<?php

namespace PaperleafTech\LaravelMigration\Tests;

use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use PaperleafTech\LaravelMigration\Commands\MigrationCommand;
use PaperleafTech\LaravelMigration\Jobs\MigrationJobSpawner;
use PaperleafTech\LaravelMigration\Tests\Fixtures\RecordingJob;
use ReflectionProperty;

/**
 * Reads real MySQL or MariaDB tables through the package. Skipped unless
 * pointed at a server, so the suite still needs nothing but SQLite:
 *
 *     MIGRATION_TEST_MYSQL_URL=mysql://root:secret@127.0.0.1:3306/scratch \
 *     composer test -- --filter MySqlSourceTest
 *
 * The same variable serves either server; the package tells them apart by
 * the reported version. Unlike PostgresSourceTest this creates and drops its
 * own tables, so point it at a disposable database, never a legacy one.
 */
class MySqlSourceTest extends TestCase
{
    private const USERS = 120;

    private const ORDERS_PER_USER = 3;

    /**
     * Small enough that every chunk boundary falls inside a run of joined
     * rows sharing one key, which is where a mid-key boundary would show up
     * as duplicated or missing rows.
     */
    private const CHUNK_SIZE = 7;

    private string $users;

    private string $orders;

    private string $dotted;

    protected function setUp(): void
    {
        parent::setUp();

        $url = getenv('MIGRATION_TEST_MYSQL_URL') ?: null;

        if ($url === null) {
            $this->markTestSkipped('Set MIGRATION_TEST_MYSQL_URL to a disposable MySQL or MariaDB database.');
        }

        config()->set('database.connections.mysql_source', ['driver' => 'mysql', 'url' => $url, 'prefix' => '']);

        // Unique per run, so two runs against one server cannot collide and a
        // run that died before tearDown leaves nothing a later run trips over.
        $suffix = bin2hex(random_bytes(4));
        $this->users = "lm_it_{$suffix}_users";
        $this->orders = "lm_it_{$suffix}_orders";
        $this->dotted = "lm_it_{$suffix}.legacy";

        $source = $this->source();

        $source->statement("create table `{$this->users}` (user_id int not null primary key, user_nm varchar(50) not null)");
        $source->statement("create table `{$this->orders}` (order_id int not null primary key, owner int not null)");
        $source->statement("create table `{$this->dotted}` (id bigint not null primary key, label varchar(50) not null)");

        $users = [];
        $orders = [];
        $dotted = [];

        for ($user = 1; $user <= self::USERS; $user++) {
            $users[] = ['user_id' => $user, 'user_nm' => "User {$user}"];
            $dotted[] = ['id' => $user * 10, 'label' => "Row {$user}"];

            for ($n = 0; $n < self::ORDERS_PER_USER; $n++) {
                $orders[] = ['order_id' => count($orders) + 1, 'owner' => $user];
            }
        }

        // Through raw identifiers: the query builder would split the dotted
        // name into database and table.
        $source->table(DB::raw("`{$this->users}`"))->insert($users);
        $source->table(DB::raw("`{$this->orders}`"))->insert($orders);
        $source->table(DB::raw("`{$this->dotted}`"))->insert($dotted);

        RecordingJob::reset();
    }

    protected function tearDown(): void
    {
        if (isset($this->users)) {
            foreach ([$this->users, $this->orders, $this->dotted] as $table) {
                $this->source()->statement("drop table if exists `{$table}`");
            }
        }

        parent::tearDown();
    }

    public function test_keyset_chunking_engages_on_this_server_version(): void
    {
        $spawner = $this->spawner($this->users);

        $this->assertSame(
            'user_id',
            $this->keyColumn($spawner),
            sprintf('Keyset chunking did not engage on server version "%s".', $this->source()->getServerVersion())
        );
        $this->assertSame(self::USERS, $spawner->totalCount);
        $this->assertSame((int) ceil(self::USERS / self::CHUNK_SIZE), $spawner->jobCount);
    }

    public function test_a_fanning_join_delivers_every_joined_row_exactly_once(): void
    {
        $spawner = $this->spawner($this->users, [[
            'table' => $this->orders,
            'first' => "{$this->users}.user_id",
            'second' => "{$this->orders}.owner",
        ]]);

        $this->assertSame('user_id', $this->keyColumn($spawner));

        // Chunks are cut on distinct keys, not joined rows.
        $this->assertSame(self::USERS, $spawner->totalCount);

        $spawner->handle();

        $pairs = array_map(
            fn (object $item): string => $this->value($item, '_user_id').':'.$this->value($item, '_order_id'),
            RecordingJob::$items
        );

        $this->assertCount(self::USERS * self::ORDERS_PER_USER, $pairs);
        $this->assertSame([], array_keys(array_filter(array_count_values($pairs), fn (int $n): bool => $n > 1)), 'Rows arrived more than once.');

        $expected = [];

        foreach (DB::connection('mysql_source')->table(DB::raw("`{$this->orders}`"))->get() as $order) {
            $expected[] = "{$order->owner}:{$order->order_id}";
        }

        sort($pairs);
        sort($expected);

        $this->assertSame($expected, $pairs);
    }

    public function test_a_table_whose_name_contains_a_dot_is_read_as_one_table(): void
    {
        $spawner = $this->spawner($this->dotted);

        $this->assertSame('id', $this->keyColumn($spawner));
        $this->assertSame(self::USERS, $spawner->totalCount);

        $spawner->handle();

        $ids = array_map(fn (object $item): int => (int) $this->value($item, '_id'), RecordingJob::$items);
        sort($ids);

        $this->assertSame(range(10, self::USERS * 10, 10), $ids);
    }

    private function spawner(string $table, array $joins = []): MigrationJobSpawner
    {
        return new MigrationJobSpawner(
            RecordingJob::class,
            'mysql_source',
            $table,
            MigrationCommand::getTableNameExpression($table, 'mysql_source'),
            [],
            $joins,
            self::CHUNK_SIZE,
            true,
        );
    }

    private function source(): Connection
    {
        return DB::connection('mysql_source');
    }

    private function keyColumn(MigrationJobSpawner $spawner): ?string
    {
        return (new ReflectionProperty($spawner, 'keyColumn'))->getValue($spawner);
    }

    /**
     * Read a column by the end of its alias. Aliases are prefixed with the
     * initials of the generated table name, which differ per run.
     */
    private function value(object $item, string $suffix): mixed
    {
        $matches = array_filter(
            (array) $item,
            fn (string $property): bool => str_ends_with(strtolower($property), $suffix),
            ARRAY_FILTER_USE_KEY
        );

        $this->assertCount(1, $matches, "Expected exactly one property ending in {$suffix}: ".implode(', ', array_keys((array) $item)));

        return reset($matches);
    }
}
