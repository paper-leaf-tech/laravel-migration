<?php

namespace PaperleafTech\LaravelMigration\Tests;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PaperleafTech\LaravelMigration\Tests\Fixtures\FailingWriteJob;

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
    }

    public function test_a_failing_chunk_leaves_nothing_behind_and_rethrows(): void
    {
        try {
            (new FailingWriteJob)->handle();
            $this->fail('The failure must propagate so the queue records it.');
        } catch (\RuntimeException $e) {
            $this->assertSame('chunk failed', $e->getMessage());
        }

        $this->assertSame(0, DB::connection('testing')->table('users')->count());
    }

    public function test_a_non_transactional_job_keeps_what_it_wrote_before_failing(): void
    {
        try {
            (new FailingWriteJob)->makeNonTransactional()->handle();
        } catch (\RuntimeException) {
        }

        $this->assertSame(1, DB::connection('testing')->table('users')->count());
    }

    public function test_a_successful_chunk_commits(): void
    {
        $job = new FailingWriteJob;
        $job->fail = false;
        $job->handle();

        $this->assertSame(2, DB::connection('testing')->table('users')->count());
        $this->assertSame(0, DB::connection('testing')->transactionLevel());
    }

    public function test_the_transaction_is_on_the_connection_the_writer_uses(): void
    {
        $job = new FailingWriteJob;
        $job->destination = 'migration';

        try {
            $job->handle();
        } catch (\RuntimeException) {
        }

        $this->assertSame(0, DB::connection('migration')->table('users')->count());
    }
}
