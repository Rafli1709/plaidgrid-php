<?php
// SPDX-License-Identifier: MIT
// The pieces of a SQL statement for a query. Column names come only from the checked definition and are quoted for the dialect;
// every value is bound as a ? parameter, which PDO turns into each driver's own placeholders. It never runs a statement.

declare(strict_types=1);

namespace Plaidgrid;

final class Sql
{
    /** @param list<mixed> $values */
    private function __construct(
        private readonly string $where,
        private readonly array $values,
        private readonly string $orderBy,
        private readonly int $limit,
        private readonly int $offset,
    ) {
    }

    /** The conditions joined by AND, without the word WHERE; '' when nothing is filtered. */
    public function where(): string
    {
        return $this->where;
    }

    /** @return list<mixed> the values of the ? placeholders in where(), in order, for PDOStatement::execute() */
    public function values(): array
    {
        return $this->values;
    }

    /** The ORDER BY list, without the words ORDER BY; it always ends with the row id. */
    public function orderBy(): string
    {
        return $this->orderBy;
    }

    /** Rows per page: a whole number, safe to write into the SQL text. */
    public function limit(): int
    {
        return $this->limit;
    }

    /** Rows to skip: a whole number, safe to write into the SQL text. */
    public function offset(): int
    {
        return $this->offset;
    }

    /** @internal Use Query::sql(). */
    public static function build(Query $query, string $dialect): self
    {
        $dialect = self::dialect($dialect);
        $table = $query->table;
        $like = $dialect === 'pgsql' ? ' ILIKE ' : ' LIKE ';
        $values = [];
        $where = [];

        if ($table->search !== null && $query->search() !== '') {
            $pattern = '%' . self::escapeLike($query->search()) . '%';
            $any = [];
            foreach ($table->columns() as $column) {
                if ($column['searchable']) {
                    $values[] = $pattern;
                    $any[] = self::name($column, $dialect) . $like . "? ESCAPE '!'";
                }
            }
            $where[] = count($any) === 1 ? $any[0] : '(' . implode(' OR ', $any) . ')';
        }

        $filters = $query->filters();
        foreach ($table->filters as $filter) {
            if (!array_key_exists($filter['name'], $filters)) {
                continue;
            }
            $wanted = $filters[$filter['name']];
            $column = $table->column($filter['column']);
            $col = self::name($column, $dialect);
            $kind = $column['kind'];
            switch ($filter['op']) {
                case 'eq':
                    $values[] = self::bound($kind, $wanted, $dialect);
                    $where[] = $col . ' = ' . self::cast($kind, $dialect);
                    break;
                case 'in':
                    if ($wanted === []) {
                        break;
                    }
                    $marks = [];
                    foreach ($wanted as $v) {
                        $values[] = self::bound($kind, $v, $dialect);
                        $marks[] = self::cast($kind, $dialect);
                    }
                    $where[] = $col . ' IN (' . implode(', ', $marks) . ')';
                    break;
                case 'gt':
                case 'gte':
                case 'lt':
                case 'lte':
                    $values[] = self::bound($kind, $wanted, $dialect);
                    $where[] = $col . ' ' . ['gt' => '>', 'gte' => '>=', 'lt' => '<', 'lte' => '<='][$filter['op']] . ' ' . self::cast($kind, $dialect);
                    break;
                case 'contains':
                case 'starts':
                    $values[] = ($filter['op'] === 'contains' ? '%' : '') . self::escapeLike($wanted) . '%';
                    $where[] = $col . $like . "? ESCAPE '!'";
                    break;
            }
        }

        $sort = $query->sort();
        $hasRowId = false;
        foreach ($sort as $s) {
            $hasRowId = $hasRowId || $s['column'] === $table->rowId;
        }
        if (!$hasRowId) {
            $sort[] = ['column' => $table->rowId, 'desc' => false];
        }
        $order = [];
        foreach ($sort as $s) {
            $column = $table->column($s['column']);
            $col = self::name($column, $dialect);
            $dir = $s['desc'] ? ' DESC' : ' ASC';
            if ($s['column'] === $table->rowId) {
                $order[] = $col . $dir;
            } elseif ($column['kind'] === 'text') {
                $order[] = '(' . $col . ' IS NULL OR ' . $col . " = '')";
                $order[] = $col . $dir;
            } elseif ($dialect === 'pgsql') {
                $order[] = $col . $dir . ' NULLS LAST';
            } else {
                $order[] = '(' . $col . ' IS NULL)';
                $order[] = $col . $dir;
            }
        }

        $limit = $query->perPage();
        $offset = ($query->page() - 1) * $limit;
        return new self(implode(' AND ', $where), $values, implode(', ', $order), $limit, $offset);
    }

    /** @internal mysql, pgsql or sqlite, from the names PDO and others use. */
    public static function dialect(string $dialect): string
    {
        return match ($dialect) {
            'mysql', 'sqlite' => $dialect,
            'pgsql', 'postgres', 'postgresql' => 'pgsql',
            default => throw new \InvalidArgumentException("dialect must be 'mysql', 'pgsql' or 'sqlite'"),
        };
    }

    /** %, _ and ! are plain signs: each gets a ! in front, for ESCAPE '!'. */
    public static function escapeLike(string $text): string
    {
        return preg_replace('/[!%_]/', '!$0', $text);
    }

    /** @internal The column's name in the database, quoted. Names were checked when the definition was read. */
    public static function name(array $column, string $dialect): string
    {
        $q = $dialect === 'mysql' ? '`' : '"';
        return implode('.', array_map(static fn (string $part): string => $q . $part . $q, explode('.', $column['dbColumn'] ?? $column['id'])));
    }

    /** @internal A placeholder, with a cast where the database would otherwise compare text with a number as two floats. */
    public static function cast(string $kind, string $dialect): string
    {
        if ($kind === 'int') {
            return match ($dialect) {
                'mysql' => 'CAST(? AS SIGNED)',
                'pgsql' => 'CAST(? AS BIGINT)',
                default => 'CAST(? AS INTEGER)',
            };
        }
        if ($kind === 'decimal') {
            return $dialect === 'mysql' ? 'CAST(? AS DECIMAL(24,6))' : 'CAST(? AS NUMERIC)';
        }
        return '?';
    }

    /** @internal Yes/no as 1 and 0 (MySQL, SQLite) or 'true' and 'false' (PostgreSQL); everything else as its normal text. */
    public static function bound(string $kind, string $value, string $dialect): string|int
    {
        if ($kind === 'bool') {
            $yes = $value === 'true';
            return $dialect === 'pgsql' ? ($yes ? 'true' : 'false') : ($yes ? 1 : 0);
        }
        return $value;
    }
}
