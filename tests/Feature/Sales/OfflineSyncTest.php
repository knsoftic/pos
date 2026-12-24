<?php

namespace Tests\Feature\Sales;

use App\Models\PosCounter;
use App\Models\Sale;
use App\Models\User;
use App\Support\PermissionRegistry;

/**
 * Sales a till rang up with no connection, arriving when it returns
 * (#pos.offline_mode).
 *
 * ================= THE SHAPE OF THE PROBLEM =================
 * Offline selling is normally hard because two tills with no connection cannot
 * see each other, and both will sell the same last piece and claim the same
 * invoice number. The shop's answer here removes most of that: ONE person is
 * trusted to keep selling, so there is only ever one offline writer. And since
 * a shop has one internet connection, when it dies every till dies together —
 * so in practice there is one writer in the whole shop.
 *
 * What that does NOT remove, and what these tests are about:
 *
 *   NUMBERING  the till cannot mint an ordinary invoice number, because that
 *              number is COUNT(*) + 1 over a table it cannot reach.
 *   TIME       the sale happened hours before it arrived, and the device's
 *              clock may be wrong by years.
 *   REPEATS    a till whose connection drops mid-send will send everything
 *              again, and must not ring the same basket up twice.
 *   TRUST      the client supplies the invoice number and the time, which are
 *              exactly the two things an attacker would most like to choose.
 */
class OfflineSyncTest extends PosScreenTest
{
    protected PosCounter $counter;

    protected function offlineShop(): User
    {
        $this->setUpBusiness();

        $this->counter = PosCounter::query()->forBusiness($this->business->id)->firstOrFail();

        $this->owner->forceFill(['pos_counter_id' => $this->counter->id])->save();
        $this->owner->refresh();

        return $this->owner;
    }

    /** @param array<string, mixed> $overrides */
    protected function queuedSale(int $productId, array $overrides = []): array
    {
        return array_merge([
            'idempotency_key' => 'off-'.bin2hex(random_bytes(6)),
            'offline_invoice_no' => 'OFF-'.$this->counter->code.'-1',
            'sold_at' => now()->subHours(3)->toIso8601String(),
            'lines' => [['product_id' => $productId, 'quantity' => 2]],
            'payments' => [['method' => 'cash', 'amount' => 140]],
        ], $overrides);
    }

    // ═══════════════════════════════════════════════ the ordinary journey

    public function test_an_afternoons_queue_lands_when_the_connection_returns(): void
    {
        $this->offlineShop();
        $product = $this->stocked(quantity: 50, price: 70);

        $queue = [
            $this->queuedSale($product->id, ['offline_invoice_no' => 'OFF-'.$this->counter->code.'-1']),
            $this->queuedSale($product->id, ['offline_invoice_no' => 'OFF-'.$this->counter->code.'-2']),
            $this->queuedSale($product->id, ['offline_invoice_no' => 'OFF-'.$this->counter->code.'-3']),
        ];

        $response = $this->actingAs($this->owner)
            ->postJson(route('app.pos.sync'), ['sales' => $queue])
            ->assertOk();

        $response->assertJsonPath('stored', 3);
        $response->assertJsonPath('refused', 0);

        $this->assertSame(3, Sale::query()->allBranches()->count());
    }

    public function test_the_sale_keeps_the_time_it_actually_happened(): void
    {
        /*
         | ⚠️ Otherwise a till offline all afternoon stamps the whole day's
         | takings on the single minute the connection returned — and the cash
         | session, the Z report and the day's profit are all wrong together,
         | in a way that looks like a theft rather than a clock.
         */
        $this->offlineShop();
        $product = $this->stocked(quantity: 50, price: 70);

        $when = now()->subHours(5)->startOfMinute();

        $this->actingAs($this->owner)->postJson(route('app.pos.sync'), [
            'sales' => [$this->queuedSale($product->id, ['sold_at' => $when->toIso8601String()])],
        ])->assertOk();

        $this->assertSame(
            $when->toDateTimeString(),
            Sale::query()->allBranches()->firstOrFail()->sold_at->toDateTimeString(),
        );
    }

