<?php

namespace Aurora\Reference\Basic;

defined('ABSPATH') || exit;

/** Unicode 16 detection keys. Original text and source coordinates always remain in UTF-8 bytes. */
final class UnicodeText
{
    private static function data(): array
    {
        static $data;
        return $data ??= json_decode(file_get_contents(dirname(__DIR__) . '/resources/unicode-16.json'),
            true, 4, JSON_THROW_ON_ERROR);
    }

    public static function fold(string $text): string
    {
        return preg_match('/[\x80-\xff]/', $text) ? strtr(strtolower($text), self::data()[3]) : strtolower($text);
    }

    public static function nfkc(string $text): string
    {
        return self::normalize($text, 0);
    }

    public static function nfc(string $text): string
    {
        return self::normalize($text, 4);
    }

    /** PCRE character classes using the same Unicode data as the catalogue. */
    public static function headingClasses(): array
    {
        return self::data()[5];
    }

    private static function normalize(string $text, int $decomposition): string
    {
        if (!preg_match('/[\x80-\xff]/', $text)) {
            return $text;
        }
        $data = self::data();
        [, $classes, $pairs] = $data;
        $text = strtr($text, $data[$decomposition]);
        $text = preg_replace_callback('/[\x{ac00}-\x{d7a3}]/u', static function (array $match): string {
            $offset = self::ordinal($match[0]) - 0xac00;
            $trail = $offset % 28;
            return self::encode(0x1100 + intdiv($offset, 588)) . self::encode(0x1161 + intdiv($offset % 588, 28)) .
                ($trail ? self::encode(0x11a7 + $trail) : '');
        }, $text);
        $units = preg_split('//u', $text, -1, PREG_SPLIT_NO_EMPTY);
        $ordered = $marks = [];
        foreach ($units as $unit) {
            if (isset($classes[$unit])) {
                $marks[] = $unit;
                continue;
            }
            self::appendMarks($ordered, $marks, $classes);
            $ordered[] = $unit;
        }
        self::appendMarks($ordered, $marks, $classes);

        $result = [];
        $starter = null;
        $lastClass = 0;
        foreach ($ordered as $unit) {
            $class = $classes[$unit] ?? 0;
            if ($starter !== null && ($lastClass === 0 || $lastClass < $class)) {
                $first = $result[$starter];
                $merged = $pairs[$first . $unit] ?? self::hangul($first, $unit);
                if ($merged !== null) {
                    $result[$starter] = $merged;
                    continue;
                }
            }
            if ($class === 0) {
                $starter = count($result);
            }
            $result[] = $unit;
            $lastClass = $class;
        }
        return implode('', $result);
    }

    private static function appendMarks(array &$ordered, array &$marks, array $classes): void
    {
        usort($marks, static fn (string $a, string $b): int => $classes[$a] <=> $classes[$b]);
        foreach ($marks as $mark) {
            $ordered[] = $mark;
        }
        $marks = [];
    }

    private static function hangul(string $first, string $next): ?string
    {
        if (strlen($first) !== 3 || strlen($next) !== 3) {
            return null;
        }
        $a = self::ordinal($first);
        $b = self::ordinal($next);
        if ($a >= 0x1100 && $a <= 0x1112 && $b >= 0x1161 && $b <= 0x1175) {
            return self::encode(0xac00 + (($a - 0x1100) * 21 + $b - 0x1161) * 28);
        }
        if ($a >= 0xac00 && $a <= 0xd7a3 && ($a - 0xac00) % 28 === 0 && $b >= 0x11a8 && $b <= 0x11c2) {
            return self::encode($a + $b - 0x11a7);
        }
        return null;
    }

    private static function ordinal(string $triple): int
    {
        return ((ord($triple[0]) & 15) << 12) | ((ord($triple[1]) & 63) << 6) | (ord($triple[2]) & 63);
    }

    private static function encode(int $code): string
    {
        return chr(0xe0 | ($code >> 12)) . chr(0x80 | (($code >> 6) & 63)) . chr(0x80 | ($code & 63));
    }
}
