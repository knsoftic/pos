<?php

namespace Tests\Feature\Deployment;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * No column may rewrite itself when its row is updated.
 *
 * ⚠️ MySQL and MariaDB, with `explicit_defaults_for_timestamp` OFF, silently
 * give the first NOT NULL `timestamp()` in a table ON UPDATE CURRENT_TIMESTAMP.
 * It is not in the migration and nobody sees it until a date is wrong: it
 * moved every till's opening time to its last sale, and every subscription's
 * start to its last status change.
 *
 * A sweep of the real schema, not a list of known tables — the next table to
 * add a NOT NULL timestamp is the one that will need it. The cure is to give
 * the column an explicit default (`->useCurrent()`) or make it nullable.
 */
class TimestampColumnsTest extends TestCase
{
    use RefreshDatabase;

    public function test_no_column_rewrites_itself_on_update(): void
    {
        if (! in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            $this->markTestSkipped('Only MySQL and MariaDB add the clause on their own.');
        }

        $offenders = collect(DB::select(
            "select TABLE_NAME as t, COLUMN_NAME as c from information_schema.COLUMNS
              where TABLE_SCHEMA = database() and lower(EXTRA) like '%on update%'",
        ))->map(fn ($r) => "{$r->t}.{$r->c}")->all();

        $this->assertSame([], $offenders, 'These columns overwrite themselves on every UPDATE: '.implode(', ', $offenders));
    }
}
