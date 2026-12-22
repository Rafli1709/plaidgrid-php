# plaidgrid/plaidgrid (PHP)

The PHP adapter of plaidgrid. It reads the query the web table sends, checks every value by the same rules as the browser and the Node adapter, and gives back the pieces of a SQL statement for PDO on MySQL, PostgreSQL or SQLite. It never runs the statement. It needs PHP 8.1 or newer with mbstring, and no Composer packages at run time.

```php
use Plaidgrid\Table;

require __DIR__ . '/vendor/autoload.php';            // or, without Composer: require 'plaidgrid/autoload.php';

$table = Table::fromJson(file_get_contents(__DIR__ . '/invoices.table.json'));
$query = $table->read($_SERVER['QUERY_STRING'] ?? ''); // $_GET also works
$sql   = $query->sql('mysql');                         // or $pdo->getAttribute(PDO::ATTR_DRIVER_NAME)

$where = $sql->where() !== '' ? ' WHERE ' . $sql->where() : '';
$count = $pdo->prepare('SELECT COUNT(*) FROM invoices' . $where);
$count->execute($sql->values());
$rows = $pdo->prepare('SELECT id, client, amount, due, status FROM invoices' . $where
    . ' ORDER BY ' . $sql->orderBy() . ' LIMIT ' . $sql->limit() . ' OFFSET ' . $sql->offset());
$rows->execute($sql->values());

header('Content-Type: application/json');
echo json_encode($query->respond($rows->fetchAll(PDO::FETCH_ASSOC), (int) $count->fetchColumn()));
```

Every placeholder is `?`, on PostgreSQL too: PDO turns them into `$1`, `$2` itself and does not bind a `$1` written in the SQL. `limit()` and `offset()` are whole numbers the adapter checked, so they can go straight into the SQL text.

Prefer the raw query string to `$_GET`. PHP keeps only the last of a name given twice (`status=open&status=late`), turns dots in names into `_`, and only keeps repeats written as `status[]=`, which plaidgrid does not send.

## What it gives

| Method | What it does |
|---|---|
| `Table::fromJson($json)`, `Table::fromArray($array)` | Checks a definition and throws `Plaidgrid\TableSpecError` naming the field (`$e->field`), with the same checks and field names as the core's `defineTable()`. |
| `$table->read($input)` | Reads a query string or an array. Never throws on a visitor's input: a wrong value is left out and listed in `problems()`. |
| `$query->search()`, `filters()`, `filter($name)`, `sort()`, `page()`, `perPage()` | The checked values, in their normal form. `sort()` is the default sort when none was asked. |
| `$query->problems()` | What was left out: `param`, `code` and `reason` for each, in reading order. |
| `$query->toQuery()` | The normal form as text, the same as the core's `toQuery()`, for links. |
| `$query->sql($dialect)` | `where()`, `values()`, `orderBy()`, `limit()`, `offset()`. Dialects: `mysql`, `pgsql` (or `postgres`), `sqlite`. |
| `$query->respond($rows, $total)` | The answer in response format v1. Values are put in the form the core reads: decimals as text, dates as YYYY-MM-DD, yes/no as `true` and `false`, whole numbers past 2^53 as text. |
| `$query->pagination($total)` | `page`, `pages`, `perPage`, `total`, `from`, `to` and `window` for a pager the page prints itself, the same window the web table shows. A page past the end becomes the last page. |
| `$query->withPage($n)` | The same query on another page, for moving to the last page once the total is known. |

The rows should be keyed by column id, so alias a column whose `dbColumn` differs: `SELECT c.name AS client`.

## The SQL it writes

The same as the Node adapter (`packages/server/README.md`): names only from the definition, quoted; every value a parameter, with casts for numbers (`CAST(? AS SIGNED)`, `CAST(? AS DECIMAL(24,6))` on MySQL, `CAST(? AS BIGINT)`, `CAST(? AS NUMERIC)` on PostgreSQL, `CAST(? AS INTEGER)`, `CAST(? AS NUMERIC)` on SQLite); yes/no as 1 and 0, or `'true'` and `'false'` on PostgreSQL; `LIKE` or `ILIKE` with `ESCAPE '!'`; empty values last. Where the database's collation decides is also the same, and `cases.skip.json` lists the same 5 cases for SQLite and for PostgreSQL.

## Tests

`php tests/run.php` (or `npm run test:php` from the repo root) needs no test framework. It runs the definition checks, the adapter's own tests and every shared case on SQLite. Set `PLAIDGRID_MYSQL=mysql://user:password@host:3306/db` and `PLAIDGRID_POSTGRES=postgres://user:password@host:5432/db` to run them on MySQL and PostgreSQL too; CI does, on PHP 8.1, 8.3 and 8.4.

## Publishing

Packagist reads a `composer.json` at the root of a repository, so this folder will need its own read-only repository (a split of the monorepo) when it is published. That waits for the release step.
