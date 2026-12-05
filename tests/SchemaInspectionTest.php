<?php

namespace PaperleafTech\LaravelMigration\Tests;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PaperleafTech\LaravelMigration\Commands\MigrationCommand;
use PaperleafTech\LaravelMigration\Jobs\MigrationJobSpawner;
use PaperleafTech\LaravelMigration\Tests\Fixtures\RecordingJob;

class SchemaInspectionTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        RecordingJob::reset();
        cache()->flush();

        Schema::connection('migration')->create('USERS', function ($table) {
            $table->integer('ID')->primary();
            $table->string('FNAME');
        });

        for ($i = 1; $i <= 300; $i++) {
            DB::connection('migration')->table('USERS')->insert(['ID' => $i, 'FNAME' => "N{$i}"]);
        }
    }

    public function test_dispatching_chunks_does_not_re_read_the_source_schema(): void
    {
        $spawner = $this->spawner();

        DB::connection('migration')->flushQueryLog();
        DB::connection('migration')->enableQueryLog();

        $spawner->handle();

        $this->assertSame(
            [],
            $this->schemaQueries(),
            'handle() must reuse the schema the constructor already read.'
        );
    }

    public function test_each_schema_kind_is_read_once_per_table_within_one_spawner(): void
    {
        DB::connection('migration')->flushQueryLog();
        DB::connection('migration')->enableQueryLog();

        $this->spawner();

        $queries = $this->schemaQueries();

        $this->assertNotEmpty($queries);
        $this->assertSame($queries, array_values(array_unique($queries)));
    }

    public function test_a_second_spawner_reads_the_schema_afresh(): void
    {
        $this->spawner();

        DB::connection('migration')->flushQueryLog();
        DB::connection('migration')->enableQueryLog();

        $this->spawner();

        $this->assertNotSame(
            [],
            $this->schemaQueries(),
            'Schema is held per instance, never across runs, so a legacy schema change is seen.'
        );
    }

    /**
     * @return array<int, string>
     */
    private function schemaQueries(): array
    {
        return array_values(array_filter(
            array_map(
                fn (array $q): string => $q['query'],
                DB::connection('migration')->getQueryLog()
            ),
            fn (string $sql): bool => str_contains($sql, 'pragma_table_xinfo')
                || str_contains($sql, 'sqlite_master')
        ));
    }

    private function spawner(): MigrationJobSpawner
    {
        return new MigrationJobSpawner(
            RecordingJob::class,
            'migration',
            'USERS',
            MigrationCommand::getTableNameExpression('USERS'),
            [],
            [],
            100,
            true,
        );
    }
}
