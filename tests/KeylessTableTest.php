<?php

namespace PaperleafTech\LaravelMigration\Tests;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PaperleafTech\LaravelMigration\Commands\MigrationCommand;
use PaperleafTech\LaravelMigration\Jobs\MigrationJobSpawner;
use PaperleafTech\LaravelMigration\Tests\Fixtures\RecordingJob;
use ReflectionProperty;

class KeylessTableTest extends TestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('laravel-migration.table_job_mapping', ['LEDGER' => RecordingJob::class]);
        $app['config']->set('laravel-migration.table_dependency_groups', [['LEDGER']]);
        $app['config']->set('laravel-migration.default_chunk_size', 3);
    }

    protected function setUp(): void
    {
        parent::setUp();

        RecordingJob::reset();
        cache()->flush();
        $this->createJobsTable();
    }

    public function test_a_table_with_no_key_at_all_runs_as_one_job_that_delivers_every_row_once(): void
    {
        $this->createLedger(fn ($t) => $t->integer('NUM'));

        $spawner = $this->spawn();
        $spawner->handle();

        $this->assertTrue($spawner->singleChunk);
        $this->assertSame(1, $spawner->jobCount);
        $this->assertSame(7, $spawner->totalCount);
        $this->assertSame(range(1, 7), $this->deliveredNumbers());
    }

    public function test_an_empty_keyless_table_plans_no_jobs(): void
    {
        $this->createLedger(fn ($t) => $t->integer('NUM'), rows: 0);

        $spawner = $this->spawn();

        $this->assertTrue($spawner->singleChunk);
        $this->assertSame(0, $spawner->jobCount);
    }

    public function test_a_non_null_unique_index_is_used_as_the_key(): void
    {
        $this->createLedger(fn ($t) => $t->integer('NUM')->unique());

        $spawner = $this->spawn();
        $spawner->handle();

        $this->assertFalse($spawner->singleChunk);
        $this->assertSame(3, $spawner->jobCount);
        $this->assertSame(range(1, 7), $this->deliveredNumbers());
        $this->assertSame('NUM', (new ReflectionProperty(MigrationJobSpawner::class, 'keyColumn'))->getValue($spawner));
    }

    public function test_a_unique_index_on_a_nullable_column_is_not_a_key(): void
    {
        $this->createLedger(fn ($t) => $t->integer('NUM')->nullable()->unique());

        $spawner = $this->spawn();

        $this->assertTrue($spawner->singleChunk);
        $this->assertSame(1, $spawner->jobCount);
    }

    public function test_the_unique_index_with_the_fewest_columns_wins(): void
    {
        $this->createLedger(function ($t) {
            $t->integer('NUM');
            $t->integer('OTHER');
            $t->unique(['NUM', 'OTHER']);
            $t->unique(['OTHER']);
        });

        $columns = new ReflectionProperty(MigrationJobSpawner::class, 'primaryKeyColumns');

        $this->assertSame(['OTHER'], $columns->getValue($this->spawn()));
    }

    public function test_a_dry_run_warns_that_a_keyless_table_runs_as_one_job(): void
    {
        $this->createLedger(fn ($t) => $t->integer('NUM'));

        $output = $this->runMigration(['--all' => true, '--dry-run' => true]);

        $this->assertStringContainsString('LEDGER has no primary key or non-null unique index, so it runs as one job', $output);
    }

    public function test_a_normal_run_warns_that_a_keyless_table_runs_as_one_job(): void
    {
        $this->createLedger(fn ($t) => $t->integer('NUM'));

        $output = $this->runMigration(['--all' => true, '--sync' => true]);

        $this->assertStringContainsString('LEDGER has no primary key or non-null unique index, so it runs as one job', $output);
    }

    public function test_an_empty_keyless_table_gets_no_single_job_warning(): void
    {
        $this->createLedger(fn ($t) => $t->integer('NUM'), rows: 0);

        $output = $this->runMigration(['--all' => true, '--dry-run' => true]);

        $this->assertStringNotContainsString('runs as one job', $output);
    }

    public function test_a_table_with_a_usable_key_gets_no_single_job_warning(): void
    {
        $this->createLedger(fn ($t) => $t->integer('NUM')->unique());

        $output = $this->runMigration(['--all' => true, '--dry-run' => true]);

        $this->assertStringNotContainsString('runs as one job', $output);
    }

    private function createLedger(\Closure $columns, int $rows = 7): void
    {
        Schema::connection('migration')->create('LEDGER', function ($table) use ($columns) {
            $columns($table);
            $table->string('NOTE')->nullable();
        });

        for ($i = 1; $i <= $rows; $i++) {
            $row = ['NUM' => $i];

            if (Schema::connection('migration')->hasColumn('LEDGER', 'OTHER')) {
                $row['OTHER'] = $i;
            }

            DB::connection('migration')->table('LEDGER')->insert($row);
        }
    }

    /**
     * @return array<int, int>
     */
    private function deliveredNumbers(): array
    {
        $numbers = array_map(fn ($item): int => (int) $item->L_NUM, RecordingJob::$items);
        sort($numbers);

        return $numbers;
    }

    private function spawn(): MigrationJobSpawner
    {
        return new MigrationJobSpawner(
            RecordingJob::class,
            'migration',
            'LEDGER',
            MigrationCommand::getTableNameExpression('LEDGER'),
            [],
            [],
            3,
            true,
        );
    }

    private function runMigration(array $arguments): string
    {
        $this->assertSame(0, Artisan::call('migration:run', $arguments));

        return Artisan::output();
    }
}
