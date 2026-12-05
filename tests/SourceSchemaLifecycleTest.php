<?php

namespace PaperleafTech\LaravelMigration\Tests;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use PaperleafTech\LaravelMigration\Commands\MigrationCommand;
use PaperleafTech\LaravelMigration\Jobs\MigrationJobSpawner;
use PaperleafTech\LaravelMigration\Tests\Fixtures\RecordingJob;

class SourceSchemaLifecycleTest extends TestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('laravel-migration.table_job_mapping', ['USERS' => RecordingJob::class]);
        // A persistent store, so a schema wrongly written to the cache would
        // survive between runs the way it does in production.
        $app['config']->set('cache.default', 'file');
    }

    protected function setUp(): void
    {
        parent::setUp();

        RecordingJob::reset();
        cache()->flush();
        $this->createJobsTable();
    }

    protected function tearDown(): void
    {
        cache()->flush();

        parent::tearDown();
    }

    public function test_a_missing_source_table_is_a_command_error_and_the_next_run_still_chunks_by_key(): void
    {
        $this->artisan('migration:run', ['table' => 'USERS', '--sync' => true])
            ->expectsOutputToContain('Table "USERS" was not found on connection "migration", has no columns, or could not be inspected (see the log).')
            ->assertFailed();

        Schema::connection('migration')->create('USERS', function ($table) {
            $table->integer('ID')->primary();
            $table->string('FNAME');
        });

        DB::connection('migration')->table('USERS')->insert([
            ['ID' => 1, 'FNAME' => 'a'],
            ['ID' => 2, 'FNAME' => 'b'],
            ['ID' => 3, 'FNAME' => 'c'],
        ]);

        $this->artisan('migration:run', ['table' => 'USERS', '--sync' => true, '--chunk-size' => 2])
            ->assertSuccessful();

        $ids = array_map(fn (object $item): int => $item->U_ID, RecordingJob::$items);
        sort($ids);

        $this->assertSame([1, 2, 3], $ids);

        $spawner = $this->spawner('USERS', 2);

        // Keyset chunking produces one boundary per chunk and counts distinct
        // keys; the unordered fallback would have no boundaries at all.
        $this->assertSame(2, $spawner->jobCount);
        $this->assertSame(3, $spawner->totalCount);
        $this->assertNotNull($this->property($spawner, 'keyColumn'));
    }

    public function test_a_missing_joined_table_is_named_in_the_error(): void
    {
        Schema::connection('migration')->create('USERS', function ($table) {
            $table->integer('ID')->primary();
        });

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Table "COMPANIES" was not found on connection "migration", has no columns, or could not be inspected (see the log).');

        $this->spawner('USERS', 100, [[
            'table' => 'COMPANIES',
            'first' => 'USERS.ID',
            'second' => 'COMPANIES.ID',
        ]]);
    }

    public function test_an_inspection_that_throws_puts_its_cause_in_the_error(): void
    {
        Schema::connection('migration')->create('USERS', function ($table) {
            $table->integer('ID')->primary();
        });

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Table "USERS" was not found on connection "migration", has no columns, or could not be inspected (see the log). Inspection failed: SQLSTATE[42000]: SELECT command denied');

        new class(RecordingJob::class, 'migration', 'USERS', MigrationCommand::getTableNameExpression('USERS'), [], [], 100, true) extends MigrationJobSpawner
        {
            protected function sourceColumns(string $table): array
            {
                return $this->rememberSchema($table, 'columns', fn (): array => throw new \RuntimeException('SQLSTATE[42000]: SELECT command denied'));
            }
        };
    }

    public function test_a_failed_index_read_on_the_base_table_is_an_error_not_a_keyless_table(): void
    {
        Schema::connection('migration')->create('USERS', function ($table) {
            $table->integer('ID')->primary();
        });

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Table "USERS" on connection "migration" could not have its indexes read (see the log). Inspection failed: SQLSTATE[42000]: SHOW command denied');

        new class(RecordingJob::class, 'migration', 'USERS', MigrationCommand::getTableNameExpression('USERS'), [], [], 100, true) extends MigrationJobSpawner
        {
            protected function sourceIndexes(string $table): array
            {
                return $this->rememberSchema($table, 'indexes', fn (): array => throw new \RuntimeException('SQLSTATE[42000]: SHOW command denied'));
            }
        };
    }

    public function test_a_table_that_simply_has_no_columns_keeps_the_plain_error(): void
    {
        try {
            $this->spawner('USERS');
            $this->fail('A missing table should be refused.');
        } catch (InvalidArgumentException $e) {
            $this->assertSame(
                'Table "USERS" was not found on connection "migration", has no columns, or could not be inspected (see the log).',
                $e->getMessage()
            );
        }
    }

    public function test_a_schema_change_between_spawners_is_picked_up(): void
    {
        Schema::connection('migration')->create('USERS', function ($table) {
            $table->integer('ID');
            $table->string('FNAME');
        });

        $this->assertNull($this->property($this->spawner('USERS'), 'keyColumn'));

        // Recreated rather than altered: adding a primary key to an existing
        // SQLite table needs the table-rebuilding alter support that early
        // Laravel 11 releases lack, which would leave the key unadded.
        Schema::connection('migration')->drop('USERS');
        Schema::connection('migration')->create('USERS', function ($table) {
            $table->integer('ID')->primary();
            $table->string('FNAME');
        });

        $this->assertSame('ID', $this->property($this->spawner('USERS'), 'keyColumn'));
    }

    public function test_schema_is_not_written_to_the_application_cache(): void
    {
        Schema::connection('migration')->create('USERS', function ($table) {
            $table->integer('ID')->primary();
        });

        $this->spawner('USERS');

        $this->assertFalse(cache()->has('laravel-migration:schema:migration:USERS:indexes'));
        $this->assertFalse(cache()->has('laravel-migration:schema:migration:USERS:columns'));
    }

    /**
     * No configuration produces a binding today: wheres are applied with
     * whereRaw() and joins compare columns. This guards against a future
     * change, or a subclass, that adds one.
     *
     * No primary key, so the offset fallback runs its count with real
     * bindings and only ships SQL once handle() builds the chunk queries. The
     * spawner has to refuse in its constructor anyway, where the command's
     * makeSpawner() turns an InvalidArgumentException into a clean error,
     * rather than in handle(), where it would surface as a stack trace.
     */
    public function test_a_bound_constraint_is_refused_before_any_chunk_is_planned(): void
    {
        Schema::connection('migration')->create('USERS', function ($table) {
            $table->integer('ID');
        });

        DB::connection('migration')->table('USERS')->insert(['ID' => 1]);

        try {
            new class(RecordingJob::class, 'migration', 'USERS', MigrationCommand::getTableNameExpression('USERS'), [], [], 100, true) extends MigrationJobSpawner
            {
                protected function applyConstraints(Builder $query): void
                {
                    $query->where('ID', '>', 0);
                }
            };
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('without their bindings', $e->getMessage());

            return;
        }

        $this->fail('The spawner must refuse a bound constraint when it is built, before handle() plans any chunk.');
    }

    public function test_a_bound_constraint_is_refused_on_the_keyset_boundary_query(): void
    {
        Schema::connection('migration')->create('USERS', function ($table) {
            $table->integer('ID')->primary();
        });

        DB::connection('migration')->table('USERS')->insert(['ID' => 1]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('without their bindings');

        new class(RecordingJob::class, 'migration', 'USERS', MigrationCommand::getTableNameExpression('USERS'), [], [], 100, true) extends MigrationJobSpawner
        {
            protected function applyConstraints(Builder $query): void
            {
                $query->where('ID', '>', 0);
            }
        };
    }

    private function spawner(string $table, int $chunkSize = 100, array $joins = []): MigrationJobSpawner
    {
        return new MigrationJobSpawner(
            RecordingJob::class,
            'migration',
            $table,
            MigrationCommand::getTableNameExpression($table),
            [],
            $joins,
            $chunkSize,
            true,
        );
    }

    private function property(object $object, string $name): mixed
    {
        $property = new \ReflectionProperty(MigrationJobSpawner::class, $name);
        $property->setAccessible(true);

        return $property->getValue($object);
    }
}
