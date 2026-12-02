<?php

namespace Tests\Feature\Press\Communication;

use Tests\TestCase;

/** EA-4 E-01: the fleet sender is the default and press:mail-check fails in production on undeliverable mail. */
class MailCheckTest extends TestCase
{
    public function test_config_falls_back_to_the_fleet_sender_never_example_or_laravel(): void
    {
        $config = $this->freshMailConfig(['MAIL_FROM_ADDRESS' => '', 'MAIL_FROM_NAME' => '']);
        $this->assertSame('no-reply@infodot.co.za', $config['from']['address']);
        $this->assertSame('Dot.Press', $config['from']['name']);

        $config = $this->freshMailConfig(['MAIL_FROM_ADDRESS' => '', 'MAIL_FROM_NAME' => 'Laravel']);
        $this->assertSame('Dot.Press', $config['from']['name']);
        $this->assertSame('Dot.Press', $config['brand']);
    }

    public function test_production_with_the_log_mailer_fails(): void
    {
        $this->app['env'] = 'production';
        config(['mail.default' => 'log', 'mail.from.address' => 'no-reply@infodot.co.za']);

        $this->artisan('press:mail-check')->expectsOutputToContain('Mailer: log')->assertExitCode(1);
    }

    public function test_production_with_an_example_sender_fails(): void
    {
        $this->app['env'] = 'production';
        config(['mail.default' => 'smtp', 'mail.from.address' => 'hello@example.com']);

        $this->artisan('press:mail-check')->expectsOutputToContain('Sender domain: example.com')->assertExitCode(1);
    }

    public function test_production_with_smtp_and_the_fleet_sender_passes(): void
    {
        $this->app['env'] = 'production';
        config(['mail.default' => 'smtp', 'mail.from.address' => 'no-reply@infodot.co.za', 'mail.mailers.smtp.password' => 'secret-value',
            'mail.mailers.smtp.username' => 'secret-user', 'mail.mailers.smtp.host' => 'mail.secret-host.test', 'mail.mailers.smtp.port' => 587]);

        $this->artisan('press:mail-check')
            ->expectsOutputToContain('Sender domain: infodot.co.za')
            ->expectsOutputToContain('host set, port 587')
            ->doesntExpectOutputToContain('secret-value')
            ->doesntExpectOutputToContain('secret-user')
            ->doesntExpectOutputToContain('secret-host')
            ->assertExitCode(0);
    }

    public function test_outside_production_it_only_warns(): void
    {
        config(['mail.default' => 'array', 'mail.from.address' => 'hello@example.com']);

        $this->artisan('press:mail-check')->assertExitCode(0);
    }

    public function test_strict_applies_the_production_rules_outside_production(): void
    {
        $this->app['env'] = 'local';
        config(['mail.default' => 'log', 'mail.from.address' => 'no-reply@infodot.co.za']);

        $this->artisan('press:mail-check --strict')
            ->expectsOutputToContain('strict: production rules')
            ->expectsOutputToContain('Problem: the log mailer delivers nothing')
            ->assertExitCode(1);

        config(['mail.default' => 'smtp', 'mail.from.address' => 'hello@example.com']);
        $this->artisan('press:mail-check --strict')->assertExitCode(1);

        config(['mail.default' => 'smtp', 'mail.from.address' => 'no-reply@infodot.co.za', 'mail.mailers.smtp.host' => 'mail.example.net', 'mail.mailers.smtp.port' => 587]);
        $this->artisan('press:mail-check --strict')->assertExitCode(0);
    }

    /** A sender and smtp settings that pass, so each R3-06 test changes one thing. */
    private function deliverable(array $overrides = []): void
    {
        $this->app['env'] = 'local';
        config(array_merge([
            'mail.default' => 'smtp',
            'mail.from.address' => 'no-reply@infodot.co.za',
            'mail.allowed_sender_domains' => ['infodot.co.za'],
            'mail.mailers.smtp.url' => null,
            'mail.mailers.smtp.host' => 'mail.example.net',
            'mail.mailers.smtp.port' => 587,
        ], $overrides));
    }

    public function test_r3_06_the_baseline_settings_pass_strictly(): void
    {
        $this->deliverable();

        $this->artisan('press:mail-check --strict')->expectsOutputToContain('look deliverable')->assertExitCode(0);
    }

    public function test_r3_06_smtp_without_a_host_or_port_fails(): void
    {
        $this->deliverable(['mail.mailers.smtp.host' => '']);
        $this->artisan('press:mail-check --strict')->expectsOutputToContain('has no SMTP host')->assertExitCode(1);

        $this->deliverable(['mail.mailers.smtp.host' => null]);
        $this->artisan('press:mail-check --strict')->expectsOutputToContain('has no SMTP host')->assertExitCode(1);

        $this->deliverable(['mail.mailers.smtp.port' => '']);
        $this->artisan('press:mail-check --strict')->expectsOutputToContain('has no SMTP port')->assertExitCode(1);

        $this->deliverable(['mail.mailers.smtp.host' => '127.0.0.1', 'mail.mailers.smtp.port' => 2525]);
        $this->artisan('press:mail-check --strict')->expectsOutputToContain('framework placeholder')->assertExitCode(1);

        // a MAIL_URL carries the server on its own
        $this->deliverable(['mail.mailers.smtp.host' => '', 'mail.mailers.smtp.url' => 'smtp://user:pass@mail.example.net:587']);
        $this->artisan('press:mail-check --strict')->doesntExpectOutputToContain('user:pass')->assertExitCode(0);
    }

