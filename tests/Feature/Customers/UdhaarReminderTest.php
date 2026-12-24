<?php

namespace Tests\Feature\Customers;

use App\Models\Business;
use App\Models\Customer;
use App\Models\Feature;
use App\Models\Limit;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use App\Services\OrganizationProvisioner;
use App\Services\SettingsService;
use App\Support\BranchContext;
use App\Support\FeatureRegistry;
use App\Support\TenantContext;
use Database\Seeders\FeatureSeeder;
use Database\Seeders\LimitSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * "Remind on WhatsApp" on a customer who owes money.
 *
 * ⚠️ THE BUTTON MUST NOT EXIST WHEN IT CANNOT WORK. Three separate things can
 * make it useless — nothing owed, no readable phone number, or a plan without
 * the feature — and in every one of them the right answer is no button at all.
 * A button that opens an empty chat is indistinguishable from one that worked,
 * so the shopkeeper presses it, sees WhatsApp open, and believes the reminder
 * went out.
 */
class UdhaarReminderTest extends TestCase
{
    use RefreshDatabase;

    protected Business $business;

    protected User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(FeatureSeeder::class);
        $this->seed(LimitSeeder::class);

        $this->business = Business::factory()->create(['name' => 'Rahat Kiryana Store']);
        $this->owner = User::factory()->for($this->business)->create(['is_business_owner' => true]);
    }

    protected function setUpShop(bool $whatsapp = true): void
    {
        $plan = Plan::factory()->monthly()->create();

        foreach (Feature::query()->get() as $feature) {
            $plan->features()->attach($feature->id, [
                'is_enabled' => $feature->code === FeatureRegistry::CUSTOMERS_WHATSAPP ? $whatsapp : true,
            ]);
        }

        foreach (Limit::query()->get() as $limit) {
            $plan->limits()->attach($limit->id, ['value' => 100]);
        }

        Subscription::factory()->forBusiness($this->business)->forPlan($plan)->create();

        app(OrganizationProvisioner::class)->provision($this->business);
        app(TenantContext::class)->setBusiness($this->business);
        app(BranchContext::class)->forUser($this->owner);

        $this->owner->refresh();
    }

    protected function customer(array $attributes = []): Customer
    {
        $customer = Customer::factory()->for($this->business)->create(array_merge([
            'name' => 'Imran Sahib',
            'phone' => '0300-1234567',
        ], $attributes));

        if (array_key_exists('balance', $attributes)) {
            // `balance` is a cache over the ledger and not fillable, so it is
            // set the only way a test honestly can.
            Customer::query()->whereKey($customer->id)->update(['balance' => $attributes['balance']]);
            $customer->refresh();
        }

        return $customer;
    }

    public function test_a_customer_who_owes_gets_a_ready_to_send_reminder(): void
    {
        $this->setUpShop();

        $customer = $this->customer(['balance' => 2400]);

        $page = $this->actingAs($this->owner)->get(route('app.customers.show', $customer))->assertOk();

        $page->assertSee('Remind on WhatsApp');
        $page->assertSee('https://wa.me/923001234567', escape: false);
    }

    public function test_the_message_states_the_balance_without_leaning_on_anybody(): void
    {
        /*
         | ⚠️ Worth a test of its own. This goes out in the shop's name to a
         | neighbour who buys here every week. A fact reads as a fact; anything
         | sharper costs the shop a customer, and WhatsApp messages cannot be
         | unsent.
         |
         | And no item list: what somebody bought is their business. A balance
         | is between the two of them, and this lands on a phone other people
         | pick up.
         */
        $this->setUpShop();

        $link = $this->reminderFrom($this->customer(['balance' => 2400]));
        $text = rawurldecode(substr($link, strpos($link, 'text=') + 5));

        $this->assertStringContainsString('Rahat Kiryana Store', $text);
        $this->assertStringContainsString('Imran Sahib', $text);
        $this->assertStringContainsString('2,400', $text);
        $this->assertStringContainsString('Shukriya', $text);

        foreach (['warning', 'legal', 'immediately', 'failure', 'action will'] as $pressure) {
            $this->assertStringNotContainsStringIgnoringCase($pressure, $text);
        }
    }

    public function test_nobody_is_reminded_about_a_debt_they_have_already_paid(): void
    {
        // The fastest way to teach a customer to ignore these.
        $this->setUpShop();

        $this->actingAs($this->owner)
            ->get(route('app.customers.show', $this->customer(['balance' => 0])))
            ->assertOk()
            ->assertDontSee('Remind on WhatsApp');
    }

    public function test_a_customer_in_credit_is_not_chased_either(): void
    {
        // Negative balance means the SHOP owes THEM.
        $this->setUpShop();

        $this->actingAs($this->owner)
            ->get(route('app.customers.show', $this->customer(['balance' => -500])))
            ->assertOk()
            ->assertDontSee('Remind on WhatsApp');
    }

    public function test_an_unusable_phone_number_draws_no_button(): void
    {
        // ⚠️ The dangerous case. wa.me with a number it cannot dial opens a
        // chat with nobody — or with a stranger — and looks like it worked.
        $this->setUpShop();

        $this->actingAs($this->owner)
            ->get(route('app.customers.show', $this->customer(['balance' => 2400, 'phone' => null])))
            ->assertOk()
            ->assertDontSee('Remind on WhatsApp');
    }

    public function test_a_plan_without_the_feature_does_not_show_it(): void
    {
        $this->setUpShop(whatsapp: false);

        $this->actingAs($this->owner)
            ->get(route('app.customers.show', $this->customer(['balance' => 2400])))
            ->assertOk()
            ->assertDontSee('Remind on WhatsApp');
    }

    public function test_the_shops_own_dialling_code_is_used(): void
    {
        // A Gulf shop's reminders must not be addressed to Pakistan.
        $this->setUpShop();

        app(SettingsService::class)->put(['format.dial_code' => '971']);

        $link = $this->reminderFrom($this->customer(['balance' => 2400, 'phone' => '050-1234567']));

        $this->assertStringStartsWith('https://wa.me/971501234567', $link);
    }

    public function test_a_payment_offers_a_confirmation_with_the_new_balance(): void
    {
        /*
         | ⚠️ THE BALANCE MUST BE THE ONE AFTER THE PAYMENT.
         |
         | `balance` is a cache over the ledger, and recording a payment has
         | just moved it. Read from the stale copy, this message tells somebody
         | they still owe what they have only now handed over -- which is the
         | one thing a receipt for money must never do, and exactly the sort of
         | thing that gets argued about a month later with no way to settle it.
         */
        $this->setUpShop();

        $customer = $this->customer(['balance' => 2400]);

        $this->actingAs($this->owner)
            ->post(route('app.customers.payments', $customer), [
                'amount' => 1000,
                'payment_method' => 'cash',
            ])
            ->assertRedirect();

        $link = session('whatsapp');

        $this->assertIsString($link);

        $text = rawurldecode(substr($link, strpos($link, 'text=') + 5));

        $this->assertStringContainsString('1,000', $text, 'what came in');
        $this->assertStringContainsString('1,400', $text, 'what is left');
        $this->assertStringNotContainsString('2,400', $text, 'the balance BEFORE the payment must not appear');
    }

    public function test_clearing_the_whole_balance_says_so_rather_than_showing_zero(): void
    {
        // "Baqaya: Rs 0.00" is a number. "Hisaab poora ho gaya" is the news.
        $this->setUpShop();

        $customer = $this->customer(['balance' => 2400]);

        $this->actingAs($this->owner)->post(route('app.customers.payments', $customer), [
            'amount' => 2400,
            'payment_method' => 'cash',
        ])->assertRedirect();

        $text = rawurldecode(substr((string) session('whatsapp'), strpos((string) session('whatsapp'), 'text=') + 5));

        $this->assertStringContainsString('Hisaab poora ho gaya', $text);
    }

    protected function reminderFrom(Customer $customer): string
    {
        $html = $this->actingAs($this->owner)
            ->get(route('app.customers.show', $customer))->getContent();

        $this->assertMatchesRegularExpression('#href="(https://wa\.me/[^"]+)"#', $html);
        preg_match('#href="(https://wa\.me/[^"]+)"#', $html, $m);

        return html_entity_decode($m[1]);
    }
}
