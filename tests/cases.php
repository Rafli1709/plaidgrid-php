<?php
// SPDX-License-Identifier: MIT
// Every shared case of spec/cases through the PHP adapter on real databases, answered the way a PHP page does it: read the
// query, count, fetch the page, respond; a page past the end is asked for again as the last page, as the core does.
// Skips are in cases.skip.json: a tag for the cases no server can run, and case ids per dialect, each with a reason. An id that
// is skipped but passes, or that names no case, fails the run.

declare(strict_types=1);

use Plaidgrid\Query;
use Plaidgrid\Table;

$specDir = __DIR__ . '/../../../spec';
$people = Table::fromJson(file_get_contents($specDir . '/tables/people.table.json'));
$rows = json_decode(file_get_contents($specDir . '/data/people.json'), true, 512, JSON_THROW_ON_ERROR);
$skips = json_decode(file_get_contents(__DIR__ . '/../cases.skip.json'), true, 512, JSON_THROW_ON_ERROR);
$cases = [];
foreach (glob($specDir . '/cases/*.json') as $file) {
    foreach (json_decode(file_get_contents($file), true, 512, JSON_THROW_ON_ERROR)['cases'] as $case) {
        $cases[] = $case;
    }
}
usort($cases, static fn (array $a, array $b): int => strcmp($a['id'], $b['id']));
$ids = array_column($cases, 'id');

// the edit cases, their bodies decoded as objects so a list and an empty object stay apart
$edits = [];
foreach (json_decode(file_get_contents($specDir . '/cases/edit.json'), false, 512, JSON_THROW_ON_ERROR)->cases as $case) {
    $expect = json_decode(json_encode($case->expect), true);
    $edits[] = ['id' => $case->id, 'body' => $case->body, 'expect' => $expect];
}
foreach ($edits as $case) {
    Check::run('read: ' . $case['id'], static function () use ($case, $people): void {
        // as a server gets it: the JSON text of the request
        $body = is_string($case['body']) ? $case['body'] : json_encode($case['body'], JSON_PRESERVE_ZERO_FRACTION);
        $edit = $people->readEdit($body);
        Check::same($case['expect']['id'], $edit->id(), 'id');
        Check::same($case['expect']['changes'], $edit->changes(), 'changes');
        Check::same($case['expect']['problems'], array_map(static fn (array $p): array => ['column' => $p['column'], 'code' => $p['code']], $edit->problems()), 'problems');
    });
}

