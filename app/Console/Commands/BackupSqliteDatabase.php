<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use PDO;
use SQLite3;
use Throwable;

/**
 * Nightly copy of the production SQLite file, same shape as Dot.Central's
 * central:backup-database: the SQLite online backup API gives a consistent
 * copy even with writers active, the newest N dated copies are kept, and
 * the command is a no-op on any other database driver. The copy lands in
 * storage/backups, outside the web root; copying it off the host is a
 * separate step (see the deploy README).
 *
 * EA-2 (O-01): the deploy also runs it after maintenance mode starts and
 * before `migrate --force`, and stops if it fails. Each copy is written to a
 * .partial file, checked with PRAGMA integrity_check (through PDO, because
 * the host may have no sqlite3 binary) and only then renamed into place, so
 * a damaged copy never replaces or prunes a good one. Copies are named by
 * date and time, so two deploys on one day keep two copies.
 *
 * EA-8 (R2-08): without the SQLite3 extension the copy is made with
 * `VACUUM INTO` through PDO, never by copying the file: a plain file copy
 * misses committed transactions still in the -wal file. VACUUM INTO reads
 * through SQLite itself (WAL included) inside one read transaction, so the
 * copy is consistent and takes no write lock. `--vacuum` forces that path.
 */
class BackupSqliteDatabase extends Command
{
    protected $signature = 'press:backup-database
        {--keep=14 : How many dated copies to keep}
        {--vacuum : Copy with VACUUM INTO through PDO even when the SQLite3 extension is available}';

    protected $description = 'Copy the SQLite database to storage/backups with the SQLite online backup API, keeping the newest N copies.';

    public function handle(): int
    {
        if (config('database.default') !== 'sqlite') {
            $this->warn('Database connection is not sqlite; nothing to back up.');

            return self::SUCCESS;
        }

        $source = (string) config('database.connections.sqlite.database');

        if ($source === ':memory:' || ! is_file($source)) {
            $this->warn("No SQLite file at {$source}; nothing to back up.");

            return self::SUCCESS;
        }

        $directory = storage_path('backups');

        if (! is_dir($directory) && ! mkdir($directory, 0750, true) && ! is_dir($directory)) {
            $this->error("Cannot create {$directory}.");

            return self::FAILURE;
        }

        $target = $directory.'/press-'.now()->format('Y-m-d-His').'.sqlite';
        $partial = $target.'.partial';
        @unlink($partial);

        DB::connection('sqlite')->getPdo();

        if (class_exists(SQLite3::class) && ! $this->option('vacuum')) {
            $from = new SQLite3($source, SQLITE3_OPEN_READONLY);
            $to = new SQLite3($partial);
            $copied = $from->backup($to);
            $to->close();
            $from->close();

            if (! $copied) {
                @unlink($partial);
                $this->error('SQLite backup API reported failure.');

                return self::FAILURE;
            }
        } elseif (($vacuumError = self::vacuumInto($source, $partial)) !== null) {
            @unlink($partial);
            $this->error("VACUUM INTO could not copy {$source}: ".mb_substr($vacuumError, 0, 500));

            return self::FAILURE;
        }

        $integrity = self::integrity($partial);
        if ($integrity !== 'ok') {
            @unlink($partial);
            $this->error('The copy failed PRAGMA integrity_check: '.mb_substr($integrity, 0, 500));

            return self::FAILURE;
        }

        if (! rename($partial, $target)) {
            @unlink($partial);
            $this->error("Could not move the checked copy to {$target}.");

            return self::FAILURE;
        }
        @chmod($target, 0600);

        $this->prune($directory, max(1, (int) $this->option('keep')));

        $this->info('Backup written to '.$target.' ('.number_format((float) filesize($target)).' bytes, integrity_check ok)');

        return self::SUCCESS;
    }

    /**
     * A consistent copy of a live SQLite file, WAL included, through PDO alone. Returns null on success, else why not.
     */
    public static function vacuumInto(string $source, string $target): ?string
    {
        try {
            $pdo = new PDO('sqlite:'.$source, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
            $pdo->exec('PRAGMA busy_timeout = 5000');
            $statement = $pdo->prepare('VACUUM INTO ?');
            $statement->execute([$target]);
            $statement = null;
            $pdo = null;

            return is_file($target) ? null : 'no file was written';
        } catch (Throwable $e) {
            return $e->getMessage();
        }
    }

    /** The result of PRAGMA integrity_check on a SQLite file: "ok", or the problems it found (or why it could not run). */
    public static function integrity(string $file): string
    {
        try {
            $pdo = new PDO('sqlite:'.$file, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
            $rows = $pdo->query('PRAGMA integrity_check')->fetchAll(PDO::FETCH_COLUMN);
            $pdo = null;

            return $rows === [] ? 'no answer' : implode('; ', array_map('strval', $rows));
        } catch (Throwable $e) {
            return 'could not be checked: '.$e->getMessage();
        }
    }

    private function prune(string $directory, int $keep): void
    {
        $files = glob($directory.'/press-*.sqlite') ?: [];
        rsort($files);

        foreach (array_slice($files, $keep) as $old) {
            @unlink($old);
        }
    }
}
