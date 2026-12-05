<?php

namespace PaperleafTech\LaravelMigration\Tests;

use Illuminate\Console\OutputStyle;
use PaperleafTech\LaravelMigration\Commands\MigrationCommand;
use PaperleafTech\LaravelMigration\Tests\Fixtures\CountingJob;
use PaperleafTech\LaravelMigration\Tests\Fixtures\NoopAfterJob;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

class EnvironmentVerificationTest extends TestCase
{
    private BufferedOutput $output;

    protected function setUp(): void
    {
        parent::setUp();

        $this->createJobsTable();
    }

    /**
     * @return array<string, array{0: mixed, 1: bool}>
     */
    public static function pingReplies(): array
    {
        return [
            'phpredis true' => [true, true],
            'phpredis false' => [false, false],
            'status string with prefix' => ['+PONG', true],
            'bare status string' => ['PONG', true],
            'unexpected string' => ['LOADING', false],
            'predis status with PONG payload' => [new class
            {
                public function getPayload(): string
                {
                    return 'PONG';
                }
            }, true],
            'predis status with other payload' => [new class
            {
                public function getPayload(): string
                {
                    return 'ERR';
                }
            }, false],
            'null' => [null, false],
        ];
    }

    #[DataProvider('pingReplies')]
    public function test_a_redis_ping_reply_is_interpreted_for_every_client_shape(mixed $reply, bool $expected): void
    {
        $command = new class extends MigrationCommand
        {
            public function interpret(mixed $reply): bool
            {
                return $this->isRedisPong($reply);
            }
        };

        $this->assertSame($expected, $command->interpret($reply));
    }

    public function test_a_redis_connection_that_throws_is_reported_as_unreachable(): void
    {
        $this->useQueueConnection('redisq', 'redis');

        $command = $this->command(new RedisStub(throws: true));

        $this->assertFalse($command->verifyEnvironment());
        $this->assertStringContainsString('Redis server is not reachable or not running: Connection refused', $this->output->fetch());
    }

    public function test_a_ping_that_answers_wrongly_is_reported_without_a_cause(): void
    {
        $this->useQueueConnection('redisq', 'redis');

        $command = $this->command(new RedisStub(ping: 'LOADING'));

        $this->assertFalse($command->verifyEnvironment());
        $this->assertStringContainsString('Redis server is not reachable or not running.', $this->output->fetch());
    }

    public function test_a_phpredis_style_true_ping_passes(): void
    {
        $this->useQueueConnection('redisq', 'redis');

        $this->assertTrue($this->command(new RedisStub(ping: true))->verifyEnvironment());
    }

    public function test_a_connection_is_judged_by_its_driver_not_its_name(): void
    {
        $this->useQueueConnection('migrations', 'redis');

        $command = $this->command(new RedisStub(ping: '+PONG', depth: 4));

        $this->assertTrue($command->verifyEnvironment());
        $this->assertSame(4, $command->count());
    }

    public function test_a_connection_named_redis_with_an_unsupported_driver_is_rejected(): void
    {
        $this->useQueueConnection('redis', 'sync');

        $command = $this->command(new RedisStub(ping: true));

        $this->assertFalse($command->verifyEnvironment());

        $output = $this->output->fetch();
        $this->assertStringContainsString('"redis"', $output);
        $this->assertStringContainsString('"sync"', $output);
    }

    public function test_a_database_driver_under_another_name_is_polled_as_database(): void
    {
        config([
            'laravel-migration.queue_connection' => 'bulk',
            'queue.connections.bulk' => ['driver' => 'database', 'table' => 'jobs', 'connection' => 'testing'],
        ]);
        $this->queueRow('migrations');

        $command = $this->command(new RedisStub);

        $this->assertTrue($command->verifyEnvironment());
        $this->assertSame(1, $command->count());
    }

    public function test_an_after_job_that_is_not_a_class_is_rejected_up_front(): void
    {
        config(['laravel-migration.after_jobs' => ['App\\Jobs\\DoesNotExist']]);

        $this->assertFalse($this->command(new RedisStub)->verifyEnvironment());
        $this->assertStringContainsString('App\\Jobs\\DoesNotExist', $this->output->fetch());
    }

    public function test_an_after_job_need_not_extend_the_base_migration_job(): void
    {
        config(['laravel-migration.after_jobs' => [NoopAfterJob::class]]);

        $this->assertTrue($this->command(new RedisStub)->verifyEnvironment());
    }

    public function test_a_mapped_job_that_does_not_extend_the_base_migration_job_is_rejected(): void
    {
        config(['laravel-migration.table_job_mapping' => ['USERS' => NoopAfterJob::class]]);

        $this->assertFalse($this->command(new RedisStub)->verifyEnvironment());

        $output = $this->output->fetch();
        $this->assertStringContainsString('USERS', $output);
        $this->assertStringContainsString('BaseMigrationJob', $output);
    }

    public function test_a_mapped_job_in_array_form_must_also_extend_the_base_migration_job(): void
    {
        config(['laravel-migration.table_job_mapping' => ['USERS' => ['job' => NoopAfterJob::class]]]);

        $this->assertFalse($this->command(new RedisStub)->verifyEnvironment());
    }

    public function test_a_mapped_job_extending_the_base_migration_job_passes(): void
    {
        config(['laravel-migration.table_job_mapping' => ['USERS' => CountingJob::class]]);

        $this->assertTrue($this->command(new RedisStub)->verifyEnvironment());
    }

    private function useQueueConnection(string $name, string $driver): void
    {
        config([
            'laravel-migration.queue_connection' => $name,
            "queue.connections.{$name}" => ['driver' => $driver, 'connection' => 'default'],
        ]);
    }

    private function command(RedisStub $redis): MigrationCommand
    {
        $command = new class($redis) extends MigrationCommand
        {
            public function __construct(private RedisStub $redis)
            {
                parent::__construct();
            }

            protected function redisQueueConnection()
            {
                return $this->redis;
            }

            public function count(): int
            {
                return $this->getQueueCount();
            }
        };
        $command->setLaravel($this->app);

        $this->output = new BufferedOutput;
        $command->setOutput(new OutputStyle(new ArrayInput([]), $this->output));

        return $command;
    }
}

/**
 * Stands in for a Redis connection, which this suite cannot assume exists.
 */
class RedisStub
{
    public function __construct(
        private mixed $ping = true,
        private bool $throws = false,
        private int $depth = 0,
    ) {}

    public function ping(): mixed
    {
        if ($this->throws) {
            throw new \RuntimeException('Connection refused');
        }

        return $this->ping;
    }

    public function llen(string $key): int
    {
        return $this->depth;
    }

    public function zcard(string $key): int
    {
        return 0;
    }
}