/** A PDO DSN, user and password from an address like mysql://user:password@host:port/db. */
$connect = static function (string $url): PDO {
    $u = parse_url($url);
    $driver = ['mysql' => 'mysql', 'postgres' => 'pgsql', 'postgresql' => 'pgsql'][$u['scheme']] ?? throw new RuntimeException('unknown database address ' . $url);
    $dsn = $driver . ':host=' . $u['host'] . (isset($u['port']) ? ';port=' . $u['port'] : '') . ';dbname=' . ltrim($u['path'], '/') . ($driver === 'mysql' ? ';charset=utf8mb4' : '');
    return new PDO($dsn, isset($u['user']) ? urldecode($u['user']) : null, isset($u['pass']) ? urldecode($u['pass']) : null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
};

$columns = ['id', 'name', 'email', 'team', 'status', 'city', 'desk', 'age', 'score', 'joined', 'remote', 'note'];

/** The people table, filled with the 40 invented rows. The text order is fixed so a run gives the same answers everywhere. */
$fill = static function (PDO $db, string $dialect) use ($rows, $columns): void {
    $db->exec('DROP TABLE IF EXISTS people');
    if ($dialect === 'mysql') {
        $t = 'VARCHAR(255)';
        $db->exec("CREATE TABLE people (id BIGINT PRIMARY KEY, name $t, email $t, team $t, status $t, city $t, desk $t, age INT, score DECIMAL(24,6), joined DATE, remote BOOLEAN, note $t) DEFAULT CHARSET utf8mb4 COLLATE utf8mb4_0900_ai_ci");
    } elseif ($dialect === 'pgsql') {
        $t = 'TEXT COLLATE "und-x-icu"';
        $db->exec("CREATE TABLE people (id BIGINT PRIMARY KEY, name $t, email $t, team $t, status $t, city $t, desk $t, age INTEGER, score NUMERIC(24,6), joined DATE, remote BOOLEAN, note $t)");
    } else {
        $db->exec('CREATE TABLE people (id INTEGER PRIMARY KEY, name TEXT, email TEXT, team TEXT, status TEXT, city TEXT, desk TEXT, age INTEGER, score NUMERIC, joined TEXT, remote INTEGER, note TEXT)');
    }
    $insert = $db->prepare('INSERT INTO people (' . implode(', ', $columns) . ') VALUES (' . implode(', ', array_fill(0, count($columns), '?')) . ')');
    foreach ($rows as $row) {
        $i = 1;
        foreach ($columns as $c) {
            $v = $row[$c] ?? null;
            if ($v === null) {
                $insert->bindValue($i, null, PDO::PARAM_NULL);
            } elseif ($c === 'remote') {
                $insert->bindValue($i, $dialect === 'pgsql' ? ($v ? 'true' : 'false') : ($v ? 1 : 0), $dialect === 'pgsql' ? PDO::PARAM_STR : PDO::PARAM_INT);
            } else {
                $insert->bindValue($i, (string) $v, PDO::PARAM_STR);
            }
            $i++;
        }
        $insert->execute();
    }
};

/** One request, answered the way a PHP page does it with the adapter. */
$serve = static function (PDO $db, string $dialect, Query $query): array {
    $sql = $query->sql($dialect);
    $where = $sql->where() !== '' ? ' WHERE ' . $sql->where() : '';
    $count = $db->prepare('SELECT COUNT(*) FROM people' . $where);
    $count->execute($sql->values());
    $total = $count->fetchColumn();
    $select = $db->prepare('SELECT * FROM people' . $where . ' ORDER BY ' . $sql->orderBy() . ' LIMIT ' . $sql->limit() . ' OFFSET ' . $sql->offset());
    $select->execute($sql->values());
    return $query->respond($select->fetchAll(PDO::FETCH_ASSOC), is_int($total) ? $total : (string) $total);
};

$runCase = static function (PDO $db, string $dialect, array $case) use ($people, $serve): void {
    $query = $people->read($case['query']);
    $answer = $serve($db, $dialect, $query);
    $pages = max(1, intdiv($answer['total'] + $answer['perPage'] - 1, $answer['perPage']));
    if ($answer['page'] > $pages && $answer['total'] > 0) {
        $query = $query->withPage($pages);
        $answer = $serve($db, $dialect, $query);
    }
    $pager = $query->pagination($answer['total']);
    $got = [
        'ids' => array_map('intval', array_column($answer['rows'], 'id')),
        'total' => $answer['total'],
        'page' => $answer['page'],
        'perPage' => $answer['perPage'],
        'pages' => $pager['pages'],
        'from' => $pager['from'],
        'to' => $pager['to'],
        'window' => $pager['window'],
        'ignored' => array_map(static fn (array $p): array => ['param' => $p['param'], 'code' => $p['code']], $answer['ignored']),
        'query' => $query->toQuery(),
    ];
    Check::same($case['expect']['ids'], $got['ids'], 'ids');
    foreach (['total', 'page', 'perPage', 'pages', 'from', 'to', 'window', 'ignored', 'query'] as $key) {
        if (array_key_exists($key, $case['expect'])) {
            Check::same($case['expect'][$key], $got[$key], $key);
        }
    }
    // Reading the written query again gives the same query (the normal form is stable).
    Check::same($query->toQuery(), $people->read($query->toQuery())->withPage($query->page())->toQuery(), 'the normal form reads back the same');
};

$targets = [
    'sqlite' => static fn (): PDO => new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]),
    'mysql' => getenv('PLAIDGRID_MYSQL') ? static fn (): PDO => $connect(getenv('PLAIDGRID_MYSQL')) : null,
    'pgsql' => getenv('PLAIDGRID_POSTGRES') ? static fn (): PDO => $connect(getenv('PLAIDGRID_POSTGRES')) : null,
];

