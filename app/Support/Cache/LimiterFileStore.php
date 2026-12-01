<?php

namespace App\Support\Cache;

use FilesystemIterator;
use Illuminate\Cache\FileStore;
use Illuminate\Filesystem\LockableFile;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Throwable;

/**
 * The rate limiter's store (EA-5, P-02): one small file per counter, outside the SQLite database.
 *
 * Production keeps the app, its sessions, cache and queue in one SQLite file, which has one write lock. The database
 * cache store increments a counter inside a write transaction, so every throttled request (a live-presentation follower
 * polls each second, two counters per poll) queued for the same lock as people saving their decks. Files on the local
 * disk have no such shared lock: each counter is locked on its own, with flock, for the microseconds of one update.
 *
 * Laravel's FileStore::increment() reads and then writes without a lock, so two requests at once could both count
 * from the same value and one hit would be lost. Here the read and the write happen under one exclusive lock.
 *
 * Expired counters are deleted now and then by the request that creates a counter (1 in `prune_lottery`), at most
 * `prune_max` files per sweep, so the folder does not grow without a scheduled job (the shared host runs only
 * essential cron).
 */
class LimiterFileStore extends FileStore
{
    /** @var array{0: int, 1: int} */
    private array $lottery = [1, 500];

    private int $pruneMax = 2000;

    /** @param  array{0: int, 1: int}  $lottery */
    public function setPruning(array $lottery, int $max): static
    {
        $this->lottery = $lottery;
        $this->pruneMax = $max;

        return $this;
    }

    public function add($key, $value, $seconds)
    {
        $added = parent::add($key, $value, $seconds);

        if ($added && random_int(1, max(1, $this->lottery[1])) <= $this->lottery[0]) {
            $this->pruneExpired();
        }

        return $added;
    }

    public function increment($key, $value = 1)
    {
        $this->ensureCacheDirectoryExists($path = $this->path($key));

        $file = new LockableFile($path, 'c+');
        try {
            $file->getExclusiveLock(true);
            $raw = (string) $file->read();

            $expire = strlen($raw) >= 10 ? (int) substr($raw, 0, 10) : 0;
            $current = 0;
            if ($expire !== 0 && $this->currentTime() < $expire) {
                $data = @unserialize(substr($raw, 10), ['allowed_classes' => false]);
                $current = is_numeric($data) ? (int) $data : 0;
            } else {
                // Missing or expired: count from zero, kept until it is replaced (FileStore's own behaviour).
                $expire = 9999999999;
            }

            $new = $current + $value;
            $file->truncate()->write(str_pad((string) $expire, 10, '0', STR_PAD_LEFT).serialize($new));
        } finally {
            $file->close();
        }

        $this->ensurePermissionsAreCorrect($path);

        return $new;
    }

    /** Deletes expired counter files; returns how many. */
    public function pruneExpired(): int
    {
        $directory = $this->getDirectory();
        if (! is_dir($directory)) {
            return 0;
        }

        $now = $this->currentTime();
        $deleted = 0;
        $seen = 0;
        try {
            $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS));
            foreach ($files as $file) {
                if (++$seen > $this->pruneMax * 5 || $deleted >= $this->pruneMax) {
                    break;
                }
                if (! $file->isFile() || str_starts_with($file->getFilename(), '.')) {
                    continue;
                }
                $head = @file_get_contents($file->getPathname(), false, null, 0, 10);
                if (is_string($head) && strlen($head) === 10 && ctype_digit($head) && (int) $head <= $now) {
                    @unlink($file->getPathname());
                    $deleted++;
                }
            }
        } catch (Throwable) {
            // A sweep is housekeeping: another request deleting the same files at once is not an error.
        }

        return $deleted;
    }
}
