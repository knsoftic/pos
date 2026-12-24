<?php

namespace Tests\Feature\Sales;

use App\Services\CustomerService;
use App\Support\PaymentMethods;

/**
 * One list of ways to be paid, spelled the way the brands spell them (#7, #7b).
 *
 * ⚠️ There were two lists. The till read the shop's; customer payments,
 * supplier payments and purchases read the OPERATOR's list of how shops pay
 * for their subscription. Easypaisa was on a purchase but not at the till,
 * and the operator changing their own billing options would have changed
 * what every shop's supplier form accepted.
 */
class PaymentMethodsTest extends PosScreenTest
{
    public function test_the_till_offers_the_wallets_people_actually_pay_with(): void
    {
        $this->setUpBusiness();

        $this->actingAs($this->owner)->get(route('app.pos.index'))
            ->assertOk()
            ->assertSee('JazzCash')
            ->assertSee('Easypaisa');
    }

    public function test_names_are_spelled_the_way_the_brands_spell_them(): void
    {
        // Str::headline('jazzcash') is "Jazzcash" — nobody's name for it.
        $this->assertSame('JazzCash', PaymentMethods::label('jazzcash'));
        $this->assertSame('Easypaisa', PaymentMethods::label('easypaisa'));
        $this->assertSame('Bank transfer', PaymentMethods::label('bank_transfer'));

        // A method a shop invented still reads sensibly.
        $this->assertSame('Mobile Wallet', PaymentMethods::label('mobile_wallet'));
    }

    public function test_a_customer_can_pay_off_udhaar_by_easypaisa(): void
    {
        $this->setUpBusiness();
        $this->actingAs($this->owner);

        $customer = app(CustomerService::class)->create(['name' => 'Ayesha', 'credit_limit' => 10000]);

        $this->post(route('app.customers.payments', $customer), [
            'amount' => 500,
            'payment_method' => 'easypaisa',
        ])->assertRedirect()->assertSessionHasNoErrors();
    }

    public function test_the_operators_billing_options_do_not_decide_what_a_shop_accepts(): void
    {
        $this->setUpBusiness();
        $this->actingAs($this->owner);

        // The operator only takes bank transfers for subscriptions…
        config(['subscription.payment_methods' => ['bank_transfer']]);

        $customer = app(CustomerService::class)->create(['name' => 'Bilal', 'credit_limit' => 10000]);

        // …which has nothing to do with a customer paying the shop in cash.
        $this->post(route('app.customers.payments', $customer), [
            'amount' => 500,
            'payment_method' => 'cash',
        ])->assertRedirect()->assertSessionHasNoErrors();
    }

    public function test_credit_is_not_a_way_to_pay_a_supplier(): void
    {
        // `credit` charges an account; it is not money changing hands.
        $this->assertNotContains('credit', PaymentMethods::money());
        $this->assertContains('credit', PaymentMethods::till());
    }
}
