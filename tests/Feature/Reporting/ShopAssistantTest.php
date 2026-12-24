<?php

namespace Tests\Feature\Reporting;

use App\Models\Branch;
use App\Models\Business;
use App\Models\Feature;
use App\Models\Limit;
use App\Models\Plan;
use App\Models\Role;
use App\Models\Subscription;
use App\Models\User;
use App\Services\OrganizationProvisioner;
use App\Support\BranchContext;
use App\Support\PermissionRegistry;
use App\Support\TenantContext;
use Database\Seeders\FeatureSeeder;
use Database\Seeders\LimitSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The floating assistant (#chat).
 *
 * ================= WHAT THESE TESTS ARE REALLY ABOUT =================
 * ⚠️ ONE RISK DOMINATES THIS FEATURE, and it is not whether the figures are
 * right — they come from the reports, which have their own tests.
 *
 * It is that a chat window is the easiest way ever built to walk around a
 * permission system. Every screen in this app is careful: a cashier cannot see
 * cost, cannot see profit, cannot see another branch. A box that answers
 * questions would hand all of it over in one sentence, and nobody would notice
 * because the answer looks like a conversation rather than a report.
 *
 * So the assistant belongs to the business OWNER specifically — not a
 * permission that could be granted by mistake, not a role that could be edited
 * into one. The owner already sees every figure it can say.
 *
 * And the check lives in the CONTROLLER, not only in the view. Hiding a button
 * is presentation; a cashier with the developer console is not doing anything
 * clever.
 */
class ShopAssistantTest extends TestCase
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

        $plan = Plan::factory()->monthly()->create();

        foreach (Feature::query()->get() as $feature) {
            $plan->features()->attach($feature->id, ['is_enabled' => true]);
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

    // ═════════════════════════════════════════════════ who may use it

    public function test_an_employee_cannot_reach_the_assistant_even_by_hand(): void
    {
        /*
         | ⚠️ THE TEST THIS FEATURE EXISTS TO PASS.
         |
         | The button is hidden from this person, and that is worth nothing on
         | its own: opening the console and posting to the endpoint is not a
         | clever attack, it is a Tuesday. Without the check in the controller
         | they would get the month's profit in one line.
         */
        $employee = User::factory()->for($this->business)->create([
            'is_business_owner' => false,
            'role_id' => Role::factory()->for($this->business)->withPermissions([
                PermissionRegistry::POS_OPERATE,
                PermissionRegistry::PRODUCTS_VIEW,
            ])->create()->id,
        ]);

        $this->actingAs($employee)->getJson(route('app.assistant.open'))->assertStatus(403);

        $this->actingAs($employee)
            ->postJson(route('app.assistant.ask'), ['id' => 'profit_month'])
            ->assertStatus(403);
    }

    public function test_the_button_is_not_even_drawn_for_an_employee(): void
    {
        $employee = User::factory()->for($this->business)->create([
            'is_business_owner' => false,
            'role_id' => Role::factory()->for($this->business)->withPermissions([
                PermissionRegistry::POS_OPERATE,
            ])->create()->id,
        ]);

        // A door somebody cannot open should not be shown to them at all.
        $this->actingAs($employee)->get(route('app.dashboard'))
            ->assertOk()
            ->assertDontSee('shopAssistant()', escape: false);
    }

    public function test_the_owner_sees_the_button(): void
    {
        $this->actingAs($this->owner)->get(route('app.dashboard'))
            ->assertOk()
            ->assertSee('shopAssistant()', escape: false);
    }

    public function test_it_stays_off_the_till(): void
    {
        // #9: the till's Pay button sits exactly where this button floats.
        $this->actingAs($this->owner)->get(route('app.pos.index'))
            ->assertOk()
            ->assertDontSee('shopAssistant()', escape: false);
    }

    // ═════════════════════════════════════════════════════ the answers

    public function test_it_opens_with_a_greeting_and_the_questions(): void
    {
        $response = $this->actingAs($this->owner)
            ->getJson(route('app.assistant.open'))
            ->assertOk();

        $response->assertJsonStructure(['text', 'questions' => [['id', 'label']]]);

        // Roman Urdu, because that is what the person reading it speaks.
        $this->assertStringContainsString('Rahat Kiryana Store', $response->json('text'));
        $this->assertStringContainsString('Aaj ki sale', json_encode($response->json('questions')));
    }

    public function test_a_quiet_day_is_said_plainly_rather_than_as_zero(): void
    {
        // "Rs 0.00" is a number somebody has to interpret. "Koi sale nahi hui"
        // is the answer they were asking for.
        $response = $this->actingAs($this->owner)
            ->postJson(route('app.assistant.ask'), ['id' => 'sales_today'])
            ->assertOk();

        $this->assertStringContainsString('koi sale nahi hui', $response->json('text'));
    }

    public function test_every_answer_offers_the_report_behind_it(): void
    {
        /*
         | The assistant is a shortcut, not a replacement. Every figure it says
         | has a report that shows the working, and the link is how somebody
         | checks a number they did not expect.
         */
        foreach (['sales_today', 'sales_month', 'profit_month', 'stock_value', 'low_stock', 'udhaar'] as $id) {
            $response = $this->actingAs($this->owner)
                ->postJson(route('app.assistant.ask'), ['id' => $id])
                ->assertOk();

            $this->assertNotNull($response->json('report'), "{$id} answered with no report behind it.");
        }
    }

    public function test_an_unknown_question_is_answered_not_crashed_on(): void
    {
        // The id comes from a browser, and a browser can send anything. A 500
        // here would turn a stale open tab into an error page.
        $this->actingAs($this->owner)
            ->postJson(route('app.assistant.ask'), ['id' => 'what-is-the-meaning-of-life'])
            ->assertOk()
            ->assertJsonPath('text', 'Ye sawal mujhe samajh nahi aaya. Neeche se koi aur chunein.');
    }

    public function test_the_questions_come_back_every_time(): void
    {
        // So the conversation can continue without reopening the panel --
        // "chatbot" means the next question is always one tap away.
        $this->actingAs($this->owner)
            ->postJson(route('app.assistant.ask'), ['id' => 'sales_today'])
            ->assertOk()
            ->assertJsonStructure(['questions' => [['id', 'label']]]);
    }

    public function test_a_signed_out_visitor_gets_nothing(): void
    {
        $this->getJson(route('app.assistant.open'))->assertStatus(401);
    }
}
