<?php

declare(strict_types=1);

namespace ReynoTECH\QueryBuilderCustom\Tests\Filters;

use Carbon\CarbonImmutable;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Facade;
use PHPUnit\Framework\TestCase;
use ReynoTECH\QueryBuilderCustom\Filters\DateFilter;
use ReynoTECH\QueryBuilderCustom\Filters\DateTimeFilter;

/**
 * Day and month filters compare the bare column, so an index on it is usable.
 * They must keep reading exactly the rows `DATE(column)`, `MONTH(column)` and
 * `YEAR(column)` read before: each case below runs the filter and that old
 * SQL side by side, on DATE, DATETIME(6) and TIMESTAMP(6) columns.
 */
final class DateFilterIndexMysqlTest extends TestCase
{
    private const MOMENTS = [
        '2024-02-28 23:59:59.999999',
        '2024-02-29 00:00:00.000000',
        '2024-02-29 12:00:00.000000',
        '2024-02-29 23:59:59.999999',
        '2024-03-01 00:00:00.000000',
        '2025-12-31 23:59:59.999999',
        '2026-01-01 00:00:00.000000',
        '2026-01-31 23:59:59.000000',
        '2026-02-01 00:00:00.000000',
        null,
    ];

    private string $table;

    protected function setUp(): void
    {
        parent::setUp();
        $this->requireMysql();

        Capsule::statement("SET time_zone = '+00:00'");
        config(['query_builder_custom.filters.boolean_expressions.timezone' => 'UTC']);
        CarbonImmutable::setTestNow('2026-01-01 12:00:00 UTC');

        $this->table = 'date_index_' . bin2hex(random_bytes(4));
        Capsule::schema()->create($this->table, function (Blueprint $table): void {
            $table->increments('id');
            $table->date('day')->nullable()->index('day_index');
            $table->dateTime('at', 6)->nullable()->index('at_index');
            $table->timestamp('ts', 6)->nullable()->index('ts_index');
        });

        Capsule::table($this->table)->insert(array_map(static fn (?string $moment): array => [
            'day' => $moment === null ? null : substr($moment, 0, 10),
            'at' => $moment,
            'ts' => $moment,
        ], self::MOMENTS));
        DateIndexModel::setTestTable($this->table);
    }

