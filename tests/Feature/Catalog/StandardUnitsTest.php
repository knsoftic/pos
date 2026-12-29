<?php

namespace Tests\Feature\Catalog;

use App\Models\Business;
use App\Models\Unit;
use App\Services\CatalogService;
use App\Services\OrganizationProvisioner;
use App\Support\TenantContext;
use Database\Seeders\FeatureSeeder;
use Database\Seeders\LimitSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Shops sell by the piece, the kilo, the litre, the metre, the strip and the
 * tola. A new shop gets all of them; an old one gets the ones it lacks.
 */
class StandardUnitsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(FeatureSeeder::class);
        $this->seed(LimitSeeder::class);
    }

    protected function tearDown(): void
    {
        app(TenantContext::class)->forget();
        parent::tearDown();
    }

    protected function unitsOf(Business $business)
    {
        return app(TenantContext::class)->runFor($business, fn () => Unit::query()->orderBy('id')->get());
    }

    public function test_a_new_shop_can_sell_by_weight_volume_length_and_count(): void
    {
        $shop = Business::factory()->create();
        app(OrganizationProvisioner::class)->provision($shop);

        $units = $this->unitsOf($shop)->keyBy('short_name');

        $this->assertSame('Piece', $this->unitsOf($shop)->first()->name);
        foreach (['pc', 'kg', 'g', 'ltr', 'ml', 'm', 'dz', 'box', 'pack', 'strip', 'tola'] as $short) {
            $this->assertTrue($units->has($short), "Missing unit {$short}");
        }

        // A kilo of rice can be sold as 1.5; a piece cannot be sold as half.
        $this->assertTrue($units['kg']->allows_decimals);
        $this->assertTrue($units['ltr']->allows_decimals);
        $this->assertTrue($units['tola']->allows_decimals);
        $this->assertFalse($units['pc']->allows_decimals);
        $this->assertFalse($units['strip']->allows_decimals);

        // Stand-alone: no conversions, so no plan feature is needed for any of them.
        $this->assertTrue($units->every(fn (Unit $u) => $u->base_unit_id === null));
    }

    public function test_an_older_shop_gets_only_what_it_lacks_and_keeps_its_own(): void
    {
        $shop = Business::factory()->create();

        app(TenantContext::class)->runFor($shop, function () use ($shop): void {
            foreach ([['Piece', 'pc', false], ['KG', 'Kilo', true]] as [$name, $short, $dec]) {
                $u = new Unit(['name' => $name, 'short_name' => $short, 'conversion_factor' => 1, 'allows_decimals' => $dec, 'is_active' => true]);
                $u->business_id = $shop->id;
                $u->save();
            }
        });

        $added = app(CatalogService::class)->ensureStandardUnits($shop);
        $again = app(CatalogService::class)->ensureStandardUnits($shop);

        $units = $this->unitsOf($shop);

        // "KG"/"Kilo" is the shop's own kilogram: kept as it was, no second one.
        $this->assertSame(1, $units->filter(fn ($u) => in_array(mb_strtolower($u->short_name), ['kg', 'kilo'], true) || mb_strtolower($u->name) === 'kilogram')->count());
        $this->assertSame(1, $units->where('name', 'Piece')->count());
        $this->assertSame(0, $units->where('name', 'Kilogram')->count());
        $this->assertSame(count(CatalogService::STANDARD_UNITS) - 2, $added);
        $this->assertSame(0, $again, 'Running it twice must add nothing the second time.');
        $this->assertTrue($units->contains('short_name', 'tola'));
    }

    public function test_the_migration_reaches_every_existing_shop(): void
    {
        $a = Business::factory()->create();
        $b = Business::factory()->create();

        $migration = require database_path('migrations/2026_12_29_100001_add_standard_units_to_existing_shops.php');
        $migration->up();

        $this->assertCount(count(CatalogService::STANDARD_UNITS), $this->unitsOf($a));
        $this->assertCount(count(CatalogService::STANDARD_UNITS), $this->unitsOf($b));
    }
}
