<?php

namespace Tests\Feature\Deployment;

use App\Enums\ProductType;
use App\Enums\StockMovementType;
use App\Models\Admin;
use App\Models\BackupRun;
use App\Models\Branch;
use App\Models\Business;
use App\Models\Feature;
use App\Models\Limit;
use App\Models\Plan;
use App\Models\Product;
use App\Models\SecureSetting;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Backup\GoogleDrive;
use App\Services\Backup\OffsiteBackup;
use App\Services\Backup\ShopExporter;
use App\Services\CustomerService;
use App\Services\InventoryService;
use App\Services\OrganizationProvisioner;
use App\Services\ProductService;
use App\Services\SaleService;
use App\Support\BranchContext;
use App\Support\LimitRegistry;
use App\Support\TenantContext;
use Database\Seeders\FeatureSeeder;
use Database\Seeders\LimitSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use ZipArchive;

/**
 * Two real shops with stock, a customer and a sale; a pretend Google Drive;
 * and a way to compare every row a shop owns before and after.
 * Shared by the backup and the deletion tests.
 */
trait ShopFixtures
{
    protected Plan $plan;

    /** @var list<array{method: string, url: string, data: array}> */
    protected array $google = [];

    protected string $work;

    /** Run by Laravel itself (setUp + trait name), after RefreshDatabase. */
    protected function setUpShopFixtures(): void
    {
        $this->seed(FeatureSeeder::class);
        $this->seed(LimitSeeder::class);

        $this->plan = Plan::factory()->monthly()->create();

        foreach (Feature::query()->get() as $feature) {
            $this->plan->features()->attach($feature->id, ['is_enabled' => true]);
        }

        foreach ([LimitRegistry::PRODUCTS, LimitRegistry::CUSTOMERS, LimitRegistry::BRANCHES, LimitRegistry::EMPLOYEES] as $code) {
            $this->plan->limits()->attach(Limit::query()->where('code', $code)->firstOrFail()->id, ['value' => 100]);
        }

        Storage::fake('public');

        $this->work = storage_path('app/offsite-test-'.uniqid());
        File::ensureDirectoryExists($this->work);
    }

    /** Run by Laravel itself (tearDown + trait name). */
    protected function tearDownShopFixtures(): void
    {
        File::deleteDirectory($this->work);
        app(TenantContext::class)->forget();
    }

    /** A shop with a branch, roles, a product on the shelf, a customer and a sale. */
    protected function shop(string $name, string $product, string $customer): Business
    {
        $business = Business::factory()->create(['name' => $name]);
        $owner = User::factory()->for($business)->create(['is_business_owner' => true]);

        Subscription::factory()->forBusiness($business)->forPlan($this->plan)->create();
        app(OrganizationProvisioner::class)->provision($business);

        app(TenantContext::class)->setBusiness($business);
        app(BranchContext::class)->forUser($owner->refresh());
        $this->actingAs($owner);

        $branch = Branch::query()->forBusiness($business->id)->firstOrFail();

        $item = app(ProductService::class)->create([
            'name' => $product,
            'type' => ProductType::Standard->value,
            'cost_price' => 40,
            'selling_price' => 70,
        ]);

        Storage::disk('public')->put("products/{$item->id}.jpg", 'picture of '.$product);
        Product::query()->whereKey($item->id)->update(['image_path' => "products/{$item->id}.jpg"]);

        app(InventoryService::class)->createMovement([
            'product' => $item,
            'branch_id' => $branch->id,
            'type' => StockMovementType::Purchase,
            'quantity' => 20,
            'unit_cost' => 40,
        ]);

        app(CustomerService::class)->create(['name' => $customer, 'phone' => '0300'.random_int(1000000, 9999999)]);

        app(SaleService::class)->complete([], [
            ['product_id' => $item->id, 'quantity' => 2],
        ], [['method' => 'cash', 'amount' => 140]]);

        app(TenantContext::class)->forget();

        return $business;
    }

    /** Every row the shop owns, table by table, in a form that compares exactly. */
    protected function snapshot(Business $business): array
    {
        $out = [];

        foreach (app(ShopExporter::class)->plan($business->id) as $table => [$where, $bindings]) {
            $rows = DB::table($table)->whereRaw($where, $bindings)->get()
                ->map(fn ($row) => json_encode((array) $row))
                ->sort()
                ->values()
                ->all();

            $out[$table] = $rows;
        }

        return $out;
    }

