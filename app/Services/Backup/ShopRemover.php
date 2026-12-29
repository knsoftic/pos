<?php

namespace App\Services\Backup;

use App\Models\Business;
use App\Services\AuditService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Deletes a shop for good — and keeps one last copy first.
 *
 * ⚠️ THIS IS THE ONE PLACE FINANCIAL ROWS ARE ERASED. Everywhere else a sale,
 * a ledger line or a stock movement is reversed, never removed (#133, #198):
 * that rule is about a shop's records WHILE IT TRADES. Removing a whole
 * tenant at the operator's hand is a different act, and it goes through
 * here only, with three locks on the door:
 *
 *   1. ARCHIVED FIRST. A live shop cannot be deleted in one step; it has to
 *      be archived (and its people locked out) before this will run.
 *   2. THE NAME IS TYPED. The controller compares it exactly.
 *   3. THE LAST COPY EXISTS BEFORE ANYTHING IS DELETED. Always on this
 *      server (backups/deleted-shops/), and on Google Drive when it is
 *      connected — where it is NOT tagged for pruning, so it is never tidied
 *      away. If Drive is connected and the upload fails, nothing is deleted.
 *
 * The rows go in ONE transaction, using the same table map as the backup
 * ({@see ShopExporter::plan()}), so a table the backup knows about is a
 * table the deletion knows about — and the copy just taken restores exactly
 * what was removed.
 */
class ShopRemover
{
    public function __construct(
        protected ShopExporter $exporter,
        protected GoogleDrive $drive,
        protected OffsiteBackup $offsite,
        protected AuditService $audit,
    ) {}

    /**
     * @return array{local: string, drive: string|null, rows: int, files: int}
     */
    public function remove(Business $business, ?int $adminId = null): array
    {
        if (! $business->trashed()) {
            throw new RuntimeException('Archive the business first. Only an archived business can be deleted permanently.');
        }

        @set_time_limit(0);

        $id = (int) $business->id;
        $name = (string) $business->name;
        $work = storage_path('app/shop-delete-'.Str::random(8));
        File::ensureDirectoryExists($work);

        try {
            // ── 1. the last copy
            $export = $this->exporter->export($business, $work);
            $local = $this->keepLocally($export['path'], $export['name']);

            $drive = null;

            if ($this->drive->isConnected()) {
                try {
                    $this->drive->upload(
                        $export['path'],
                        $export['name'],
                        $this->drive->folder(['Deleted shops', $this->offsite->folderName($business)]),
                        prunable: false,
                    );
                } catch (Throwable $e) {
                    throw new RuntimeException('Nothing was deleted: the backup could not be sent to Google Drive. '.$e->getMessage(), 0, $e);
                }

                $drive = $export['name'];
            }

            // ── 2. the rows, all or nothing
            $uploads = $this->exporter->uploads($id);
            $this->deleteRows($id);

            // ── 3. its files, after the rows are gone. A failure here leaves
            // an orphaned picture, never a half-deleted shop.
            foreach ($uploads as [$disk, $path]) {
                rescue(fn () => Storage::disk($disk)->delete($path), report: false);
            }
        } finally {
            File::deleteDirectory($work);
        }

        // business_id null: the business this would point at no longer exists.
        $this->audit->log(
            'business.deleted',
            null,
            "Business \"{$name}\" (#{$id}) deleted permanently.",
            ['business_id' => $id, 'name' => $name, 'rows' => $export['rows'], 'backup' => $local, 'drive' => $drive],
            businessId: null,
        );

        Log::channel('financial')->warning('Business deleted permanently.', [
            'business_id' => $id, 'name' => $name, 'admin_id' => $adminId, 'rows' => $export['rows'], 'backup' => $local,
        ]);

        return ['local' => $local, 'drive' => $drive, 'rows' => $export['rows'], 'files' => count($uploads)];
    }

    /** What deleting would remove, for the confirmation screen. @return array<string, int> */
    public function preview(Business $business): array
    {
        $counts = [];

        foreach ($this->exporter->plan((int) $business->id) as $table => [$where, $bindings]) {
            $counts[$table] = (int) DB::table($table)->whereRaw($where, $bindings)->count();
        }

        return $counts;
    }

    protected function keepLocally(string $zip, string $name): string
    {
        $disk = Storage::disk(config('backup.destination.disk'));
        $target = rtrim((string) config('backup.destination.path'), '/').'/deleted-shops/'.$name;
        $stream = fopen($zip, 'rb');

        try {
            if (! $disk->put($target, $stream)) {
                throw new RuntimeException('Nothing was deleted: the backup could not be written to '.$target.'.');
            }
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }

        return $target;
    }

    protected function deleteRows(int $id): void
    {
        $plan = $this->exporter->plan($id);

        // Rows reached through a parent first, while the parent still says
        // whose they are; the business row itself last.
        $order = array_merge(
            array_intersect_key($plan, ShopExporter::THROUGH_PARENT),
            array_diff_key($plan, ShopExporter::THROUGH_PARENT, ['businesses' => true]),
            ['businesses' => $plan['businesses']],
        );

        DB::transaction(function () use ($order, $id): void {
            $users = DB::table('users')->where('business_id', $id);

            // Platform tables that point at this shop's people by value.
            DB::table('sessions')->whereIn('user_id', (clone $users)->select('id'))->delete();
            DB::table('password_reset_tokens')->whereIn('email', (clone $users)->select('email'))->delete();

            // Every table is in the list, so nothing is left pointing at a
            // removed row; checks are off only so the order cannot trip them.
            DB::statement('SET FOREIGN_KEY_CHECKS=0');

            try {
                foreach ($order as $table => [$where, $bindings]) {
                    DB::table($table)->whereRaw($where, $bindings)->delete();
                }
            } finally {
                DB::statement('SET FOREIGN_KEY_CHECKS=1');
            }
        });
    }
}
