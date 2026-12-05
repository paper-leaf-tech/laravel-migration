<?php

namespace PaperleafTech\LaravelMigration\Tests;

use Illuminate\Console\OutputStyle;
use Illuminate\Console\View\Components\Factory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use PaperleafTech\LaravelMigration\Tests\Fixtures\InstantQueueCommand;
use PaperleafTech\LaravelMigration\Tests\Fixtures\NoopAfterJob;
use PaperleafTech\LaravelMigration\Tests\Fixtures\ScriptedQueueCommand;
use PaperleafTech\LaravelMigration\Tests\Fixtures\StallClockCommand;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

class SilentFailureTest extends TestCase
{
    private BufferedOutput $output;

    protected function setUp(): void
    {
        parent::setUp();

        $this->createJobsTable();

        Schema::connection('testing')->create('failed_jobs', function ($table) {
            $table->id();
            $table->string('uuid')->unique();
            $table->text('connection');
            $table->text('queue');
            $table->longText('payload');
            $table->longText('exception');
            $table->timestamp('failed_at')->useCurrent();
        });

        ScriptedQueueCommand::$queueCounts = [];
        ScriptedQueueCommand::$onPoll = null;
        StallClockCommand::$clock = 0.0;
        StallClockCommand::$secondsPerPause = 100;
    }

    public function test_a_failed_after_job_fails_the_run(): void
    {
        config([
            'laravel-migration.after_jobs' => [NoopAfterJob::class],
            'laravel-migration.table_dependency_groups' => [],
        ]);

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

        $command = $this->makeCommand(InstantQueueCommand::class);

        $this->assertFalse($command->migrateAllTables());
        $this->assertStringContainsString('1 job(s) failed', $this->output->fetch());
    }

    public function test_after_jobs_that_succeed_keep_the_run_successful(): void
    {
        config([
            'laravel-migration.after_jobs' => [NoopAfterJob::class],
            'laravel-migration.table_dependency_groups' => [],
        ]);

        ScriptedQueueCommand::$queueCounts = [1, 0];

        $this->assertTrue($this->makeCommand(InstantQueueCommand::class)->migrateAllTables());
    }

    public function test_an_error_other_than_a_missing_table_is_not_swallowed_when_counting_failures(): void
    {
        config(['queue.failed.database' => 'no_such_connection']);
        ScriptedQueueCommand::$queueCounts = [0];

        $command = $this->makeCommand(ScriptedQueueCommand::class);

        $this->expectException(\InvalidArgumentException::class);

        $command->awaitQueue($command->getOutput()->createProgressBar(1), 1);
    }

    public function test_a_stalled_queue_warns_once_and_keeps_waiting(): void
    {
        // Depth never moves for six polls (600 simulated seconds), then drains.
        ScriptedQueueCommand::$queueCounts = [3, 3, 3, 3, 3, 3, 3, 0];

        $command = $this->makeCommand(StallClockCommand::class);

        $this->assertTrue($command->awaitQueue($command->getOutput()->createProgressBar(1), 3));

        $output = $this->output->fetch();
        $this->assertSame(1, substr_count($output, 'No worker appears to be processing'));
        $this->assertStringContainsString('"database"', $output);
        $this->assertStringContainsString('"migrations"', $output);
        $this->assertSame([], ScriptedQueueCommand::$queueCounts, 'The wait carried on until the queue drained.');
    }

    public function test_a_queue_that_keeps_moving_never_warns(): void
    {
        ScriptedQueueCommand::$queueCounts = [9, 8, 7, 6, 5, 4, 3, 2, 1, 0];

        $command = $this->makeCommand(StallClockCommand::class);
        $command->awaitQueue($command->getOutput()->createProgressBar(1), 9);

        $this->assertStringNotContainsString('No worker appears', $this->output->fetch());
    }

    public function test_the_stall_clock_restarts_whenever_the_depth_changes(): void
    {
        // Two stalled stretches of 200s each, separated by a change: neither reaches 300s.
        ScriptedQueueCommand::$queueCounts = [3, 3, 3, 2, 2, 2, 0];

        $command = $this->makeCommand(StallClockCommand::class);
        $command->awaitQueue($command->getOutput()->createProgressBar(1), 3);

        $this->assertStringNotContainsString('No worker appears', $this->output->fetch());
    }

    public function test_a_misconfigured_failed_jobs_connection_fails_up_front(): void
    {
        config(['queue.failed.database' => 'no_such_connection']);

        $command = $this->makeCommand(InstantQueueCommand::class);

        $this->assertFalse($command->verifyEnvironment());
        $this->assertStringContainsString('no_such_connection', $this->output->fetch());
    }

    public function test_a_missing_failed_jobs_table_does_not_fail_verification(): void
    {
        Schema::connection('testing')->drop('failed_jobs');

        $this->assertTrue($this->makeCommand(InstantQueueCommand::class)->verifyEnvironment());
    }

    private function makeCommand(string $class): ScriptedQueueCommand
    {
        $command = new $class;
        $command->setLaravel($this->app);

        $this->output = new BufferedOutput;
        $style = new OutputStyle(new ArrayInput([]), $this->output);
        $command->setOutput($style);

        // Command::run() normally builds the components factory.
        $components = new \ReflectionProperty($command, 'components');
        $components->setValue($command, new Factory($style));

        return $command;
    }
}