    protected function connectDrive(): void
    {
        SecureSetting::put('google_drive.client_id', 'test.apps.googleusercontent.com');
        SecureSetting::put('google_drive.client_secret', 'test-secret');
        SecureSetting::put('google_drive.refresh_token', 'refresh-123');
    }

    /**
     * A pretend Google Drive. Records every call; folders get ids; uploads
     * whose file name contains one of $refuse fail.
     *
     * @param  list<string>  $refuse
     */
    protected function fakeGoogle(array $refuse = [], bool $revoked = false): void
    {
        $this->google = [];
        $next = 0;

        Http::fake(function (Request $request) use ($refuse, $revoked, &$next) {
            $url = $request->url();
            $method = $request->method();
            $data = str_contains($request->header('Content-Type')[0] ?? '', 'json') ? ($request->data() ?: []) : [];

            $this->google[] = ['method' => $method, 'url' => $url, 'data' => $data];

            if (str_starts_with($url, 'https://oauth2.googleapis.com/token')) {
                return $revoked
                    ? Http::response(['error' => 'invalid_grant'], 400)
                    : Http::response(['access_token' => 'access-1', 'expires_in' => 3600, 'refresh_token' => 'refresh-new']);
            }

            if (str_contains($url, '/drive/v3/about')) {
                return Http::response(['user' => ['emailAddress' => 'owner@example.test']]);
            }

            if (str_contains($url, 'upload/drive/v3/files?uploadType=resumable')) {
                return Http::response([], 200, ['Location' => 'https://upload.test/session/'.rawurlencode($data['name'] ?? 'x')]);
            }

            if (str_starts_with($url, 'https://upload.test/session/')) {
                $name = rawurldecode(substr($url, strlen('https://upload.test/session/')));

                foreach ($refuse as $bad) {
                    if (str_contains($name, $bad)) {
                        return Http::response(['error' => ['message' => 'Quota exceeded']], 403);
                    }
                }

                return Http::response(['id' => 'file-'.(++$next), 'size' => '100']);
            }

            if ($method === 'POST' && str_contains($url, '/drive/v3/files')) {
                return Http::response(['id' => 'folder-'.(++$next)]);
            }

            if ($method === 'GET' && preg_match('#/drive/v3/files/[^?/]+#', $url)) {
                return Http::response(['id' => 'x', 'trashed' => false]);
            }

            if ($method === 'DELETE') {
                return Http::response(null, 204);
            }

            return Http::response(['files' => []]);
        });
    }

    /** @return list<string> names of the folders the fake was asked to make */
    protected function folders(): array
    {
        return collect($this->google)
            ->filter(fn ($c) => $c['method'] === 'POST' && ($c['data']['mimeType'] ?? null) === 'application/vnd.google-apps.folder')
            ->map(fn ($c) => $c['data']['name'])
            ->values()
            ->all();
    }

    /** @return list<string> */
    protected function uploadedNames(): array
    {
        return collect($this->google)
            ->filter(fn ($c) => str_contains($c['url'], 'uploadType=resumable'))
            ->map(fn ($c) => $c['data']['name'])
            ->values()
            ->all();
    }

    /** Run a shop file the way `mysql db < shop.sql` would. */
    protected function restore(string $sql): void
    {
        // START TRANSACTION would commit this test's own transaction and leak
        // rows into the next test. The file's atomicity is MySQL's; what is
        // under test here is that it puts back exactly the right rows.
        $this->assertStringContainsString("START TRANSACTION;\n", $sql);
        $this->assertStringContainsString("\nCOMMIT;\n", $sql);

        DB::unprepared(str_replace(["START TRANSACTION;\n", "\nCOMMIT;\n"], ['', "\n"], $sql));
    }

    protected function sqlOf(Business $business): string
    {
        $export = app(ShopExporter::class)->export($business, $this->work);
        $zip = new ZipArchive;
        $zip->open($export['path']);

        return $zip->getFromName('shop.sql');
    }

    protected function sellAgain(Business $business): void
    {
        $owner = User::query()->where('business_id', $business->id)->firstOrFail();
        app(TenantContext::class)->setBusiness($business);
        app(BranchContext::class)->forUser($owner);
        $this->actingAs($owner);

        app(SaleService::class)->complete([], [
            ['product_id' => Product::query()->firstOrFail()->id, 'quantity' => 1],
        ], [['method' => 'cash', 'amount' => 70]]);

        app(TenantContext::class)->forget();
    }

}
