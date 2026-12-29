<?php

namespace App\Services\Backup;

use App\Models\Business;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use ZipArchive;

/**
 * One shop's data, on its own — a zip that can be put back into this
 * installation without touching any other shop (#backups).
 *
 * The whole-system backup (`pos:backup`) is one file for every shop together.
 * That is right for "the server died", and wrong for "one shop needs last
 * Tuesday back": restoring it rewinds every other shop too. This is the
 * other half.
 *
 * WHAT IS IN THE ZIP
 *   shop.sql       puts the shop back to this moment: in ONE transaction it
 *                  removes the shop's current rows and inserts the saved ones.
 *                  `mysql <database> < shop.sql` on the same installation.
 *                  Only this shop's rows are touched — every DELETE carries
 *                  its business id — and if anything fails, nothing changes.
 *   manifest.json  who, when, which schema, how many rows per table
 *   files/…        the shop's uploads — product pictures, receipts, logo,
 *                  payment QR. Rows without their files are a shop that
 *                  looks intact and is not.
 *
 * ⚠️ THE TWO RULES THIS CLASS EXISTS TO KEEP
 *
 *  1. Never another shop's row. Every table is read through ONE where-clause
 *     built in {@see plan()}, pinned to this business id. Tested with two
 *     shops whose rows must not cross.
 *
 *  2. Never silently miss a table. Every table in the schema must be either
 *     the shop's (has `business_id`), the shop's through a parent (listed in
 *     THROUGH_PARENT), or the platform's (listed in PLATFORM_TABLES). A table
 *     that is none of these STOPS the export with its name — a backup that
 *     quietly leaves out a new table is discovered on the day it is needed.
 */
class ShopExporter
{
    /** Belong to the installation, not to any shop. */
    public const PLATFORM_TABLES = [
        'admins', 'admin_password_reset_tokens', 'announcements', 'backup_runs',
        'cache', 'cache_locks', 'failed_jobs', 'features', 'job_batches', 'jobs',
        'limits', 'migrations', 'password_reset_tokens', 'plan_feature',
        'plan_limit', 'plan_prices', 'plans', 'platform_settings',
        'secure_settings', 'sessions',
    ];

    /** No `business_id` of their own — they belong to a shop through a parent. */
    public const THROUGH_PARENT = [
        'role_permissions' => ['role_id', 'roles'],
        'stock_transfer_items' => ['stock_transfer_id', 'stock_transfers'],
        'announcement_dismissals' => ['user_id', 'users'],
    ];

    /** Rows per INSERT statement: small enough to restore on a modest server. */
    protected const BATCH = 200;

    /** @var list<string>|null */
    protected ?array $withBusinessId = null;

    /** @var array<string, list<string>>|null table => columns, generated ones left out */
    protected ?array $columns = null;

    /**
     * Which rows of which table belong to this shop.
     *
     * @param  list<string>|null  $tables  the schema's tables; read from the database when not given
     * @return array<string, array{0: string, 1: list<int>}> table => [where, bindings]
     */
    public function plan(int $businessId, ?array $tables = null): array
    {
        $plan = ['businesses' => ['`id` = ?', [$businessId]]];

        foreach ($tables ?? $this->tables() as $table) {
            if ($table === 'businesses' || in_array($table, self::PLATFORM_TABLES, true)) {
                continue;
            }

            if (in_array($table, $this->tablesWithBusinessId(), true)) {
                $plan[$table] = ['`business_id` = ?', [$businessId]];

                continue;
            }

            if (isset(self::THROUGH_PARENT[$table])) {
                [$column, $parent] = self::THROUGH_PARENT[$table];
                $plan[$table] = ["`{$column}` IN (SELECT `id` FROM `{$parent}` WHERE `business_id` = ?)", [$businessId]];

                continue;
            }

            throw new RuntimeException(
                "Table `{$table}` belongs neither to a shop nor to the platform, so a shop backup cannot know "
                .'whether to include it. Add it to ShopExporter::THROUGH_PARENT or PLATFORM_TABLES.'
            );
        }

        return $plan;
    }

