<?php
// SPDX-License-Identifier: MIT
// A checked table definition, read from the same JSON file the browser and the Node adapter use. It throws at once, naming the
// field, when the definition cannot work, with the same checks and field names as the core's defineTable().

declare(strict_types=1);

namespace Plaidgrid;

final class Table
{
    private const NAME = '/^[A-Za-z_][A-Za-z0-9_]{0,63}\z/';
    private const DB_COLUMN = '/^[A-Za-z_][A-Za-z0-9_]{0,63}(\.[A-Za-z_][A-Za-z0-9_]{0,63})?\z/';
    private const KINDS = ['text', 'int', 'decimal', 'date', 'bool'];
    private const OPS = ['eq', 'in', 'gt', 'gte', 'lt', 'lte', 'contains', 'starts'];
    private const ALIGNS = ['start', 'center', 'end'];
    private const FORMATS = ['plain', 'number', 'decimal2', 'idr', 'percent', 'date'];
    private const NUMBER_FORMATS = ['number', 'decimal2', 'idr', 'percent'];
    private const RESERVED = ['sort', 'page', 'per_page'];
    private const COLUMN_KEYS = ['id', 'title', 'kind', 'dbColumn', 'allowed', 'sortable', 'searchable', 'align', 'format', 'hidden', 'priority', 'width', 'editable', 'required', 'pin'];
    private const SIZE_MAX = 1000;

    /**
     * @param array<string, array<string, mixed>> $columns by id, in definition order
     * @param array{name: string, maxLength: int}|null $search
     * @param list<array{name: string, column: string, op: string}> $filters
     * @param list<array{column: string, desc: bool}> $defaultSort
     */
    private function __construct(
        public readonly string $rowId,
        private readonly array $columns,
        public readonly ?array $search,
        public readonly array $filters,
        public readonly array $defaultSort,
        public readonly int $maxSortColumns,
        public readonly int $pageSize,
        public readonly int $maxPageSize,
    ) {
    }

