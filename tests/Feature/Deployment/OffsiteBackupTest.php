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
use Tests\TestCase;
use ZipArchive;

/**
 * Off-site backups: one file per shop, sent to Google Drive.
 *
 * ================= WHAT THESE TESTS DEFEND =================
 *  1. A SHOP'S FILE NEVER CARRIES ANOTHER SHOP'S ROWS.
 *  2. A SHOP COMES BACK EXACTLY — rows deleted, file restored, every row of
 *     every table identical, and the other shop untouched throughout.
 *  3. NO TABLE IS SILENTLY LEFT OUT. A new table must be classified, or the
 *     export stops and names it.
 *  4. ONE SHOP FAILING DOES NOT STOP THE OTHERS, and is named, not hidden.
 *  5. THE SECRET IS WRITE-ONLY and stored encrypted; the OAuth answer is
 *     accepted only with the state this admin's own button set.
 */
class OffsiteBackupTest extends TestCase
{
    use RefreshDatabase;

    use ShopFixtures;

    // ═══════════════════════════════════════════════════════════ the export

    public function test_every_table_belongs_to_a_shop_or_to_the_platform(): void
    {
        $exporter = app(ShopExporter::class);
        $plan = $exporter->plan(1);

        foreach ($exporter->tables() as $table) {
            $this->assertTrue(
                isset($plan[$table]) || in_array($table, ShopExporter::PLATFORM_TABLES, true),
                "Table `{$table}` is in no shop backup and is not marked as the platform's.",
            );
        }

        $this->assertArrayHasKey('sales', $plan);
        $this->assertArrayHasKey('role_permissions', $plan);
        $this->assertArrayHasKey('stock_transfer_items', $plan);
    }

