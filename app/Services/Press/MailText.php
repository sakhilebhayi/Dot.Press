<?php

namespace App\Services\Press;

use Illuminate\Support\HtmlString;

/**
 * Text a member typed (names, deck titles, notes, comments) on its way into a notification mail. The mail theme renders
 * every line as Markdown, so `[text](https://...)` would become a link and `![](https://...)` a picture, inside a message
 * that carries the platform's address and credibility.
 *
 * plain() turns the text into numeric character references for every Markdown and HTML character. CommonMark treats a
 * character reference as literal text (never as syntax), so nothing the member typed can become a link, picture,
 * emphasis or tag; the HTML part shows it once-escaped, and the text part (which Laravel html_entity_decodes) shows the
 * characters as typed, with no backslashes. Because the result is already escaped, the line it goes into must reach
 * the Blade template as a line(): a plain string would be escaped a second time (`&amp;amp;`, R3-02).
 *
 * subject() keeps a line break out of a header; a subject is never Markdown or HTML, so it is not escaped.
 */
final class MailText
{
    /** The characters that carry meaning in Markdown or HTML. */
    private const SPECIAL = '/[\\\\`*_{}\[\]()#+\-.!|<>~&"\'=:]/u';

    /** A value for a line of the mail body: control characters out, every Markdown and HTML character as a reference. */
    public static function plain(?string $text, int $max = 500): string
    {
        $text = self::singleLine((string) $text);
        $text = mb_strlen($text) > $max ? mb_substr($text, 0, $max - 1).'…' : $text;

        return (string) preg_replace_callback(self::SPECIAL, fn (array $m): string => '&#'.mb_ord($m[0]).';', $text);
    }

    /**
     * A body line (or greeting, or sign-off) assembled from platform text and plain() values, marked as already escaped
     * so Blade does not escape it again. The platform text must not itself contain `&`, `<` or `>`.
     */
    public static function line(string $markdown): HtmlString
    {
        return new HtmlString($markdown);
    }

    /** A value for the subject line: one line of plain text. */
    public static function subject(?string $text): string
    {
        return self::singleLine((string) $text);
    }

    private static function singleLine(string $text): string
    {
        $text = (string) preg_replace('/[\x00-\x1F\x7F\x{2028}\x{2029}]+/u', ' ', $text);

        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }
}
