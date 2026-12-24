<?php
// SPDX-License-Identifier: MIT
// The rules of query format v1 that every implementation shares (spec/README.md): trimming, decoding, checking each kind and
// writing the normal form. Internal: use Table and Query.

declare(strict_types=1);

namespace Plaidgrid;

/** @internal */
final class Rules
{
    public const TEXT_MAX = 200;
    public const MATCH_MAX = 100;
    public const LIST_MAX = 50;
    public const PAGE_MAX = 1000000;
    public const EDIT_TEXT_MAX = 10000;
    public const SAFE_INT = 9007199254740991; // the largest whole number a browser reads from JSON without losing digits

    /** Trims only the ASCII blanks (space, tab, LF, VT, FF, CR). */
    public static function trim(string $text): string
    {
        return trim($text, " \t\n\x0B\x0C\r");
    }

    /** Characters (code points), the same count as the core. */
    public static function length(string $text): int
    {
        return mb_strlen($text, 'UTF-8');
    }

    /** One part of a query: + is a space, %XX a byte; the bytes must be valid UTF-8. Null when they are not. */
    public static function decode(string $part): ?string
    {
        $text = str_replace('+', ' ', $part);
        if (preg_match('/%(?![0-9A-Fa-f]{2})/', $text) === 1) {
            return null;
        }
        $bytes = rawurldecode($text);
        return mb_check_encoding($bytes, 'UTF-8') ? $bytes : null;
    }

    /** Everything but A-Z a-z 0-9 - . _ ~ percent-encoded with capital hex digits (RFC 3986). */
    public static function encode(string $text): string
    {
        return rawurlencode($text);
    }

    /**
     * Checks a trimmed, non-blank value for its kind and gives its normal form, or a problem.
     *
     * @param list<string>|null $allowed
     * @return array{0: ?string, 1: ?string, 2: ?string} [value, code, reason]
     */
    public static function check(string $text, string $kind, ?array $allowed, int $longest): array
    {
        switch ($kind) {
            case 'text':
                if (self::length($text) > $longest) {
                    return [null, 'too_long', 'longer than ' . $longest . ' characters'];
                }
                if ($allowed !== null && !in_array($text, $allowed, true)) {
                    return [null, 'not_allowed', 'not one of the allowed values'];
                }
                return [$text, null, null];
            case 'int':
                return preg_match('/^-?[0-9]{1,18}\z/', $text) === 1
                    ? [self::normalDecimal($text), null, null]
                    : [null, 'bad_value', 'not a whole number'];
            case 'decimal':
                return preg_match('/^-?[0-9]{1,18}(\.[0-9]{1,6})?\z/', $text) === 1
                    ? [self::normalDecimal($text), null, null]
                    : [null, 'bad_value', 'not a number like 12.50'];
            case 'date':
                return self::isDate($text) ? [$text, null, null] : [null, 'bad_value', 'not a date like 2026-11-17'];
            case 'bool':
                $word = preg_match('/^[\x00-\x7f]*\z/', $text) === 1 ? strtr($text, 'ABCDEFGHIJKLMNOPQRSTUVWXYZ', 'abcdefghijklmnopqrstuvwxyz') : $text;
                if (in_array($word, ['1', 'true', 'yes', 'on'], true)) {
                    return ['true', null, null];
                }
                if (in_array($word, ['0', 'false', 'no', 'off'], true)) {
                    return ['false', null, null];
                }
                return [null, 'bad_value', 'not true or false'];
        }
        throw new \LogicException('unknown kind ' . $kind);
    }

    /**
     * One new value for a column: its normal form (null empties the cell), or a problem.
     *
     * @param array<string, mixed> $column
     * @return array{0: ?string, 1: ?string, 2: ?string} [value, code, reason]
     */
    public static function checkEdit(array $column, mixed $input): array
    {
        $kind = $column['kind'];
        $text = '';
        if (is_string($input)) {
            if (!mb_check_encoding($input, 'UTF-8') || str_contains($input, "\0")) {
                return [null, 'bad_value', 'not valid text'];
            }
            $text = self::trim($input);
        } elseif ($input !== null) {
            if ($kind === 'bool' && is_bool($input)) {
                $text = $input ? 'true' : 'false';
            } elseif ($kind === 'int' && self::isSafeWhole($input)) {
                $text = (string) (int) $input;
            } elseif ($kind === 'decimal' && (is_int($input) || (is_float($input) && is_finite($input)))) {
                $text = is_int($input) ? (string) $input : self::floatText($input);
            } else {
                return [null, 'bad_value', 'not a ' . $kind . ' value'];
            }
        }
        if ($text === '') {
            return $column['required'] ? [null, 'required', 'cannot be empty'] : [null, null, null];
        }
        return self::check($text, $kind, $column['allowed'] ?? null, self::EDIT_TEXT_MAX);
    }

