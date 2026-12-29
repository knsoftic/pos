<?php

namespace Tests\Feature\Deployment;

use App\Models\Admin;
use App\Models\AuditLog;
use App\Models\Business;
use App\Models\User;
use App\Services\Backup\ShopExporter;
use App\Services\Backup\ShopRemover;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;
use ZipArchive;

/**
 * Archive → restore, or archive → delete permanently.
 *
 * ================= WHAT THESE TESTS DEFEND =================
 *  1. TWO STEPS. A live shop cannot be deleted; it is archived first, and an
 *     archive is undone by Restore with nothing lost.
 *  2. THE NAME IS TYPED EXACTLY, or nothing happens.
 *  3. THE LAST COPY EXISTS BEFORE ANYTHING GOES — and it is the real thing:
 *     restoring it brings back every row that was deleted.
 *  4. EVERY ROW AND FILE OF THAT SHOP GOES, AND NOTHING OF ANY OTHER SHOP.
 *  5. IF DRIVE IS CONNECTED AND REFUSES THE COPY, NOTHING IS DELETED, and the
 *     copy Drive does take is never pruned.
 */
class BusinessDeletionTest extends TestCase
{
    use RefreshDatabase;
    use ShopFixtures;

    protected Admin $admin;

    protected function setUp(): void
    {
        parent::setUp();   // also runs setUpShopFixtures()

        $this->admin = Admin::factory()->create();

        config([
            'filesystems.disks.backup_test' => ['driver' => 'local', 'root' => $this->work.'/disk'],
            'backup.destination.disk' => 'backup_test',
            'backup.destination.path' => 'backups',
        ]);
    }

    protected function archive(Business $business): Business
    {
        $this->actingAs($this->admin, 'admin')
            ->delete(route('admin.businesses.destroy', $business))
            ->assertRedirect(route('admin.businesses.index'));

        return Business::withTrashed()->findOrFail($business->id);
    }

    protected function rowsOf(int $businessId): int
    {
        $total = 0;

        foreach (app(ShopExporter::class)->plan($businessId) as $table => [$where, $bindings]) {
            $total += DB::table($table)->whereRaw($where, $bindings)->count();
        }

        return $total;
    }

    // ═══════════════════════════════════════════════════════════ archive / restore

    public function test_archiving_locks_the_shop_and_restoring_brings_it_back_unchanged(): void
    {
        $ali = $this->shop('Ali Traders', 'Tea', 'Aslam');
        $before = $this->snapshot($ali);

        $archived = $this->archive($ali);
        $this->assertTrue($archived->trashed());

        // Its owner is turned away.
        $owner = User::query()->where('business_id', $ali->id)->firstOrFail();
        $this->actingAs($owner)->get(route('app.dashboard'))->assertRedirect(route('login'));

        // It is listed under Archived, with both ways forward.
        $this->actingAs($this->admin, 'admin')
            ->get(route('admin.businesses.index', ['archived' => 1]))
            ->assertOk()
            ->assertSee('Ali Traders')
            ->assertSee('Restore')
            ->assertSee('Delete permanently');

        $this->actingAs($this->admin, 'admin')
            ->post(route('admin.businesses.restore', $archived))
            ->assertRedirect(route('admin.businesses.show', $ali));

        $after = $this->snapshot(Business::findOrFail($ali->id));
        unset($before['businesses'], $after['businesses'], $before['audit_logs'], $after['audit_logs']);

        // Being signed out rotates the remember token — that is the lock-out
        // working, not the archive changing data.
        $strip = fn (array $rows) => array_map(fn ($r) => preg_replace('/"remember_token":"[^"]*"/', '', $r), $rows);
        $before['users'] = $strip($before['users']);
        $after['users'] = $strip($after['users']);

        $this->assertSame($before, $after, 'Archive and restore changed the shop.');
    }

    public function test_a_live_shop_cannot_be_deleted_in_one_step(): void
    {
        $ali = $this->shop('Ali Traders', 'Tea', 'Aslam');
        $rows = $this->rowsOf($ali->id);

        $this->actingAs($this->admin, 'admin')
            ->delete(route('admin.businesses.force-destroy', $ali), ['confirm_name' => 'Ali Traders'])
            ->assertRedirect(route('admin.businesses.edit', $ali))
            ->assertSessionHas('error');

        $this->actingAs($this->admin, 'admin')
            ->get(route('admin.businesses.delete', $ali))
            ->assertRedirect(route('admin.businesses.edit', $ali));

        $this->assertSame($rows, $this->rowsOf($ali->id));
    }

    public function test_the_wrong_name_deletes_nothing(): void
    {
        $ali = $this->archive($this->shop('Ali Traders', 'Tea', 'Aslam'));
        $rows = $this->rowsOf($ali->id);

        foreach (['ali traders', 'Ali Trader', ''] as $typed) {
            $this->actingAs($this->admin, 'admin')
                ->from(route('admin.businesses.delete', $ali))
                ->delete(route('admin.businesses.force-destroy', $ali), ['confirm_name' => $typed])
                ->assertSessionHasErrors('confirm_name');
        }

        $this->assertSame($rows, $this->rowsOf($ali->id));
        $this->assertSame([], Storage::disk('backup_test')->allFiles());
    }

    // ═══════════════════════════════════════════════════════════ delete permanently

