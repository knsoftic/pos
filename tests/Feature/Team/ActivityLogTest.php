<?php

namespace Tests\Feature\Team;

use App\Models\AuditLog;
use App\Models\Business;
use App\Models\Product;
use App\Services\AuditService;
use App\Services\ProductService;
use App\Services\SaleService;
use App\Support\FeatureRegistry;
use App\Support\PermissionRegistry;
use Illuminate\Support\Carbon;
use Tests\Feature\Sales\PosScreenTest;

/**
 * The shop's activity log (#61, #177).
 *
 * ⚠️ WHY THIS FILE EXISTS. "Activity Log" was sold on Professional, and the
 * trail behind it was being written all along — but there was no screen for a
 * shop to read it, and `audit.view` was checked nowhere. A feature sweep in the
 * browser found it.
 *
 * The one rule that matters most here: `audit_logs` has no tenant scope of its
 * own, so the page pins every query to the shop by hand. The first test below
 * is that rule.
 */
class ActivityLogTest extends PosScreenTest
{
    /** Save the product the way its form does: every field, one of them changed. */
    protected function edit(Product $product, array $changes): void
    {
        $product->refresh();

        app(ProductService::class)->update($product, array_merge([
            'name' => $product->name,
            'sku' => $product->sku,
            'barcode' => $product->barcode,
            'category_id' => $product->category_id,
            'brand_id' => $product->brand_id,
            'unit_id' => $product->unit_id,
            'cost_price' => $product->cost_price,
            'selling_price' => $product->selling_price,
            'tax_rate' => $product->tax_rate,
            'alert_quantity' => $product->alert_quantity,
            'track_inventory' => $product->track_inventory,
            'description' => $product->description,
        ], $changes));
    }

    // ═════════════════════════════════════════════════════ tenancy

    public function test_another_shops_trail_never_shows(): void
    {
        $this->setUpBusiness();

        $other = Business::factory()->create();

        AuditLog::query()->create([
            'business_id' => $other->id,
            'actor_type' => AuditService::ACTOR_USER,
            'event' => 'sale.voided',
            'description' => 'NEIGHBOURS SECRET VOID',
            'created_at' => now(),
        ]);

        // The operator's own events have no shop at all — and are not this
        // shop's business either.
        AuditLog::query()->create([
            'business_id' => null,
            'actor_type' => AuditService::ACTOR_ADMIN,
            'event' => 'plan.updated',
            'description' => 'OPERATOR PLAN EDIT',
            'created_at' => now(),
        ]);

        app(AuditService::class)->log('product.created', null, 'OUR OWN ENTRY');

        $this->actingAs($this->owner)->get(route('app.activity.index'))
            ->assertOk()
            ->assertSee('OUR OWN ENTRY')
            ->assertDontSee('NEIGHBOURS SECRET VOID')
            ->assertDontSee('OPERATOR PLAN EDIT');
    }

    // ═════════════════════════════════════════════════════ what it shows

    public function test_it_says_who_did_it(): void
    {
        $this->setUpBusiness();
        $this->actingAs($this->owner);

        app(SaleService::class)->complete([], [
            ['product_id' => $this->stocked(price: 70)->id, 'quantity' => 1],
        ], [['method' => 'cash', 'amount' => 70]]);

        $this->get(route('app.activity.index'))
            ->assertOk()
            ->assertSee($this->owner->name)
            ->assertSee('Sale');
    }

    public function test_a_price_change_says_from_what_to_what(): void
    {
        /*
         | "Store Owner updated Cola" is half an answer. Product edits used to
         | record only the SKU; now they record what moved.
         */
        $this->setUpBusiness();
        $this->actingAs($this->owner);

        $product = $this->stocked(price: 70);

        $this->edit($product, ['selling_price' => 85]);

        $this->get(route('app.activity.index'))
            ->assertOk()
            ->assertSee('Selling Price')
            ->assertSee('70.00')
            ->assertSee('85');
    }

    public function test_the_log_is_not_a_side_door_to_cost_prices(): void
    {
        // Somebody who may read the trail but not see costs learns that the
        // cost changed — not to what.
        $this->setUpBusiness();
        $this->actingAs($this->owner);

        $product = $this->stocked(price: 70, overrides: ['cost_price' => 41.25]);
        $this->edit($product, ['cost_price' => 47.5]);

        $auditor = $this->userWith([PermissionRegistry::AUDIT_VIEW]);

        $this->actingAs($auditor)->get(route('app.activity.index'))
            ->assertOk()
            ->assertSee('Cost Price')
            ->assertDontSee('47.50')
            ->assertDontSee('41.25');
    }

    public function test_times_are_the_shops_own_day(): void
    {
        $this->setUpBusiness();
        $this->business->forceFill(['timezone' => 'Asia/Karachi'])->save();

        // 21:30 UTC on the 24th is 02:30 on the 25th in Karachi.
        AuditLog::query()->create([
            'business_id' => $this->business->id,
            'actor_type' => AuditService::ACTOR_SYSTEM,
            'event' => 'sale.completed',
            'description' => 'LATE NIGHT SALE',
            'created_at' => Carbon::parse('2026-12-24 21:30:00', 'UTC'),
        ]);

        // Filtering by the 25th — the shop's day — finds it.
        $this->actingAs($this->owner)
            ->get(route('app.activity.index', ['from' => '2026-12-25', 'to' => '2026-12-25']))
            ->assertOk()
            ->assertSee('LATE NIGHT SALE')
            ->assertSee('02:30');

        // And the 24th — UTC's day — does not.
        $this->actingAs($this->owner)
            ->get(route('app.activity.index', ['from' => '2026-12-24', 'to' => '2026-12-24']))
            ->assertOk()
            ->assertDontSee('LATE NIGHT SALE');
    }

    public function test_it_can_be_narrowed_to_one_person(): void
    {
        $this->setUpBusiness();

        $cashier = $this->userWith([PermissionRegistry::POS_OPERATE], ['name' => 'Cashier Bilal']);

        app(AuditService::class)->log('auth.login', null, 'OWNER ENTRY', actor: $this->owner);
        app(AuditService::class)->log('auth.login', null, 'BILAL ENTRY', actor: $cashier);

        $this->actingAs($this->owner)
            ->get(route('app.activity.index', ['user' => $cashier->id]))
            ->assertOk()
            ->assertSee('BILAL ENTRY')
            ->assertDontSee('OWNER ENTRY');
    }

    // ═════════════════════════════════════════════════════ who may see it

    public function test_a_cashier_cannot_read_the_trail(): void
    {
        $this->setUpBusiness();

        $cashier = $this->userWith([PermissionRegistry::POS_OPERATE]);

        $this->actingAs($cashier)->getJson(route('app.activity.index'))->assertForbidden();

        $this->actingAs($cashier)->get(route('app.dashboard'))
            ->assertDontSee(route('app.activity.index'), escape: false);
    }

    public function test_a_plan_without_it_does_not_offer_it(): void
    {
        $this->setUpBusiness([FeatureRegistry::TEAM_ACTIVITY_LOG => false]);

        $this->actingAs($this->owner)->getJson(route('app.activity.index'))->assertForbidden();

        $this->actingAs($this->owner)->get(route('app.dashboard'))
            ->assertDontSee(route('app.activity.index'), escape: false);
    }

    public function test_the_owner_finds_it_in_the_sidebar(): void
    {
        $this->setUpBusiness();

        $this->actingAs($this->owner)->get(route('app.dashboard'))
            ->assertOk()
            ->assertSee(route('app.activity.index'), escape: false);
    }
}
