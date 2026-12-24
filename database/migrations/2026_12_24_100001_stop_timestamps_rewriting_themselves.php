<?php

use App\Models\Subscription;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/*
|--------------------------------------------------------------------------
| ⚠️ Four dates that were quietly rewriting themselves
|--------------------------------------------------------------------------
| MySQL and MariaDB, when `explicit_defaults_for_timestamp` is OFF (MariaDB's
| default before 10.10, and many shared hosts), give the FIRST non-nullable
| TIMESTAMP in a table `DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP`
| — nobody asked for it, the migration does not say it, and it is invisible
| until somebody looks.
|
| The result: every UPDATE to the row overwrote the column with the database
| server's own clock (local time, not UTC):
|
|   cash_sessions.opened_at     every cash sale updates the session, so a
|                               till "opened" at the time of its last sale —
|                               found because Till history said a drawer
|                               opened five hours AFTER it closed
|   subscriptions.starts_at     any status change or plan switch moved the
|                               start date to that moment
|   sale_payments.received_at   inserted only, so not yet hit — but armed
|   announcement_dismissals.dismissed_at
|
| The fix gives each an explicit DEFAULT with no ON UPDATE, which is the one
| thing that stops the server adding its own. The app always writes these
| values itself, so the default is never actually used.
|
| A server that never added the clause is left alone — this checks first.
|
| Then the damage is undone from records that were never touched:
|   - a till opened at the moment its row was created, so `created_at`
|   - a subscription's start is recoverable from how it was made, below
*/
return new class extends Migration
{
    /** @var list<array{0: string, 1: string}> */
    protected array $columns = [
        ['cash_sessions', 'opened_at'],
        ['subscriptions', 'starts_at'],
        ['sale_payments', 'received_at'],
        ['announcement_dismissals', 'dismissed_at'],
    ];

    public function up(): void
    {
        if (! in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            return;
        }

        $broken = [];

        foreach ($this->columns as [$table, $column]) {
            if ($this->rewritesItself($table, $column)) {
                $broken[] = $table;
                DB::statement("ALTER TABLE `{$table}` MODIFY `{$column}` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP");
            }
        }

        // ⚠️ Repair ONLY where the clause was really there. On a server that
        // never added it the dates were never rewritten, and "fixing" them
        // from a rule would be the only thing that could make one wrong.
        if (in_array('cash_sessions', $broken, true)) {
            $this->repairTills();
        }

        if (in_array('subscriptions', $broken, true)) {
            $this->repairSubscriptions();
        }
    }

    public function down(): void
    {
        // Nothing to undo: putting the self-rewriting clause back would only
        // re-break the dates. The repaired values are the true ones.
    }

    protected function rewritesItself(string $table, string $column): bool
    {
        $extra = DB::selectOne(
            'select EXTRA as extra from information_schema.COLUMNS where TABLE_SCHEMA = database() and TABLE_NAME = ? and COLUMN_NAME = ?',
            [$table, $column],
        )?->extra;

        return is_string($extra) && str_contains(strtolower($extra), 'on update');
    }

    /**
     * `opened_at` and `created_at` are both `now()` in the same request
     * (CashSessionService::open), so a till whose opened_at is LATER than
     * its row was created has been rewritten. Only those are touched.
     */
    protected function repairTills(): void
    {
        DB::table('cash_sessions')
            ->whereNotNull('created_at')
            ->whereColumn('opened_at', '>', 'created_at')
            ->update(['opened_at' => DB::raw('created_at')]);
    }

    /**
     * A subscription's start, from the way it was made (SubscriptionService):
     *
     *   assigned       the audit entry records starts_at — the operator may
     *                  have chosen a date, so it is read, not guessed
     *   renewed        the old period's end if that was still ahead,
     *                  otherwise the moment of renewal
     *   anything else  trial, plan change: the moment it was made
     *
     * Only rows that were UPDATED after creation can have been rewritten, so
     * no other row is touched — and a row is only changed when the recovered
     * date differs from what is there.
     */
    protected function repairSubscriptions(): void
    {
        $rows = DB::table('subscriptions')
            ->whereNotNull('created_at')
            ->whereColumn('updated_at', '>', 'created_at')
            ->get(['id', 'starts_at', 'created_at']);

        foreach ($rows as $row) {
            $origin = DB::table('audit_logs')
                ->where('auditable_type', Subscription::class)
                ->where('auditable_id', $row->id)
                ->whereIn('event', ['subscription.assigned', 'subscription.renewed', 'subscription.trial_started', 'subscription.plan_changed'])
                ->orderBy('id')
                ->first(['event', 'properties', 'created_at']);

            $props = json_decode((string) ($origin->properties ?? ''), true) ?: [];

            $start = match ($origin->event ?? null) {
                'subscription.assigned' => $props['starts_at'] ?? $row->created_at,
                'subscription.renewed' => isset($props['previous_ends_at'])
                    && Carbon::parse($props['previous_ends_at'])->greaterThan(Carbon::parse($origin->created_at))
                        ? $props['previous_ends_at']
                        : $row->created_at,
                default => $row->created_at,
            };

            if (Carbon::parse($start)->notEqualTo(Carbon::parse($row->starts_at))) {
                DB::table('subscriptions')->where('id', $row->id)->update(['starts_at' => $start]);
            }
        }
    }
};
