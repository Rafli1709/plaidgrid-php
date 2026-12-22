<?php
// SPDX-License-Identifier: MIT
// The PHP adapter's own promises: the SQL text holds only checked column names, every value is a ? parameter, each dialect gets
// its casts and empty-last order, and respond() puts PDO's values in the form the core reads. The same promises as the Node
// adapter's tests, so the two stay alike.

declare(strict_types=1);

use Plaidgrid\Sql;
use Plaidgrid\Table;

$invoices = Table::fromArray([
    'v' => 1,
    'rowId' => 'id',
    'columns' => [
        ['id' => 'id', 'title' => 'ID', 'kind' => 'int', 'sortable' => true],
        ['id' => 'client', 'title' => 'Client', 'kind' => 'text', 'sortable' => true, 'searchable' => true, 'dbColumn' => 'c.name'],
        ['id' => 'note', 'title' => 'Note', 'kind' => 'text', 'searchable' => true],
        ['id' => 'amount', 'title' => 'Amount', 'kind' => 'decimal', 'sortable' => true],
        ['id' => 'due', 'title' => 'Due', 'kind' => 'date', 'sortable' => true],
        ['id' => 'paid', 'title' => 'Paid', 'kind' => 'bool', 'sortable' => true],
        ['id' => 'status', 'title' => 'Status', 'kind' => 'text', 'allowed' => ['open', 'late', 'paid']],
    ],
    'filters' => [
        ['name' => 'status', 'column' => 'status', 'op' => 'in'],
        ['name' => 'from', 'column' => 'due', 'op' => 'gte'],
        ['name' => 'min', 'column' => 'amount', 'op' => 'gte'],
        ['name' => 'ids', 'column' => 'id', 'op' => 'in'],
        ['name' => 'paid', 'column' => 'paid', 'op' => 'eq'],
        ['name' => 'client', 'column' => 'client', 'op' => 'starts'],
    ],
    'sort' => ['default' => '-due'],
    'paging' => ['size' => 20, 'maxSize' => 50],
]);

Check::run('adapter: mysql gets backtick names, casts for numbers, 1 and 0 for yes and no', static function () use ($invoices): void {
    $q = $invoices->read('q=50%25_off&status=open,late&min=10.50&ids=7&paid=yes&client=An&sort=client,-amount&page=3&per_page=10');
    $sql = $q->sql('mysql');
    Check::same("(`c`.`name` LIKE ? ESCAPE '!' OR `note` LIKE ? ESCAPE '!') AND `status` IN (?, ?) AND `amount` >= CAST(? AS DECIMAL(24,6)) AND `id` IN (CAST(? AS SIGNED)) AND `paid` = ? AND `c`.`name` LIKE ? ESCAPE '!'", $sql->where());
    Check::same(['%50!%!_off%', '%50!%!_off%', 'open', 'late', '10.5', '7', 1, 'An%'], $sql->values());
    Check::same("(`c`.`name` IS NULL OR `c`.`name` = ''), `c`.`name` ASC, (`amount` IS NULL), `amount` DESC, `id` ASC", $sql->orderBy());
    Check::same([10, 20], [$sql->limit(), $sql->offset()]);
});

Check::run('adapter: pgsql gets ILIKE, NULLS LAST, true and false, and ? placeholders that PDO numbers itself', static function () use ($invoices): void {
    $sql = $invoices->read('q=ann&paid=0&from=2026-01-01&ids=1,2')->sql('pgsql');
    Check::same(<<<'SQL'
        ("c"."name" ILIKE ? ESCAPE '!' OR "note" ILIKE ? ESCAPE '!') AND "due" >= ? AND "id" IN (CAST(? AS BIGINT), CAST(? AS BIGINT)) AND "paid" = ?
        SQL, $sql->where());
    Check::same(['%ann%', '%ann%', '2026-01-01', '1', '2', 'false'], $sql->values());
    Check::same('"due" DESC NULLS LAST, "id" ASC', $sql->orderBy());
    Check::same($sql->where(), $invoices->read('q=ann&paid=0&from=2026-01-01&ids=1,2')->sql('postgres')->where());
});

Check::run('adapter: sqlite gets double-quoted names and casts', static function () use ($invoices): void {
    $sql = $invoices->read('min=-0.5&ids=3&sort=paid')->sql('sqlite');
    Check::same('"amount" >= CAST(? AS NUMERIC) AND "id" IN (CAST(? AS INTEGER))', $sql->where());
    Check::same('("paid" IS NULL), "paid" ASC, "id" ASC', $sql->orderBy());
});

Check::run('adapter: nothing asked gives no conditions, the default sort and the first page', static function () use ($invoices): void {
    $sql = $invoices->read('')->sql('mysql');
    Check::same(['', [], '(`due` IS NULL), `due` DESC, `id` ASC', 20, 0], [$sql->where(), $sql->values(), $sql->orderBy(), $sql->limit(), $sql->offset()]);
    Check::same('', $invoices->read(null)->toQuery());
});

