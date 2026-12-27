<?php

namespace App\Tickets;

/**
 * The text a client wrote in an email, without the older messages their email app adds below it.
 *
 * Only quoted parts at the end are cut. When nothing would be left, for example because the client
 * wrote below the quote, the whole text is kept: too much text is better than a lost answer.
 */
class ReplyText
{
    private const MAX_HTML = 2_000_000;

    private const MAX_TEXT = 500_000;

    /**
     * The line at the top of every ticket email. Everything from it on is the old message. Only the
     * signs around the words matter, so it works in every language.
     */
    public static function marker(): string
    {
        return '##- '.__('Write your reply above this line').' -##';
    }

    public static function from(?string $text, ?string $html): string
    {
        $text = self::normalize((string) $text);

        if ($text === '' && filled($html)) {
            $text = self::normalize(self::htmlToText((string) $html));
        }

        $reply = self::withoutQuote($text);

        return $reply !== '' ? $reply : self::withoutMarks($text);
    }

    private static function withoutQuote(string $text): string
    {
        $cut = strpos($text, '##-');
        $end = $cut === false ? false : strpos($text, '-##', $cut);

        // Mail apps can break the line in two, but not by much.
        if ($cut !== false && $end !== false && $end - $cut < 400) {
            $text = substr($text, 0, $cut);
        }

        $lines = explode("\n", $text);

        // "-----Original Message-----" in any language, or Outlook's line of underscores.
        foreach ($lines as $index => $line) {
            if (preg_match('/^\s*(-{4,}\s?\S.{0,60}?-{4,}|_{20,})\s*$/u', $line) === 1) {
                $lines = array_slice($lines, 0, $index);

                break;
            }
        }

        $lines = self::dropEnd($lines, fn (string $line): bool => preg_match('/^\s*>/', $line) === 1);

        // The header lines Outlook puts above the old message: From, Sent, To, Subject.
        $headers = 0;

        for ($index = count($lines) - 1; $index >= 0 && preg_match('/^\s*\*?[\p{L} ]{2,20}\*?\s?:\*?\s*\S/u', $lines[$index]) === 1; $index--) {
            $headers++;
        }

        if ($headers >= 3 && preg_match('/@/', implode("\n", array_slice($lines, -$headers))) === 1) {
            $lines = array_slice($lines, 0, -$headers);
        } else {
            $lines = self::withoutIntroduction($lines);
        }

        return trim(implode("\n", $lines));
    }

    /**
     * Drop "On 5 May 2026 at 10:00, Support <support@example.com> wrote:", which can run over
     * several lines. It ends with a colon and names an address or a time.
     *
     * @param  list<string>  $lines
     * @return list<string>
     */
    private static function withoutIntroduction(array $lines): array
    {
        $lines = self::dropEnd($lines, fn (string $line): bool => false);

        if ($lines === [] || preg_match('/[:：]\s*$/u', $lines[count($lines) - 1]) !== 1) {
            return $lines;
        }

        $introduction = '';

        for ($count = 1; $count <= 3 && $count <= count($lines); $count++) {
            $line = trim($lines[count($lines) - $count]);

            if ($line === '') {
                break;
            }

            $introduction = $line.' '.$introduction;

            if (mb_strlen($introduction) < 300 && preg_match('/\d{4}/', $introduction) === 1 && preg_match('/@|\d{1,2}[:.]\d{2}/', $introduction) === 1) {
                return array_slice($lines, 0, -$count);
            }
        }

        return $lines;
    }

    /**
     * @param  list<string>  $lines
     * @param  callable(string): bool  $drop
     * @return list<string>
     */
    private static function dropEnd(array $lines, callable $drop): array
    {
        while ($lines !== [] && (trim(end($lines)) === '' || $drop(end($lines)))) {
            array_pop($lines);
        }

        return $lines;
    }

    private static function withoutMarks(string $text): string
    {
        return trim((string) preg_replace('/##-.{0,390}?-##/su', '', $text));
    }

    private static function htmlToText(string $html): string
    {
        $html = mb_scrub(substr($html, 0, self::MAX_HTML), 'UTF-8');
        $html = (string) preg_replace('#<(style|script|head|title)\b[^>]*>.*?</\1\s*>#is', '', $html);
        $html = (string) preg_replace('/\s+/u', ' ', $html);
        $html = (string) preg_replace('#<(br|/p|/div|/tr|/li|/h[1-6]|/blockquote|hr)\b[^>]*>#i', "\n", $html);
        $html = (string) preg_replace('#<li\b[^>]*>#i', '- ', $html);

        return html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    private static function normalize(string $text): string
    {
        $text = mb_scrub(substr($text, 0, self::MAX_TEXT), 'UTF-8');
        $text = str_replace(["\r\n", "\r", "\u{00A0}"], ["\n", "\n", ' '], $text);
        // No control characters, and none that hide text or turn it around.
        $text = (string) preg_replace('/[\x00-\x08\x0B-\x1F\x7F\x{200B}\x{2028}-\x{202E}\x{2060}-\x{2069}\x{FEFF}]/u', '', $text);
        $text = (string) preg_replace('/[ \t]+\n/', "\n", $text);

        return trim((string) preg_replace('/\n{4,}/', "\n\n\n", $text));
    }
}
