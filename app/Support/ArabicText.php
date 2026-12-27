<?php

namespace App\Support;

/**
 * Arabic and Kurdish letters for the PDF engine, which draws every letter on its own from left to
 * right. Each letter becomes the shape it has at that place in the word, and the letters of a
 * right-to-left part are put in the order they are seen.
 *
 * A long text that wraps in the PDF has its lines in the wrong order, so this is for names,
 * addresses and short descriptions.
 */
class ArabicText
{
    private const LETTERS = '\x{0621}-\x{064A}\x{0671}-\x{06D3}\x{06D5}';

    /**
     * The shapes of each letter: alone, at the end, at the start and in the middle of a word. A
     * letter with two shapes never joins the letter after it.
     */
    private const SHAPES = [
        0x0621 => [0xFE80],
        0x0622 => [0xFE81, 0xFE82],
        0x0623 => [0xFE83, 0xFE84],
        0x0624 => [0xFE85, 0xFE86],
        0x0625 => [0xFE87, 0xFE88],
        0x0626 => [0xFE89, 0xFE8A, 0xFE8B, 0xFE8C],
        0x0627 => [0xFE8D, 0xFE8E],
        0x0628 => [0xFE8F, 0xFE90, 0xFE91, 0xFE92],
        0x0629 => [0xFE93, 0xFE94],
        0x062A => [0xFE95, 0xFE96, 0xFE97, 0xFE98],
        0x062B => [0xFE99, 0xFE9A, 0xFE9B, 0xFE9C],
        0x062C => [0xFE9D, 0xFE9E, 0xFE9F, 0xFEA0],
        0x062D => [0xFEA1, 0xFEA2, 0xFEA3, 0xFEA4],
        0x062E => [0xFEA5, 0xFEA6, 0xFEA7, 0xFEA8],
        0x062F => [0xFEA9, 0xFEAA],
        0x0630 => [0xFEAB, 0xFEAC],
        0x0631 => [0xFEAD, 0xFEAE],
        0x0632 => [0xFEAF, 0xFEB0],
        0x0633 => [0xFEB1, 0xFEB2, 0xFEB3, 0xFEB4],
        0x0634 => [0xFEB5, 0xFEB6, 0xFEB7, 0xFEB8],
        0x0635 => [0xFEB9, 0xFEBA, 0xFEBB, 0xFEBC],
        0x0636 => [0xFEBD, 0xFEBE, 0xFEBF, 0xFEC0],
        0x0637 => [0xFEC1, 0xFEC2, 0xFEC3, 0xFEC4],
        0x0638 => [0xFEC5, 0xFEC6, 0xFEC7, 0xFEC8],
        0x0639 => [0xFEC9, 0xFECA, 0xFECB, 0xFECC],
        0x063A => [0xFECD, 0xFECE, 0xFECF, 0xFED0],
        0x0640 => [0x0640, 0x0640, 0x0640, 0x0640],
        0x0641 => [0xFED1, 0xFED2, 0xFED3, 0xFED4],
        0x0642 => [0xFED5, 0xFED6, 0xFED7, 0xFED8],
        0x0643 => [0xFED9, 0xFEDA, 0xFEDB, 0xFEDC],
        0x0644 => [0xFEDD, 0xFEDE, 0xFEDF, 0xFEE0],
        0x0645 => [0xFEE1, 0xFEE2, 0xFEE3, 0xFEE4],
        0x0646 => [0xFEE5, 0xFEE6, 0xFEE7, 0xFEE8],
        0x0647 => [0xFEE9, 0xFEEA, 0xFEEB, 0xFEEC],
        0x0648 => [0xFEED, 0xFEEE],
        0x0649 => [0xFEEF, 0xFEF0],
        0x064A => [0xFEF1, 0xFEF2, 0xFEF3, 0xFEF4],
        0x067E => [0xFB56, 0xFB57, 0xFB58, 0xFB59],
        0x0686 => [0xFB7A, 0xFB7B, 0xFB7C, 0xFB7D],
        0x0695 => [0x0695, 0xFEAE],
        0x0698 => [0xFB8A, 0xFB8B],
        0x06A4 => [0xFB6A, 0xFB6B, 0xFB6C, 0xFB6D],
        0x06A9 => [0xFB8E, 0xFB8F, 0xFB90, 0xFB91],
        0x06AF => [0xFB92, 0xFB93, 0xFB94, 0xFB95],
        0x06B5 => [0x06B5, 0xFEDE, 0xFEDF, 0xFEE0],
        0x06BE => [0xFBAA, 0xFBAB, 0xFBAC, 0xFBAD],
        0x06C6 => [0xFBD9, 0xFBDA],
        0x06CC => [0xFBFC, 0xFBFD, 0xFBFE, 0xFBFF],
        0x06CE => [0x06CE, 0xFBFD, 0xFBFE, 0xFBFF],
        0x06D5 => [0xFEE9, 0xFEEA],
    ];

