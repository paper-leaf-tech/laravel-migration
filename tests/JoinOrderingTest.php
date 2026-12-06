<?php

namespace PaperleafTech\LaravelMigration\Tests;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use PaperleafTech\LaravelMigration\Commands\MigrationCommand;
use PaperleafTech\LaravelMigration\Jobs\MigrationJobSpawner;
use PaperleafTech\LaravelMigration\Tests\Fixtures\RecordingJob;
use ReflectionMethod;
use ReflectionProperty;

class JoinOrderingTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        RecordingJob::reset();
        cache()->flush();
        $this->createJobsTable();
    }

    public function test_the_fallback_order_includes_the_joined_tables_primary_key(): void
    {
        Schema::connection('migration')->create('USERS', function ($table) {
            $table->integer('REGION');
            $table->integer('NUM');
            $table->primary(['REGION', 'NUM']);
        });
        Schema::connection('migration')->create('ORDERS', function ($table) {
            $table->integer('ID')->primary();
            $table->integer('USER_REGION')->nullable();
            $table->integer('USER_NUM')->nullable();
        });

        $order = $this->fallbackOrderBy($this->spawn('left', [['table' => 'ORDERS', 'first' => 'USERS.REGION', 'second' => 'ORDERS.USER_REGION']]));

        $this->assertSame('"USERS"."REGION" asc, "USERS"."NUM" asc, "ORDERS"."ID" asc', $order);
    }

    public function test_a_right_join_delivers_unmatched_rows_once_with_chunk_size_one(): void
    {
        $this->createUsersAndOrders();

        $this->spawn('right', chunkSize: 1)->handle();

        $this->assertSame([10, 11, 12], $this->deliveredOrderIds());
    }

    public function test_a_right_join_delivers_unmatched_rows_once_with_a_large_chunk_size(): void
    {
        $this->createUsersAndOrders();

        $this->spawn('right', chunkSize: 500)->handle();

        $this->assertSame([10, 11, 12], $this->deliveredOrderIds());
    }

    public function test_a_right_join_has_no_key_column_but_the_same_left_join_does(): void
    {
        $this->createUsersAndOrders();

        $this->assertNull($this->keyColumn($this->spawn('right')));
        $this->assertNull($this->keyColumn($this->spawn('full')));
        $this->assertSame('ID', $this->keyColumn($this->spawn('left')));
        $this->assertSame('ID', $this->keyColumn($this->spawn(null)));
    }

    public function test_the_join_type_is_trimmed_and_case_insensitive(): void
    {
        $this->createUsersAndOrders();

        $this->assertNull($this->keyColumn($this->spawn('  RIGHT OUTER ')));
        $this->assertNull($this->keyColumn($this->spawn('Full Outer')));
        $this->assertSame('ID', $this->keyColumn($this->spawn('LEFT OUTER')));
    }

    public function test_a_joined_table_without_a_primary_key_is_skipped_with_a_warning(): void
    {
        Schema::connection('migration')->create('USERS', function ($table) {
            $table->integer('ID')->primary();
        });
        Schema::connection('migration')->create('ORDERS', function ($table) {
            $table->integer('OID');
            $table->integer('USER_ID')->nullable();
        });

        Log::spy();

        $order = $this->fallbackOrderBy($this->spawn('left'));

        $this->assertSame('"USERS"."ID" asc', $order);

        Log::shouldHaveReceived('warning')
            ->withArgs(fn (string $message): bool => str_contains($message, 'is joined to table "ORDERS", which has no primary key')
                && str_contains($message, 'not ordered deterministically'))
            ->once();
    }

    public function test_a_keyset_run_reads_no_joined_table_indexes(): void
    {
        $this->createUsersAndOrders();

        $spawner = $this->spawn('left');
        $memo = (new ReflectionProperty(MigrationJobSpawner::class, 'schemaMemo'))->getValue($spawner);

        $this->assertArrayNotHasKey('ORDERS', $memo['indexes'] ?? []);
    }

    private function createUsersAndOrders(): void
    {
        Schema::connection('migration')->create('USERS', function ($table) {
            $table->integer('ID')->primary();
        });
        Schema::connection('migration')->create('ORDERS', function ($table) {
            $table->integer('ID')->primary();
            $table->integer('USER_ID')->nullable();
        });

        DB::connection('migration')->table('USERS')->insert([['ID' => 1], ['ID' => 2]]);
        DB::connection('migration')->table('ORDERS')->insert([
            ['ID' => 10, 'USER_ID' => 1],
            ['ID' => 11, 'USER_ID' => null],
            ['ID' => 12, 'USER_ID' => null],
        ]);
    }

    /**
     * @return array<string, string>
     */
    private function join(?string $type): array
    {
        $join = ['table' => 'ORDERS', 'first' => 'USERS.ID', 'second' => 'ORDERS.USER_ID'];

        if ($type !== null) {
            $join['type'] = $type;
        }

        return $join;
    }

    private function spawn(?string $type, ?array $joins = null, int $chunkSize = 500): MigrationJobSpawner
    {
        return new MigrationJobSpawner(
            RecordingJob::class,
            'migration',
            'USERS',
            MigrationCommand::getTableNameExpression('USERS'),
            [],
            $joins ?? [$this->join($type)],
            $chunkSize,
            true,
        );
    }

    private function fallbackOrderBy(MigrationJobSpawner $spawner): ?string
    {
        return (new ReflectionMethod(MigrationJobSpawner::class, 'getFallbackOrderBy'))->invoke($spawner);
    }

    private function keyColumn(MigrationJobSpawner $spawner): ?string
    {
        return (new ReflectionProperty(MigrationJobSpawner::class, 'keyColumn'))->getValue($spawner);
    }

    /**
     * @return array<int, int>
     */
    private function deliveredOrderIds(): array
    {
        $ids = array_map(fn ($item): int => (int) $item->O_ID, RecordingJob::$items);
        sort($ids);

        return $ids;
    }
}