    public function test_sending_the_queue_twice_does_not_sell_twice(): void
    {
        // ⚠️ A till whose connection drops mid-send WILL send everything
        // again. That is correct behaviour on its part, and the server has to
        // recognise what it already holds (#91).
        $this->offlineShop();
        $product = $this->stocked(quantity: 50, price: 70);

        $queue = ['sales' => [$this->queuedSale($product->id)]];

        $this->actingAs($this->owner)->postJson(route('app.pos.sync'), $queue)
            ->assertOk()->assertJsonPath('stored', 1);

        $this->actingAs($this->owner)->postJson(route('app.pos.sync'), $queue)
            ->assertOk()
            ->assertJsonPath('stored', 0)
            ->assertJsonPath('results.0.status', 'already');

        $this->assertSame(1, Sale::query()->allBranches()->count());
    }

    public function test_one_bad_sale_does_not_cost_the_shop_the_other_twenty_nine(): void
    {
        /*
         | ⚠️ THE OPPOSITE OF THE EXCEL IMPORT, deliberately.
         |
         | There, a half-applied file leaves a catalogue nobody can reason
         | about, so one bad row rolls the lot back. Here, every sale already
         | happened and its money is already in the drawer. Refusing the good
         | ones because somebody at head office deleted a product would be
         | throwing away real takings over one line.
         */
        $this->offlineShop();
        $product = $this->stocked(quantity: 50, price: 70);

        $response = $this->actingAs($this->owner)->postJson(route('app.pos.sync'), [
            'sales' => [
                $this->queuedSale($product->id, ['offline_invoice_no' => 'OFF-'.$this->counter->code.'-1']),
                // A product that is not there any more.
                $this->queuedSale(999999, ['offline_invoice_no' => 'OFF-'.$this->counter->code.'-2']),
                $this->queuedSale($product->id, ['offline_invoice_no' => 'OFF-'.$this->counter->code.'-3']),
            ],
        ])->assertOk();

        $response->assertJsonPath('stored', 2);
        $response->assertJsonPath('refused', 1);
        $response->assertJsonPath('results.1.status', 'refused');

        $this->assertSame(2, Sale::query()->allBranches()->count());
    }

    // ═══════════════════════════════════════════ what may not be trusted

    public function test_a_till_cannot_mint_a_number_in_the_main_series(): void
    {
        /*
         | ⚠️ THE ONE THAT MATTERS MOST. The client supplies this string. If it
         | were taken as given, an offline device could write INV-202612-00007
         | straight into the books' main sequence — where a repeated or
         | invented number is precisely what an auditor asks about, and where
         | the shop has no way to explain it.
         */
        $this->offlineShop();
        $product = $this->stocked(quantity: 50, price: 70);

        $response = $this->actingAs($this->owner)->postJson(route('app.pos.sync'), [
            'sales' => [$this->queuedSale($product->id, ['offline_invoice_no' => 'INV-202612-00007'])],
        ])->assertOk();

        $response->assertJsonPath('refused', 1);
        $this->assertSame(0, Sale::query()->allBranches()->count());
    }

    public function test_a_till_cannot_mint_into_another_tills_series(): void
    {
        // Two offline devices each minting in the other's series would collide
        // on the day they both came back — with both sales already made.
        $this->offlineShop();
        $product = $this->stocked(quantity: 50, price: 70);

        $response = $this->actingAs($this->owner)->postJson(route('app.pos.sync'), [
            'sales' => [$this->queuedSale($product->id, ['offline_invoice_no' => 'OFF-SOMEONE-ELSE-1'])],
        ])->assertOk();

        $response->assertJsonPath('refused', 1);
        $this->assertSame(0, Sale::query()->allBranches()->count());
    }