    /**
     * Kurdish letters whose joined shapes are not in Unicode: the mark that goes with the shape of
     * the plain letter (a small v above, or below for the heavy r).
     */
    private const MARKS = [0x0695 => 0x032C, 0x06B5 => 0x030C, 0x06CE => 0x030C];

    /**
     * Lam and a following alef are drawn as one letter: alone and at the end of a word.
     */
    private const LAM_ALEF = [
        0x0622 => [0xFEF5, 0xFEF6],
        0x0623 => [0xFEF7, 0xFEF8],
        0x0625 => [0xFEF9, 0xFEFA],
        0x0627 => [0xFEFB, 0xFEFC],
    ];

    private const MIRRORED = ['(' => ')', ')' => '(', '[' => ']', ']' => '[', '{' => '}', '}' => '{', '«' => '»', '»' => '«'];

    /**
     * The texts of an HTML page, ready for the PDF engine. Tags and styles stay as they are.
     */
    public static function inHtml(string $html): string
    {
        return (string) preg_replace_callback(
            '~<style\b.*?</style>|<[^>]*>|[^<]+~su',
            fn (array $part): string => $part[0][0] === '<' ? $part[0] : self::visual($part[0]),
            $html,
        );
    }

    /**
     * Each right-to-left part of a text as it is seen: from its first to its last Arabic letter, with
     * a number after it and the brackets around it.
     */
    public static function visual(string $text): string
    {
        $letter = '['.self::LETTERS.']';

        // Vowel marks are left out: the engine cannot put them on their letter.
        if (preg_match("/{$letter}/u", $text) !== 1) {
            return $text;
        }

        $text = (string) preg_replace('/[\x{064B}-\x{065F}\x{0670}]/u', '', $text);

        // No line break, letter of another script or HTML entity is inside a part.
        return (string) preg_replace_callback(
            "/[(\\[{«]*(?:{$letter}(?:[^\\p{L}&;<>\\r\\n]|{$letter})*)?{$letter}(?: *\\p{Nd}+(?:[.,:\\/-]\\p{Nd}+)*)?[)\\]}»]*/u",
            fn (array $part): string => self::reverse($part[0]),
            $text,
        );
    }

    private static function reverse(string $part): string
    {
        // Numbers read from left to right, also inside right-to-left text.
        preg_match_all('/\p{Nd}+(?:[.,:\/-]\p{Nd}+)*|['.self::LETTERS.']+|./u', $part, $pieces);

        return implode('', array_map(
            fn (string $piece): string => match (true) {
                preg_match('/^['.self::LETTERS.']/u', $piece) === 1 => self::word($piece),
                // It only ends the joining and has no shape of its own.
                $piece === "\u{200C}" => '',
                default => self::MIRRORED[$piece] ?? $piece,
            },
            array_reverse($pieces[0]),
        ));
    }

    /**
     * One word: every letter in the shape for its place, last letter first.
     */
    private static function word(string $word): string
    {
        $letters = array_map(mb_ord(...), mb_str_split($word));
        $count = count($letters);
        $seen = [];
        $joined = false;

        for ($i = 0; $i < $count; $i++) {
            $letter = $letters[$i];
            $shapes = self::SHAPES[$letter] ?? [$letter];
            $next = $letters[$i + 1] ?? null;

            if ($letter === 0x0644 && isset(self::LAM_ALEF[$next])) {
                array_unshift($seen, mb_chr(self::LAM_ALEF[$next][(int) $joined]));
                $joined = false;
                $i++;

                continue;
            }

            // A letter with one shape joins on neither side.
            $joins = count($shapes) === 4 && $next !== null && count(self::SHAPES[$next] ?? [$next]) > 1;
            $before = $joined && count($shapes) > 1;
            $place = ($joins ? 2 : 0) + ($before ? 1 : 0);
            $mark = $place > 0 && isset(self::MARKS[$letter]) ? mb_chr(self::MARKS[$letter]) : '';

            array_unshift($seen, mb_chr($shapes[$place]).$mark);
            $joined = $joins;
        }

        return implode('', $seen);
    }
}
