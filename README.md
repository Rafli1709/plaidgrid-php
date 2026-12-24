# plaidgrid/plaidgrid (PHP)

The PHP adapter of plaidgrid. It reads the query the web table sends, checks every value by the same rules as the browser and the Node adapter, and gives back the pieces of a SQL statement for PDO on MySQL, PostgreSQL or SQLite. It never runs the statement. It needs PHP 8.1 or newer with mbstring, and no Composer packages at run time.

Version 0.2.0. Install with `composer require plaidgrid/plaidgrid`, or copy this folder and `require` its `autoload.php`; a [step-by-step PHP page](https://rafli1709.github.io/plaidgrid/manual/server-php.html) and the [reference](https://rafli1709.github.io/plaidgrid/servers.html#php) are on the docs site.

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
| `$table->readEdit($body)` | Reads a saved change `{ id, changes }`, as JSON text or the decoded array. Never throws on a visitor's input: `ok()`, `id()`, `changes()` and `problems()`. |
| `$edit->sql($dialect, $table = null)` | `set()`, `where()` and `values()` for an `UPDATE` of one row, or `null` when nothing valid changes. **Check who may change that row and those columns before running it.** |
| `$query->withPage($n)` | The same query on another page, for moving to the last page once the total is known. |
| `$query->enhanceAttributes($total, $src)` | `data-pg-src`, `data-pg-total` and `data-pg-query` for the `<table>` tag of a table the page prints, escaped for HTML, so the web table's `enhance()` can take it over while PHP keeps the paging. The query is the printed page's, moved to the last page past the end. |

The rows should be keyed by column id, so alias a column whose `dbColumn` differs: `SELECT c.name AS client`.

## A printed table the web table takes over

A PHP page can print one page of the table with its pager links, so it works with JavaScript off, and let the web table take it over while PHP keeps the paging. Print `enhanceAttributes()` in the `<table>` tag, a `data-pg-col` on each head cell and a `data-pg-id` on each row, and mark the printed pager and search form with `data-pg-for` and the table's id. The JSON comes from the same query code at another address (or the same one, answering JSON when asked):

```php
<form method="get" data-pg-for="invoices">…</form>
<table id="invoices" <?= $query->enhanceAttributes($total, '/api/invoices') ?>>
  <thead><tr><th data-pg-col="no">Invoice</th><th data-pg-col="amount">Amount</th></tr></thead>
  <tbody>
    <?php foreach ($query->respond($rows, $total)['rows'] as $row): ?>
      <tr data-pg-id="<?= $e($row['no']) ?>"><td><?= $e($row['no']) ?></td><td data-pg-value="<?= $e($row['amount']) ?>">Rp <?= $e(number_format((float) $row['amount'], 0, ',', '.')) ?></td></tr>
    <?php endforeach ?>
  </tbody>
</table>
<nav data-pg-for="invoices">… the links of $query->pagination($total) …</nav>
```

```js
enhance(document.getElementById('invoices'), { spec: invoicesJson, syncUrl: true });
```

Print `respond()`'s values, or put them in `data-pg-value` beside formatted text, and print every column the web table can show, so the printed rows hold the same values as the JSON ones. `demo/php/router.php` does all this at `/enhanced`; see `packages/dom/README.md` for the browser's side.

## The SQL it writes

The same as the Node adapter (`packages/server/README.md`): names only from the definition, quoted; every value a parameter, with casts for numbers (`CAST(? AS SIGNED)`, `CAST(? AS DECIMAL(24,6))` on MySQL, `CAST(? AS BIGINT)`, `CAST(? AS NUMERIC)` on PostgreSQL, `CAST(? AS INTEGER)`, `CAST(? AS NUMERIC)` on SQLite); yes/no as 1 and 0, or `'true'` and `'false'` on PostgreSQL; `LIKE` or `ILIKE` with `ESCAPE '!'`; empty values last. Where the database's collation decides is also the same, and `cases.skip.json` lists the same 5 cases for SQLite and for PostgreSQL.

## Tests

`php tests/run.php` (or `npm run test:php` from the repo root) needs no test framework. It runs the definition checks, the adapter's own tests and every shared case on SQLite. Set `PLAIDGRID_MYSQL=mysql://user:password@host:3306/db` and `PLAIDGRID_POSTGRES=postgres://user:password@host:5432/db` to run them on MySQL and PostgreSQL too; CI does, on PHP 8.1, 8.3 and 8.4.

## Publishing

Packagist reads a `composer.json` at the root of a repository, so this folder is published from its own read-only repository, a split of this one made at each release. The steps are in `RELEASING.md` at the repo root.