    /** Reads a definition from its JSON text, as in Table::fromJson(file_get_contents('invoices.table.json')). */
    public static function fromJson(string $json): self
    {
        try {
            $value = json_decode($json, false, 64, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new TableSpecError('table', 'is not JSON: ' . $e->getMessage());
        }
        return self::define($value);
    }

    /** Reads a definition written as a PHP array with the same fields as the JSON. */
    public static function fromArray(array $spec): self
    {
        return self::fromJson(json_encode($spec, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION));
    }

    /**
     * Reads a visitor's query: the raw query string ($_SERVER['QUERY_STRING'], best, since PHP's $_GET keeps only the last of
     * repeated names) or an array such as $_GET. Never throws on a visitor's input: a wrong value is left out and reported.
     *
     * @param string|array<array-key, mixed>|null $input
     */
    public function read(string|array|null $input): Query
    {
        $params = self::parse($input ?? '');
        $problems = [];
        $state = ['search' => '', 'filters' => [], 'sort' => null, 'page' => 1, 'perPage' => $this->pageSize];

        if ($this->search !== null) {
            [$value, $problem] = $this->readSearch($params[$this->search['name']] ?? []);
            if ($problem !== null) {
                $problems[] = $problem;
            } else {
                $state['search'] = $value;
            }
        }
        foreach ($this->filters as $filter) {
            [$value, $problem] = $this->readFilter($filter, $params[$filter['name']] ?? []);
            if ($problem !== null) {
                $problems[] = $problem;
            } elseif ($value !== null) {
                $state['filters'][$filter['name']] = $value;
            }
        }
        [$sort, $problem] = $this->readSort($params['sort'] ?? []);
        if ($problem !== null) {
            $problems[] = $problem;
        } else {
            $state['sort'] = $sort;
        }
        [$state['page'], $problem] = self::readPage($params['page'] ?? []);
        if ($problem !== null) {
            $problems[] = $problem;
        }
        [$state['perPage'], $problem] = $this->readPerPage($params['per_page'] ?? []);
        if ($problem !== null) {
            $problems[] = $problem;
        }
        return new Query($this, $state, $problems);
    }

    /**
     * Reads a change the web table sends, { id, changes: { column: value } }: the request body as JSON text
     * (file_get_contents('php://input')) or an array already decoded from it. Only editable columns are taken and every value
     * is checked by the browser's rules; a wrong one is reported, never thrown. Save it only when ok() is true.
     *
     * @param string|array<array-key, mixed>|null $body
     */
    public function readEdit(string|array|null $body): Edit
    {
        if (is_string($body)) {
            $decoded = json_decode($body, false, 64, JSON_BIGINT_AS_STRING);
            $data = $decoded instanceof \stdClass ? get_object_vars($decoded) : null;
        } else {
            $data = $body;
        }
        $given = is_array($data) ? ($data['changes'] ?? null) : null;
        // an object of column => value: a list, or anything else, is not a change
        $changes = $given instanceof \stdClass ? get_object_vars($given) : (is_array($given) && !array_is_list($given) ? $given : []);
        if ($changes === []) {
            return new Edit($this, '', [], [['column' => '', 'code' => 'bad_value', 'reason' => 'not { id, changes: { column: value } }']]);
        }

        $problems = [];
        $id = $this->rowIdText($data['id'] ?? null);
        if ($id === null) {
            $problems[] = ['column' => $this->rowId, 'code' => 'bad_value', 'reason' => 'not a row id'];
        }
        $out = [];
        // the columns in the definition's order, then the names it does not know
        foreach ($this->columns as $name => $column) {
            if (!array_key_exists($name, $changes)) {
                continue;
            }
            [$value, $code, $reason] = $column['editable'] ? Rules::checkEdit($column, $changes[$name]) : [null, 'not_editable', 'not a column that can be edited'];
            if ($code !== null) {
                $problems[] = ['column' => $name, 'code' => $code, 'reason' => $reason];
            } else {
                $out[$name] = $value;
            }
        }
        foreach (array_keys($changes) as $name) {
            if (!isset($this->columns[(string) $name])) {
                $problems[] = ['column' => (string) $name, 'code' => 'not_editable', 'reason' => 'not a column that can be edited'];
            }
        }
        return new Edit($this, $id ?? '', $out, $problems);
    }

    /** The id of the row to change: a whole number for an int row id (its normal form), else the text exactly as it is. */
    private function rowIdText(mixed $value): ?string
    {
        if ($this->columns[$this->rowId]['kind'] === 'int') {
            $text = is_string($value) ? Rules::trim($value) : (Rules::isSafeWhole($value) ? (string) (int) $value : '');
            return preg_match('/^-?[0-9]{1,18}\z/', $text) === 1 ? Rules::normalDecimal($text) : null;
        }
        return is_string($value) && $value !== '' && mb_check_encoding($value, 'UTF-8') && !str_contains($value, "\0") && Rules::length($value) <= Rules::TEXT_MAX ? $value : null;
    }

    /** @return array<string, mixed> the column with its defaults filled in */
    public function column(string $id): array
    {
        if (!isset($this->columns[$id])) {
            throw new \InvalidArgumentException('no column "' . $id . '" in this table');
        }
        return $this->columns[$id];
    }

    /** @return array<string, array<string, mixed>> by id, in definition order */
    public function columns(): array
    {
        return $this->columns;
    }

    // ------------------------------------------------------------------------------------------------------------ reading

    /**
     * The values of each name, in order. A value that does not decode is null.
     *
     * @return array<string, list<?string>>
     */
    private static function parse(string|array $input): array
    {
        $out = [];
        if (is_string($input)) {
            $text = $input !== '' && $input[0] === '?' ? substr($input, 1) : $input;
            foreach (explode('&', $text) as $piece) {
                if ($piece === '') {
                    continue;
                }
                $eq = strpos($piece, '=');
                $name = Rules::decode($eq === false ? $piece : substr($piece, 0, $eq));
                if ($name === null) {
                    continue;
                }
                $out[$name][] = Rules::decode($eq === false ? '' : substr($piece, $eq + 1));
            }
            return $out;
        }
        foreach ($input as $name => $value) {
            foreach (is_array($value) ? $value : [$value] as $v) {
                $out[(string) $name][] = self::plain($v);
            }
        }
        return $out;
    }

    private static function plain(mixed $value): ?string
    {
        if (is_string($value)) {
            return mb_check_encoding($value, 'UTF-8') ? $value : null;
        }
        if (is_int($value)) {
            return (string) $value;
        }
        if (is_float($value)) {
            return is_finite($value) ? self::floatText($value) : null;
        }
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }
        if ($value === null) {
            return '';
        }
        return null;
    }

    /** A float as JavaScript writes it, closely enough for a query value: 2.5, 30, 0.1. */
    private static function floatText(float $value): string
    {
        $text = var_export($value, true);
        return str_ends_with($text, '.0') ? substr($text, 0, -2) : $text;
    }

