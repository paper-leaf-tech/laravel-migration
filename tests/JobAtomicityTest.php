<?php

namespace PaperleafTech\LaravelMigration\Tests;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PaperleafTech\LaravelMigration\Tests\Fixtures\FailingWriteJob;
use PaperleafTech\LaravelMigration\Tests\Fixtures\SqliteTransactionalRowJob;
use PaperleafTech\LaravelMigration\Tests\Fixtures\SqliteTransactionalWriteJob;

/**
 * The suite's destinations are SQLite, where the chunk transaction is off by
 * default. The rollback, commit and connection tests therefore use jobs that
 * override runsInTransaction() to turn it back on, which is the documented
 * way to do so and exercises the same handle() path a MySQL, MariaDB or
 * PostgreSQL writer takes by default.
 */
class JobAtomicityTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        foreach (['testing', 'migration'] as $connection) {
            Schema::connection($connection)->create('users', function ($table) {
                $table->id();
                $table->string('name')->nullable();
                $table->integer('mig_customer_id')->nullable();
            });
        }

        // Configured but never connected: only its driver name is read.
        config()->set('database.connections.my', ['driver' => 'mysql', 'database' => 'destination', 'prefix' => '']);
    }

    public function test_a_failing_chunk_leaves_nothing_behind_and_rethrows(): void
    {
        try {
            (new SqliteTransactionalWriteJob)->handle();
            $this->fail('The failure must propagate so the queue records it.');
        } catch (\RuntimeException $e) {
            $this->assertSame('chunk failed', $e->getMessage());
        }

        $this->assertSame(0, DB::connection('testing')->table('users')->count());
    }

    public function test_a_sqlite_writer_runs_the_chunk_without_a_transaction_by_default(): void
    {
        try {
            (new FailingWriteJob)->handle();
            $this->fail('The failure must propagate so the queue records it.');
        } catch (\RuntimeException $e) {
            $this->assertSame('chunk failed', $e->getMessage());
        }

        $this->assertSame(
            1,
            DB::connection('testing')->table('users')->count(),
            'With no transaction, the row written before the failure stays.'
        );
    }

    public function test_a_sqlite_writer_is_judged_not_to_need_the_transaction(): void
    {
        $this->assertFalse((new FailingWriteJob)->wouldRunInTransaction());
    }

    public function test_a_non_sqlite_writer_runs_the_chunk_in_a_transaction_by_default(): void
    {
        $job = new FailingWriteJob;
        $job->destination = 'my';

        $this->assertTrue($job->wouldRunInTransaction());
    }

    public function test_opting_out_is_honoured_on_a_non_sqlite_writer(): void
    {
        $job = (new FailingWriteJob)->makeNonTransactional();
        $job->destination = 'my';

        $this->assertFalse($job->wouldRunInTransaction());
    }

    public function test_a_non_transactional_job_keeps_what_it_wrote_before_failing(): void
    {
        try {
            (new SqliteTransactionalWriteJob)->makeNonTransactional()->handle();
        } catch (\RuntimeException) {
        }

        $this->assertSame(1, DB::connection('testing')->table('users')->count());
    }

    public function test_a_successful_chunk_commits(): void
    {
        $job = new SqliteTransactionalWriteJob;
        $job->fail = false;
        $job->handle();

        $this->assertSame(2, DB::connection('testing')->table('users')->count());
        $this->assertSame(0, DB::connection('testing')->transactionLevel());
    }

    public function test_the_transaction_is_on_the_connection_the_writer_uses(): void
    {
        $job = new SqliteTransactionalWriteJob;
        $job->destination = 'migration';

        try {
            $job->handle();
        } catch (\RuntimeException) {
        }

        $this->assertSame(0, DB::connection('migration')->table('users')->count());
    }

    public function test_a_chunk_read_from_the_source_rolls_back_when_it_fails_midway(): void
    {
        Schema::connection('migration')->create('LEGACY', function ($table) {
            $table->integer('ID')->primary();
        });
        DB::connection('migration')->table('LEGACY')->insert([['ID' => 1], ['ID' => 2], ['ID' => 3]]);

        $job = (new SqliteTransactionalRowJob)
            ->setConnection('migration')
            ->setTable('LEGACY')
            ->setQuery('select * from LEGACY order by ID');

        try {
            $job->handle();
            $this->fail('The failure must propagate.');
        } catch (\RuntimeException) {
        }

        $this->assertSame(0, DB::connection('testing')->table('users')->count());
    }
}