Check::run("adapter: a visitor's text never reaches the SQL text", static function () use ($invoices): void {
    $evil = "x') OR 1=1; DROP TABLE invoices; --";
    $q = $invoices->read(['q' => $evil, 'client' => $evil, 'sort' => 'id;DROP', 'id`' => '1', 'status' => 'open']);
    foreach (['mysql', 'pgsql', 'sqlite'] as $dialect) {
        $sql = $q->sql($dialect);
        Check::true(preg_match('/DROP|1=1/', $sql->where() . ' ' . $sql->orderBy()) === 0, $dialect . ': ' . $sql->where());
        Check::true(in_array('%' . $evil . '%', $sql->values(), true), 'the search is a value');
    }
    Check::same(['bad_sort'], array_column($q->problems(), 'code'));
});

Check::run('adapter: the problems and the normal form come with the query', static function () use ($invoices): void {
    $q = $invoices->read('status=open,gone&per_page=500&page=x&unknown=1&pg_v=2&min=010.50');
    Check::same([['status', 'not_allowed'], ['page', 'bad_page'], ['per_page', 'per_page_capped']], array_map(static fn (array $p): array => [$p['param'], $p['code']], $q->problems()));
    Check::same('min=10.5&per_page=50', $q->toQuery());
});

Check::run('adapter: $_GET works, with a list for a repeated name', static function () use ($invoices): void {
    $q = $invoices->read(['status' => ['open', 'late'], 'page' => 2, 'paid' => true, 'min' => 2.5]);
    Check::same('status=open,late&min=2.5&paid=true&page=2', $q->toQuery());
    Check::same(['bad_value'], array_column($invoices->read(['min' => ['a' => ['b']]])->problems(), 'code'));
});

Check::run('adapter: respond gives response format v1 with values the core reads', static function () use ($invoices): void {
    $q = $invoices->read('page=2&per_page=7&status=nope');
    $out = $q->respond([
        ['id' => '10', 'client' => 'Ann', 'amount' => 1250000.0, 'due' => new DateTimeImmutable('2026-12-30 00:00:00'), 'paid' => 1, 'extra' => 'kept'],
        ['id' => 11, 'client' => null, 'amount' => '12.50', 'due' => '2026-12-31', 'paid' => 'f', 'extra' => null],
        (object) ['id' => 9007199254740993, 'amount' => 1.0E-7, 'paid' => false],
    ], '133');
    Check::same([
        'v' => 1,
        'rows' => [
            ['id' => 10, 'client' => 'Ann', 'amount' => '1250000', 'due' => '2026-12-30', 'paid' => true, 'extra' => 'kept'],
            ['id' => 11, 'client' => null, 'amount' => '12.50', 'due' => '2026-12-31', 'paid' => false, 'extra' => null],
            ['id' => '9007199254740993', 'amount' => '0.0000001', 'paid' => false],
        ],
        'total' => 133,
        'page' => 2,
        'perPage' => 7,
        'ignored' => [['param' => 'status', 'code' => 'not_allowed', 'reason' => 'not one of the allowed values']],
    ], $out);
    Check::throws(InvalidArgumentException::class, static fn () => $q->respond([], -1));
    Check::throws(InvalidArgumentException::class, static fn () => $q->respond([], 'many'));
});

Check::run('adapter: pagination gives the window for a pager the page prints, moved to the last page past the end', static function () use ($invoices): void {
    Check::same(['page' => 5, 'pages' => 7, 'perPage' => 20, 'total' => 133, 'from' => 81, 'to' => 100, 'window' => [1, 2, 3, 4, 5, 6, 7]], $invoices->read('page=5')->pagination(133));
    Check::same(7, $invoices->read('page=40')->pagination(133)['page']);
    Check::same(['page' => 1, 'pages' => 1, 'perPage' => 20, 'total' => 0, 'from' => 0, 'to' => 0, 'window' => [1]], $invoices->read('')->pagination(0));
    Check::same([1, '…', 8, 9, 10, 11, 12, '…', 40], $invoices->read('page=10')->pagination(800)['window']);
});

Check::run('adapter: withPage keeps the rest of the query and what was left out', static function () use ($invoices): void {
    $q = $invoices->read('status=open&page=99&per_page=x')->withPage(3);
    Check::same('status=open&page=3', $q->toQuery());
    Check::same(['bad_per_page'], array_column($q->problems(), 'code'));
    Check::throws(InvalidArgumentException::class, static fn () => $q->withPage(0));
});

Check::run('adapter: wrong use throws at once', static function () use ($invoices): void {
    Check::throws(InvalidArgumentException::class, static fn () => $invoices->read('')->sql('oracle'));
});

Check::run('adapter: escapeLike makes %, _ and ! plain', static function (): void {
    Check::same('50!%!_off!!', Sql::escapeLike('50%_off!'));
});

Check::run('adapter: enhanceAttributes gives the source, the total and the printed query, escaped and moved past the end', static function () use ($invoices): void {
    Check::same('data-pg-src="/api/invoices?x=1&amp;y=&quot;2&quot;" data-pg-total="133" data-pg-query="status=open,late&amp;page=7"',
        $invoices->read('status=open,late&page=40')->enhanceAttributes(133, '/api/invoices?x=1&y="2"'));
    Check::same('data-pg-src="/api" data-pg-total="0" data-pg-query=""', $invoices->read('')->enhanceAttributes('0', '/api'));
});
