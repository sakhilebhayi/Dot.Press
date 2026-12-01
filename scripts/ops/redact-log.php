<?php

/*
 * Redacted summary of a Laravel log, for .github/workflows/server-logs.yml (EA-2, finding O-04).
 *
 * The repository is public, so whatever a workflow prints is public for 90 days. This script prints only:
 *   - the number of entries per level in the scanned part of the log;
 *   - for the newest N ERROR/CRITICAL/ALERT/EMERGENCY entries: the timestamp, the level, the exception class and the
 *     first line of the message with e-mail addresses, IP addresses, URL query strings, bearer/hex/base64-looking
 *     tokens and runs of 6 or more digits replaced by placeholders, cut to 200 characters.
 * Never printed: stack traces, the context JSON, any line that is not an entry header.
 *
 *   php scripts/ops/redact-log.php storage/logs/laravel.log [--entries=20] [--max-bytes=20000000]
 *
 * Plain PHP with no framework, so it runs on the host even when the application cannot boot.
 */
if (PHP_SAPI !== 'cli') {
    exit(1);
}

$file = null;
$entries = 20;
$maxBytes = 20_000_000;
foreach (array_slice($argv, 1) as $arg) {
    if (str_starts_with($arg, '--entries=')) {
        $entries = max(1, min(200, (int) substr($arg, 10)));
    } elseif (str_starts_with($arg, '--max-bytes=')) {
        $maxBytes = max(1024, (int) substr($arg, 12));
    } elseif ($file === null) {
        $file = $arg;
    }
}

if ($file === null || ! is_file($file) || ! is_readable($file)) {
    fwrite(STDOUT, "No readable log file given.\n");
    exit(0);
}

/** Replaces personal data and secrets in one line of text. */
function press_redact(string $text): string
{
    // SQL with its bindings filled in (QueryException messages carry the values: names, e-mail addresses, text).
    $text = (string) preg_replace('~\bSQL: .*$~s', 'SQL: [sql])', $text);
    // URL query strings and fragments (signed links, tokens, e-mail addresses in parameters).
    $text = (string) preg_replace('~\b((?:https?|wss?)://[^\s?#"\'<>]*)[?#][^\s"\'<>]*~i', '$1?[query]', $text);
    // E-mail addresses.
    $text = (string) preg_replace('~[A-Za-z0-9._%+\-]+@[A-Za-z0-9.\-]+\.[A-Za-z]{2,}~', '[email]', $text);
    // Authorization headers.
    $text = (string) preg_replace('~\b(Bearer|Basic)\s+[^\s"\',;]{8,}~i', '$1 [token]', $text);
    // IPv6 (validated, so clock times such as 10:00:00 survive), then IPv4.
    $text = (string) preg_replace_callback('~(?<![\w:.])(?:[0-9A-Fa-f]{0,4}:){2,7}[0-9A-Fa-f]{0,4}(?:%\w+)?(?![\w:])~', static function (array $m): string {
        $candidate = preg_replace('~%\w+$~', '', $m[0]);

        return filter_var($candidate, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false ? '[ip]' : $m[0];
    }, $text);
    $text = (string) preg_replace_callback('~(?<![\d.])(?:\d{1,3}\.){3}\d{1,3}(?![\d.])~', static fn (array $m): string => filter_var($m[0], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false ? '[ip]' : $m[0], $text);
    // Long token-looking strings: 20+ characters of a base64/hex/url-safe alphabet that mix letters and digits.
    $text = (string) preg_replace_callback('~(?<![A-Za-z0-9+/=_\-])[A-Za-z0-9+/=_\-]{20,}(?![A-Za-z0-9+/=_\-])~', static function (array $m): string {
        return preg_match('~\d~', $m[0]) === 1 && preg_match('~[A-Za-z]~', $m[0]) === 1 ? '[token]' : $m[0];
    }, $text);
    // Host account names in absolute paths.
    $text = (string) preg_replace('~/home\d?/[^/\s"\']+~', '/home/[user]', $text);
    // Long digit runs (phone, account, card, ID numbers).
    $text = (string) preg_replace('~\d{6,}~', '[number]', $text);

    return $text;
}

/** One redacted summary line for an entry header, or null when the line is not one. */
function press_parse_header(string $line): ?array
{
    if (preg_match('~^\[(\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}:\d{2})(?:\.\d+)?(?:[+\-]\d{2}:?\d{2})?\]\s+[\w\-]+\.([A-Z]+):\s?(.*)$~', $line, $m) !== 1) {
        return null;
    }
    $rest = $m[3];

    $class = '';
    if (preg_match('~\[object\]\s*\(([A-Za-z0-9_\\\\]+)\(code:~', $rest, $c) === 1) {
        $class = str_replace('\\\\', '\\', $c[1]);
    }

    // The message ends where Laravel appends the context and extra arrays (" {...} []", " [] []" or " {...}").
    $message = $rest;
    foreach ([' {"', ' []', ' {}'] as $marker) {
        $at = strpos($message, $marker);
        if ($at !== false) {
            $message = substr($message, 0, $at);
        }
    }
    $message = press_redact(trim($message));
    if (mb_strlen($message) > 200) {
        $message = mb_substr($message, 0, 199).'…';
    }

    return ['time' => $m[1], 'level' => $m[2], 'class' => $class, 'message' => $message];
}

$size = (int) filesize($file);
$handle = fopen($file, 'rb');
if ($handle === false) {
    fwrite(STDOUT, "The log file could not be opened.\n");
    exit(0);
}
$partial = $size > $maxBytes;
if ($partial) {
    fseek($handle, -$maxBytes, SEEK_END);
    fgets($handle); // skip the cut line
}

$counts = [];
$recent = [];
$severe = ['ERROR', 'CRITICAL', 'ALERT', 'EMERGENCY'];
$newest = null;
while (($line = fgets($handle)) !== false) {
    $entry = press_parse_header(rtrim($line, "\r\n"));
    if ($entry === null) {
        continue;
    }
    $counts[$entry['level']] = ($counts[$entry['level']] ?? 0) + 1;
    $newest = $entry['time'];
    if (in_array($entry['level'], $severe, true)) {
        $recent[] = $entry;
        if (count($recent) > $entries) {
            array_shift($recent);
        }
    }
}
fclose($handle);

ksort($counts);
echo '== '.basename($file).': '.number_format($size).' bytes'.($partial ? ', last '.number_format($maxBytes).' bytes scanned' : '').', newest entry '.($newest ?? 'none')."\n";
echo '== Entries per level: '.($counts === [] ? 'none' : implode(' ', array_map(static fn ($l, $n) => "{$l}={$n}", array_keys($counts), $counts)))."\n";
echo '== Newest '.count($recent).' ERROR/CRITICAL/ALERT/EMERGENCY entries (redacted; no stack traces, no context):'."\n";
foreach ($recent as $e) {
    echo '['.$e['time'].'] '.$e['level'].' '.($e['class'] !== '' ? $e['class'].': ' : '').$e['message']."\n";
}
