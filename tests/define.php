<?php
// SPDX-License-Identifier: MIT
// Table::fromJson() checks a definition the same way as the core's defineTable(), and names the same fields.

declare(strict_types=1);

use Plaidgrid\Table;
use Plaidgrid\TableSpecError;

$base = static fn (): array => [
    'v' => 1,
    'rowId' => 'id',
    'columns' => [
        ['id' => 'id', 'title' => 'ID', 'kind' => 'int', 'sortable' => true],
        ['id' => 'name', 'title' => 'Name', 'kind' => 'text', 'searchable' => true, 'sortable' => true],
        ['id' => 'status', 'title' => 'Status', 'kind' => 'text', 'allowed' => ['open', 'late']],
        ['id' => 'due', 'title' => 'Due', 'kind' => 'date', 'sortable' => true],
    ],
    'filters' => [['name' => 'status', 'column' => 'status', 'op' => 'in']],
    'sort' => ['default' => '-due'],
];

Check::run('define: a good definition gets its defaults', static function () use ($base): void {
    $t = Table::fromArray($base());
    Check::same(['name' => 'q', 'maxLength' => 100], $t->search);
    Check::same([20, 100], [$t->pageSize, $t->maxPageSize]);
    Check::same([['column' => 'due', 'desc' => true]], $t->defaultSort);
    Check::same(3, $t->maxSortColumns);
    Check::same('end', $t->column('id')['align']);
    Check::same('start', $t->column('name')['align']);
    Check::same('date', $t->column('due')['format']);
});

Check::run('define: the shared people table reads', static function (): void {
    $t = Table::fromJson(file_get_contents(__DIR__ . '/../../../spec/tables/people.table.json'));
    Check::same(18, count($t->filters));
    Check::same([10, 25], [$t->pageSize, $t->maxPageSize]);
});

$fails = static function (string $field, callable $change) use ($base): void {
    Check::run('define: a mistake in ' . $field . ' is named', static function () use ($field, $change, $base): void {
        $spec = $base();
        $change($spec);
        Check::throws(TableSpecError::class, static fn () => Table::fromArray($spec), static fn (TableSpecError $e) => Check::same($field, $e->field));
    });
};

$fails('v', static function (array &$s): void { $s['v'] = 2; });
$fails('columns', static function (array &$s): void { $s['columns'] = []; });
$fails('columns[4].id', static function (array &$s): void { $s['columns'][] = ['id' => 'name', 'title' => 'Again', 'kind' => 'text']; });
$fails('columns[1].id', static function (array &$s): void { $s['columns'][1]['id'] = '1name'; });
$fails('columns[1].kind', static function (array &$s): void { $s['columns'][1]['kind'] = 'string'; });
$fails('columns[1].title', static function (array &$s): void { $s['columns'][1]['title'] = ''; });
$fails('columns[0].searchable', static function (array &$s): void { $s['columns'][0]['searchable'] = true; });
$fails('columns[0].allowed', static function (array &$s): void { $s['columns'][0]['allowed'] = ['1']; });
$fails('columns[2].allowed[1]', static function (array &$s): void { $s['columns'][2]['allowed'] = ['open', 'open']; });
$fails('columns[2].allowed[0]', static function (array &$s): void { $s['columns'][2]['allowed'] = [' open']; });
$fails('columns[1].format', static function (array &$s): void { $s['columns'][1]['format'] = 'idr'; });
$fails('columns[1].dbColumn', static function (array &$s): void { $s['columns'][1]['dbColumn'] = 'a.b.c'; });
$fails('columns[1].dbColumn', static function (array &$s): void { $s['columns'][1]['dbColumn'] = 'name`; DROP TABLE x'; });
$fails('columns[1].priority', static function (array &$s): void { $s['columns'][1]['priority'] = 4; });
$fails('columns[1].width', static function (array &$s): void { $s['columns'][1]['width'] = 0; });
$fails('columns[1].editable', static function (array &$s): void { $s['columns'][1]['editable'] = 'yes'; });
$fails('columns[1].required', static function (array &$s): void { $s['columns'][1]['required'] = true; });
$fails('columns[0].editable', static function (array &$s): void { $s['columns'][0]['editable'] = true; });
$fails('columns[1].pin', static function (array &$s): void { $s['columns'][1]['pin'] = 'left'; });
$fails('columns[1].colour', static function (array &$s): void { $s['columns'][1]['colour'] = 'red'; });
$fails('columns[1].sortable', static function (array &$s): void { $s['columns'][1]['sortable'] = 'yes'; });
$fails('rowId', static function (array &$s): void { $s['rowId'] = 'nope'; });
$fails('rowId', static function (array &$s): void { $s['rowId'] = 'due'; });
$fails('filters[1].column', static function (array &$s): void { $s['filters'][] = ['name' => 'x', 'column' => 'nope', 'op' => 'eq']; });
$fails('filters[1].op', static function (array &$s): void { $s['filters'][] = ['name' => 'x', 'column' => 'id', 'op' => 'contains']; });
$fails('filters[1].op', static function (array &$s): void { $s['filters'][] = ['name' => 'x', 'column' => 'name', 'op' => 'gt']; });
$fails('filters[1].name', static function (array &$s): void { $s['filters'][] = ['name' => 'sort', 'column' => 'name', 'op' => 'eq']; });
$fails('filters[1].name', static function (array &$s): void { $s['filters'][] = ['name' => 'page', 'column' => 'name', 'op' => 'eq']; });
$fails('filters[1].name', static function (array &$s): void { $s['filters'][] = ['name' => 'pg_x', 'column' => 'name', 'op' => 'eq']; });
$fails('filters[1].name', static function (array &$s): void { $s['filters'][] = ['name' => 'q', 'column' => 'name', 'op' => 'eq']; });
$fails('filters[1].name', static function (array &$s): void { $s['filters'][] = ['name' => 'status', 'column' => 'name', 'op' => 'eq']; });
$fails('sort.default', static function (array &$s): void { $s['sort']['default'] = 'status'; });
$fails('sort.maxColumns', static function (array &$s): void { $s['sort']['maxColumns'] = 4; });
$fails('paging.maxSize', static function (array &$s): void { $s['paging'] = ['size' => 50, 'maxSize' => 10]; });
$fails('columns', static function (array &$s): void { $s['columns'] = (object) []; });

Check::run('define: JSON that is not JSON is named', static function (): void {
    Check::throws(TableSpecError::class, static fn () => Table::fromJson('{'), static fn (TableSpecError $e) => Check::same('table', $e->field));
});
