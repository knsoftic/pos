<?php

namespace Tests\Feature\Deployment;

use App\Enums\BillingCycle;
use App\Models\Admin;
use App\Models\AuditLog;
use App\Models\Business;
use App\Models\Plan;
use App\Models\User;
use App\Services\Backup\ShopExporter;
use App\Services\SubscriptionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Bulk actions on /admin/businesses.
 *
 * What these defend:
 *   1. THE TWO STEPS SURVIVE BULK. A live shop cannot be bulk-deleted; only
 *      archived ones, after a typed phrase, each with its own last copy first.
 *   2. ONLY THE TICKED SHOPS change.
 *   3. EACH SHOP GOES THROUGH THE SINGLE ACTION'S PATH: audit entries,
 *      SubscriptionService for plans, ShopRemover for deletes.
 */
class BusinessBulkTest extends TestCase
{
    use RefreshDatabase;
    use ShopFixtures;

    protected Admin $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = Admin::factory()->create();

        config([
            'filesystems.disks.backup_test' => ['driver' => 'local', 'root' => $this->work.'/disk'],
            'backup.destination.disk' => 'backup_test',
            'backup.destination.path' => 'backups',
        ]);
    }

    protected function rowsOf(int $businessId): int
    {
        $total = 0;

        foreach (app(ShopExporter::class)->plan($businessId) as $table => [$where, $bindings]) {
            $total += DB::table($table)->whereRaw($where, $bindings)->count();
        }

        return $total;
    }

    protected function asAdmin(): static
    {
        return $this->actingAs($this->admin, 'admin');
    }

    // ═══════════════════════════════════════════════════════════ status / archive

    public function test_suspend_and_activate_only_the_ticked_shops(): void
    {
        $ali = $this->shop('Ali Traders', 'Tea', 'Aslam');
        $bilal = $this->shop('Bilal Store', 'Rice', 'Bano');
        $chand = $this->shop('Chand Medical', 'Panadol', 'Chaudhry');

        $this->asAdmin()
            ->post(route('admin.businesses.bulk.status'), ['ids' => [$ali->id, $bilal->id], 'status' => Business::STATUS_SUSPENDED])
            ->assertRedirect(route('admin.businesses.index'))
            ->assertSessionHas('success');

        $this->assertTrue($ali->fresh()->isSuspended());
        $this->assertTrue($bilal->fresh()->isSuspended());
        $this->assertTrue($chand->fresh()->isActive());
        $this->assertSame(2, AuditLog::query()->where('event', 'business.suspended')->count());

        // Their owner is turned away, as with a single suspend.
        $owner = User::query()->where('business_id', $ali->id)->firstOrFail();
        $this->actingAs($owner, 'web')->get(route('app.dashboard'))->assertRedirect(route('login'));

        $this->asAdmin()
            ->post(route('admin.businesses.bulk.status'), ['ids' => [$ali->id], 'status' => Business::STATUS_ACTIVE]);

        $this->assertTrue($ali->fresh()->isActive());
        $this->assertTrue($bilal->fresh()->isSuspended());
    }

    public function test_bulk_archive_and_bulk_restore(): void
    {
        $ali = $this->shop('Ali Traders', 'Tea', 'Aslam');
        $bilal = $this->shop('Bilal Store', 'Rice', 'Bano');
        $rows = $this->rowsOf($ali->id);

        $this->asAdmin()->post(route('admin.businesses.bulk.archive'), ['ids' => [$ali->id, $bilal->id]])->assertSessionHas('success');

        $this->assertTrue(Business::withTrashed()->find($ali->id)->trashed());
        $this->assertTrue(Business::withTrashed()->find($bilal->id)->trashed());
        $this->assertSame($rows, $this->rowsOf($ali->id), 'Archiving deleted data.');

        $this->asAdmin()
            ->get(route('admin.businesses.index', ['archived' => 1]))
            ->assertSee('data-bulk-item', false)
            ->assertSee('Delete permanently');

        $this->asAdmin()->post(route('admin.businesses.bulk.restore'), ['ids' => [$ali->id]])->assertSessionHas('success');

        $this->assertFalse(Business::withTrashed()->find($ali->id)->trashed());
        $this->assertTrue(Business::withTrashed()->find($bilal->id)->trashed());
    }

    // ═══════════════════════════════════════════════════════════ edit

    public function test_bulk_edit_moves_plan_and_extends(): void
    {
        $ali = $this->shop('Ali Traders', 'Tea', 'Aslam');
        $bilal = $this->shop('Bilal Store', 'Rice', 'Bano');
        $chand = $this->shop('Chand Medical', 'Panadol', 'Chaudhry');

        $gold = Plan::factory()->monthly()->create(['name' => 'Golden']);
        $before = app(SubscriptionService::class)->current($chand)->ends_at;

        $this->asAdmin()->post(route('admin.businesses.bulk.update'), [
            'ids' => [$ali->id, $bilal->id],
            'plan_id' => $gold->id,
            'billing_cycle' => BillingCycle::Monthly->value,
            'extend_days' => 10,
            'status' => '',
        ])->assertSessionHas('success')->assertSessionMissing('error');

        foreach ([$ali, $bilal] as $shop) {
            $current = app(SubscriptionService::class)->current($shop);
            $this->assertSame($gold->id, $current->plan_id);
            $this->assertTrue($current->ends_at->greaterThan(now()->addMonth()->addDays(9)));
        }

        $this->assertNotSame($gold->id, app(SubscriptionService::class)->current($chand)->plan_id);
        $this->assertEquals($before, app(SubscriptionService::class)->current($chand)->ends_at);
    }

    public function test_an_empty_bulk_edit_changes_nothing(): void
    {
        $ali = $this->shop('Ali Traders', 'Tea', 'Aslam');

        $this->asAdmin()
            ->from(route('admin.businesses.index'))
            ->post(route('admin.businesses.bulk.update'), ['ids' => [$ali->id], 'status' => ''])
            ->assertSessionHas('error');
    }

    // ═══════════════════════════════════════════════════════════ delete permanently

    public function test_a_live_shop_cannot_be_bulk_deleted(): void
    {
        $ali = $this->shop('Ali Traders', 'Tea', 'Aslam');
        $rows = $this->rowsOf($ali->id);

        $this->asAdmin()
            ->from(route('admin.businesses.index'))
            ->delete(route('admin.businesses.bulk.destroy'), ['ids' => [$ali->id], 'confirm_phrase' => 'DELETE 1 SHOP'])
            ->assertSessionHasErrors('ids');

        $this->assertSame($rows, $this->rowsOf($ali->id));
        $this->assertSame([], Storage::disk('backup_test')->allFiles());
    }

    public function test_the_wrong_phrase_deletes_nothing(): void
    {
        $ali = $this->shop('Ali Traders', 'Tea', 'Aslam');
        $bilal = $this->shop('Bilal Store', 'Rice', 'Bano');
        $this->asAdmin()->post(route('admin.businesses.bulk.archive'), ['ids' => [$ali->id, $bilal->id]]);
        $rows = $this->rowsOf($ali->id);

        foreach (['DELETE 1 SHOP', 'delete 2 shops', 'DELETE', ''] as $typed) {
            $this->asAdmin()
                ->from(route('admin.businesses.bulk.delete', ['ids' => [$ali->id, $bilal->id]]))
                ->delete(route('admin.businesses.bulk.destroy'), ['ids' => [$ali->id, $bilal->id], 'confirm_phrase' => $typed])
                ->assertSessionHasErrors('confirm_phrase');
        }

        $this->assertSame($rows, $this->rowsOf($ali->id));
        $this->assertSame([], Storage::disk('backup_test')->allFiles());
    }

    public function test_bulk_delete_backs_up_each_shop_and_removes_only_those(): void
    {
        $ali = $this->shop('Ali Traders', 'Tea', 'Aslam');
        $bilal = $this->shop('Bilal Store', 'Rice', 'Bano');
        $chand = $this->shop('Chand Medical', 'Panadol', 'Chaudhry');
        $this->asAdmin()->post(route('admin.businesses.bulk.archive'), ['ids' => [$ali->id, $bilal->id, $chand->id]]);
        $chandRows = $this->rowsOf($chand->id);

        $this->asAdmin()
            ->get(route('admin.businesses.bulk.delete', ['ids' => [$ali->id, $bilal->id]]))
            ->assertOk()
            ->assertSee('Ali Traders')
            ->assertSee('Bilal Store')
            ->assertDontSee('Chand Medical')
            ->assertSee('DELETE 2 SHOPS');

        $this->asAdmin()
            ->delete(route('admin.businesses.bulk.destroy'), ['ids' => [$ali->id, $bilal->id], 'confirm_phrase' => 'DELETE 2 SHOPS'])
            ->assertRedirect(route('admin.businesses.index', ['archived' => 1]))
            ->assertSessionHas('success');

        $this->assertNull(Business::withTrashed()->find($ali->id));
        $this->assertNull(Business::withTrashed()->find($bilal->id));
        $this->assertSame(0, $this->rowsOf($ali->id));
        $this->assertSame(0, $this->rowsOf($bilal->id));

        // The one left archived is untouched, and each deleted shop has its own copy.
        $this->assertSame($chandRows, $this->rowsOf($chand->id));
        $this->assertCount(2, Storage::disk('backup_test')->files('backups/deleted-shops'));
    }
}