    /**
     * @param list<?string> $values
     * @return array{0: string, 1: ?array{param: string, code: string, reason: string}}
     */
    private function readSearch(array $values): array
    {
        $param = $this->search['name'];
        if (count($values) > 1) {
            return ['', self::problem($param, 'bad_value', 'given more than once')];
        }
        if ($values === []) {
            return ['', null];
        }
        if ($values[0] === null) {
            return ['', self::problem($param, 'bad_value', 'not valid UTF-8 text')];
        }
        $text = Rules::trim($values[0]);
        $max = $this->search['maxLength'];
        if (Rules::length($text) > $max) {
            return ['', self::problem($param, 'too_long', 'longer than ' . $max . ' characters')];
        }
        return [$text, null];
    }

    /**
     * @param array{name: string, column: string, op: string} $filter
     * @param list<?string> $values
     * @return array{0: string|list<string>|null, 1: ?array{param: string, code: string, reason: string}}
     */
    private function readFilter(array $filter, array $values): array
    {
        $name = $filter['name'];
        $column = $this->columns[$filter['column']];
        $longest = $filter['op'] === 'contains' || $filter['op'] === 'starts' ? Rules::MATCH_MAX : Rules::TEXT_MAX;
        if ($filter['op'] === 'in') {
            foreach ($values as $v) {
                if ($v === null) {
                    return [null, self::problem($name, 'bad_value', 'not valid UTF-8 text')];
                }
            }
            // One value is a comma list; a parameter given more than once has one item per value, never split.
            $pieces = count($values) === 1 ? explode(',', $values[0]) : $values;
            $items = [];
            foreach ($pieces as $p) {
                $t = Rules::trim($p);
                if ($t !== '') {
                    $items[] = $t;
                }
            }
            if ($items === []) {
                return [null, null];
            }
            if (count($items) > Rules::LIST_MAX) {
                return [null, self::problem($name, 'too_many', 'more than ' . Rules::LIST_MAX . ' values')];
            }
            $out = [];
            foreach ($items as $item) {
                [$value, $code, $reason] = Rules::check($item, $column['kind'], $column['allowed'] ?? null, $longest);
                if ($code !== null) {
                    return [null, self::problem($name, $code, $reason)];
                }
                if (!in_array($value, $out, true)) {
                    $out[] = $value;
                }
            }
            return [$out, null];
        }
        if ($values === []) {
            return [null, null];
        }
        if (count($values) > 1) {
            return [null, self::problem($name, 'bad_value', 'given more than once')];
        }
        if ($values[0] === null) {
            return [null, self::problem($name, 'bad_value', 'not valid UTF-8 text')];
        }
        $text = Rules::trim($values[0]);
        if ($text === '') {
            return [null, null];
        }
        [$value, $code, $reason] = Rules::check($text, $column['kind'], $column['allowed'] ?? null, $longest);
        return $code !== null ? [null, self::problem($name, $code, $reason)] : [$value, null];
    }

    /**
     * @param list<?string> $values
     * @return array{0: list<array{column: string, desc: bool}>|null, 1: ?array{param: string, code: string, reason: string}}
     */
    private function readSort(array $values): array
    {
        $problem = self::problem('sort', 'bad_sort', 'not columns that can be sorted');
        if (count($values) > 1 || ($values !== [] && $values[0] === null)) {
            return [null, $problem];
        }
        if ($values === []) {
            return [null, null];
        }
        $text = Rules::trim($values[0]);
        if ($text === '') {
            return [null, null];
        }
        $parsed = Rules::parseSort($text, $this->columns, $this->maxSortColumns);
        if ($parsed === null) {
            return [null, $problem];
        }
        return [Rules::sortText($parsed) === Rules::sortText($this->defaultSort) ? null : $parsed, null];
    }

    /**
     * @param list<?string> $values
     * @return array{0: int, 1: ?array{param: string, code: string, reason: string}}
     */
    private static function readPage(array $values): array
    {
        $problem = self::problem('page', 'bad_page', 'not a page number from 1 to 1000000');
        if (count($values) > 1 || ($values !== [] && $values[0] === null)) {
            return [1, $problem];
        }
        if ($values === []) {
            return [1, null];
        }
        $text = Rules::trim($values[0]);
        if ($text === '') {
            return [1, null];
        }
        if (preg_match('/^[0-9]{1,7}\z/', $text) !== 1) {
            return [1, $problem];
        }
        $n = (int) $text;
        return $n >= 1 && $n <= Rules::PAGE_MAX ? [$n, null] : [1, $problem];
    }

