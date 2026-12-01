<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;

/**
 * EA-4 E-01: says which mailer and sender domain are in effect, and fails in production when mail would never leave the
 * host or would go out from an address that is not ours. `--strict` (EA-8 R2-06) applies the production rules whatever
 * APP_ENV says: the live host is recorded with APP_ENV=local, so the deploy decides.
 *
 * EA-8 R3-06 closed three blind spots. It now also fails on:
 *  - an smtp mailer with no host or no port (and no MAIL_URL), or still on the framework's 127.0.0.1:2525 placeholder;
 *  - a failover or roundrobin chain with no leg that can deliver (only log/array legs, or smtp legs as above);
 *  - a sender domain outside mail.allowed_sender_domains (MAIL_ALLOWED_SENDER_DOMAINS, default infodot.co.za).
 *
 * Read only: it sends nothing and prints no credentials or server names, only mailer names, whether a host is set and
 * the sender's domain.
 */
class PressMailCheck extends Command
{
    protected $signature = 'press:mail-check {--strict : Apply the production rules whatever APP_ENV says}';

    protected $description = 'Report the effective mailer and sender domain; fail in production (or with --strict) if mail cannot be delivered.';

    /** Transports that never deliver anything. */
    private const UNDELIVERED = ['log', 'array'];

    /** Transports that are a list of other mailers. */
    private const CHAINS = ['failover', 'roundrobin'];

    public function handle(): int
    {
        $mailer = (string) config('mail.default');
        $transport = (string) config("mail.mailers.{$mailer}.transport", $mailer);
        $address = (string) config('mail.from.address');
        $domain = mb_strtolower(str_contains($address, '@') ? substr($address, (int) strrpos($address, '@') + 1) : '');
        $name = (string) config('mail.from.name');
        $allowed = array_values(array_filter(array_map('strval', (array) config('mail.allowed_sender_domains', ['infodot.co.za']))));
        $strict = (bool) $this->option('strict');
        $production = app()->environment('production') || $strict;

        $this->line('Environment: '.app()->environment().($strict ? ' (strict: production rules)' : ''));
        $this->line("Mailer: {$mailer} (transport {$transport})");
        $this->line('Sender domain: '.($domain !== '' ? $domain : '(none)'));
        $this->line("Sender name: {$name}");
        $this->line('Allowed sender domains: '.($allowed !== [] ? implode(', ', $allowed) : '(none)'));

        $problems = [];
        $why = $this->undeliverable($mailer, []);
        if ($why !== null) {
            $problems[] = $why;
        }
        if ($domain === '' || $domain === 'example.com' || str_ends_with($domain, '.example.com')) {
            $problems[] = 'the sender address is not a real one: set MAIL_FROM_ADDRESS=no-reply@infodot.co.za';
        } elseif (! in_array($domain, array_map('mb_strtolower', $allowed), true)) {
            $problems[] = "the sender domain {$domain} is not an allowed sender domain: use no-reply@infodot.co.za, or add the domain to MAIL_ALLOWED_SENDER_DOMAINS once its SPF and DKIM are in place";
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

    /**
     * Why this mailer cannot deliver, or null when it can. A chain can deliver when at least one of its legs can.
     *
     * @param  list<string>  $seen  mailers already on the path, so a chain that names itself cannot loop
     */
    private function undeliverable(string $mailer, array $seen): ?string
    {
        if (in_array($mailer, $seen, true)) {
            return "the {$mailer} mailer names itself in its own chain";
        }

        $config = config("mail.mailers.{$mailer}");
        if (! is_array($config)) {
            return "there is no {$mailer} mailer in config/mail.php";
        }

        $transport = (string) ($config['transport'] ?? $mailer);

        if (in_array($transport, self::UNDELIVERED, true)) {
            return "the {$mailer} mailer delivers nothing: set MAIL_MAILER=smtp and the MAIL_HOST/PORT/USERNAME/PASSWORD settings";
        }

        if (in_array($transport, self::CHAINS, true)) {
            $legs = array_values(array_map('strval', (array) ($config['mailers'] ?? [])));
            foreach ($legs as $leg) {
                if ($this->undeliverable($leg, [...$seen, $mailer]) === null) {
                    return null;
                }
            }

            return "the {$mailer} chain (".($legs !== [] ? implode(', ', $legs) : 'empty').') has no leg that can deliver: give it a configured smtp mailer';
        }

        if ($transport === 'smtp') {
            if (trim((string) ($config['url'] ?? '')) !== '') {
                return null;
            }
            $host = mb_strtolower(trim((string) ($config['host'] ?? '')));
            $port = trim((string) ($config['port'] ?? ''));
            $this->line("SMTP ({$mailer}): host ".($host !== '' ? 'set' : 'missing').', port '.($port !== '' ? $port : 'missing'));

            if ($host === '' || $port === '') {
                return "the {$mailer} mailer has no SMTP ".($host === '' ? 'host' : 'port').': set MAIL_HOST and MAIL_PORT (or MAIL_URL)';
            }
            if (in_array($host, ['127.0.0.1', 'localhost'], true) && $port === '2525') {
                return "the {$mailer} mailer is still on the framework placeholder (local port 2525): set MAIL_HOST and MAIL_PORT";
            }
        }

        return null;
    }
}