    public function test_a_new_unclassified_table_stops_the_export_and_is_named(): void
    {
        // Not a real CREATE TABLE: DDL commits the test's transaction.
        $exporter = app(ShopExporter::class);

        try {
            $exporter->plan(1, [...$exporter->tables(), 'zz_new_thing']);
            $this->fail('An unclassified table was silently skipped.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('zz_new_thing', $e->getMessage());
        }
    }

    public function test_a_shops_file_never_carries_another_shops_rows(): void
    {
        $ali = $this->shop('Ali Traders', 'Ali Special Tea', 'Aslam Bhai');
        $this->shop('Bilal Store', 'Bilal Secret Soap', 'Kamran Sahib');

        $export = app(ShopExporter::class)->export($ali, $this->work);

        $zip = new ZipArchive;
        $zip->open($export['path']);
        $sql = $zip->getFromName('shop.sql');
        $manifest = json_decode($zip->getFromName('manifest.json'), true);

        $this->assertStringContainsString('Ali Special Tea', $sql);
        $this->assertStringContainsString('Aslam Bhai', $sql);
        $this->assertStringNotContainsString('Bilal', $sql);
        $this->assertStringNotContainsString('Kamran', $sql);

        $this->assertSame($ali->id, $manifest['business']['id']);
        $this->assertSame(1, $manifest['tables']['sales']);

        // Its picture travels with it; the other shop's does not.
        $pictures = collect(range(0, $zip->numFiles - 1))->map(fn ($i) => $zip->getNameIndex($i))->filter(fn ($n) => str_starts_with($n, 'files/'));
        $this->assertCount(1, $pictures);
        $this->assertSame('picture of Ali Special Tea', $zip->getFromName($pictures->first()));
    }

    public function test_a_shop_comes_back_exactly_after_its_rows_are_lost(): void
    {
        $ali = $this->shop('Ali Traders', 'Ali Special Tea', 'Aslam Bhai');
        $bilal = $this->shop('Bilal Store', 'Bilal Secret Soap', 'Kamran Sahib');

        $before = $this->snapshot($ali);
        $bilalBefore = $this->snapshot($bilal);
        $this->assertNotEmpty($before['stock_movements']);
        $this->assertNotEmpty($before['role_permissions']);

        $sql = $this->sqlOf($ali);

        // The worst day: every row of the shop is gone.
        DB::statement('SET FOREIGN_KEY_CHECKS=0');
        $plan = app(ShopExporter::class)->plan($ali->id);
        foreach (array_merge(array_intersect_key($plan, ShopExporter::THROUGH_PARENT), $plan) as $table => [$where, $bindings]) {
            DB::table($table)->whereRaw($where, $bindings)->delete();
        }
        DB::statement('SET FOREIGN_KEY_CHECKS=1');

        $this->assertSame(0, DB::table('sales')->where('business_id', $ali->id)->count());

        $this->restore($sql);

        $this->assertSame($before, $this->snapshot($ali), 'The restored shop differs from the one that was backed up.');
        $this->assertSame($bilalBefore, $this->snapshot($bilal), 'Restoring one shop changed another.');
    }

    public function test_restoring_rewinds_that_shop_only(): void
    {
        $ali = $this->shop('Ali Traders', 'Ali Special Tea', 'Aslam Bhai');
        $bilal = $this->shop('Bilal Store', 'Bilal Secret Soap', 'Kamran Sahib');

        $before = $this->snapshot($ali);
        $sql = $this->sqlOf($ali);

        // Life goes on in both shops after the backup.
        $this->sellAgain($ali);
        $this->sellAgain($bilal);
        $bilalNow = $this->snapshot($bilal);
        $this->assertSame(2, DB::table('sales')->where('business_id', $ali->id)->count());

        $this->restore($sql);

        $this->assertSame($before, $this->snapshot($ali), 'The later sale survived the restore.');
        $this->assertSame($bilalNow, $this->snapshot($bilal), 'Restoring Ali Traders rewound Bilal Store too.');
        $this->assertSame(2, DB::table('sales')->where('business_id', $bilal->id)->count());
    }

    // ═══════════════════════════════════════════════════════════ to Google Drive

    public function test_each_shop_lands_in_its_own_folder_on_drive(): void
    {
        $ali = $this->shop('Ali Traders', 'Tea', 'Aslam');
        $bilal = $this->shop('Bilal Store', 'Soap', 'Kamran');
        $this->connectDrive();
        $this->fakeGoogle();

        $archive = $this->work.'/pos-backup-2026-12-24-010000.zip';
        File::put($archive, 'whole system');

        $run = app(OffsiteBackup::class)->run($archive);

        $this->assertSame(BackupRun::STATUS_OK, $run->status);
        $this->assertSame(2, $run->shops_uploaded);
        $this->assertSame(2, $run->shops_total);
        $this->assertSame('pos-backup-2026-12-24-010000.zip', $run->full_file);

        $folders = $this->folders();
        $this->assertContains('KN Softic POS Backups', $folders);
        $this->assertContains('Whole system', $folders);
        $this->assertContains('Shops', $folders);
        $this->assertContains("Ali Traders (#{$ali->id})", $folders);
        $this->assertContains("Bilal Store (#{$bilal->id})", $folders);
        $this->assertContains(now('Asia/Karachi')->format('Y-m'), $folders);

        $names = $this->uploadedNames();
        $this->assertContains('pos-backup-2026-12-24-010000.zip', $names);
        $this->assertCount(1, array_filter($names, fn ($n) => str_starts_with($n, Business::find($ali->id)->slug.'_')));

        // Every file is tagged, so pruning can only ever find our own.
        $upload = collect($this->google)->first(fn ($c) => str_contains($c['url'], 'uploadType=resumable'));
        $this->assertSame(['knSofticPosBackup' => '1'], $upload['data']['appProperties']);
    }

    public function test_one_shop_failing_does_not_stop_the_others_and_is_named(): void
    {
        $ali = $this->shop('Ali Traders', 'Tea', 'Aslam');
        $this->shop('Bilal Store', 'Soap', 'Kamran');
        $this->connectDrive();
        $this->fakeGoogle(refuse: [Business::find($ali->id)->slug.'_']);

        $run = app(OffsiteBackup::class)->run(null, systemError: 'mysqldump failed');

        $this->assertSame(BackupRun::STATUS_PARTIAL, $run->status);
        $this->assertSame(1, $run->shops_uploaded);

        $what = collect($run->failures)->pluck('why', 'what');
        $this->assertStringContainsString('Quota exceeded', $what["Ali Traders (#{$ali->id})"]);
        $this->assertSame('mysqldump failed', $what['Whole system']);
    }

    public function test_a_withdrawn_google_permission_is_said_in_plain_words(): void
    {
        $this->shop('Ali Traders', 'Tea', 'Aslam');
        $this->connectDrive();
        $this->fakeGoogle(revoked: true);

        $run = app(OffsiteBackup::class)->run(null);

        $this->assertSame(BackupRun::STATUS_FAILED, $run->status);
        $this->assertStringContainsString('Connect Google Drive again', $run->message);
    }

    public function test_pruning_only_asks_for_files_this_app_tagged(): void
    {
        $this->connectDrive();
        $this->fakeGoogle();

        app(GoogleDrive::class)->prune(now()->subDays(60));

        $list = collect($this->google)->first(fn ($c) => $c['method'] === 'GET' && str_contains($c['url'], 'appProperties'));
        $this->assertNotNull($list);
        $this->assertStringContainsString(rawurlencode("appProperties has { key='knSofticPosBackup' and value='1' }"), str_replace('+', '%20', $list['url']));
    }

    public function test_the_nightly_backup_still_sends_the_shops_when_the_dump_fails(): void
    {
        $this->shop('Ali Traders', 'Tea', 'Aslam');
        $this->connectDrive();
        $this->fakeGoogle();

        config([
            'backup.mysqldump' => 'C:\\nowhere\\mysqldump.exe',
            'filesystems.disks.backup_test' => ['driver' => 'local', 'root' => $this->work.'/disk'],
            'backup.destination.disk' => 'backup_test',
        ]);

        $this->artisan('pos:backup')->assertFailed();

        $run = BackupRun::query()->latest('id')->firstOrFail();
        $this->assertSame(BackupRun::STATUS_PARTIAL, $run->status);
        $this->assertSame(1, $run->shops_uploaded);
        $this->assertNull($run->full_file);
    }

    public function test_without_drive_the_nightly_backup_behaves_as_before(): void
    {
        Http::fake();

        config([
            'backup.mysqldump' => 'C:\\nowhere\\mysqldump.exe',
            'filesystems.disks.backup_test' => ['driver' => 'local', 'root' => $this->work.'/disk'],
            'backup.destination.disk' => 'backup_test',
        ]);

        $this->artisan('pos:backup')->assertFailed();

        $this->assertSame(0, BackupRun::query()->count());
        Http::assertNothingSent();
    }

    // ═══════════════════════════════════════════════════════════ the admin screen

    public function test_the_secret_is_stored_encrypted_and_never_shown_again(): void
    {
        $admin = Admin::factory()->create();

        $this->actingAs($admin, 'admin')
            ->post(route('admin.backups.credentials'), [
                'client_id' => '1234-abc.apps.googleusercontent.com',
                'client_secret' => 'GOCSPX-very-secret-value',
            ])
            ->assertRedirect();

        $raw = DB::table('secure_settings')->where('key', 'google_drive.client_secret')->value('value');
        $this->assertNotNull($raw);
        $this->assertStringNotContainsString('GOCSPX-very-secret-value', $raw);
        $this->assertSame('GOCSPX-very-secret-value', SecureSetting::value('google_drive.client_secret'));

        $this->actingAs($admin, 'admin')
            ->get(route('admin.backups.index'))
            ->assertOk()
            ->assertSee('1234-abc.apps.googleusercontent.com')
            ->assertDontSee('GOCSPX-very-secret-value')
            ->assertSee('Connect Google Drive');
    }

    public function test_googles_answer_is_refused_without_this_admins_state(): void
    {
        $admin = Admin::factory()->create();
        SecureSetting::put('google_drive.client_id', 'test.apps.googleusercontent.com');
        SecureSetting::put('google_drive.client_secret', 'test-secret');
        $this->fakeGoogle();

        $this->actingAs($admin, 'admin')
            ->withSession(['google_drive.oauth_state' => 'the-real-state'])
            ->get(route('admin.backups.google.callback', ['code' => 'attacker-code', 'state' => 'forged']))
            ->assertRedirect(route('admin.backups.index'))
            ->assertSessionHas('error');

        $this->assertNull(SecureSetting::value('google_drive.refresh_token'));
        Http::assertNothingSent();
    }

    public function test_connecting_keeps_a_refresh_token_and_names_the_account(): void
    {
        $admin = Admin::factory()->create();
        SecureSetting::put('google_drive.client_id', 'test.apps.googleusercontent.com');
        SecureSetting::put('google_drive.client_secret', 'test-secret');
        $this->fakeGoogle();

        $connect = $this->actingAs($admin, 'admin')->post(route('admin.backups.google.connect'));
        $location = $connect->headers->get('Location');
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);

        $this->assertStringStartsWith('https://accounts.google.com/', $location);
        $this->assertSame(GoogleDrive::SCOPE, $query['scope']);
        $this->assertSame('offline', $query['access_type']);

        $this->get(route('admin.backups.google.callback', ['code' => 'good-code', 'state' => $query['state']]))
            ->assertRedirect(route('admin.backups.index'))
            ->assertSessionHas('success');

        $this->assertSame('refresh-new', SecureSetting::value('google_drive.refresh_token'));
        $this->assertSame('owner@example.test', SecureSetting::value('google_drive.email'));
        $this->assertTrue(app(GoogleDrive::class)->isConnected());
    }

    public function test_only_an_operator_reaches_the_backups_screen(): void
    {
        $this->get(route('admin.backups.index'))->assertRedirect(route('admin.login'));

        $business = Business::factory()->create();
        $owner = User::factory()->for($business)->create(['is_business_owner' => true]);

        $this->actingAs($owner)->get(route('admin.backups.index'))->assertRedirect(route('admin.login'));
        $this->actingAs($owner)->post(route('admin.backups.run'))->assertRedirect(route('admin.login'));
    }
}