    /**
     * Write the shop's zip into $workDir.
     *
     * @return array{path: string, name: string, rows: int, files: int, missing: list<string>, tables: array<string, int>}
     */
    public function export(Business $business, string $workDir): array
    {
        $plan = $this->plan((int) $business->id);
        $stamp = now(config('backup.timezone'))->format('Y-m-d_H-i');
        $name = Str::slug($business->slug ?: $business->name).'_'.$stamp.'.zip';
        $sqlPath = $workDir.DIRECTORY_SEPARATOR.'shop-'.$business->id.'.sql';
        $zipPath = $workDir.DIRECTORY_SEPARATOR.$name;

        $counts = [];
        $pdo = DB::connection()->getPdo();
        $sql = fopen($sqlPath, 'wb');

        try {
            fwrite($sql, $this->header($business, $plan));

            // One read transaction: every table as of the same instant, so a
            // sale made while the export runs is either wholly in or wholly out.
            DB::transaction(function () use ($plan, $sql, $pdo, &$counts): void {
                foreach ($plan as $table => [$where, $bindings]) {
                    $counts[$table] = $this->writeTable($sql, $pdo, $table, $where, $bindings);
                }
            });

            fwrite($sql, "\nCOMMIT;\nSET FOREIGN_KEY_CHECKS=1;\n");
        } finally {
            fclose($sql);
        }

        [$files, $missing] = $this->files((int) $business->id);

        $zip = new ZipArchive;

        if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException("Could not create {$zipPath}.");
        }

        $zip->addFile($sqlPath, 'shop.sql');

        foreach ($files as $entry => $absolute) {
            $zip->addFile($absolute, 'files/'.$entry);
        }