foreach ($targets as $dialect => $open) {
    $list = $skips[$dialect] ?? [];
    Check::run($dialect . ': cases.skip.json names only cases that exist, each with a reason', static function () use ($list, $skips, $ids): void {
        foreach (array_merge($list, $skips['all'] ?? []) as $s) {
            Check::true(is_string($s['reason'] ?? null) && $s['reason'] !== '', 'no reason for ' . ($s['id'] ?? $s['tag'] ?? '?'));
            if (isset($s['id'])) {
                Check::true(in_array($s['id'], $ids, true), 'no case ' . $s['id']);
            }
        }
    });
    if ($open === null) {
        $why = $dialect . ': ' . ($dialect === 'mysql' ? 'PLAIDGRID_MYSQL' : 'PLAIDGRID_POSTGRES') . ' is not set';
        if (getenv('PLAIDGRID_REQUIRE_DBS') === '1') {
            Check::$failed[] = $why;
        } else {
            Check::$skipped[] = $why;
        }
        continue;
    }
    $db = $open();
    $fill($db, $dialect);
    foreach ($cases as $case) {
        if (!empty($case['steps']) || array_key_exists('body', $case)) {
            continue;
        }
        foreach ($skips['all'] ?? [] as $s) {
            if (isset($s['tag']) && in_array($s['tag'], $case['tags'], true)) {
                continue 2;
            }
        }
        $skip = null;
        foreach ($list as $s) {
            if (($s['id'] ?? null) === $case['id']) {
                $skip = $s;
            }
        }
        Check::run($dialect . ': ' . $case['id'], static function () use ($db, $dialect, $case, $skip, $runCase): void {
            if ($skip === null) {
                $runCase($db, $dialect, $case);
                return;
            }
            try {
                $runCase($db, $dialect, $case);
            } catch (Throwable) {
                return;
            }
            throw new RuntimeException('skipped as "' . $skip['reason'] . '" but it passes: remove it from cases.skip.json');
        });
    }
    // then the changes that can be saved, which leave the table changed
    foreach ($edits as $case) {
        // the age column here is a 32-bit INTEGER, too small for the 18-digit case
        if ($case['expect']['problems'] !== [] || $case['id'] === 'edit.int-of-18-digits') {
            continue;
        }
        Check::run($dialect . ': ' . $case['id'], static function () use ($db, $dialect, $case, $people): void {
            $edit = $people->readEdit($case['body'] instanceof stdClass ? json_encode($case['body']) : $case['body']);
            $sql = $edit->sql($dialect);
            $db->prepare('UPDATE people SET ' . $sql->set() . ' WHERE ' . $sql->where())->execute($sql->values());
            $select = $db->prepare('SELECT * FROM people WHERE id = ?');
            $select->execute([$edit->id()]);
            $row = $people->read('')->respond([$select->fetch(PDO::FETCH_ASSOC)], 1)['rows'][0];
            foreach ($edit->changes() as $column => $value) {
                $held = $row[$column];
                if ($value === null) {
                    Check::same(null, $held, $column);
                } elseif ($people->column($column)['kind'] === 'decimal') {
                    Check::same($value, Plaidgrid\Rules::normalDecimal((string) $held), $column);
                } elseif (is_bool($held)) {
                    Check::same($value, $held ? 'true' : 'false', $column);
                } else {
                    Check::same($value, (string) $held, $column);
                }
            }
        });
    }
}

