<?php

namespace PaperleafTech\LaravelMigration\Tests;

use Illuminate\Support\Facades\DB;
use PaperleafTech\LaravelMigration\Jobs\MigrationJobSpawner;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionClass;
use ReflectionMethod;

/**
 * On MySQL and MariaDB a dot is part of the table name, so schema inspection
 * has to look the whole name up in the connection's database. Laravel 12's
 * schema builder splits it into database and table instead, which found
 * nothing for a legacy table such as LEGACY.USERS.
 *
 * The connections here never open a socket: pretend mode compiles the
 * inspection queries and records them without running them. MySqlSourceTest
 * covers the same path against real servers.
 */
class LiteralDotSchemaTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config()->set('database.connections.my', ['driver' => 'mysql', 'database' => 'legacy_db', 'prefix' => '']);
        config()->set('database.connections.maria', ['driver' => 'mariadb', 'database' => 'legacy_db', 'prefix' => '']);
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function inspections(): array
    {
        return [
            'mysql columns' => ['my', 'sourceColumns'],
            'mysql indexes' => ['my', 'sourceIndexes'],
            'mariadb columns' => ['maria', 'sourceColumns'],
            'mariadb indexes' => ['maria', 'sourceIndexes'],
        ];
    }

    #[DataProvider('inspections')]
    public function test_a_dotted_table_is_inspected_whole_in_the_connections_database(string $connection, string $method): void
    {
        $queries = $this->inspect($connection, $method, 'LEGACY.USERS');

        $this->assertCount(1, $queries);
        $this->assertStringContainsString("table_schema = 'legacy_db'", $queries[0]['query']);
        $this->assertStringContainsString("table_name = 'LEGACY.USERS'", $queries[0]['query']);
    }

    public function test_the_table_prefix_is_applied_to_the_whole_name(): void
    {
        config()->set('database.connections.my.prefix', 'old_');

        $queries = $this->inspect('my', 'sourceColumns', 'LEGACY.USERS');

        $this->assertStringContainsString("table_name = 'old_LEGACY.USERS'", $queries[0]['query']);
    }

    /**
     * Run one of the spawner's inspection methods in pretend mode and return
     * the queries it would have sent.
     *
     * @return array<int, array{query: string, bindings: array, time: float|null}>
     */
    private function inspect(string $connection, string $method, string $table): array
    {
        // Built without the constructor, which would inspect the table for
        // real and fail on the empty result pretend mode returns.
        $spawner = (new ReflectionClass(MigrationJobSpawner::class))->newInstanceWithoutConstructor();

        foreach (['conn' => $connection, 'table' => $table] as $property => $value) {
            (new ReflectionClass($spawner))->getProperty($property)->setValue($spawner, $value);
        }

        $read = new ReflectionMethod($spawner, $method);

        return DB::connection($connection)->pretend(fn () => $read->invoke($spawner, $table));
    }
}
