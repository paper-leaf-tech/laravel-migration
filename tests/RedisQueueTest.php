<?php

namespace PaperleafTech\LaravelMigration\Tests;

use Illuminate\Console\OutputStyle;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use PaperleafTech\LaravelMigration\Commands\MigrationCommand;
use PaperleafTech\LaravelMigration\Tests\Fixtures\NoopAfterJob;
use ReflectionMethod;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

/**
 * Drives the Redis queue path against a real server. Skipped unless pointed
 * at one, so the suite still needs nothing but SQLite:
 *
 *     MIGRATION_TEST_REDIS_HOST=127.0.0.1 MIGRATION_TEST_REDIS_PORT=6379 \
 *     REDIS_CLIENT=predis composer test -- --filter RedisQueueTest
 *
 * REDIS_CLIENT picks the client, defaulting to phpredis when the extension is
 * loaded and predis otherwise; the two disagree on what a ping returns. The
 * test flushes one database index (MIGRATION_TEST_REDIS_DATABASE, default 5)
 * before and after it runs, and touches no other.
 */
class RedisQueueTest extends TestCase
{
    private const QUEUE_CONNECTION = 'redis_migrations';

    private const REDIS_CONNECTION = 'migration_test';

    protected function setUp(): void
    {
        parent::setUp();

        $host = getenv('MIGRATION_TEST_REDIS_HOST') ?: null;
        $port = getenv('MIGRATION_TEST_REDIS_PORT') ?: null;

        if ($host === null || $port === null) {
            $this->markTestSkipped('Set MIGRATION_TEST_REDIS_HOST and MIGRATION_TEST_REDIS_PORT to a Redis server.');
        }

        $client = getenv('REDIS_CLIENT') ?: (extension_loaded('redis') ? 'phpredis' : 'predis');

        // Compared against false and '' rather than tested for truthiness:
        // "0" is falsy in PHP, so `?: 5` would turn an explicit database 0
        // into 5 and flush an index nobody named.
        $db = getenv('MIGRATION_TEST_REDIS_DATABASE');
        $db = ($db === false || $db === '') ? 5 : (int) $db;

        config([
            'database.redis.client' => $client,
            'database.redis.'.self::REDIS_CONNECTION => [
                'host' => $host,
                'port' => (int) $port,
                'database' => $db,
            ],
            'queue.connections.'.self::QUEUE_CONNECTION => [
                'driver' => 'redis',
                'connection' => self::REDIS_CONNECTION,
                'queue' => 'default',
                'retry_after' => 90,
                'block_for' => null,
            ],
            'laravel-migration.queue_connection' => self::QUEUE_CONNECTION,
        ]);

        $this->createJobsTable();

        Redis::connection(self::REDIS_CONNECTION)->flushdb();
    }

    protected function tearDown(): void
    {
        if (config('laravel-migration.queue_connection') === self::QUEUE_CONNECTION) {
            Redis::connection(self::REDIS_CONNECTION)->flushdb();
        }

        parent::tearDown();
    }

    public function test_the_environment_verifies_against_a_live_server(): void
    {
        [$command, $output] = $this->command();

        $this->assertTrue($command->verifyEnvironment(), $output->fetch());
    }

    public function test_the_queue_count_includes_pending_reserved_and_delayed_jobs_on_the_migration_queue_only(): void
    {
        $queue = Queue::connection(self::QUEUE_CONNECTION);

        for ($i = 0; $i < 3; $i++) {
            $queue->push(new NoopAfterJob, '', 'migrations');
        }

        // Popping without running leaves the job reserved, as a busy worker
        // would: in flight and still outstanding.
        $this->assertNotNull($queue->pop('migrations'));

        $queue->later(600, new NoopAfterJob, '', 'migrations');

        // Unrelated application work on the same connection.
        $queue->push(new NoopAfterJob, '', 'default');
        $queue->later(600, new NoopAfterJob, '', 'default');

        [$command] = $this->command();

        // Two pending, one reserved, one delayed.
        $this->assertSame(4, $this->queueCount($command));
    }

    /**
     * @return array{0: MigrationCommand, 1: BufferedOutput}
     */
    private function command(): array
    {
        $command = new MigrationCommand;
        $command->setLaravel($this->app);

        $output = new BufferedOutput;
        $command->setOutput(new OutputStyle(new ArrayInput([]), $output));

        return [$command, $output];
    }

    private function queueCount(MigrationCommand $command): int
    {
        return (new ReflectionMethod($command, 'getQueueCount'))->invoke($command);
    }
}
