<?php
// SPDX-License-Identifier: MIT
// A visitor's query after reading: every value checked and in its normal form, with what was left out. It gives the pieces of a
// SQL statement, the answer for the browser (response format v1) and the page numbers for a pager the page prints itself.

declare(strict_types=1);

namespace Plaidgrid;

final class Query
{
    /**
     * @param array{search: string, filters: array<string, string|list<string>>, sort: list<array{column: string, desc: bool}>|null, page: int, perPage: int} $state
     * @param list<array{param: string, code: string, reason: string}> $problems
     * @internal Made by Table::read().
     */
    public function __construct(
        public readonly Table $table,
        private readonly array $state,
        private readonly array $problems,
    ) {
    }

    /** The search text, '' when none. */
    public function search(): string
    {
        return $this->state['search'];
    }

    /** @return array<string, string|list<string>> the filters that hold a value, by name; an in filter is a list */
    public function filters(): array
    {
        return $this->state['filters'];
    }

    /** @return string|list<string>|null */
    public function filter(string $name): string|array|null
    {
        return $this->state['filters'][$name] ?? null;
    }

    /** @return list<array{column: string, desc: bool}> the sort in use, the default one when none was asked, without the row id */
    public function sort(): array
    {
        return $this->state['sort'] ?? $this->table->defaultSort;
    }

    public function page(): int
    {
        return $this->state['page'];
    }

    public function perPage(): int
    {
        return $this->state['perPage'];
    }

    /** @return list<array{param: string, code: string, reason: string}> what was left out, in reading order */
    public function problems(): array
    {
        return $this->problems;
    }

    /** The same query on another page, keeping what was left out. For a page past the end once the total is known. */
    public function withPage(int $page): self
    {
        if ($page < 1 || $page > Rules::PAGE_MAX) {
            throw new \InvalidArgumentException('page must be from 1 to ' . Rules::PAGE_MAX);
        }
        $state = $this->state;
        $state['page'] = $page;
        return new self($this->table, $state, $this->problems);
    }

    /**
     * The query in its normal form, the same text the core's toQuery() writes: search, the filters in definition order, sort,
     * page and per_page, with defaults left out.
     */
    public function toQuery(): string
    {
        $table = $this->table;
        $parts = [];
        if ($table->search !== null && $this->state['search'] !== '') {
            $parts[] = Rules::encode($table->search['name']) . '=' . Rules::encode($this->state['search']);
        }
        foreach ($table->filters as $filter) {
            $value = $this->state['filters'][$filter['name']] ?? null;
            if ($value === null || $value === []) {
                continue;
            }
            $name = Rules::encode($filter['name']);
            if (is_array($value)) {
                $hasComma = false;
                foreach ($value as $v) {
                    $hasComma = $hasComma || str_contains($v, ',');
                }
                if ($hasComma) {
                    // Repeated, so no item is split; a single item gets a blank second parameter, which reading drops.
                    foreach (count($value) > 1 ? $value : [$value[0], ''] as $v) {
                        $parts[] = $name . '=' . Rules::encode($v);
                    }
                } else {
                    $parts[] = $name . '=' . implode(',', array_map([Rules::class, 'encode'], $value));
                }
            } else {
                $parts[] = $name . '=' . Rules::encode($value);
            }
        }
        if ($this->state['sort'] !== null && Rules::sortText($this->state['sort']) !== Rules::sortText($table->defaultSort)) {
            $parts[] = 'sort=' . Rules::sortText($this->state['sort']);
        }
        if ($this->state['page'] !== 1) {
            $parts[] = 'page=' . $this->state['page'];
        }
        if ($this->state['perPage'] !== $table->pageSize) {
            $parts[] = 'per_page=' . $this->state['perPage'];
        }
        return implode('&', $parts);
    }

    /**
     * The pieces of a SQL statement for PDO: where(), values(), orderBy(), limit(), offset().
     *
     * @param string $dialect mysql, pgsql or sqlite, as PDO names its drivers ('postgres' and 'postgresql' also work)
     */
    public function sql(string $dialect): Sql
    {
        return Sql::build($this, $dialect);
    }

