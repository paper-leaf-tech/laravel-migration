<?php

namespace PaperleafTech\LaravelMigration\Tests;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use PaperleafTech\LaravelMigration\Commands\MigrationCommand;
use PaperleafTech\LaravelMigration\Tests\Fixtures\InstantQueueCommand;
use PaperleafTech\LaravelMigration\Tests\Fixtures\RecordingJob;
use PaperleafTech\LaravelMigration\Tests\Fixtures\ScriptedQueueCommand;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The up-front checks that only matter to some kinds of run are made only
 * for those runs: reading failed jobs when the command will wait on the
 * queue, and after-job classes when the run is --all.
 */
class ScopedVerificationTest extends TestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('laravel-migration.table_job_mapping', ['USERS' => RecordingJob::class]);
        $app['config']->set('laravel-migration.table_dependency_groups', [['USERS']]);
        $app['config']->set('laravel-migration.after_jobs', []);
    }

    protected function setUp(): void
    {
        parent::setUp();

        RecordingJob::reset();
        $this->createJobsTable();

        Schema::connection('migration')->create('USERS', function ($table) {
            $table->integer('ID')->primary();
        });
        DB::connection('migration')->table('USERS')->insert([['ID' => 1], ['ID' => 2]]);
    }

    /**
     * @return array<string, array{0: array<string, mixed>}>
     */
    public static function runsThatDoNotWait(): array
    {
        return [
            'single table in process' => [['table' => 'USERS']],
            'single table, --queue --sync' => [['table' => 'USERS', '--queue' => true, '--sync' => true]],
            'single table, --queue --no-wait' => [['table' => 'USERS', '--queue' => true, '--no-wait' => true]],
            'single table, --queue --dry-run' => [['table' => 'USERS', '--queue' => true, '--dry-run' => true]],
            '--all --sync' => [['--all' => true, '--sync' => true]],
            '--all --no-wait' => [['--all' => true, '--no-wait' => true]],
            '--all --dry-run' => [['--all' => true, '--dry-run' => true]],
        ];
    }

    #[DataProvider('runsThatDoNotWait')]
    public function test_a_run_that_does_not_wait_does_not_need_readable_failed_jobs(array $parameters): void
    {
        config(['queue.failed.database' => 'no_such_connection']);

        $this->artisan('migration:run', $parameters)
            ->doesntExpectOutputToContain('Failed jobs cannot be read')
            ->assertSuccessful();
    }

    /**
     * @return array<string, array{0: array<string, mixed>}>
     */
    public static function runsThatWait(): array
    {
        return [
            'single table, --queue' => [['table' => 'USERS', '--queue' => true]],
            '--all' => [['--all' => true]],
        ];
    }

    #[DataProvider('runsThatWait')]
    public function test_a_run_that_waits_still_checks_failed_jobs_before_dispatching(array $parameters): void
    {
        config(['queue.failed.database' => 'no_such_connection']);

        $this->artisan('migration:run', $parameters)
            ->expectsOutputToContain('Failed jobs cannot be read from the "no_such_connection" database connection')
            ->assertFailed();

        $this->assertSame(0, DB::connection('testing')->table('jobs')->count(), 'Nothing was dispatched.');
    }

    public function test_a_single_table_run_does_not_validate_after_jobs(): void
    {
        config(['laravel-migration.after_jobs' => ['App\\Jobs\\DoesNotExist']]);

        $this->artisan('migration:run', ['table' => 'USERS'])
            ->doesntExpectOutputToContain('App\\Jobs\\DoesNotExist')
            ->assertSuccessful();

        $this->assertCount(2, RecordingJob::$items);
    }

    public function test_an_all_run_still_validates_after_jobs_before_migrating(): void
    {
        config(['laravel-migration.after_jobs' => ['App\\Jobs\\DoesNotExist']]);

        $this->artisan('migration:run', ['--all' => true, '--sync' => true])
            ->expectsOutputToContain('The after job "App\\Jobs\\DoesNotExist" is not a valid class.')
            ->assertFailed();

        $this->assertSame([], RecordingJob::$items, 'No table was migrated.');
    }

    public function test_a_queued_single_table_whose_wait_fails_still_prints_its_summary(): void
    {
        Schema::connection('testing')->create('failed_jobs', function ($table) {
            $table->id();
            $table->string('uuid')->unique();
            $table->text('connection');
            $table->text('queue');
            $table->longText('payload');
            $table->longText('exception');
            $table->timestamp('failed_at')->useCurrent();
        });

        // The table was planned and dispatched; one of its jobs then failed.
        ScriptedQueueCommand::$queueCounts = [1, 0];
        ScriptedQueueCommand::$onPoll = function (int $remaining): void {
            if ($remaining === 0) {
                DB::connection('testing')->table('failed_jobs')->insert([
                    'uuid' => (string) Str::uuid(),
                    'connection' => 'database',
                    'queue' => 'migrations',
                    'payload' => '{}',
                    'exception' => 'boom',
                ]);
            }
        };
        $this->app->bind(MigrationCommand::class, InstantQueueCommand::class);

        try {
            $this->artisan('migration:run', ['table' => 'USERS', '--queue' => true])
                ->expectsOutputToContain('1 job(s) failed')
                ->expectsOutputToContain('Migrated 2 rows from 1 table in 1 job')
                ->assertFailed();
        } finally {
            ScriptedQueueCommand::$queueCounts = [];
            ScriptedQueueCommand::$onPoll = null;
        }
    }

    public function test_a_queued_single_table_that_cannot_be_planned_prints_no_summary(): void
    {
        Schema::connection('migration')->drop('USERS');

        $this->artisan('migration:run', ['table' => 'USERS', '--queue' => true])
            ->expectsOutputToContain('Table "USERS" was not found on connection "migration"')
            ->doesntExpectOutputToContain('Migrated 0 rows')
            ->assertFailed();
    }
}
