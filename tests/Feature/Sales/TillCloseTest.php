<?php

namespace Tests\Feature\Sales;

use App\Enums\CashSessionStatus;
use App\Models\CashSession;
use App\Services\RoleService;
use App\Support\FeatureRegistry;

/**
 * A whole day at the till: open, sell, pay something out, count, close (#139, #46).
 *
 * ⚠️ WHY THIS FILE EXISTS. The service could always do all of this — close a
 * till, count it, stamp the over/short. But no route reached anything past
 * OPEN, so a shop sold "cash register" on Starter could begin a day and never
 * end one. The part that makes the feature worth having — "the drawer should
 * hold 4,320; you counted 3,970; you are 350 short" — was the part nobody could
 * get to. A feature-sweep in the browser found it; these tests hold it.
 */
class TillCloseTest extends PosScreenTest
{
    protected function openTill(float $float = 1000): CashSession
    {
        $this->actingAs($this->owner)
            ->post(route('app.pos.session.open'), ['opening_float' => $float])
            ->assertRedirect();

        return CashSession::query()->allBranches()->latest('id')->firstOrFail();
    }

    protected function sellForCash(float $price, int $qty = 1): void
    {
        $product = $this->stocked(quantity: 50, price: $price);

        $this->actingAs($this->owner)->postJson(route('app.pos.checkout'), [
            'idempotency_key' => 'till-'.bin2hex(random_bytes(6)),
            'lines' => [['product_id' => $product->id, 'quantity' => $qty]],
            'payments' => [['method' => 'cash', 'amount' => $price * $qty]],
        ])->assertOk();
    }

    // ═════════════════════════════════════════════════════ the whole day

    public function test_a_till_can_be_closed_and_says_it_balances(): void
    {
        $this->setUpBusiness();
        $this->openTill(1000);
        $this->sellForCash(250, 2);   // 500 in

        // 1,000 float + 500 taken = 1,500 should be there.
        $this->actingAs($this->owner)
            ->post(route('app.pos.session.close'), ['counted_cash' => 1500])
            ->assertRedirect()
            ->assertSessionHas('success');

        $session = CashSession::query()->allBranches()->latest('id')->firstOrFail();

        $this->assertSame(CashSessionStatus::Closed, $session->status);
        $this->assertSame(0.0, (float) $session->difference);
        $this->assertStringContainsString('balances exactly', session('success'));
    }

    public function test_a_short_drawer_is_said_in_words_not_just_a_minus_sign(): void
    {
        /*
         | "−350.00" at the end of a long day is a figure somebody has to work
         | out. "Rs 350.00 short" is the thing they need to know. Said as an
         | error-coloured message, because it is one.
         */
        $this->setUpBusiness();
        $this->openTill(1000);
        $this->sellForCash(250, 2);   // should hold 1,500

        $this->actingAs($this->owner)
            ->post(route('app.pos.session.close'), ['counted_cash' => 1150])
            ->assertRedirect()
            ->assertSessionHas('error');

        $this->assertStringContainsString('short', session('error'));
        $this->assertSame(-350.0, (float) CashSession::query()->allBranches()->latest('id')->firstOrFail()->difference);
    }

    public function test_money_paid_out_is_expected_to_be_missing(): void
    {
        // Paying the tea boy out of the drawer is not a shortfall — if it is
        // recorded. That is the whole reason the paid-out form exists.
        $this->setUpBusiness();
        $this->openTill(1000);

        $this->actingAs($this->owner)
            ->post(route('app.pos.session.movement'), ['direction' => 'out', 'amount' => 200, 'reason' => 'Chai'])
            ->assertRedirect()
            ->assertSessionHas('success');

        // 1,000 − 200 = 800 should be there.
        $this->actingAs($this->owner)
            ->post(route('app.pos.session.close'), ['counted_cash' => 800])
            ->assertSessionHas('success');

        $this->assertSame(0.0, (float) CashSession::query()->allBranches()->latest('id')->firstOrFail()->difference);
    }

    public function test_a_paid_out_needs_a_reason(): void
    {
        // ⚠️ A paid-out with no reason is the first thing anyone asks about
        // when the drawer is short — and by then nobody remembers.
        $this->setUpBusiness();
        $this->openTill(1000);

        $this->actingAs($this->owner)
            ->post(route('app.pos.session.movement'), ['direction' => 'out', 'amount' => 200, 'reason' => ''])
            ->assertSessionHasErrors('reason');
    }