    /**
     * The answer for the browser, response format v1. Row values are put in the form the core reads: decimals as text,
     * dates as YYYY-MM-DD, yes/no as true and false.
     *
     * @param iterable<array<string, mixed>|object> $rows
     * @return array{v: int, rows: list<array<string, mixed>>, total: int, page: int, perPage: int, ignored: list<array{param: string, code: string, reason: string}>}
     */
    public function respond(iterable $rows, int|string $total): array
    {
        $count = self::count($total);
        $columns = $this->table->columns();
        $out = [];
        foreach ($rows as $row) {
            $row = is_object($row) ? get_object_vars($row) : $row;
            if (!is_array($row)) {
                throw new \InvalidArgumentException('each row must be an array or an object');
            }
            $clean = [];
            foreach ($row as $key => $value) {
                $key = (string) $key;
                $clean[$key] = isset($columns[$key]) ? self::cell($columns[$key]['kind'], $value) : $value;
            }
            $out[] = $clean;
        }
        return [
            'v' => 1,
            'rows' => $out,
            'total' => $count,
            'page' => $this->state['page'],
            'perPage' => $this->state['perPage'],
            'ignored' => $this->problems,
        ];
    }

    /**
     * The page numbers for a pager the page prints itself, the same window the web table shows. A page past the end is moved
     * to the last page.
     *
     * @return array{page: int, pages: int, perPage: int, total: int, from: int, to: int, window: list<int|string>}
     */
    public function pagination(int|string $total): array
    {
        $count = self::count($total);
        $perPage = $this->state['perPage'];
        $pages = Rules::pageCount($count, $perPage);
        $page = min($this->state['page'], $pages);
        return [
            'page' => $page,
            'pages' => $pages,
            'perPage' => $perPage,
            'total' => $count,
            'from' => $count === 0 ? 0 : ($page - 1) * $perPage + 1,
            'to' => $count === 0 ? 0 : min($count, $page * $perPage),
            'window' => Rules::window($page, $pages),
        ];
    }

    /**
     * The attributes that let the web table's enhance() take over a table this page printed while the server keeps the paging:
     * where the JSON is ($src), how many rows match, and the printed page's query (moved to the last page past the end, as
     * pagination() does). Escaped for HTML, ready to print inside the <table> tag.
     */
    public function enhanceAttributes(int|string $total, string $src): string
    {
        $pager = $this->pagination($total);
        $e = static fn (string $text): string => htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        return 'data-pg-src="' . $e($src) . '" data-pg-total="' . $pager['total'] . '" data-pg-query="'
            . $e($this->withPage($pager['page'])->toQuery()) . '"';
    }

    private static function count(int|string $total): int
    {
        if (is_string($total)) {
            if (preg_match('/^[0-9]{1,18}\z/', $total) !== 1) {
                throw new \InvalidArgumentException('total must be a whole number of rows from 0');
            }
            $total = (int) $total;
        }
        if ($total < 0) {
            throw new \InvalidArgumentException('total must be a whole number of rows from 0');
        }
        return $total;
    }

    private const SAFE_INT = 9007199254740991; // the largest whole number a browser reads from JSON without losing digits

    private static function cell(string $kind, mixed $value): mixed
    {
        if ($value === null) {
            return null;
        }
        switch ($kind) {
            case 'int':
                if (is_string($value) && preg_match('/^-?[0-9]{1,18}\z/', $value) === 1) {
                    $value = (int) $value;
                }
                if (is_int($value) && ($value > self::SAFE_INT || $value < -self::SAFE_INT)) {
                    return (string) $value;
                }
                return $value;
            case 'decimal':
                if (is_int($value)) {
                    return (string) $value;
                }
                if (is_float($value)) {
                    return is_finite($value) ? self::floatText($value) : null;
                }
                return is_string($value) ? $value : $value;
            case 'bool':
                if (is_bool($value)) {
                    return $value;
                }
                if (is_int($value)) {
                    return $value === 1 ? true : ($value === 0 ? false : $value);
                }
                if (is_string($value)) {
                    $word = strtolower(Rules::trim($value));
                    if (in_array($word, ['1', 't', 'true', 'yes', 'on'], true)) {
                        return true;
                    }
                    if (in_array($word, ['0', 'f', 'false', 'no', 'off'], true)) {
                        return false;
                    }
                }
                return $value;
            case 'date':
                if ($value instanceof \DateTimeInterface) {
                    return $value->format('Y-m-d');
                }
                if (is_string($value) && preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}/', $value) === 1) {
                    return substr($value, 0, 10);
                }
                return $value;
            default:
                return $value;
        }
    }

    /** A float as plain text with no exponent: 1250000.0 is 1250000, 1.0E-7 is 0.0000001. */
    private static function floatText(float $value): string
    {
        $text = var_export($value, true);
        if (stripos($text, 'e') !== false) {
            $text = rtrim(rtrim(sprintf('%.20F', $value), '0'), '.');
        }
        return str_ends_with($text, '.0') ? substr($text, 0, -2) : $text;
    }
}