    /**
     * @param list<?string> $values
     * @return array{0: int, 1: ?array{param: string, code: string, reason: string}}
     */
    private function readPerPage(array $values): array
    {
        $bad = self::problem('per_page', 'bad_per_page', 'not a number of rows');
        if (count($values) > 1 || ($values !== [] && $values[0] === null)) {
            return [$this->pageSize, $bad];
        }
        if ($values === []) {
            return [$this->pageSize, null];
        }
        $text = Rules::trim($values[0]);
        if ($text === '') {
            return [$this->pageSize, null];
        }
        if (preg_match('/^[0-9]{1,18}\z/', $text) !== 1 || preg_match('/^0+\z/', $text) === 1) {
            return [$this->pageSize, $bad];
        }
        $digits = ltrim($text, '0');
        if (strlen($digits) > 4 || (int) $digits > $this->maxPageSize) {
            return [$this->maxPageSize, self::problem('per_page', 'per_page_capped', 'too big, using ' . $this->maxPageSize)];
        }
        return [(int) $digits, null];
    }

    /** @return array{param: string, code: string, reason: string} */
    private static function problem(string $param, string $code, string $reason): array
    {
        return ['param' => $param, 'code' => $code, 'reason' => $reason];
    }

    // ----------------------------------------------------------------------------------------------------------- checking

