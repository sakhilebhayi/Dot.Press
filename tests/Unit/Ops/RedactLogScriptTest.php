<?php

namespace Tests\Unit\Ops;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/**
 * EA-2 / O-04: server-logs.yml prints this script's output into the Actions log of a public repository, so nothing
 * personal or secret in the log may survive it.
 */
class RedactLogScriptTest extends TestCase
{
    private function redact(string $log, string ...$args): string
    {
        $root = dirname(__DIR__, 3);
        $process = new Process([PHP_BINARY, $root.'/scripts/ops/redact-log.php', $log, ...$args]);
        $process->mustRun();

        return $process->getOutput();
    }

    public function test_personal_data_secrets_stack_traces_and_context_never_survive(): void
    {
        $out = $this->redact(dirname(__DIR__, 2).'/Fixtures/ops/laravel-sample.log');

        foreach ([
            'jane.doe@example.com', 'jane.doe%40example.com', 'Jane Doe', // e-mail addresses and a name inside SQL
            '203.0.113.45', '198.51.100.7', '2001:db8:85a3::8a2e:370:7334', // IPv4 and IPv6
            'signature=', '9f86d081884c7d659a2feaa0c55ad015', // the query string of a signed URL
            'deadbeefdeadbeefdeadbeefdeadbeefdeadbeef', 'aGVsbG8gd29ybGQgdGhpcyBpcyBhIHNlY3JldA0xMjM0', // tokens
            '0821234567', // a phone number
            '[stacktrace]', '#0 ', 'SecretStackFrameController', 'SocketStream.php', 'acct123', // stack traces, paths
            'PRIVATE-CONTEXT-MARKER', '"userId"', // the context JSON
            'Scheduler heartbeat', 'Slow request', // INFO and WARNING bodies are only counted
        ] as $secret) {
            $this->assertStringNotContainsString($secret, $out, "leaked: {$secret}");
        }

        $this->assertStringContainsString('CRITICAL=1 ERROR=3 INFO=1 WARNING=1', $out);
        $this->assertStringContainsString('ERROR Symfony\Component\Mailer\Exception\TransportException: Mail to [email] failed for https://pres.example.test/reset-password/abc?[query]', $out);
        $this->assertStringContainsString('ERROR RuntimeException: Token check failed for Bearer [token] from [ip] phone [number]', $out);
        $this->assertStringContainsString('CRITICAL Payload [token] rejected', $out);
        $this->assertStringContainsString('(Connection: sqlite, SQL: [sql])', $out);
    }

    public function test_lines_are_capped_and_only_the_newest_entries_are_listed(): void
    {
        $log = tempnam(sys_get_temp_dir(), 'redact-');
        $lines = '';
        for ($i = 1; $i <= 30; $i++) {
            $lines .= sprintf("[2026-11-30 09:%02d:00] production.ERROR: Failure number %02d %s\n", $i, $i, str_repeat('word ', 100));
        }
        $lines .= "[2026-11-30 09:59:00] production.ERROR: Clock 10:00:00 is fine [] []\n";
        file_put_contents($log, $lines);

        try {
            $out = $this->redact($log, '--entries=5');
        } finally {
            @unlink($log);
        }

        $entries = array_values(array_filter(explode("\n", $out), fn ($l) => str_starts_with($l, '[2026')));
        $this->assertCount(5, $entries);
        $this->assertStringContainsString('Failure number 27', $entries[0]);
        $this->assertStringContainsString('Clock 10:00:00 is fine', $entries[4]);
        foreach ($entries as $line) {
            $this->assertLessThanOrEqual(260, mb_strlen($line));
        }
    }

    public function test_a_missing_file_prints_a_note_and_succeeds(): void
    {
        $this->assertStringContainsString('No readable log file', $this->redact('/nonexistent/laravel.log'));
    }
}
