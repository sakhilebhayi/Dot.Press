<?php

namespace Tests\Support;

use Illuminate\Support\Facades\DB;

/** The suite runs on SQLite, and on MariaDB in the rehearsal: the few places where the two really differ. */
trait KnowsTheDatabase
{
    protected function onSqlite(): bool
    {
        return DB::getDriverName() === 'sqlite';
    }

    /** SQL with SQLite's quotation marks around names, whichever database wrote it. */
    protected static function plainSql(string $sql): string
    {
        return str_replace('`', '"', $sql);
    }

    /** MariaDB's unique index on users.email already refuses a second address that differs only in capitals. */
    protected function needsAddressesThatDifferOnlyInCapitals(): void
    {
        if (! $this->onSqlite()) {
            $this->markTestSkipped('This database does not let two accounts differ only in capitals.');
        }
    }
}
