<?php

namespace Tests\Feature\Catalog;

use App\Enums\ProductType;
use App\Models\AuditLog;
use App\Models\Brand;
use App\Models\Business;
use App\Models\Category;
use App\Models\Feature;
use App\Models\Limit;
use App\Models\Plan;
use App\Models\Product;
use App\Models\Role;
use App\Models\Subscription;
use App\Models\Unit;
use App\Models\User;
use App\Services\OrganizationProvisioner;
use App\Services\ProductImportService;
use App\Services\ProductService;
use App\Support\LimitRegistry;
use App\Support\PermissionRegistry;
use App\Support\TenantContext;
use Database\Seeders\FeatureSeeder;
use Database\Seeders\LimitSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

/**
 * Bulk delete / activate / edit on the product list.
 *
 * What these defend:
 *   1. ONLY THE SELECTION. Ticked ids, or exactly what the list's filters match
 *      ("all N matching") — never a product outside it, never another shop's.
 *   2. SAME AUTHORITIES AS ONE AT A TIME. Delete needs products.delete, edit
 *      needs products.update, cost moves only for someone who may see cost.
 *   3. HISTORY PER PRODUCT. A bulk edit leaves an audit entry on each product
 *      with its old and new values.
 *   4. DELETE THEN RE-IMPORT WORKS. A deleted product keeps its SKU, so the
 *      importer brings it back instead of failing on every line.
 */
class ProductBulkTest extends TestCase
{
    use RefreshDatabase;

    protected Business $business;

    protected User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(FeatureSeeder::class);
        $this->seed(LimitSeeder::class);

        $this->business = Business::factory()->create(['name' => 'Bulk Pharmacy']);
        $this->owner = User::factory()->for($this->business)->create(['is_business_owner' => true]);

        $plan = Plan::factory()->monthly()->create();

        foreach (Feature::query()->get() as $feature) {
            $plan->features()->attach($feature->id, ['is_enabled' => true]);
        }

        foreach ([LimitRegistry::PRODUCTS => 100, LimitRegistry::CATEGORIES => 50, LimitRegistry::BRANDS => 50, LimitRegistry::BRANCHES => 10] as $code => $value) {
            $plan->limits()->attach(Limit::query()->where('code', $code)->firstOrFail()->id, ['value' => $value]);
        }