    public function test_the_confirmation_screen_says_what_goes_and_where_the_copy_goes(): void
    {
        $ali = $this->archive($this->shop('Ali Traders', 'Tea', 'Aslam'));

        $this->actingAs($this->admin, 'admin')
            ->get(route('admin.businesses.delete', $ali))
            ->assertOk()
            ->assertSee('Delete “Ali Traders” permanently', false)
            ->assertSee('Sales')
            ->assertSee('backups/deleted-shops/')
            ->assertSee('Google Drive is not connected');
    }

    public function test_deleting_removes_every_row_and_file_of_that_shop_and_nothing_else(): void
    {
        $ali = $this->shop('Ali Traders', 'Ali Special Tea', 'Aslam');
        $bilal = $this->shop('Bilal Store', 'Soap', 'Kamran');
        $ali = $this->archive($ali);
        $bilalBefore = $this->snapshot($bilal);
        $aliPicture = Storage::disk('public')->allFiles();
        $this->assertCount(2, $aliPicture);

        $this->actingAs($this->admin, 'admin')
            ->delete(route('admin.businesses.force-destroy', $ali), ['confirm_name' => 'Ali Traders'])
            ->assertRedirect(route('admin.businesses.index', ['archived' => 1]))
            ->assertSessionHas('success');

        $this->assertSame(0, $this->rowsOf($ali->id), 'Rows of the deleted shop survived.');
        $this->assertNull(Business::withTrashed()->find($ali->id));
        $this->assertSame($bilalBefore, $this->snapshot($bilal), 'Deleting one shop touched another.');

        // Ali's picture is gone, Bilal's stays.
        $this->assertCount(1, Storage::disk('public')->allFiles());

        // The owner's email is free again.
        $this->assertSame(0, User::query()->allTenants()->where('business_id', $ali->id)->count());

        // The act is on the record, pointing at no business — there is none.
        $log = AuditLog::query()->where('event', 'business.deleted')->firstOrFail();
        $this->assertNull($log->business_id);
        $this->assertSame('Ali Traders', $log->properties['name']);
    }

    public function test_the_copy_taken_first_brings_the_shop_back(): void
    {
        $ali = $this->archive($this->shop('Ali Traders', 'Ali Special Tea', 'Aslam'));
        $before = $this->snapshot($ali);

        $this->actingAs($this->admin, 'admin')
            ->delete(route('admin.businesses.force-destroy', $ali), ['confirm_name' => 'Ali Traders']);

        $this->assertSame(0, $this->rowsOf($ali->id));

        $copies = Storage::disk('backup_test')->files('backups/deleted-shops');
        $this->assertCount(1, $copies);

        $zip = new ZipArchive;
        $zip->open(Storage::disk('backup_test')->path($copies[0]));
        $this->restore($zip->getFromName('shop.sql'));

        // The audit entry written AFTER the copy is the only difference.
        $after = $this->snapshot(Business::withTrashed()->findOrFail($ali->id));
        $this->assertSame($before, $after, 'The last copy does not bring back what was deleted.');
    }

    public function test_with_drive_connected_the_copy_goes_there_and_is_never_pruned(): void
    {
        $ali = $this->archive($this->shop('Ali Traders', 'Tea', 'Aslam'));
        $this->connectDrive();
        $this->fakeGoogle();

        app(ShopRemover::class)->remove($ali, $this->admin->id);

        $this->assertContains('Deleted shops', $this->folders());
        $this->assertContains("Ali Traders (#{$ali->id})", $this->folders());

        $upload = collect($this->google)->first(fn ($c) => str_contains($c['url'], 'uploadType=resumable'));
        $this->assertArrayNotHasKey('knSofticPosBackup', $upload['data']['appProperties']);
    }

    public function test_if_drive_refuses_the_copy_nothing_is_deleted(): void
    {
        $ali = $this->archive($this->shop('Ali Traders', 'Tea', 'Aslam'));
        $rows = $this->rowsOf($ali->id);
        $this->connectDrive();
        $this->fakeGoogle(refuse: [Business::withTrashed()->find($ali->id)->slug.'_']);

        $this->actingAs($this->admin, 'admin')
            ->from(route('admin.businesses.delete', $ali))
            ->delete(route('admin.businesses.force-destroy', $ali), ['confirm_name' => 'Ali Traders'])
            ->assertRedirect(route('admin.businesses.delete', $ali))
            ->assertSessionHas('error', fn ($m) => str_contains($m, 'Nothing was deleted'));

        $this->assertSame($rows, $this->rowsOf($ali->id));
        $this->assertCount(1, Storage::disk('public')->allFiles(), 'A refused backup still cost the shop its picture.');
    }

    public function test_only_an_operator_can_reach_any_of_it(): void
    {
        $ali = $this->shop('Ali Traders', 'Tea', 'Aslam');
        $owner = User::query()->where('business_id', $ali->id)->firstOrFail();

        $this->actingAs($owner)->delete(route('admin.businesses.destroy', $ali))->assertRedirect(route('admin.login'));
        $this->actingAs($owner)->post(route('admin.businesses.restore', $ali))->assertRedirect(route('admin.login'));
        $this->actingAs($owner)->delete(route('admin.businesses.force-destroy', $ali), ['confirm_name' => 'Ali Traders'])
            ->assertRedirect(route('admin.login'));

        $this->assertNotNull(Business::find($ali->id));
    }
}