        $zip->addFromString('manifest.json', json_encode([
            'kind' => 'kn-softic-pos/shop-backup',
            'business' => ['id' => $business->id, 'name' => $business->name, 'slug' => $business->slug],
            'exported_at' => now()->utc()->toIso8601String(),
            'app_url' => config('app.url'),
            'schema' => DB::table('migrations')->orderByDesc('id')->value('migration'),
            'rows' => array_sum($counts),
            'tables' => $counts,
            'files' => count($files),
            'missing_files' => $missing,
            'restore' => 'On the SAME installation, at the same schema: mysql <database> < shop.sql '
                .'replaces this shop\'s current rows with these, in one transaction, and touches no other shop. '
                .'Then copy files/* back onto the uploads disk (storage/app/public). '
                .'Plans, features and admins are the installation\'s and are not in this file.',
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

        $zip->close();
        @unlink($sqlPath);

        return [
            'path' => $zipPath,
            'name' => $name,
            'rows' => array_sum($counts),
            'files' => count($files),
            'missing' => $missing,
            'tables' => $counts,
        ];
    }

    // ------------------------------------------------------------- internals

    /** @return list<string> */
    public function tables(): array
    {
        return collect(DB::select(
            "select TABLE_NAME as t from information_schema.TABLES where TABLE_SCHEMA = database() and TABLE_TYPE = 'BASE TABLE'"
        ))->pluck('t')->sort()->values()->all();
    }

    /** @return list<string> */
    protected function tablesWithBusinessId(): array
    {
        return $this->withBusinessId ??= collect(DB::select(
            "select TABLE_NAME as t from information_schema.COLUMNS where TABLE_SCHEMA = database() and COLUMN_NAME = 'business_id'"
        ))->pluck('t')->all();
    }

    /** @return array<string, list<string>> */
    protected function columns(): array
    {
        if ($this->columns !== null) {
            return $this->columns;
        }

        $this->columns = [];

        $rows = DB::select(
            "select TABLE_NAME as t, COLUMN_NAME as c, EXTRA as e from information_schema.COLUMNS
             where TABLE_SCHEMA = database() order by TABLE_NAME, ORDINAL_POSITION"
        );

        foreach ($rows as $row) {
            if (! str_contains(strtoupper((string) $row->e), 'GENERATED')) {
                $this->columns[$row->t][] = $row->c;
            }
        }

        return $this->columns;
    }

    /**
     * @param  resource  $out
     * @param  list<int>  $bindings
     */
    protected function writeTable($out, \PDO $pdo, string $table, string $where, array $bindings): int
    {
        $count = 0;
        $columns = null;
        $batch = [];

        $flush = function () use (&$batch, &$columns, $out, $table): void {
            if ($batch === []) {
                return;
            }

            $cols = implode(', ', array_map(fn ($c) => "`{$c}`", $columns));
            fwrite($out, "INSERT INTO `{$table}` ({$cols}) VALUES\n".implode(",\n", $batch).";\n");
            $batch = [];
        };

        fwrite($out, "\n-- {$table}\n");

        // Generated columns are left out: MySQL refuses an INSERT that gives one
        // a value, and recomputes it anyway (stocks.variant_key).
        $select = $this->columns()[$table] ?? ['*'];

        foreach (DB::table($table)->select($select)->whereRaw($where, $bindings)->cursor() as $row) {
            $row = (array) $row;
            $columns ??= array_keys($row);

            $batch[] = '('.implode(', ', array_map(
                fn ($v) => $v === null ? 'NULL' : $pdo->quote((string) $v),
                array_values($row),
            )).')';

            $count++;

            if (count($batch) >= self::BATCH) {
                $flush();
            }
        }

        $flush();

        return $count;
    }

    /** @param  array<string, array{0: string, 1: list<int>}>  $plan */
    protected function header(Business $business, array $plan): string
    {
        $id = (int) $business->id;

        // Rows reached through a parent go first, while the parent still says
        // whose they are.
        $order = array_merge(
            array_intersect_key($plan, self::THROUGH_PARENT),
            array_diff_key($plan, self::THROUGH_PARENT),
        );

        $deletes = '';

        foreach ($order as $table => [$where]) {
            $deletes .= "DELETE FROM `{$table}` WHERE ".str_replace('?', (string) $id, $where).";\n";
        }

        return "-- KN Softic POS — shop backup\n"
            ."-- Shop: {$business->name} (#{$id})\n"
            .'-- Taken: '.now()->utc()->toDateTimeString()." UTC\n"
            ."-- Puts THIS shop back to the moment above, on the same installation.\n"
            ."-- Other shops are not touched. One transaction: all of it, or none.\n\n"
            ."SET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS=0;\nSTART TRANSACTION;\n\n"
            ."-- the shop as it is now, out\n".$deletes
            ."\n-- the shop as it was, in\n";
    }

    /**
     * The shop's uploads, found from the columns that point at them.
     *
     * @return array{0: array<string, string>, 1: list<string>} [zip entry => absolute path, missing]
     */
    protected function files(int $businessId): array
    {
        $found = [];
        $missing = [];

        foreach ($this->uploads($businessId) as [$disk, $path]) {
            $storage = Storage::disk($disk);

            // Only a local disk has a path a zip can read from; a cloud disk
            // already lives off this machine and is not what this protects.
            if (config("filesystems.disks.{$disk}.driver") !== 'local' || ! $storage->exists($path)) {
                $missing[] = $path;

                continue;
            }

            $found[ltrim($path, '/')] = $storage->path($path);
        }

        return [$found, $missing];
    }

    /**
     * Every uploaded file the shop's rows point at, as [disk, path] pairs.
     *
     * @return list<array{0: string, 1: string}>
     */
    public function uploads(int $businessId): array
    {
        $pictures = (string) config('uploads.products.disk', 'public');
        $receipts = (string) config('uploads.receipts.disk', $pictures);

        $wanted = [];

        $add = function (?string $path, string $disk) use (&$wanted): void {
            if (is_string($path) && $path !== '') {
                $wanted[$disk.'|'.$path] = [$disk, $path];
            }
        };

        $add(DB::table('businesses')->where('id', $businessId)->value('logo_path'), $pictures);

        foreach (DB::table('users')->where('business_id', $businessId)->whereNotNull('avatar_path')->pluck('avatar_path') as $p) {
            $add($p, $pictures);
        }

        foreach (DB::table('products')->where('business_id', $businessId)->whereNotNull('image_path')->pluck('image_path') as $p) {
            $add($p, $pictures);
        }

        foreach (['expenses', 'other_incomes'] as $table) {
            foreach (DB::table($table)->where('business_id', $businessId)->whereNotNull('attachment_path')->pluck('attachment_path') as $p) {
                $add($p, $receipts);
            }
        }

        $qr = DB::table('settings')->where('business_id', $businessId)->where('key', 'pos.payment_qr_path')->value('value');
        $add(is_string($qr) ? (json_decode($qr, true) ?? $qr) : null, $pictures);

        return array_values($wanted);
    }
}