    /** A whole number that every language holds exactly. */
    public static function isSafeWhole(mixed $value): bool
    {
        return (is_int($value) || (is_float($value) && is_finite($value) && floor($value) === $value)) && $value <= self::SAFE_INT && $value >= -self::SAFE_INT;
    }

    /** A float as plain text with no exponent: 1250000.0 is 1250000, 1.0E-7 is 0.0000001. */
    public static function floatText(float $value): string
    {
        $text = var_export($value, true);
        if (stripos($text, 'e') !== false) {
            $text = rtrim(rtrim(sprintf('%.20F', $value), '0'), '.');
        }
        return str_ends_with($text, '.0') ? substr($text, 0, -2) : $text;
    }

    /** 030 is 30, 2.50 is 2.5, -0 is 0. */
    public static function normalDecimal(string $text): string
    {
        $negative = $text[0] === '-';
        $body = $negative ? substr($text, 1) : $text;
        $dot = strpos($body, '.');
        $whole = ltrim($dot === false ? $body : substr($body, 0, $dot), '0');
        $fraction = $dot === false ? '' : rtrim(substr($body, $dot + 1), '0');
        if ($whole === '') {
            $whole = '0';
        }
        $out = $fraction === '' ? $whole : $whole . '.' . $fraction;
        return $negative && $out !== '0' ? '-' . $out : $out;
    }

    public static function isDate(string $text): bool
    {
        if (preg_match('/^([0-9]{4})-([0-9]{2})-([0-9]{2})\z/', $text, $m) !== 1) {
            return false;
        }
        $year = (int) $m[1];
        return $year >= 1 && checkdate((int) $m[2], (int) $m[3], $year);
    }

    /**
     * Reads "-due,client": sortable columns, each once, at most $maxColumns. Null when it is not like that.
     *
     * @param array<string, array<string, mixed>> $columns by id
     * @return list<array{column: string, desc: bool}>|null
     */
    public static function parseSort(string $text, array $columns, int $maxColumns): ?array
    {
        $tokens = explode(',', $text);
        if (count($tokens) > $maxColumns) {
            return null;
        }
        $out = [];
        foreach ($tokens as $token) {
            $desc = $token !== '' && $token[0] === '-';
            $id = $desc ? substr($token, 1) : $token;
            if (!isset($columns[$id]) || !$columns[$id]['sortable']) {
                return null;
            }
            foreach ($out as $s) {
                if ($s['column'] === $id) {
                    return null;
                }
            }
            $out[] = ['column' => $id, 'desc' => $desc];
        }
        return $out;
    }

    /** @param list<array{column: string, desc: bool}> $sort */
    public static function sortText(array $sort): string
    {
        return implode(',', array_map(static fn (array $s): string => ($s['desc'] ? '-' : '') . $s['column'], $sort));
    }

    /** The number of pages: at least 1. */
    public static function pageCount(int $total, int $perPage): int
    {
        return max(1, intdiv($total + $perPage - 1, $perPage));
    }

    /**
     * The first page, the last page and two on each side of the current one; a gap of one page shows that page, a bigger gap shows ….
     *
     * @return list<int|string>
     */
    public static function window(int $current, int $pages): array
    {
        $shown = [1];
        for ($n = max(2, $current - 2); $n <= min($pages, $current + 2); $n++) {
            $shown[] = $n;
        }
        if ($shown[count($shown) - 1] !== $pages) {
            $shown[] = $pages;
        }
        $out = [];
        foreach ($shown as $i => $n) {
            if ($i > 0) {
                $gap = $n - $shown[$i - 1];
                if ($gap === 2) {
                    $out[] = $n - 1;
                } elseif ($gap > 2) {
                    $out[] = '…';
                }
            }
            $out[] = $n;
        }
        return $out;
    }
}