        Subscription::factory()->forBusiness($this->business)->forPlan($plan)->create();
        app(OrganizationProvisioner::class)->provision($this->business);
        app(TenantContext::class)->setBusiness($this->business);
    }

    protected function product(string $name, float $price = 100, array $extra = []): Product
    {
        return app(ProductService::class)->create(array_merge([
            'name' => $name,
            'type' => ProductType::Standard->value,
            'cost_price' => $price / 2,
            'selling_price' => $price,
        ], $extra));
    }

    protected function staff(array $permissions): User
    {
        $role = Role::factory()->for($this->business)->withPermissions($permissions)->create();

        return User::factory()->for($this->business)->create(['role_id' => $role->id]);
    }

    // ═══════════════════════════════════════════════════════════════ delete

    public function test_bulk_delete_removes_only_the_ticked_products(): void
    {
        [$a, $b, $c] = [$this->product('Panadol'), $this->product('Brufen'), $this->product('Flagyl')];

        $this->actingAs($this->owner)
            ->post(route('app.products.bulk.delete'), ['ids' => [$a->id, $b->id]])
            ->assertRedirect()
            ->assertSessionHas('success', '2 products deleted.');

        $this->assertSoftDeleted($a);
        $this->assertSoftDeleted($b);
        $this->assertNotSoftDeleted($c);
    }

    public function test_all_matching_follows_the_lists_filters_exactly(): void
    {
        $tablets = Category::factory()->for($this->business)->create(['name' => 'Tablet']);
        $syrups = Category::factory()->for($this->business)->create(['name' => 'Syrup']);

        $t1 = $this->product('Panadol Tablets', 40, ['category_id' => $tablets->id]);
        $t2 = $this->product('Brufen Tablets', 50, ['category_id' => $tablets->id]);
        $s1 = $this->product('Brufen Syrup', 120, ['category_id' => $syrups->id]);

        // "Brufen" within Tablets: one product, though two say Brufen and two are tablets.
        $this->actingAs($this->owner)
            ->post(route('app.products.bulk.status'), [
                'all_matching' => 1,
                'active' => 0,
                'filter' => ['search' => 'Brufen', 'category' => (string) $tablets->id],
            ])
            ->assertRedirect(route('app.products.index', ['search' => 'Brufen', 'category' => $tablets->id]));

        $this->assertFalse($t2->fresh()->is_active);
        $this->assertTrue($t1->fresh()->is_active);
        $this->assertTrue($s1->fresh()->is_active);
    }

    public function test_nothing_ticked_changes_nothing(): void
    {
        $a = $this->product('Panadol');

        $this->actingAs($this->owner)
            ->post(route('app.products.bulk.delete'), [])
            ->assertSessionHasErrors('ids');

        $this->assertNotSoftDeleted($a);
    }

    public function test_another_shops_product_cannot_be_reached_by_id(): void
    {
        $mine = $this->product('Panadol');

        $other = Business::factory()->create();
        $theirs = app(TenantContext::class)->runFor($other, fn () => Product::factory()->for($other)->create());

        $this->actingAs($this->owner)
            ->post(route('app.products.bulk.delete'), ['ids' => [$mine->id, $theirs->id]])
            ->assertSessionHas('success', '1 product deleted.');

        $this->assertNull(Product::withoutGlobalScopes()->find($theirs->id)?->deleted_at);
    }

    // ═══════════════════════════════════════════════════════════════ permissions

    public function test_bulk_actions_need_the_same_permissions_as_single_ones(): void
    {
        $a = $this->product('Panadol');

        $viewer = $this->staff([PermissionRegistry::PRODUCTS_VIEW]);
        $this->actingAs($viewer)->postJson(route('app.products.bulk.delete'), ['ids' => [$a->id]])->assertForbidden();
        $this->actingAs($viewer)->postJson(route('app.products.bulk.update'), ['ids' => [$a->id], 'is_active' => 'inactive'])->assertForbidden();

        $editor = $this->staff([PermissionRegistry::PRODUCTS_VIEW, PermissionRegistry::PRODUCTS_UPDATE]);
        $this->actingAs($editor)->postJson(route('app.products.bulk.delete'), ['ids' => [$a->id]])->assertForbidden();

        $this->assertNotSoftDeleted($a);
        $this->assertTrue($a->fresh()->is_active);

        // The list shows the boxes to the editor, not to the viewer.
        $this->actingAs($editor)->get(route('app.products.index'))->assertSee('data-bulk-item', false)->assertDontSee('Bulk delete');
        $this->actingAs($viewer)->get(route('app.products.index'))->assertDontSee('data-bulk-item', false);
    }

    public function test_someone_who_cannot_see_cost_cannot_move_it_in_bulk(): void
    {
        $a = $this->product('Panadol', 100);

        $editor = $this->staff([PermissionRegistry::PRODUCTS_VIEW, PermissionRegistry::PRODUCTS_UPDATE]);

        $this->actingAs($editor)->post(route('app.products.bulk.update'), [
            'ids' => [$a->id],
            'cost_price' => ['mode' => 'set', 'value' => 1],
            'selling_price' => ['mode' => 'increase_percent', 'value' => 10],
        ])->assertSessionHas('success');

        $this->assertEquals(50, (float) $a->fresh()->cost_price);
        $this->assertEquals(110, (float) $a->fresh()->selling_price);
    }

    // ═══════════════════════════════════════════════════════════════ edit

    public function test_bulk_edit_changes_only_the_filled_fields_and_logs_each_product(): void
    {
        $tablets = Category::factory()->for($this->business)->create(['name' => 'Tablet']);
        $haleon = Brand::factory()->for($this->business)->create(['name' => 'Haleon']);
        $strip = Unit::query()->where('short_name', 'strip')->first()
            ?? Unit::factory()->for($this->business)->create(['name' => 'Strip', 'short_name' => 'strip']);

        $a = $this->product('Panadol', 100, ['tax_rate' => 5, 'alert_quantity' => 3]);
        $b = $this->product('Brufen', 30.10, ['tax_rate' => 5, 'alert_quantity' => 3]);
        $untouched = $this->product('Flagyl', 100);

        $this->actingAs($this->owner)->post(route('app.products.bulk.update'), [
            'ids' => [$a->id, $b->id],
            'category_id' => (string) $tablets->id,
            'brand_id' => (string) $haleon->id,
            'unit_id' => (string) $strip->id,
            'selling_price' => ['mode' => 'increase_percent', 'value' => 10],
            'cost_price' => ['mode' => '', 'value' => ''],
            'tax_rate' => '',
            'alert_quantity' => '',
            'track_inventory' => '',
            'is_active' => '',
        ])->assertSessionHas('success', '2 products updated.');

        foreach ([[$a, 110.0], [$b, 33.11]] as [$product, $price]) {
            $fresh = $product->fresh();
            $this->assertSame($tablets->id, $fresh->category_id);
            $this->assertSame($haleon->id, $fresh->brand_id);
            $this->assertSame($strip->id, $fresh->unit_id);
            $this->assertEquals($price, (float) $fresh->selling_price);
            // Left empty = kept.
            $this->assertEquals(5, (float) $fresh->tax_rate);
            $this->assertEquals(3, (float) $fresh->alert_quantity);
            $this->assertEquals((float) $product->cost_price, (float) $fresh->cost_price);
        }

        $this->assertNull($untouched->fresh()->category_id);
        $this->assertEquals(100, (float) $untouched->fresh()->selling_price);

        $log = AuditLog::query()->where('event', 'product.updated')->where('auditable_id', $a->id)->latest('id')->firstOrFail();
        $this->assertEquals(100, (float) $log->properties['before']['selling_price']);
        $this->assertEquals(110, (float) $log->properties['after']['selling_price']);
    }

    public function test_a_price_never_goes_below_zero_and_none_clears_a_category(): void
    {
        $tablets = Category::factory()->for($this->business)->create(['name' => 'Tablet']);
        $a = $this->product('Panadol', 30, ['category_id' => $tablets->id]);

        $this->actingAs($this->owner)->post(route('app.products.bulk.update'), [
            'ids' => [$a->id],
            'category_id' => 'none',
            'selling_price' => ['mode' => 'decrease_amount', 'value' => 50],
        ])->assertSessionHas('success');

        $this->assertNull($a->fresh()->category_id);
        $this->assertEquals(0, (float) $a->fresh()->selling_price);
    }

    public function test_a_category_of_another_shop_is_refused(): void
    {
        $a = $this->product('Panadol');
        $other = Business::factory()->create();
        $foreign = app(TenantContext::class)->runFor($other, fn () => Category::factory()->for($other)->create());

        $this->actingAs($this->owner)->post(route('app.products.bulk.update'), [
            'ids' => [$a->id],
            'category_id' => (string) $foreign->id,
        ])->assertSessionHas('error');

        $this->assertNull($a->fresh()->category_id);
    }

    public function test_an_empty_edit_is_refused(): void
    {
        $a = $this->product('Panadol');

        $this->actingAs($this->owner)
            ->post(route('app.products.bulk.update'), ['ids' => [$a->id], 'category_id' => ''])
            ->assertSessionHas('error');
    }

    public function test_a_service_never_starts_tracking_stock(): void
    {
        $service = $this->product('Home delivery', 100, ['type' => ProductType::Service->value]);
        $item = $this->product('Panadol', 100, ['track_inventory' => false]);

        $this->actingAs($this->owner)->post(route('app.products.bulk.update'), [
            'ids' => [$service->id, $item->id],
            'track_inventory' => 'yes',
        ]);

        $this->assertFalse($service->fresh()->track_inventory);
        $this->assertTrue($item->fresh()->track_inventory);
    }

    // ═══════════════════════════════════════════════════════════ delete + re-import

    public function test_a_sheet_imported_again_after_bulk_delete_brings_the_products_back(): void
    {
        $csv = "name,sku,unit,selling_price,category\n"
            ."Panadol Tablets 500Mg,MED-09342,Tablet,3.64,Tablet\n"
            ."Brufen Syrup 90Ml,MED-01234,Bottle,180,Syrup\n";

        $import = fn () => app(ProductImportService::class)->import(
            UploadedFile::fake()->createWithContent('meds.csv', $csv),
            true,
        );

        $this->actingAs($this->owner);
        $this->assertSame(2, $import()['created']);

        $ids = Product::query()->orderBy('id')->pluck('id')->all();
        $this->post(route('app.products.bulk.delete'), ['ids' => $ids])->assertSessionHas('success', '2 products deleted.');
        $this->assertSame(0, Product::query()->count());

        $again = $import();

        $this->assertSame([], $again['errors']);
        $this->assertSame(2, $again['created']);
        $this->assertSame($ids, Product::query()->orderBy('id')->pluck('id')->all(), 'The same products came back, not copies.');
    }
}
