<?php
// SPDX-License-Identifier: MIT
// The PHP adapter's tests, with no test framework to install: `php tests/run.php`. It runs the definition checks, the adapter's
// own promises and every shared case of spec/cases on SQLite (pdo_sqlite), plus MySQL 8 and PostgreSQL 16 when
// PLAIDGRID_MYSQL and PLAIDGRID_POSTGRES give their addresses (mysql://user:password@host:port/db). With
// PLAIDGRID_REQUIRE_DBS=1, a missing address fails the run instead of skipping. Exits 1 when anything fails.

declare(strict_types=1);

require __DIR__ . '/../autoload.php';

final class Check
{
    public static int $passed = 0;
    /** @var list<string> */
    public static array $failed = [];
    /** @var list<string> */
    public static array $skipped = [];

    public static function run(string $name, callable $test): void
    {
        try {
            $test();
            self::$passed++;
        } catch (Throwable $e) {
            self::$failed[] = $name . "\n    " . str_replace("\n", "\n    ", get_class($e) . ': ' . $e->getMessage());
        }
    }

    public static function same(mixed $expected, mixed $actual, string $what = ''): void
    {
        if ($expected !== $actual) {
            throw new RuntimeException(($what !== '' ? $what . ': ' : '') . 'expected ' . self::show($expected) . ', got ' . self::show($actual));
        }
    }

    public static function true(bool $value, string $what): void
    {
        if (!$value) {
            throw new RuntimeException($what);
        }
    }

    /** @param class-string<Throwable> $class */
    public static function throws(string $class, callable $call, ?callable $about = null): void
    {
        try {
            $call();
        } catch (Throwable $e) {
            if (!$e instanceof $class) {
                throw new RuntimeException('expected ' . $class . ', got ' . get_class($e) . ': ' . $e->getMessage());
            }
            if ($about !== null) {
                $about($e);
            }
            return;
        }
        throw new RuntimeException('expected ' . $class . ', nothing was thrown');
    }

    public static function show(mixed $value): string
    {
        return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION) ?: var_export($value, true);
    }
}

foreach (['define.php', 'adapter.php', 'cases.php'] as $file) {
    require __DIR__ . '/' . $file;
}

foreach (Check::$skipped as $line) {
    echo 'skipped: ', $line, "\n";
}
foreach (Check::$failed as $line) {
    echo 'FAILED: ', $line, "\n";
}
echo Check::$passed, ' passed, ', count(Check::$failed), ' failed, ', count(Check::$skipped), " skipped\n";
exit(Check::$failed === [] ? 0 : 1);