    private static function define(mixed $json): self
    {
        $spec = self::record($json, 'table');
        self::onlyKeys($spec, ['v', 'rowId', 'columns', 'search', 'filters', 'sort', 'paging'], 'table');
        if (!property_exists($spec, 'v') || !self::isWhole($spec->v) || (int) $spec->v !== 1) {
            throw new TableSpecError('v', 'must be 1 (this is plaidgrid format v1)');
        }

        $rawColumns = self::listOf($spec->columns ?? null, 'columns');
        if ($rawColumns === []) {
            throw new TableSpecError('columns', 'needs at least one column');
        }
        $columns = [];
        foreach ($rawColumns as $i => $raw) {
            $where = 'columns[' . $i . ']';
            $c = self::record($raw, $where);
            self::onlyKeys($c, self::COLUMN_KEYS, $where);
            $id = self::name($c->id ?? null, $where . '.id');
            if (isset($columns[$id])) {
                throw new TableSpecError($where . '.id', 'the column "' . $id . '" is given twice');
            }
            if (!is_string($c->title ?? null) || $c->title === '') {
                throw new TableSpecError($where . '.title', 'must be text that is not empty');
            }
            $kind = self::oneOf($c->kind ?? null, self::KINDS, $where . '.kind');
            $column = [
                'id' => $id,
                'title' => $c->title,
                'kind' => $kind,
                'sortable' => self::flag($c, 'sortable', $where),
                'searchable' => self::flag($c, 'searchable', $where),
                'hidden' => self::flag($c, 'hidden', $where),
                'editable' => self::flag($c, 'editable', $where),
                'required' => self::flag($c, 'required', $where),
                'align' => property_exists($c, 'align') ? self::oneOf($c->align, self::ALIGNS, $where . '.align') : ($kind === 'int' || $kind === 'decimal' ? 'end' : 'start'),
                'format' => property_exists($c, 'format') ? self::oneOf($c->format, self::FORMATS, $where . '.format') : ($kind === 'int' || $kind === 'decimal' ? 'number' : ($kind === 'date' ? 'date' : 'plain')),
            ];
            if ($column['searchable'] && $kind !== 'text') {
                throw new TableSpecError($where . '.searchable', 'only a text column can be part of the search');
            }
            if ($column['required'] && !$column['editable']) {
                throw new TableSpecError($where . '.required', 'is for an editable column');
            }
            if (in_array($column['format'], self::NUMBER_FORMATS, true) && $kind !== 'int' && $kind !== 'decimal') {
                throw new TableSpecError($where . '.format', 'the format "' . $column['format'] . '" is for int and decimal columns');
            }
            if ($column['format'] === 'date' && $kind !== 'date') {
                throw new TableSpecError($where . '.format', 'the format "date" is for date columns');
            }
            if (property_exists($c, 'dbColumn')) {
                if (!is_string($c->dbColumn) || preg_match(self::DB_COLUMN, $c->dbColumn) !== 1) {
                    throw new TableSpecError($where . '.dbColumn', 'must be a column name, or table.column');
                }
                $column['dbColumn'] = $c->dbColumn;
            }
            if (property_exists($c, 'allowed')) {
                if ($kind !== 'text') {
                    throw new TableSpecError($where . '.allowed', 'a list of allowed values is only for text columns');
                }
                $column['allowed'] = self::allowedList($c->allowed, $where . '.allowed');
            }
            if (property_exists($c, 'priority')) {
                if (!self::isWhole($c->priority) || !in_array((int) $c->priority, [1, 2, 3], true)) {
                    throw new TableSpecError($where . '.priority', 'must be 1, 2 or 3');
                }
                $column['priority'] = (int) $c->priority;
            }
            if (property_exists($c, 'width')) {
                if (!(is_int($c->width) || is_float($c->width)) || !is_finite((float) $c->width) || $c->width <= 0) {
                    throw new TableSpecError($where . '.width', 'must be a number of pixels above 0');
                }
                $column['width'] = $c->width;
            }
            if (property_exists($c, 'pin')) {
                $column['pin'] = self::oneOf($c->pin, ['start', 'end'], $where . '.pin');
            }
            $columns[$id] = $column;
        }

        $rowId = $spec->rowId ?? null;
        if (!is_string($rowId) || !isset($columns[$rowId])) {
            throw new TableSpecError('rowId', 'must name one of the columns');
        }
        if ($columns[$rowId]['kind'] !== 'int' && $columns[$rowId]['kind'] !== 'text') {
            throw new TableSpecError('rowId', 'the row id column must be an int or text column');
        }
        if ($columns[$rowId]['editable']) {
            throw new TableSpecError('columns[' . array_search($rowId, array_keys($columns), true) . '].editable', 'the row id cannot be edited');
        }

        $search = null;
        $searchable = false;
        foreach ($columns as $column) {
            $searchable = $searchable || $column['searchable'];
        }
        if (property_exists($spec, 'search')) {
            $s = self::record($spec->search, 'search');
            self::onlyKeys($s, ['name', 'maxLength'], 'search');
            if (!$searchable) {
                throw new TableSpecError('search', 'needs at least one searchable column');
            }
            $searchName = property_exists($s, 'name') ? self::name($s->name, 'search.name') : 'q';
            self::paramName($searchName, 'search.name');
            $maxLength = property_exists($s, 'maxLength') ? self::whole($s->maxLength, 1, 200, 'search.maxLength') : 100;
            $search = ['name' => $searchName, 'maxLength' => $maxLength];
        } elseif ($searchable) {
            $search = ['name' => 'q', 'maxLength' => 100];
        }

        $filters = [];
        if (property_exists($spec, 'filters')) {
            $names = [];
            foreach (self::listOf($spec->filters, 'filters') as $i => $raw) {
                $where = 'filters[' . $i . ']';
                $f = self::record($raw, $where);
                self::onlyKeys($f, ['name', 'column', 'op'], $where);
                $filterName = self::name($f->name ?? null, $where . '.name');
                self::paramName($filterName, $where . '.name');
                if ($search !== null && $filterName === $search['name']) {
                    throw new TableSpecError($where . '.name', 'is the name of the search');
                }
                if (isset($names[$filterName])) {
                    throw new TableSpecError($where . '.name', 'the filter "' . $filterName . '" is given twice');
                }
                $names[$filterName] = true;
                if (!is_string($f->column ?? null) || !isset($columns[$f->column])) {
                    throw new TableSpecError($where . '.column', 'is not one of the columns');
                }
                $op = self::oneOf($f->op ?? null, self::OPS, $where . '.op');
                $kind = $columns[$f->column]['kind'];
                if (($op === 'contains' || $op === 'starts') && $kind !== 'text') {
                    throw new TableSpecError($where . '.op', $op . ' needs a text column, not ' . $kind);
                }
                if (in_array($op, ['gt', 'gte', 'lt', 'lte'], true) && !in_array($kind, ['int', 'decimal', 'date'], true)) {
                    throw new TableSpecError($where . '.op', $op . ' needs an int, decimal or date column, not ' . $kind);
                }
                if ($op === 'in' && $kind === 'bool') {
                    throw new TableSpecError($where . '.op', 'in is not for a bool column: use eq');
                }
                $filters[] = ['name' => $filterName, 'column' => $f->column, 'op' => $op];
            }
        }

        $maxColumns = 3;
        $defaultSort = [];
        if (property_exists($spec, 'sort')) {
            $s = self::record($spec->sort, 'sort');
            self::onlyKeys($s, ['default', 'maxColumns'], 'sort');
            if (property_exists($s, 'maxColumns')) {
                $maxColumns = self::whole($s->maxColumns, 1, 3, 'sort.maxColumns');
            }
            if (property_exists($s, 'default')) {
                if (!is_string($s->default)) {
                    throw new TableSpecError('sort.default', 'must be text like "-due" or "client,-due"');
                }
                $parsed = Rules::parseSort($s->default, $columns, $maxColumns);
                if ($parsed === null) {
                    throw new TableSpecError('sort.default', 'must name sortable columns, at most ' . $maxColumns . ', each once, like "-due"');
                }
                $defaultSort = $parsed;
            }
        }

        $size = 20;
        $maxSize = 100;
        if (property_exists($spec, 'paging')) {
            $p = self::record($spec->paging, 'paging');
            self::onlyKeys($p, ['size', 'maxSize'], 'paging');
            if (property_exists($p, 'size')) {
                $size = self::whole($p->size, 1, self::SIZE_MAX, 'paging.size');
            }
            $maxSize = property_exists($p, 'maxSize') ? self::whole($p->maxSize, $size, self::SIZE_MAX, 'paging.maxSize') : max($size, 100);
        }

        return new self($rowId, $columns, $search, $filters, $defaultSort, $maxColumns, $size, $maxSize);
    }

