<?php
// SPDX-License-Identifier: MIT
// The pieces of an UPDATE for an edit. Column names come only from the checked definition and are quoted for the dialect; every
// value is bound as a ? parameter. It never runs a statement.

declare(strict_types=1);

namespace Plaidgrid;

final class EditSql
{
    /** @param list<mixed> $values */
    private function __construct(
        private readonly string $set,
        private readonly string $where,
        private readonly array $values,
    ) {
    }

    /** The assignments, without the word SET. */
    public function set(): string
    {
        return $this->set;
    }

    /** The condition that picks the row, without the word WHERE. */
    public function where(): string
    {
        return $this->where;
    }

    /** @return list<mixed> the values of the ? placeholders in set() and then where() */
    public function values(): array
    {
        return $this->values;
    }

    /** @internal Use Edit::sql(). */
    public static function build(Edit $edit, string $dialect, ?string $table): self
    {
        $values = [];
        $set = [];
        foreach ($edit->changes() as $id => $value) {
            $column = $edit->table->column($id);
            if ($value === null) {
                $values[] = null;
                $set[] = self::own($column, $dialect, $table) . ' = ?';
            } else {
                $values[] = Sql::bound($column['kind'], $value, $dialect);
                $set[] = self::own($column, $dialect, $table) . ' = ' . Sql::cast($column['kind'], $dialect);
            }
        }
        $key = $edit->table->column($edit->table->rowId);
        $values[] = Sql::bound($key['kind'], $edit->id(), $dialect);
        return new self(implode(', ', $set), self::own($key, $dialect, $table) . ' = ' . Sql::cast($key['kind'], $dialect), $values);
    }

    /**
     * The column in the updated table, without the table's name: PostgreSQL and SQLite refuse it in SET. A column that comes
     * from another table (a join) cannot be updated by this statement.
     *
     * @param array<string, mixed> $column
     */
    private static function own(array $column, string $dialect, ?string $table): string
    {
        $parts = explode('.', $column['dbColumn'] ?? $column['id']);
        if (count($parts) === 2 && $parts[0] !== $table) {
            throw new \InvalidArgumentException('the column "' . $column['id'] . '" is in the table "' . $parts[0] . '": pass that name to sql(), or update it with your own statement');
        }
        return Sql::name(['id' => end($parts)], $dialect);
    }
}