    public function test_a_clock_from_the_future_is_not_believed(): void
    {
        // A sale dated next year disappears from every report the shop reads.
        $this->offlineShop();
        $product = $this->stocked(quantity: 50, price: 70);

        $this->actingAs($this->owner)->postJson(route('app.pos.sync'), [
            'sales' => [$this->queuedSale($product->id, ['sold_at' => now()->addYear()->toIso8601String()])],
        ])->assertOk()->assertJsonPath('stored', 1);

        $this->assertTrue(
            Sale::query()->allBranches()->firstOrFail()->sold_at->lessThanOrEqualTo(now()->addMinute()),
            'A time from the future must be clamped to now.',
        );
    }

    public function test_a_till_with_a_flat_battery_is_not_believed_either(): void
    {
        // ⚠️ Real and common: a dead CMOS battery leaves a till sitting in
        // 2016. Those sales would vanish from this year's books entirely.
        $this->offlineShop();
        $product = $this->stocked(quantity: 50, price: 70);

        $this->actingAs($this->owner)->postJson(route('app.pos.sync'), [
            'sales' => [$this->queuedSale($product->id, ['sold_at' => '2016-03-04T10:00:00+05:00'])],
        ])->assertOk()->assertJsonPath('stored', 1);

        $this->assertTrue(
            Sale::query()->allBranches()->firstOrFail()->sold_at->greaterThan(now()->subDays(8)),
            'A time older than the queue could plausibly be must be clamped.',
        );
    }

    // ═══════════════════════════════════════════════════ who may do this

    public function test_someone_without_the_permission_cannot_send_offline_sales(): void
    {
        $this->offlineShop();
        $product = $this->stocked(quantity: 50, price: 70);

        $cashier = $this->userWithout(PermissionRegistry::POS_OFFLINE);

        $this->actingAs($cashier)->postJson(route('app.pos.sync'), [
            'sales' => [$this->queuedSale($product->id)],
        ])->assertStatus(403);

        $this->assertSame(0, Sale::query()->allBranches()->count());
    }

    public function test_a_queued_sale_without_its_key_is_refused_outright(): void
    {
        /*
         | ⚠️ Required, not optional. The key is the only thing that makes a
         | resend safe, and a till that queued a sale without one cannot be
         | told apart from a till ringing the same basket up twice. Better to
         | refuse it at the door than to guess later.
         */
        $this->offlineShop();
        $product = $this->stocked(quantity: 50, price: 70);

        $sale = $this->queuedSale($product->id);
        unset($sale['idempotency_key']);

        $this->actingAs($this->owner)
            ->postJson(route('app.pos.sync'), ['sales' => [$sale]])
            ->assertStatus(422);
    }

    public function test_the_unsent_sales_warning_lives_inside_the_till(): void
    {
        /*
         | ⚠️ The "N sale(s) are still only on this computer" banner and the
         | "No connection" banner were placed ABOVE the till's Alpine
         | component, where `queued` and `offline` do not exist. Every load
         | threw a ReferenceError and neither banner could ever appear — the
         | one warning that money has not reached the server was silent.
         |
         | A view test cannot run Alpine, so it checks the thing that broke:
         | both banners come AFTER the component opens.
         */
        $this->setUpBusiness();

        $html = $this->actingAs($this->owner)->get(route('app.pos.index'))->assertOk()->getContent();

        $till = strpos($html, 'x-data="till(');
        $this->assertNotFalse($till);
        $this->assertGreaterThan($till, strpos($html, 'x-if="queued &gt; 0"') ?: strpos($html, 'x-if="queued > 0"'));
        $this->assertGreaterThan($till, strpos($html, 'x-if="offline &amp;&amp; ! online"') ?: strpos($html, 'x-if="offline && ! online"'));
    }

    /** A user in this shop with every POS permission EXCEPT the named one. */
    protected function userWithout(string $permission): User
    {
        $codes = array_values(array_filter(
            [PermissionRegistry::POS_OPERATE, PermissionRegistry::POS_OFFLINE],
            fn (string $code) => $code !== $permission,
        ));

        return $this->userWith($codes);
    }
}
