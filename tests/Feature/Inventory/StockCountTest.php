<?php

namespace Tests\Feature\Inventory;

use App\Enums\StockMovementType;
use App\Models\Stock;
use App\Models\StockMovement;
use App\Services\SaleService;
use App\Support\FeatureRegistry;
use App\Support\PermissionRegistry;
use Tests\Feature\Sales\PosScreenTest;

/**
 * Stock take: count the shelf, and the system corrects itself (#30).
 *
 * ⚠️ WHY THIS FILE EXISTS. "Stock Take" was sold on Professional with a
 * permission and a movement type both ready — and no screen. The plan
 * catalogue test passed it anyway, because it read the permission's feature
 * label as a gate. Both are fixed; these tests hold the screen.
 */
class StockCountTest extends PosScreenTest
{
    protected function onShelf(int $productId): float
    {
        return (float) Stock::query()
            ->where('branch_id', $this->branch->id)
            ->where('product_id', $productId)
            ->value('quantity');
    }

    protected function submitCount(array $lines, array $extra = [])
    {
        return $this->actingAs($this->owner)->post(route('app.inventory.count.store'), [
            'branch_id' => $this->branch->id,
            'lines' => $lines,
        ] + $extra);
    }

    // ═════════════════════════════════════════════════════ the count

    public function test_a_short_shelf_is_corrected_through_the_ledger(): void
    {
        $this->setUpBusiness();
        $cola = $this->stocked(quantity: 50);

        $this->submitCount([['product_id' => $cola->id, 'expected' => 50, 'counted' => 47]])
            ->assertRedirect()
            ->assertSessionHas('error');   // a loss is said as one

        $this->assertSame(47.0, $this->onShelf($cola->id));

        // Not overwritten — posted. The count is in the ledger forever.
        $movement = StockMovement::query()->where('product_id', $cola->id)->latest('id')->firstOrFail();
        $this->assertSame(StockMovementType::StockTake, $movement->type);
        $this->assertSame(-3.0, (float) $movement->quantity);
    }

    public function test_a_blank_line_is_skipped_not_written_off(): void
    {
        /*
         | ⚠️ The dangerous misreading: a shelf nobody looked at, read as
         | "counted zero", writes the whole stock off.
         */
        $this->setUpBusiness();
        $cola = $this->stocked(quantity: 50);
        $water = $this->stocked(quantity: 30, overrides: ['name' => 'Water 1.5L', 'sku' => 'WATER-1']);

        $this->submitCount([
            ['product_id' => $cola->id, 'expected' => 50, 'counted' => 50],
            ['product_id' => $water->id, 'expected' => 30, 'counted' => ''],
        ])->assertSessionHas('success');

        $this->assertSame(30.0, $this->onShelf($water->id));
    }

    public function test_a_sale_made_while_counting_is_not_mistaken_for_a_loss(): void
    {
        /*
         | ⚠️ THE SUBTLE ONE. The sheet opened saying 50. The shelf was counted:
         | 47. Before the sheet was saved, the till sold 2. The truth on the
         | shelf now is 45 — three were missing, two were sold.
         |
         | Comparing the count with the LIVE figure (48) would post −1 and
         | leave 47: it would quietly undo the sale. Comparing with what the
         | sheet showed (50) posts −3 and leaves 45. Only the second is right.
         */
        $this->setUpBusiness();
        $this->actingAs($this->owner);
        $cola = $this->stocked(quantity: 50);

        app(SaleService::class)->complete([], [['product_id' => $cola->id, 'quantity' => 2]], [['method' => 'cash', 'amount' => 140]]);
        $this->assertSame(48.0, $this->onShelf($cola->id));

        $this->submitCount([['product_id' => $cola->id, 'expected' => 50, 'counted' => 47]]);

        $this->assertSame(45.0, $this->onShelf($cola->id));
    }

    public function test_a_count_that_matches_posts_nothing(): void
    {
        $this->setUpBusiness();
        $cola = $this->stocked(quantity: 50);
        $before = StockMovement::query()->count();

        $this->submitCount([['product_id' => $cola->id, 'expected' => 50, 'counted' => 50]])
            ->assertSessionHas('success');

        $this->assertSame($before, StockMovement::query()->count());
        $this->assertStringContainsString('exactly', session('success'));
    }

    public function test_a_surplus_is_added(): void
    {
        $this->setUpBusiness();
        $cola = $this->stocked(quantity: 50);

        $this->submitCount([['product_id' => $cola->id, 'expected' => 50, 'counted' => 52]])
            ->assertSessionHas('success');

        $this->assertSame(52.0, $this->onShelf($cola->id));
    }

    public function test_the_sheet_lists_the_shelf_with_what_the_system_says(): void
    {
        $this->setUpBusiness();
        $this->stocked(quantity: 50);

        $this->actingAs($this->owner)->get(route('app.inventory.count'))
            ->assertOk()
            ->assertSee('Cola 500ml')
            ->assertSee('name="lines[0][expected]" value="50"', escape: false);
    }

    // ═════════════════════════════════════════════════════ who may do it

    public function test_a_cashier_cannot_count_stock(): void
    {
        $this->setUpBusiness();
        $cola = $this->stocked(quantity: 50);
        $cashier = $this->userWith([PermissionRegistry::POS_OPERATE, PermissionRegistry::INVENTORY_VIEW]);

        $this->actingAs($cashier)->getJson(route('app.inventory.count'))->assertForbidden();
        $this->actingAs($cashier)->postJson(route('app.inventory.count.store'), [
            'branch_id' => $this->branch->id,
            'lines' => [['product_id' => $cola->id, 'expected' => 50, 'counted' => 0]],
        ])->assertForbidden();

        $this->assertSame(50.0, $this->onShelf($cola->id));

        $this->actingAs($cashier)->get(route('app.inventory.index'))
            ->assertOk()->assertDontSee(route('app.inventory.count'), escape: false);
    }

    public function test_a_plan_without_stock_take_does_not_offer_it(): void
    {
        $this->setUpBusiness([FeatureRegistry::INVENTORY_STOCK_TAKE => false]);

        $this->actingAs($this->owner)->getJson(route('app.inventory.count'))->assertForbidden();
        $this->actingAs($this->owner)->get(route('app.inventory.index'))
            ->assertOk()->assertDontSee(route('app.inventory.count'), escape: false);
    }

    public function test_the_owner_finds_it_on_the_inventory_screen(): void
    {
        $this->setUpBusiness();

        $this->actingAs($this->owner)->get(route('app.inventory.index'))
            ->assertOk()->assertSee(route('app.inventory.count'), escape: false);
    }
}
