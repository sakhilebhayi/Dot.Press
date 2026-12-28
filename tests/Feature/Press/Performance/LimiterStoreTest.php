<?php

namespace Tests\Feature\Press\Performance;

use App\Models\Deck;
use App\Models\PresentSession;
use App\Models\Project;
use App\Models\Slide;
use App\Models\User;
use App\Support\Cache\LimiterFileStore;
use Illuminate\Cache\RateLimiter;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use ReflectionProperty;
use Symfony\Component\Process\Process;
use Tests\Support\KnowsTheDatabase;
use Tests\TestCase;

/**
 * EA-5, P-02: a live-presentation follower polls once a second. Counting those polls must not write to the SQLite
 * file the whole app shares (one write lock), so the rate limiter counts in its own file store.
 */
class LimiterStoreTest extends TestCase
{
    use KnowsTheDatabase;
    use RefreshDatabase;

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().'/press-limiter-test-'.Str::random(8);
        config(['cache.stores.limiter.path' => $this->dir]);
    }

    protected function tearDown(): void
    {
        (new Filesystem)->deleteDirectory($this->dir);
        parent::tearDown();
    }

    /** Points the app's rate limiter (with the named limits already registered on it) at a store. */
    private function limitIn(string $store): void
    {
        $limiter = app(RateLimiter::class);
        (new ReflectionProperty($limiter, 'cache'))->setValue($limiter, Cache::store($store));
    }

    private function liveSession(): PresentSession
    {
        $owner = User::factory()->withPersonalTeam()->create();
        $project = Project::create(['user_id' => $owner->id, 'team_id' => $owner->currentTeam->id, 'name' => 'P', 'slug' => 'p']);
        $deck = Deck::create(['project_id' => $project->id, 'user_id' => $owner->id, 'title' => 'D', 'sort_order' => 0]);
        Slide::create(['deck_id' => $deck->id, 'title' => 'One', 'sort_order' => 0, 'els' => []]);

        return PresentSession::create([
            'deck_id' => $deck->id, 'user_id' => $owner->id, 'token' => Str::random(40), 'slide_index' => 0, 'step' => 0,
            'state' => ['rev' => 1, 'cover' => null, 'remote_key' => Str::random(32)], 'command' => ['queue' => []], 'last_seen' => now(),
        ]);
    }

    /** @return list<string> */
    private function writesDuring(callable $fn): array
    {
        $writes = [];
        Event::listen(QueryExecuted::class, function (QueryExecuted $q) use (&$writes): void {
            if (preg_match('/^\s*(insert|update|delete|replace)\b/i', $q->sql) === 1) {
                $writes[] = self::plainSql($q->sql);
            }
        });
        $fn();

        return $writes;
    }

    public function test_the_limiter_store_is_the_locked_file_store(): void
    {
        $this->assertInstanceOf(LimiterFileStore::class, Cache::store('limiter')->getStore());
        $this->assertSame('limiter-file', config('cache.stores.limiter.driver'));
    }

    public function test_a_follower_poll_writes_nothing_to_the_database_and_is_still_counted(): void
    {
        $session = $this->liveSession();
        $this->limitIn('limiter');

        $writes = $this->writesDuring(function () use ($session): void {
            for ($i = 0; $i < 3; $i++) {
                $this->getJson('/live/'.$session->token.'/state')->assertOk();
            }
        });

        $this->assertSame([], $writes);
        // Both limits of present-state counted all three polls, in files.
        $limiter = app(RateLimiter::class);
        $this->assertSame(3, $limiter->attempts(md5('present-state'.'state|'.$session->token)));
        $this->assertNotEmpty((new Filesystem)->allFiles($this->dir));
    }

    public function test_the_database_store_did_write_on_every_poll(): void
    {
        // The behaviour P-02 removes, kept as a check that the test above can see a write when there is one.
        $session = $this->liveSession();
        $this->limitIn('database');

        $writes = $this->writesDuring(fn () => $this->getJson('/live/'.$session->token.'/state')->assertOk());

        $this->assertNotEmpty(array_filter($writes, fn ($sql) => str_contains($sql, '"cache"')));
    }

    public function test_the_limit_still_applies(): void
    {
        $this->limitIn('limiter');
        $limiter = app(RateLimiter::class);
        for ($i = 0; $i < 3; $i++) {
            $limiter->hit('k', 60);
        }

        $this->assertTrue($limiter->tooManyAttempts('k', 3));
        $this->assertFalse($limiter->tooManyAttempts('k', 4));
        $this->assertGreaterThan(0, $limiter->availableIn('k'));
        $limiter->clear('k');
        $this->assertSame(0, $limiter->attempts('k'));
    }

    public function test_increments_from_parallel_processes_are_not_lost(): void
    {
        $script = sys_get_temp_dir().'/press-limiter-'.Str::random(6).'.php';
        file_put_contents($script, '<?php require '.var_export(base_path('vendor/autoload.php'), true).';'
            .'$s = new App\Support\Cache\LimiterFileStore(new Illuminate\Filesystem\Filesystem, $argv[1]);'
            .'for ($i = 0; $i < 200; $i++) { $s->increment("n"); }');
        $store = new LimiterFileStore(new Filesystem, $this->dir);
        $store->put('n', 0, 600);

        $procs = [];
        for ($p = 0; $p < 4; $p++) {
            $procs[] = $proc = new Process([PHP_BINARY, $script, $this->dir]);
            $proc->start();
        }
        foreach ($procs as $proc) {
            $proc->wait();
            $this->assertTrue($proc->isSuccessful(), $proc->getErrorOutput());
        }
        @unlink($script);

        $this->assertSame(800, (int) $store->get('n'));
    }

    public function test_expired_counters_are_pruned_and_live_ones_kept(): void
    {
        $store = new LimiterFileStore(new Filesystem, $this->dir);
        $store->put('old', 5, 1);
        $store->put('live', 5, 600);
        $this->travel(5)->seconds();

        $this->assertSame(1, $store->pruneExpired());
        $this->assertFileDoesNotExist($store->path('old'));
        $this->assertFileExists($store->path('live'));
    }
}