    private static function record(mixed $value, string $where): \stdClass
    {
        if (!$value instanceof \stdClass) {
            throw new TableSpecError($where, 'must be an object');
        }
        return $value;
    }

    /** @return list<mixed> */
    private static function listOf(mixed $value, string $where): array
    {
        if (!is_array($value) || !array_is_list($value)) {
            throw new TableSpecError($where, 'must be a list');
        }
        return $value;
    }

    /** @param list<string> $keys */
    private static function onlyKeys(\stdClass $value, array $keys, string $where): void
    {
        foreach (array_keys(get_object_vars($value)) as $key) {
            if (!in_array((string) $key, $keys, true)) {
                throw new TableSpecError($where === 'table' ? (string) $key : $where . '.' . $key, 'is not a field of a plaidgrid v1 definition');
            }
        }
    }

    private static function name(mixed $value, string $where): string
    {
        if (!is_string($value) || preg_match(self::NAME, $value) !== 1) {
            throw new TableSpecError($where, 'must be 1 to 64 letters, digits or _, not starting with a digit');
        }
        return $value;
    }

    private static function paramName(string $value, string $where): void
    {
        if (in_array($value, self::RESERVED, true)) {
            throw new TableSpecError($where, '"' . $value . '" is used by the table itself (sort, page, per_page)');
        }
        if (str_starts_with($value, 'pg_')) {
            throw new TableSpecError($where, 'names starting with pg_ are kept for later versions');
        }
    }

    /** @param list<string> $options */
    private static function oneOf(mixed $value, array $options, string $where): string
    {
        if (!is_string($value) || !in_array($value, $options, true)) {
            throw new TableSpecError($where, 'must be one of ' . implode(', ', $options));
        }
        return $value;
    }

    private static function flag(\stdClass $c, string $key, string $where): bool
    {
        if (!property_exists($c, $key)) {
            return false;
        }
        if (!is_bool($c->$key)) {
            throw new TableSpecError($where . '.' . $key, 'must be true or false');
        }
        return $c->$key;
    }

    private static function isWhole(mixed $value): bool
    {
        return is_int($value) || (is_float($value) && is_finite($value) && floor($value) === $value);
    }

    private static function whole(mixed $value, int $min, int $max, string $where): int
    {
        if (!self::isWhole($value) || $value < $min || $value > $max) {
            throw new TableSpecError($where, 'must be a whole number from ' . $min . ' to ' . $max);
        }
        return (int) $value;
    }

    /** @return list<string> */
    private static function allowedList(mixed $value, string $where): array
    {
        $raw = self::listOf($value, $where);
        if ($raw === []) {
            throw new TableSpecError($where, 'needs at least one value');
        }
        $out = [];
        foreach ($raw as $i => $v) {
            if (!is_string($v) || $v === '' || Rules::trim($v) !== $v) {
                throw new TableSpecError($where . '[' . $i . ']', 'must be text that is not empty and has no blank at its ends');
            }
            if (in_array($v, $out, true)) {
                throw new TableSpecError($where . '[' . $i . ']', 'the value "' . $v . '" is given twice');
            }
            $out[] = $v;
        }
        return $out;
    }
}