    protected function tearDown(): void
    {
        Capsule::schema()->dropIfExists($this->table);
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    /** @return iterable<string, array{string, string, string, list<string>}> */
    public static function cases(): iterable
    {
        foreach (['2024-02-29', '2026-01-01', '2030-01-01'] as $day) {
            yield "eq $day" => ['eq', $day, 'DATE(:col) = ?', [$day]];
        }

        foreach (['<>' => 'neq', '<' => 'lt', '<=' => 'lte', '>' => 'gt', '>=' => 'gte'] as $sql => $operator) {
            foreach (['2024-02-29', '2026-01-01'] as $day) {
                yield "$operator $day" => [$operator, $day, "DATE(:col) $sql ?", [$day]];
            }
        }

        foreach ([['2024-02-29', '2024-03-01'], ['2025-12-31', '2026-01-01'], ['2026-01-01', '2025-12-31']] as [$from, $to]) {
            yield "bw $from,$to" => ['bw', "$from,$to", 'DATE(:col) BETWEEN ? AND ?', [$from, $to]];
        }
        yield 'bw one day' => ['bw', '2024-02-29', 'DATE(:col) BETWEEN ? AND ?', ['2024-02-29', '2024-02-29']];

        yield 'in' => ['in', '2024-02-28,2026-01-01', 'DATE(:col) IN (?, ?)', ['2024-02-28', '2026-01-01']];

        foreach (['2024-02' => [2, 2024], '2025-12' => [12, 2025], '2026-01' => [1, 2026]] as $month => [$m, $y]) {
            yield "my $month" => ['my', $month, 'MONTH(:col) = ? AND YEAR(:col) = ?', [(string) $m, (string) $y]];
        }

        foreach ([['2024-02', '2024-03', 202402, 202403], ['2025-12', '2026-01', 202512, 202601], ['2026-01', '2025-12', 202601, 202512]] as [$from, $to, $a, $b]) {
            yield "bmy $from,$to" => ['bmy', "$from,$to", '(YEAR(:col) * 100 + MONTH(:col)) BETWEEN ? AND ?', [(string) $a, (string) $b]];
        }

        $relative = [
            'today' => ['2026-01-01', '2026-01-01'],
            'yesterday' => ['2025-12-31', '2025-12-31'],
            'last_7_days' => ['2025-12-26', '2026-01-01'],
            'this_month' => ['2026-01-01', '2026-01-31'],
            'last_month' => ['2025-12-01', '2025-12-31'],
            'last_year' => ['2025-01-01', '2025-12-31'],
        ];
        foreach ($relative as $preset => $range) {
            yield "relative $preset" => ['relative', $preset, 'DATE(:col) BETWEEN ? AND ?', $range];
        }
    }

    /**
     * @dataProvider cases
     * @param list<string> $bindings
     */
    public function test_reads_the_rows_the_wrapped_column_read(string $operator, string $value, string $oldSql, array $bindings): void
    {
        $filter = new DateFilter('Y-m-d', 'Y-m');

        foreach (['day', 'at', 'ts'] as $column) {
            $expected = Capsule::table($this->table)
                ->whereRaw(str_replace(':col', "`{$column}`", $oldSql), $bindings)
                ->orderBy('id')
                ->pluck('id')
                ->all();

            $this->assertSame($expected, $this->apply($filter, [$operator, $value], $column), "$operator $value on $column");
        }
    }

    public function test_the_index_on_the_column_can_be_used(): void
    {
        $filter = new DateFilter('Y-m-d', 'Y-m');

        foreach ([['eq', '2024-02-29'], ['lte', '2024-02-29'], ['bw', '2024-02-29,2024-03-01'], ['my', '2024-02'], ['relative', 'this_month']] as $condition) {
            foreach (['day' => 'day_index', 'at' => 'at_index', 'ts' => 'ts_index'] as $column => $index) {
                $query = DateIndexModel::query();
                $filter($query, $condition, $column);

                $plan = Capsule::selectOne('EXPLAIN ' . $query->toSql(), $query->getBindings());
                $this->assertStringContainsString($index, (string) $plan->possible_keys, implode(' ', $condition) . " on $column");
            }
        }

        $wrapped = Capsule::selectOne("EXPLAIN SELECT * FROM `{$this->table}` WHERE DATE(`at`) = ?", ['2024-02-29']);
        $this->assertNull($wrapped->possible_keys, 'a function around the column hides its index');
    }

    public function test_with_time_the_moment_is_compared_as_it_is(): void
    {
        $filter = new DateTimeFilter('Y-m-d H:i:s');

        $this->assertSame([3], $this->apply($filter, ['eq', '2024-02-29 12:00:00'], 'at'));
        $this->assertSame([1, 2], $this->apply($filter, ['lt', '2024-02-29 12:00:00'], 'at'));
        $this->assertSame([3, 4, 5], $this->apply($filter, ['bw', '2024-02-29 12:00:00,2024-03-01 00:00:00'], 'at'));
        $this->assertSame([2, 3], $this->apply($filter, ['in', '2024-02-29 00:00:00,2024-02-29 12:00:00'], 'at'));
        $this->assertSame([6, 7], $this->apply($filter, ['relative', 'last_7_days'], 'at'));
    }

    /** @return list<int> */
    private function apply(object $filter, mixed $value, string $column): array
    {
        $query = DateIndexModel::query()->orderBy('id');
        $filter($query, $value, $column);

        return $query->pluck('id')->all();
    }

    private function requireMysql(): void
    {
        $host = getenv('MYSQL_HOST') ?: getenv('DB_HOST');
        $database = getenv('MYSQL_DATABASE') ?: getenv('DB_DATABASE');
        $username = getenv('MYSQL_USERNAME') ?: getenv('DB_USERNAME');

        if (! $host || ! $database || ! $username) {
            $this->markTestSkipped('MySQL not configured. Set MYSQL_* or DB_* env vars.');
        }

        $capsule = new Capsule();
        $capsule->addConnection([
            'driver' => 'mysql',
            'host' => $host,
            'port' => (int) (getenv('MYSQL_PORT') ?: getenv('DB_PORT') ?: 3306),
            'database' => $database,
            'username' => $username,
            'password' => getenv('MYSQL_PASSWORD') ?: getenv('DB_PASSWORD') ?: '',
            'charset' => 'utf8mb4',
            'collation' => 'utf8mb4_unicode_ci',
            'prefix' => '',
            'strict' => true,
        ]);
        $capsule->setAsGlobal();
        $capsule->bootEloquent();
        $container = $capsule->getContainer();
        $container->instance('db', $capsule->getDatabaseManager());
        Facade::setFacadeApplication($container);

        try {
            Capsule::connection()->getPdo();
        } catch (\Throwable $e) {
            $this->markTestSkipped('MySQL not available: ' . $e->getMessage());
        }
    }
}

final class DateIndexModel extends \Illuminate\Database\Eloquent\Model
{
    public $timestamps = false;

    protected $guarded = [];

    protected static string $dynamicTable = 'tests';

    public static function setTestTable(string $table): void
    {
        static::$dynamicTable = $table;
    }

    public function getTable(): string
    {
        return static::$dynamicTable;
    }
}
