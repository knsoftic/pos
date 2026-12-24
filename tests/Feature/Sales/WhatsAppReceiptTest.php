<?php

namespace Tests\Feature\Sales;

use App\Models\Customer;
use App\Services\SaleService;

/**
 * "Here is your receipt", on WhatsApp (#customers.whatsapp).
 *
 * The printed slip goes over the counter; this is the copy that survives the
 * walk home. It carries totals, not the item list — a phone message has to be
 * readable in one glance, and the items are on the paper in their hand.
 *
 * ⚠️ NOTHING IS SENT FROM THE SERVER. The button opens the shopkeeper's own
 * WhatsApp with the text ready; they press send.
 */
class WhatsAppReceiptTest extends SalesBookTest
{
    public function test_a_sale_to_a_named_customer_offers_the_receipt(): void
    {
        $this->setUpBusiness();
        $this->actingAs($this->owner);

        $sale = $this->sell($this->stocked(price: 70), 3);

        $customer = Customer::factory()->for($this->business)
            ->create(['name' => 'Imran Sahib', 'phone' => '0300-1234567']);

        $sale->forceFill(['customer_id' => $customer->id])->saveQuietly();

        $page = $this->actingAs($this->owner)
            ->get(route('app.sales.show', $sale))->assertOk();

        $page->assertSee('Receipt on WhatsApp');
        $page->assertSee('https://wa.me/923001234567', escape: false);
    }

    public function test_a_walk_in_gets_no_button(): void
    {
        // ⚠️ Most sales here ARE walk-ins. There is nobody to send it to, and
        // a dead button on the commonest screen in the shop teaches people to
        // stop trusting the ones that work.
        $this->setUpBusiness();
        $this->actingAs($this->owner);

        $sale = $this->sell($this->stocked(price: 70));

        $this->actingAs($this->owner)
            ->get(route('app.sales.show', $sale))
            ->assertOk()
            ->assertDontSee('Receipt on WhatsApp');
    }

    public function test_the_message_carries_the_invoice_number_and_total(): void
    {
        $this->setUpBusiness();
        $this->actingAs($this->owner);

        $sale = $this->sell($this->stocked(price: 70), 3);

        $customer = Customer::factory()->for($this->business)
            ->create(['name' => 'Imran Sahib', 'phone' => '0300-1234567']);

        $sale->forceFill(['customer_id' => $customer->id])->saveQuietly();

        $html = $this->actingAs($this->owner)->get(route('app.sales.show', $sale))->getContent();

        preg_match('#href="(https://wa\.me/[^"]+)"#', $html, $m);
        $text = rawurldecode(substr(html_entity_decode($m[1]), strpos(html_entity_decode($m[1]), 'text=') + 5));

        $this->assertStringContainsString($sale->invoice_no, $text);
        $this->assertStringContainsString('210', $text, '3 x 70');
        $this->assertStringContainsString('Shukriya', $text);
    }

    public function test_an_unpaid_balance_is_named_on_the_receipt_itself(): void
    {
        /*
         | ⚠️ So the reminder later is not the first the customer hears of it.
         | A shop that chases a balance the customer never saw written down is
         | arguing about memory; one that put it on the receipt is not.
         */
        $this->setUpBusiness();
        $this->actingAs($this->owner);

        // A khata customer: 0 means cash-only, so a credit sale needs a ceiling.
        $customer = Customer::factory()->for($this->business)
            ->create(['name' => 'Imran Sahib', 'phone' => '0300-1234567', 'credit_limit' => 5000]);

        $product = $this->stocked(price: 70);

        // Paid 100 of 210: the rest goes on the khata.
        $sale = app(SaleService::class)->complete(
            ['customer_id' => $customer->id],
            [['product_id' => $product->id, 'quantity' => 3]],
            [['method' => 'cash', 'amount' => 100]],
        );

        $html = $this->actingAs($this->owner)->get(route('app.sales.show', $sale))->getContent();

        preg_match('#href="(https://wa\.me/[^"]+)"#', $html, $m);
        $text = rawurldecode(substr(html_entity_decode($m[1]), strpos(html_entity_decode($m[1]), 'text=') + 5));

        $this->assertStringContainsString('Remaining', $text);
        $this->assertStringContainsString('110', $text, '210 less the 100 paid');
    }
}
