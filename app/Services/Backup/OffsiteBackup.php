<?php

namespace App\Services\Backup;

use App\Models\BackupRun;
use App\Models\Business;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Sends backups off this machine, to the operator's Google Drive (#backups).
 *
 *   KN Softic POS Backups/
 *     Whole system/2026-12/pos-backup-2026-12-24-010000.zip      ← everything, one file
 *     Shops/Ali Traders (#7)/2026-12/ali-traders_2026-12-24_01-00.zip
 *     Shops/Bilal Store (#9)/2026-12/bilal-store_2026-12-24_01-00.zip
 *
 * The whole-system archive answers "the server died". The per-shop files
 * answer "one shop needs last Tuesday back" without rewinding everyone else.
 *
 * ⚠️ ONE SHOP FAILING DOES NOT STOP THE OTHERS. Each shop is its own try; a
 * run that sent nine of ten is recorded as PARTIAL with the tenth named, not
 * as a failure that hides the nine, and not as a success that hides the one.
 */
class OffsiteBackup
{
    public function __construct(
        protected GoogleDrive $drive,
        protected ShopExporter $exporter,
    ) {}

    public function enabled(): bool
    {
        return $this->drive->isConnected();
    }

    /**
     * @param  string|null  $systemArchive  the archive `pos:backup` just made, or null if it could not make one
     * @param  string|null  $systemError  why there is no archive, when there is none
     */
    public function run(?string $systemArchive, string $trigger = 'scheduled', ?int $adminId = null, ?string $systemError = null): BackupRun
    {
        @set_time_limit(0);

        $run = BackupRun::query()->create([
            'trigger' => $trigger,
            'status' => BackupRun::STATUS_RUNNING,
            'started_at' => now(),
            'admin_id' => $adminId,
        ]);

        $failures = [];
        $bytes = 0;
        $uploaded = 0;
        $month = now(config('backup.timezone'))->format('Y-m');
        $work = storage_path('app/drive-backup-'.Str::random(8));
        File::ensureDirectoryExists($work);

        try {
            // ── can we reach Drive at all? Find out before exporting every shop.
            try {
                $this->drive->folder([]);
            } catch (Throwable $e) {
                $run->fill([
                    'status' => BackupRun::STATUS_FAILED,
                    'finished_at' => now(),
                    'shops_total' => Business::query()->withTrashed()->count(),
                    'message' => $e->getMessage(),
                ])->save();

                Log::warning('Off-site backup could not reach Google Drive.', ['run' => $run->id, 'error' => $e->getMessage()]);

                return $run;
            }

            // ── the whole system
            if ($systemArchive !== null && is_file($systemArchive)) {
                try {
                    $file = $this->drive->upload(
                        $systemArchive,
                        basename($systemArchive),
                        $this->drive->folder(['Whole system', $month]),
                    );
                    $bytes += $file['size'];
                    $run->full_file = basename($systemArchive);
                } catch (Throwable $e) {
                    $failures[] = ['what' => 'Whole system', 'why' => $e->getMessage()];
                }
            } else {
                $failures[] = ['what' => 'Whole system', 'why' => $systemError ?? 'No whole-system archive was made.'];
            }

            // ── each shop, on its own
            $shops = Business::query()->withTrashed()->orderBy('id')->get();
            $run->shops_total = $shops->count();

            foreach ($shops as $shop) {
                $label = $this->folderName($shop);

                try {
                    $export = $this->exporter->export($shop, $work);

                    try {
                        $file = $this->drive->upload(
                            $export['path'],
                            $export['name'],
                            $this->drive->folder(['Shops', $label, $month]),
                        );
                    } finally {
                        @unlink($export['path']);
                    }

                    $bytes += $file['size'];
                    $uploaded++;

                    if ($export['missing'] !== []) {
                        $failures[] = [
                            'what' => $label,
                            'why' => count($export['missing']).' uploaded file(s) were missing from disk and could not be included.',
                            'partial' => true,
                        ];
                    }
                } catch (Throwable $e) {
                    $failures[] = ['what' => $label, 'why' => $e->getMessage()];
                }
            }

            // ── old copies, only after this run's copies are safely up
            try {
                $days = (int) config('backup.drive.retention_days');

                if ($days > 0 && $uploaded > 0) {
                    $run->pruned = $this->drive->prune(now()->subDays($days));
                }
            } catch (Throwable $e) {
                $failures[] = ['what' => 'Removing old copies', 'why' => $e->getMessage()];
            }
        } finally {
            File::deleteDirectory($work);
        }

        $hardFailures = array_filter($failures, fn ($f) => empty($f['partial']));
        $sentNothing = $uploaded === 0 && $run->full_file === null;

        $run->fill([
            'status' => match (true) {
                $sentNothing => BackupRun::STATUS_FAILED,
                $hardFailures !== [] || $failures !== [] => BackupRun::STATUS_PARTIAL,
                default => BackupRun::STATUS_OK,
            },
            'finished_at' => now(),
            'shops_uploaded' => $uploaded,
            'bytes_uploaded' => $bytes,
            'failures' => $failures ?: null,
            'message' => $sentNothing
                ? Str::limit(collect($failures)->pluck('why')->unique()->implode(' · '), 500) ?: 'Nothing was sent.'
                : null,
        ])->save();

        if ($failures !== []) {
            Log::warning('Off-site backup finished with problems.', ['run' => $run->id, 'failures' => $failures]);
        }

        return $run;
    }

    /** "Ali Traders (#7)" — the id keeps two shops with one name apart, and a renamed shop findable. */
    public function folderName(Business $shop): string
    {
        $name = trim(preg_replace('/[\\\\\/:*?"<>|]+/', ' ', (string) $shop->name) ?? '');

        return ($name !== '' ? Str::limit($name, 60, '') : 'Shop').' (#'.$shop->id.')';
    }
}