    public function test_r3_06_an_unset_mail_host_no_longer_falls_back_to_a_local_placeholder(): void
    {
        $saved = getenv('MAIL_HOST');
        putenv('MAIL_HOST');
        unset($_ENV['MAIL_HOST'], $_SERVER['MAIL_HOST']);
        try {
            $config = require base_path('config/mail.php');
        } finally {
            if ($saved !== false) {
                putenv('MAIL_HOST='.$saved);
            }
        }

        $this->assertSame('', $config['mailers']['smtp']['host']);
    }

    public function test_r3_06_a_chain_with_no_deliverable_leg_fails(): void
    {
        foreach (['failover', 'roundrobin'] as $chain) {
            $this->deliverable(['mail.default' => $chain, "mail.mailers.{$chain}" => ['transport' => $chain, 'mailers' => ['log', 'array']]]);
            $this->artisan('press:mail-check --strict')->expectsOutputToContain('has no leg that can deliver')->assertExitCode(1);

            // smtp without a host followed by log: still nothing goes out
            $this->deliverable(['mail.default' => $chain, 'mail.mailers.smtp.host' => '', "mail.mailers.{$chain}" => ['transport' => $chain, 'mailers' => ['smtp', 'log']]]);
            $this->artisan('press:mail-check --strict')->expectsOutputToContain('has no leg that can deliver')->assertExitCode(1);

            // a configured smtp leg delivers; a log leg after it is only the last resort
            $this->deliverable(['mail.default' => $chain, "mail.mailers.{$chain}" => ['transport' => $chain, 'mailers' => ['smtp', 'log']]]);
            $this->artisan('press:mail-check --strict')->assertExitCode(0);

            // a chain that names itself cannot loop
            $this->deliverable(['mail.default' => $chain, "mail.mailers.{$chain}" => ['transport' => $chain, 'mailers' => [$chain]]]);
            $this->artisan('press:mail-check --strict')->assertExitCode(1);
        }
    }

    public function test_r3_06_a_sender_outside_the_allowed_domains_fails_and_a_custom_domain_can_be_allowed(): void
    {
        $this->deliverable(['mail.from.address' => 'no-reply@test.invalid']);
        $this->artisan('press:mail-check --strict')->expectsOutputToContain('not an allowed sender domain')->assertExitCode(1);

        $this->deliverable(['mail.from.address' => 'hello@infodot.co.za.evil.test']);
        $this->artisan('press:mail-check --strict')->assertExitCode(1);

        $this->deliverable(['mail.from.address' => 'no-reply@Press.Example.org', 'mail.allowed_sender_domains' => ['infodot.co.za', 'press.example.org']]);
        $this->artisan('press:mail-check --strict')->assertExitCode(0);
    }

    public function test_r3_06_the_allowed_domains_come_from_the_environment_with_the_fleet_default(): void
    {
        $this->assertSame(['infodot.co.za'], $this->freshMailConfig(['MAIL_ALLOWED_SENDER_DOMAINS' => ''])['allowed_sender_domains']);
        $this->assertSame(['infodot.co.za', 'press.example.org'], $this->freshMailConfig(['MAIL_ALLOWED_SENDER_DOMAINS' => ' InfoDot.co.za , press.example.org,'])['allowed_sender_domains']);
    }

    public function test_the_deploy_runs_the_check_strictly_and_as_a_warning(): void
    {
        $deploy = (string) file_get_contents(base_path('.github/workflows/deploy.yml'))
            ."\n".(string) file_get_contents(base_path('scripts/deploy/remote-deploy.sh'));

        $this->assertMatchesRegularExpression('/press:mail-check --strict \|\| echo "::warning::/', $deploy);
    }

    /**
     * @param  array<string, string>  $env
     * @return array<string, mixed>
     */
    private function freshMailConfig(array $env): array
    {
        $saved = [];
        foreach ($env as $key => $value) {
            $saved[$key] = [getenv($key), $_ENV[$key] ?? null, $_SERVER[$key] ?? null];
            putenv("{$key}={$value}");
            $_ENV[$key] = $value;
            $_SERVER[$key] = $value;
        }
        try {
            return require base_path('config/mail.php');
        } finally {
            foreach ($saved as $key => [$process, $env, $server]) {
                $process === false ? putenv($key) : putenv("{$key}={$process}");
                if ($env === null) {
                    unset($_ENV[$key]);
                } else {
                    $_ENV[$key] = $env;
                }
                if ($server === null) {
                    unset($_SERVER[$key]);
                } else {
                    $_SERVER[$key] = $server;
                }
            }
        }
    }
}
