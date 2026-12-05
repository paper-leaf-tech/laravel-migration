<?php

namespace PaperleafTech\LaravelMigration\Tests;

use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use PaperleafTech\LaravelMigration\Commands\MigrationCommand;
use PaperleafTech\LaravelMigration\Jobs\MigrationJobSpawner;
use PaperleafTech\LaravelMigration\Tests\Fixtures\RecordingJob;
use ReflectionMethod;

class AliasCollisionTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        RecordingJob::reset();
        cache()->flush();

        Schema::connection('migration')->create('USERS', function ($table) {
            $table->integer('ID')->primary();
            $table->string('NAME');
        });

        Schema::connection('migration')->create('UNITS', function ($table) {
            $table->integer('ID')->primary();
            $table->string('NAME');
            $table->integer('USER_ID');
        });

        Schema::connection('migration')->create('COMPANIES', function ($table) {
            $table->integer('ID')->primary();
            $table->integer('USER_ID');
        });
    }

    public function test_two_tables_with_the_same_initials_and_a_shared_column_are_refused(): void
    {
        try {
            $this->spawn(joins: [$this->unitsJoin()]);
            $this->fail('Expected the colliding aliases to be refused.');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('USERS.NAME', $e->getMessage());
            $this->assertStringContainsString('UNITS.NAME', $e->getMessage());
            $this->assertStringContainsString('U_NAME', $e->getMessage());
            $this->assertStringContainsString('USERS.ID', $e->getMessage());
            $this->assertStringContainsString('UNITS.ID', $e->getMessage());
            $this->assertStringContainsString('U_ID', $e->getMessage());
            $this->assertStringContainsString('"columns" setting', $e->getMessage());
        }
    }

    public function test_a_collision_on_the_base_key_says_it_is_always_selected_and_points_to_a_view(): void
    {
        try {
            $this->spawn(joins: [$this->unitsJoin()], columns: ['UNITS.ID']);
            $this->fail('Expected the colliding aliases to be refused.');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('USERS.ID', $e->getMessage());
            $this->assertStringContainsString('always selected', $e->getMessage());
            $this->assertStringContainsString('view', $e->getMessage());
        }
    }

    public function test_a_projection_that_selects_one_column_of_each_pair_is_accepted(): void
    {
        $spawner = $this->spawn(joins: [$this->unitsJoin()], columns: ['USERS.NAME', 'UNITS.USER_ID']);

        $this->assertInstanceOf(MigrationJobSpawner::class, $spawner);
    }

    public function test_tables_with_different_initials_are_accepted(): void
    {
        $spawner = $this->spawn(joins: [[
            'table' => 'COMPANIES',
            'first' => 'USERS.ID',
            'second' => 'COMPANIES.USER_ID',
        ]]);

        $this->assertInstanceOf(MigrationJobSpawner::class, $spawner);
    }

    public function test_postgresql_aliases_are_compared_by_their_first_63_bytes(): void
    {
        $method = new ReflectionMethod(MigrationJobSpawner::class, 'aliasComparisonKey');
        $method->setAccessible(true);
        $spawner = $this->spawn();

        $first = str_repeat('A', 63).'X';
        $second = str_repeat('A', 63).'Y';

        $this->assertSame(
            $method->invoke($spawner, 'pgsql', $first),
            $method->invoke($spawner, 'pgsql', $second)
        );
        $this->assertNotSame(
            $method->invoke($spawner, 'sqlite', $first),
            $method->invoke($spawner, 'sqlite', $second)
        );
    }

    private function unitsJoin(): array
    {
        return [
            'table' => 'UNITS',
            'first' => 'USERS.ID',
            'second' => 'UNITS.USER_ID',
        ];
    }

    private function spawn(array $joins = [], array $columns = []): MigrationJobSpawner
    {
        return new MigrationJobSpawner(
            RecordingJob::class,
            'migration',
            'USERS',
            MigrationCommand::getTableNameExpression('USERS'),
            [],
            $joins,
            500,
            true,
            $columns,
        );
    }
}
