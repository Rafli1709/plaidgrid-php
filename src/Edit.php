<?php
// SPDX-License-Identifier: MIT
// A change the web table sent, after reading: the row id and the new values, each checked and in its normal form, with what was
// wrong. It gives the pieces of the UPDATE statement; it never runs one.

declare(strict_types=1);

namespace Plaidgrid;

final class Edit
{
    /**
     * @param array<string, ?string> $changes by column id
     * @param list<array{column: string, code: string, reason: string}> $problems
     * @internal Made by Table::readEdit().
     */
    public function __construct(
        public readonly Table $table,
        private readonly string $id,
        private readonly array $changes,
        private readonly array $problems,
    ) {
    }

    /** Nothing is wrong and there is something to change: only then may it be saved. */
    public function ok(): bool
    {
        return $this->problems === [] && $this->changes !== [];
    }

    /** The row to change, as a text. */
    public function id(): string
    {
        return $this->id;
    }

    /** @return array<string, ?string> the new values by column id, in their normal form; null empties the cell */
    public function changes(): array
    {
        return $this->changes;
    }

    /** @return list<array{column: string, code: string, reason: string}> */
    public function problems(): array
    {
        return $this->problems;
    }

    /**
     * The pieces of an UPDATE for PDO: set(), where() and values(). Add your own condition for who may change the row:
     *
     *     $sql = $edit->sql($driver);
     *     $st = $pdo->prepare('UPDATE invoices SET ' . $sql->set() . ' WHERE ' . $sql->where() . ' AND owner_id = ?');
     *     $st->execute([...$sql->values(), $userId]);
     *
     * @param string $dialect mysql, pgsql or sqlite, as PDO names its drivers
     * @param string|null $table the table the statement updates, needed when a dbColumn is written table.column
     */
    public function sql(string $dialect, ?string $table = null): EditSql
    {
        if (!$this->ok()) {
            throw new \LogicException('check ok() before saving an edit');
        }
        return EditSql::build($this, Sql::dialect($dialect), $table);
    }
}