    public function test_the_shortfall_is_still_there_next_week(): void
    {
        // Said once in red at closing, then the page reloads. The history is
        // where somebody finds out why Tuesday was down.
        $this->setUpBusiness();
        $this->openTill(1000);

        $this->actingAs($this->owner)
            ->post(route('app.pos.session.close'), ['counted_cash' => 650, 'notes' => 'Counted twice']);

        $this->actingAs($this->owner)->get(route('app.pos.sessions'))
            ->assertOk()
            ->assertSee('350.00 short')
            ->assertSee('Counted twice');
    }

    public function test_a_days_trading_does_not_move_the_time_the_till_opened(): void
    {
        /*
         | ⚠️ It did. The database had quietly given `opened_at` ON UPDATE
         | CURRENT_TIMESTAMP, and every cash sale updates the session — so a
         | till "opened" at the time of its last sale, in the server's local
         | clock. Till history showed a drawer opening five hours AFTER it
         | closed, which is how it was found.
         */
        $this->setUpBusiness();

        $this->travelTo(now()->setTime(9, 0));
        $session = $this->openTill(1000);
        $opened = $session->opened_at->toDateTimeString();

        $this->travelTo(now()->setTime(13, 0));
        $this->sellForCash(250);

        $this->actingAs($this->owner)
            ->post(route('app.pos.session.movement'), ['direction' => 'out', 'amount' => 50, 'reason' => 'Chai']);

        $this->travelTo(now()->setTime(21, 0));
        $this->actingAs($this->owner)->post(route('app.pos.session.close'), ['counted_cash' => 1200]);

        $this->assertSame($opened, $session->fresh()->opened_at->toDateTimeString());
    }

    // ═════════════════════════════════════════════════════ who may do it

    public function test_a_cashier_may_open_the_day_but_not_sign_off_its_shortfall(): void
    {
        /*
         | Exactly how the shipped Cashier role was always DESIGNED —
         | pos.open_register yes, pos.close_register no. The permissions
         | existed; nothing checked them until now.
         */
        $this->setUpBusiness();

        $cashier = $this->userWith(RoleService::presets()['cashier']['permissions']);

        $this->actingAs($cashier)
            ->post(route('app.pos.session.open'), ['opening_float' => 500])
            ->assertRedirect();

        /*
         | JSON so the refusal arrives as a status code. A form post is refused
         | IN PLACE — redirected back with the reason — which is this app's
         | rule for permissions, so a cashier is never thrown off the till.
         | Either way the point is the same: the drawer stays open.
         */
        $this->actingAs($cashier)
            ->postJson(route('app.pos.session.close'), ['counted_cash' => 500])
            ->assertForbidden();

        // Nor read everyone else's shortfalls.
        $this->actingAs($cashier)
            ->getJson(route('app.pos.sessions'))
            ->assertForbidden();

        $this->assertSame(
            CashSessionStatus::Open,
            CashSession::query()->allBranches()->latest('id')->firstOrFail()->status,
            'A cashier must not be able to close and stamp the drawer.',
        );
    }

    public function test_the_close_button_is_only_drawn_for_someone_who_may_close(): void
    {
        $this->setUpBusiness();
        $this->openTill(1000);

        $this->actingAs($this->owner)->get(route('app.pos.index'))
            ->assertOk()->assertSee('Count and close');

        $cashier = $this->userWith(RoleService::presets()['cashier']['permissions']);

        $this->actingAs($cashier)->get(route('app.pos.index'))
            ->assertOk()->assertDontSee('Count and close');
    }

    public function test_a_till_can_be_opened_even_when_the_shop_does_not_require_one(): void
    {
        /*
         | ⚠️ The open form used to appear ONLY when the shop's setting made a
         | session compulsory. On the default setting, a shop that had paid
         | for the cash register had no way to open a till at all.
         */
        $this->setUpBusiness();
        config(['pos.require_cash_session' => false]);

        $this->actingAs($this->owner)->get(route('app.pos.index'))
            ->assertOk()
            ->assertSee(route('app.pos.session.open'), escape: false);
    }

    public function test_a_plan_without_the_cash_register_shows_none_of_it(): void
    {
        $this->setUpBusiness([FeatureRegistry::ACCOUNTING_CASH_REGISTER => false]);

        $this->actingAs($this->owner)->get(route('app.pos.index'))
            ->assertOk()
            ->assertDontSee(route('app.pos.session.open'), escape: false);

        $this->actingAs($this->owner)
            ->postJson(route('app.pos.session.close'), ['counted_cash' => 0])
            ->assertForbidden();
    }

    public function test_closing_with_no_open_till_says_so(): void
    {
        $this->setUpBusiness();

        $this->actingAs($this->owner)
            ->post(route('app.pos.session.close'), ['counted_cash' => 100])
            ->assertStatus(422);
    }
}
