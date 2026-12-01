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
        config(['mail.default' => 'smtp', 'mail.from.address' => 'no-reply@infodot.co.za', 'mail.mailers.smtp.password' => 'secret-value']);

        $this->artisan('press:mail-check')
            ->expectsOutputToContain('Sender domain: infodot.co.za')
            ->doesntExpectOutputToContain('secret-value')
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

        config(['mail.default' => 'smtp', 'mail.from.address' => 'no-reply@infodot.co.za']);
        $this->artisan('press:mail-check --strict')->assertExitCode(0);
    }

    public function test_the_deploy_runs_the_check_strictly_and_as_a_warning(): void
    {
        $deploy = (string) file_get_contents(base_path('.github/workflows/deploy.yml'));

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
