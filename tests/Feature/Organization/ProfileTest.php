<?php

namespace Tests\Feature\Organization;

use App\Models\AuditLog;
use App\Models\Business;
use App\Models\Feature;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use App\Services\OrganizationProvisioner;
use Database\Seeders\FeatureSeeder;
use Database\Seeders\LimitSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * "My profile" (user menu → My profile & password).
 *
 * Every signed-in person — owner or cashier — changes their OWN name, phone and
 * password here. Until this screen existed the only way to change your own
 * password was "Forgot password".
 */
class ProfileTest extends TestCase
{
    use RefreshDatabase;

    protected Business $business;

    protected User $owner;

    protected User $cashier;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(FeatureSeeder::class);
        $this->seed(LimitSeeder::class);

        $this->business = Business::factory()->create(['name' => 'Profile Test Shop']);
        $this->owner = User::factory()->for($this->business)->create([
            'is_business_owner' => true, 'password' => 'Old-Passw0rd!',
        ]);
        $this->cashier = User::factory()->for($this->business)->create([
            'name' => 'Sana Cashier', 'password' => 'Cash1er-Pass!',
        ]);

        $plan = Plan::factory()->monthly()->create();
        foreach (Feature::query()->get() as $feature) {
            $plan->features()->attach($feature->id, ['is_enabled' => true]);
        }
        Subscription::factory()->forBusiness($this->business)->forPlan($plan)->create();
        app(OrganizationProvisioner::class)->provision($this->business);
    }

    public function test_the_user_menu_links_to_my_profile_and_a_real_settings_page(): void
    {
        $this->actingAs($this->owner)->get(route('app.dashboard'))
            ->assertOk()
            ->assertSee(route('app.profile.edit'), false)
            ->assertSee('My profile &amp; password', false)
            ->assertSee(route('app.settings.index'), false)
            ->assertDontSee('href="#"', false);
    }

    public function test_a_cashier_without_settings_rights_still_gets_their_profile(): void
    {
        // A fresh employee with no role: no permissions at all.
        $this->actingAs($this->cashier)->get(route('app.profile.edit'))
            ->assertOk()
            ->assertSee('Sana Cashier')
            ->assertSee('Change password');
    }

    public function test_you_change_your_own_name_and_phone_but_not_your_email(): void
    {
        $email = $this->cashier->email;

        $this->actingAs($this->cashier)
            ->put(route('app.profile.update'), [
                'name' => 'Sana Bibi',
                'phone' => '0300-1234567',
                'email' => 'taken-over@example.com',
                'is_business_owner' => true,
            ])
            ->assertRedirect()
            ->assertSessionHas('success');

        $fresh = $this->cashier->fresh();
        $this->assertSame('Sana Bibi', $fresh->name);
        $this->assertSame('0300-1234567', $fresh->phone);
        $this->assertSame($email, $fresh->email, 'The login email is not changed from here.');
        $this->assertFalse((bool) $fresh->is_business_owner, 'Nobody makes themselves owner from a profile form.');
    }

    public function test_the_password_changes_only_with_the_current_one(): void
    {
        $this->actingAs($this->cashier)
            ->from(route('app.profile.edit'))
            ->put(route('app.profile.password'), [
                'current_password' => 'not-my-password',
                'password' => 'Brand-New-Pass9!',
                'password_confirmation' => 'Brand-New-Pass9!',
            ])
            ->assertRedirect(route('app.profile.edit'))
            ->assertSessionHasErrorsIn('password', ['current_password']);

        $this->assertTrue(Hash::check('Cash1er-Pass!', $this->cashier->fresh()->password));
    }

    public function test_a_good_password_change_is_saved_logged_and_ends_remember_me_elsewhere(): void
    {
        $this->cashier->forceFill(['remember_token' => 'old-remember-token'])->save();

        $this->actingAs($this->cashier)
            ->put(route('app.profile.password'), [
                'current_password' => 'Cash1er-Pass!',
                'password' => 'Brand-New-Pass9!',
                'password_confirmation' => 'Brand-New-Pass9!',
            ])
            ->assertRedirect()
            ->assertSessionHas('success');

        $fresh = $this->cashier->fresh();
        $this->assertTrue(Hash::check('Brand-New-Pass9!', $fresh->password));
        $this->assertNotSame('old-remember-token', $fresh->remember_token);
        $this->assertTrue(
            AuditLog::query()->withoutGlobalScopes()
                ->where('event', 'profile.password_changed')
                ->where('auditable_id', $this->cashier->id)
                ->exists(),
        );
    }

    public function test_the_new_password_must_be_confirmed(): void
    {
        $this->actingAs($this->owner)
            ->put(route('app.profile.password'), [
                'current_password' => 'Old-Passw0rd!',
                'password' => 'Brand-New-Pass9!',
                'password_confirmation' => 'Something-Else9!',
            ])
            ->assertSessionHasErrorsIn('password', ['password']);

        $this->assertTrue(Hash::check('Old-Passw0rd!', $this->owner->fresh()->password));
    }

    public function test_a_lapsed_shop_can_still_change_its_own_password(): void
    {
        Subscription::query()->withoutGlobalScopes()->where('business_id', $this->business->id)->delete();

        // Everything else is locked…
        $this->actingAs($this->owner)->get(route('app.dashboard'))->assertRedirect(route('app.billing.index'));

        // …but your own profile and password are not.
        $this->actingAs($this->owner)->get(route('app.profile.edit'))->assertOk();
        $this->actingAs($this->owner)
            ->put(route('app.profile.password'), [
                'current_password' => 'Old-Passw0rd!',
                'password' => 'Brand-New-Pass9!',
                'password_confirmation' => 'Brand-New-Pass9!',
            ])
            ->assertSessionHas('success');
    }
}
