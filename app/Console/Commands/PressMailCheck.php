<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;

/**
 * EA-4 E-01: says which mailer and sender domain are in effect, and fails in production when mail would never leave the
 * host (the log or array mailer) or would go out from an example.com address. `--strict` (EA-8 R2-06) applies the
 * production rules whatever APP_ENV says: the live host is recorded with APP_ENV=local, so the deploy decides. Read only: it sends nothing and prints no
 * credentials, only the mailer name and the sender's domain.
 */
class PressMailCheck extends Command
{
    protected $signature = 'press:mail-check {--strict : Apply the production rules whatever APP_ENV says}';

    protected $description = 'Report the effective mailer and sender domain; fail in production if mail cannot be delivered.';

    /** Mailers that never deliver anything. */
    private const UNDELIVERED = ['log', 'array'];

    public function handle(): int
    {
        $mailer = (string) config('mail.default');
        $transport = (string) config("mail.mailers.{$mailer}.transport", $mailer);
        $address = (string) config('mail.from.address');
        $domain = mb_strtolower(str_contains($address, '@') ? substr($address, (int) strrpos($address, '@') + 1) : '');
        $name = (string) config('mail.from.name');
        $production = app()->environment('production') || (bool) $this->option('strict');

        $this->line('Environment: '.app()->environment().($this->option('strict') ? ' (strict: production rules)' : ''));
        $this->line("Mailer: {$mailer} (transport {$transport})");
        $this->line('Sender domain: '.($domain !== '' ? $domain : '(none)'));
        $this->line("Sender name: {$name}");

        $problems = [];
        if (in_array($mailer, self::UNDELIVERED, true) || in_array($transport, self::UNDELIVERED, true)) {
            $problems[] = "the {$mailer} mailer delivers nothing: set MAIL_MAILER=smtp and the MAIL_HOST/PORT/USERNAME/PASSWORD settings";
        }
        if ($domain === '' || $domain === 'example.com' || str_ends_with($domain, '.example.com')) {
            $problems[] = 'the sender address is not a real one: set MAIL_FROM_ADDRESS=no-reply@infodot.co.za';
        }

        if ($problems === []) {
            $this->info('Mail settings look deliverable.');

            return self::SUCCESS;
        }

        foreach ($problems as $problem) {
            $production ? $this->error('Problem: '.$problem.'.') : $this->warn('Note: '.$problem.'.');
        }

        return $production ? self::FAILURE : self::SUCCESS;
    }
}
