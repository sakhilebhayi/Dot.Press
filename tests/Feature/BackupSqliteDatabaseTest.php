<?php

namespace Tests\Feature;

use App\Console\Commands\BackupSqliteDatabase;
use Illuminate\Support\Facades\Schedule;
use Tests\TestCase;

/**
 * The production SQLite file holds this app's only copy of its data, so it is copied
 * nightly by the scheduler. The copy uses SQLite's online backup API
 * (consistent even with writers active) and keeps the newest N files.
 */
class BackupSqliteDatabaseTest extends TestCase
{
    public function test_it_copies_a_file_database_and_prunes_old_copies(): void
    {
        $dir = sys_get_temp_dir().'/press-backup-'.uniqid();
        mkdir($dir);
        $backups = $dir.'/backups';
        mkdir($backups);
        $db = $dir.'/database.sqlite';

        $source = new \SQLite3($db);
        $source->exec('create table t (id integer primary key, name text)');
        $source->exec("insert into t (name) values ('kept')");
        $source->close();

        config()->set('database.default', 'sqlite');
        config()->set('database.connections.sqlite.database', $db);
        $this->app->useStoragePath($dir);

        foreach (['2020-01-01', '2020-01-02', '2020-01-03'] as $day) {
            touch($backups."/press-{$day}.sqlite");
        }

        $this->travelTo(now()->setTime(10, 15, 30));
        $this->artisan('press:backup-database', ['--keep' => 2])
            ->expectsOutputToContain('integrity_check ok')
            ->assertSuccessful();

        $today = $backups.'/press-'.now()->format('Y-m-d').'-101530.sqlite';
        $this->assertFileExists($today);
        $this->assertSame([], glob($backups.'/*.partial') ?: []);

        $copy = new \SQLite3($today, SQLITE3_OPEN_READONLY);
        $this->assertSame('kept', $copy->querySingle('select name from t'));
        $copy->close();

        $remaining = array_map('basename', glob($backups.'/press-*.sqlite') ?: []);
        sort($remaining);
        $this->assertSame(['press-2020-01-03.sqlite', basename($today)], $remaining);
    }

    /**
     * EA-2 (O-01): the deploy runs this before migrating and stops when it fails, so a copy that does not pass
     * PRAGMA integrity_check must fail the command, leave nothing behind and never prune the older, good copies.
     */
    public function test_a_copy_that_fails_the_integrity_check_fails_the_command_and_keeps_older_copies(): void
    {
        $dir = sys_get_temp_dir().'/press-backup-'.uniqid();
        mkdir($dir.'/backups', 0777, true);
        $db = $dir.'/database.sqlite';

        $source = new \SQLite3($db);
        $source->exec('create table t (id integer primary key, name text)');
        $source->exec('create index t_name on t (name)');
        for ($i = 0; $i < 50; $i++) {
            $source->exec("insert into t (name) values ('row{$i}')");
        }
        $root = (int) $source->querySingle("select rootpage from sqlite_master where name = 't_name'");
        $pageSize = (int) $source->querySingle('pragma page_size');
        $source->close();

        // Overwrite the cell area at the end of the index page: the file opens, but it is malformed.
        $handle = fopen($db, 'r+b');
        fseek($handle, $root * $pageSize - 600);
        fwrite($handle, str_repeat("\xAB", 600));
        fclose($handle);

        config()->set('database.default', 'sqlite');
        config()->set('database.connections.sqlite.database', $db);
        $this->app->useStoragePath($dir);

        foreach (['2020-01-01', '2020-01-02', '2020-01-03'] as $day) {
            touch($dir."/backups/press-{$day}.sqlite");
        }

        $this->artisan('press:backup-database', ['--keep' => 1])
            ->expectsOutputToContain('integrity_check')
            ->assertFailed();

        $left = array_map('basename', glob($dir.'/backups/*') ?: []);
        sort($left);
        $this->assertSame(['press-2020-01-01.sqlite', 'press-2020-01-02.sqlite', 'press-2020-01-03.sqlite'], $left);
    }

    /**
     * EA-8 (R2-08): the path used without the SQLite3 extension must include committed rows that are still only in
     * the -wal file. A plain file copy (the old fallback) loses them; VACUUM INTO does not.
     */
    public function test_the_fallback_copy_includes_rows_still_in_the_wal(): void
    {
        $dir = sys_get_temp_dir().'/press-backup-'.uniqid();
        mkdir($dir.'/backups', 0777, true);
        $db = $dir.'/database.sqlite';

        $writer = new \PDO('sqlite:'.$db);
        $writer->exec('PRAGMA journal_mode = WAL');
        $writer->exec('PRAGMA wal_autocheckpoint = 0');
        $writer->exec('create table t (id integer primary key, name text)');
        $writer->exec('PRAGMA wal_checkpoint(TRUNCATE)');
        for ($i = 0; $i < 20; $i++) {
            $writer->exec("insert into t (name) values ('wal{$i}')");
        }
        $this->assertGreaterThan(0, (int) @filesize($db.'-wal'), 'the rows are only in the WAL');

        // What the old fallback did: the main file alone has the table but none of the rows.
        copy($db, $dir.'/plain-copy.sqlite');
        $plain = new \PDO('sqlite:'.$dir.'/plain-copy.sqlite');
        $this->assertSame(0, (int) $plain->query('select count(*) from t')->fetchColumn());
        $plain = null;

        config()->set('database.default', 'sqlite');
        config()->set('database.connections.sqlite.database', $db);
        $this->app->useStoragePath($dir);

        $this->artisan('press:backup-database', ['--vacuum' => true])
            ->expectsOutputToContain('integrity_check ok')
            ->assertSuccessful();

        $copies = glob($dir.'/backups/press-*.sqlite') ?: [];
        $this->assertCount(1, $copies);
        $this->assertSame([], glob($dir.'/backups/*.partial') ?: []);
        $copy = new \PDO('sqlite:'.$copies[0]);
        $this->assertSame(20, (int) $copy->query('select count(*) from t')->fetchColumn());
        $copy = null;
        $writer = null;
    }

    public function test_a_failed_vacuum_into_fails_the_command_and_leaves_nothing(): void
    {
        $file = sys_get_temp_dir().'/press-not-a-db-'.uniqid().'.sqlite';
        file_put_contents($file, str_repeat('not sqlite ', 200));
        $target = $file.'.copy';

        $this->assertNotNull(BackupSqliteDatabase::vacuumInto($file, $target));
        $this->assertFileDoesNotExist($target);
        @unlink($file);
    }

    public function test_the_integrity_check_reads_ok_for_a_sound_file(): void
    {
        $file = sys_get_temp_dir().'/press-sound-'.uniqid().'.sqlite';
        $db = new \SQLite3($file);
        $db->exec('create table t (id integer primary key)');
        $db->close();

        $this->assertSame('ok', BackupSqliteDatabase::integrity($file));
        @unlink($file);
    }

    public function test_it_does_nothing_for_an_in_memory_database(): void
    {
        config()->set('database.default', 'sqlite');
        config()->set('database.connections.sqlite.database', ':memory:');

        $this->artisan('press:backup-database')
            ->expectsOutputToContain('nothing to back up')
            ->assertSuccessful();
    }

    public function test_it_is_scheduled_nightly(): void
    {
        // routes/console.php is only read once a console command has run.
        $this->artisan('schedule:list')->run();

        $events = collect(Schedule::events())->map(fn ($e) => [$e->command, $e->expression]);

        $this->assertTrue($events->contains(fn ($e) => str_contains((string) $e[0], 'press:backup-database') && $e[1] === '55 2 * * *'));
    }
}
