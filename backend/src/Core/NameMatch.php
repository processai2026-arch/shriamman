<?php
declare(strict_types=1);

namespace App\Core;

/**
 * Matching a name as it was said to the name in the books: Tamil script written in Latin letters, sounds Tamil writes
 * alike folded together, and a trigram score (as Postgres pg_trgm) over the result. Used for "did you mean" candidates,
 * never to pick a party without asking.
 */
final class NameMatch
{
    private const VOWELS = ['அ' => 'a', 'ஆ' => 'aa', 'இ' => 'i', 'ஈ' => 'ii', 'உ' => 'u', 'ஊ' => 'uu', 'எ' => 'e', 'ஏ' => 'ee', 'ஐ' => 'ai',
        'ஒ' => 'o', 'ஓ' => 'oo', 'ஔ' => 'au'];
    private const SIGNS = ['ா' => 'aa', 'ி' => 'i', 'ீ' => 'ii', 'ு' => 'u', 'ூ' => 'uu', 'ெ' => 'e', 'ே' => 'ee', 'ை' => 'ai', 'ொ' => 'o', 'ோ' => 'oo', 'ௌ' => 'au', '்' => ''];
    private const CONSONANTS = ['க' => 'k', 'ங' => 'ng', 'ச' => 'ch', 'ஞ' => 'nj', 'ட' => 't', 'ண' => 'n', 'த' => 'th', 'ந' => 'n', 'ப' => 'p', 'ம' => 'm',
        'ய' => 'y', 'ர' => 'r', 'ல' => 'l', 'வ' => 'v', 'ழ' => 'zh', 'ள' => 'l', 'ற' => 'r', 'ன' => 'n', 'ஜ' => 'j', 'ஷ' => 'sh', 'ஸ' => 's', 'ஹ' => 'h'];

    /** Tamil script in Latin letters; other text unchanged. */
    public static function latin(string $text): string
    {
        $out = '';
        $chars = preg_split('//u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        foreach ($chars as $i => $c) {
            if (isset(self::CONSONANTS[$c])) {
                $next = $chars[$i + 1] ?? '';
                $out .= self::CONSONANTS[$c] . (isset(self::SIGNS[$next]) ? '' : 'a');
            } elseif (isset(self::SIGNS[$c])) {
                $out .= self::SIGNS[$c];
            } else {
                $out .= self::VOWELS[$c] ?? $c;
            }
        }
        return $out;
    }

    /** A spelling-insensitive key: Latin letters, sounds Tamil writes alike folded (g/k, d/t, b/p, sh/s), no doubled letters. */
    public static function key(string $name): string
    {
        $s = mb_strtolower(self::latin($name));
        $s = preg_replace('/[^a-z0-9]+/', ' ', $s);
        $s = strtr($s, ['sh' => 's', 'zh' => 'l', 'th' => 't', 'dh' => 't', 'ph' => 'p', 'bh' => 'p', 'kh' => 'k', 'gh' => 'k', 'ch' => 's',
            'ck' => 'k', 'j' => 's', 'g' => 'k', 'd' => 't', 'b' => 'p', 'w' => 'v', 'z' => 's', 'q' => 'k', 'c' => 'k', 'x' => 'ks', 'f' => 'p', 'y' => 'i']);
        $s = preg_replace('/([a-z])\1+/', '$1', $s);
        return trim(preg_replace('/\s+/', ' ', $s));
    }

    /**
     * How alike two names sound, 0 to 1: each word said is matched to the most alike word of the name, and every word
     * must resemble one ("Nobody Buyer" is not "Action Buyer"); the score is their average.
     */
    public static function score(string $said, string $name): float
    {
        $a = array_filter(explode(' ', self::key($said)));
        $b = array_filter(explode(' ', self::key($name)));
        if (!$a || !$b) return 0.0;
        $sum = 0.0;
        foreach ($a as $word) {
            $best = 0.0;
            foreach ($b as $other) $best = max($best, self::trigrams($word, $other));
            if ($best <= 0.1) return 0.0;
            $sum += $best;
        }
        return $sum / count($a);
    }

    /**
     * How close a misheard name is to the real one, 0 to 1. Speech recognition swaps a word for one that sounds near it
     * ("Mac Impact", "மார்க் எம்டெக்ஸ்" for "Mach Impex"), which shares too few trigrams for score(). Every word said
     * must be at least half right against some word of the name; the result is their average by edit distance.
     */
    public static function misheard(string $said, string $name): float
    {
        $a = array_filter(explode(' ', self::key($said)), fn($w) => strlen($w) >= 3);
        $b = array_filter(explode(' ', self::key($name)), fn($w) => strlen($w) >= 3);
        // A name of a few letters ("SMI") is near too many others to say anything.
        if (strlen(implode('', $a)) < 5 || !$b) return 0.0;
        $sum = 0.0;
        foreach ($a as $word) {
            $best = 0.0;
            foreach ($b as $other) $best = max($best, 1 - levenshtein($word, $other) / max(strlen($word), strlen($other)));
            if ($best < 0.5) return 0.0;
            $sum += $best;
        }
        return $sum / count($a);
    }

    private static function trigrams(string $a, string $b): float
    {
        $grams = function (string $s): array {
            $set = [];
            foreach (explode(' ', $s) as $w) {
                $w = "  $w ";
                for ($i = 0; $i + 3 <= strlen($w); $i++) $set[substr($w, $i, 3)] = true;
            }
            return $set;
        };
        $x = $grams($a);
        $y = $grams($b);
        $union = count($x + $y);
        return $union ? count(array_intersect_key($x, $y)) / $union : 0.0;
    }
}
