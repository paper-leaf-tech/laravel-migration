# Laravel Migration Utilities

[![Tests](https://img.shields.io/github/actions/workflow/status/paper-leaf-tech/laravel-migration/tests.yml?branch=main&label=tests)](https://github.com/paper-leaf-tech/laravel-migration/actions/workflows/tests.yml)
[![Latest version](https://img.shields.io/packagist/v/paper-leaf-tech/laravel-migration)](https://packagist.org/packages/paper-leaf-tech/laravel-migration)
[![Total downloads](https://img.shields.io/packagist/dt/paper-leaf-tech/laravel-migration)](https://packagist.org/packages/paper-leaf-tech/laravel-migration)
[![PHP version](https://img.shields.io/packagist/dependency-v/paper-leaf-tech/laravel-migration/php)](https://packagist.org/packages/paper-leaf-tech/laravel-migration)
[![License](https://img.shields.io/packagist/l/paper-leaf-tech/laravel-migration)](LICENSE.md)

A Laravel package to simplify the process of running repeatable data migrations and tracking migrated records. This package provides developer-friendly commands and utilities to help manage migration logic with safety and traceability.

## ✨ Features

- Create and scaffold migration jobs easily.
- Run a migration on a single table, or all tables in one command.
- Handle migration scale. From 100 rows to millions, jobs will be chunked and processed in a memory-safe way.

## 📦 Requirements

- Laravel 11, 12 or 13 (the suite runs against all three)
- PHP 8.2+
- A queue connection whose driver is `database` or `redis`. These are the only two drivers the command's queue-wait logic understands. The driver is read from `queue.connections.{name}.driver`, so the connection's name does not matter; any other driver is rejected before a migration starts, with an error naming the connection and its driver.
- If using a database queue the [jobs table](https://laravel.com/docs/12.x/queues#driver-prerequisites) must be present. A redis queue can ignore this requirement. Both the phpredis extension and `predis/predis` work as the Redis client; the reachability check accepts whichever reply the client gives to a ping.
- A source and destination on any of MySQL, MariaDB, PostgreSQL or SQLite, in any combination. See [Source and destination databases](#-source-and-destination-databases).

## 🗄 Source and destination databases

The package reads from the `database_connection` in `config/laravel-migration.php` (the *source*) and your jobs write to the application's connections (the *destination*). The two are independent, so any source driver works with any destination driver:

| Source | Destination |
| --- | --- |
| MySQL / MariaDB | MySQL / MariaDB |
| MySQL / MariaDB | PostgreSQL |
| PostgreSQL | MySQL / MariaDB |
| PostgreSQL | PostgreSQL |
| SQLite | any of the above (the test suite runs SQLite to SQLite) |

SQL Server is quoted by its own grammar and has its lower bound-parameter limit respected, but is untested.

Every identifier in the chunk SQL is quoted by the source connection's own query grammar — backticks on MySQL, double quotes on PostgreSQL and SQLite, brackets on SQL Server. Destination writes go through Laravel's query builder, so they follow the destination's grammar too. Anything you write by hand, such as `wheres` in the mapping, is applied verbatim: quote it for the source engine.

**Dotted table names** are read according to the source driver:

| Source driver | `'legacy.user_account'` means |
| --- | --- |
| PostgreSQL, SQLite, SQL Server | Table `user_account` in schema (or attached database) `legacy`. On SQLite, Laravel 12 or later only. |
| MySQL, MariaDB | One table literally named `legacy.user_account`, as in every earlier version. |

On SQLite, reading `legacy.user_account` as a table in the attached database `legacy` needs Laravel 12 or later. Laravel 11's SQLite schema grammar rewrites the name to `legacy__user_account` and looks for that in the main database, so the table is reported as not found.

The MySQL reading is kept for compatibility with legacy tables that have a dot in their name. From Laravel 12 the framework's schema builder reads every dotted name as `schema.table`, MySQL and MariaDB included, so such a table could not be inspected and the package built invalid SQL for it. The package now reads these tables' columns and indexes itself, so a dotted name stays one table on Laravel 11, 12 and 13. A schema qualifier is not part of the alias prefix: on PostgreSQL, `legacy.user_account`'s columns are aliased `U_A_*`.

**Alias case.** PostgreSQL folds unquoted identifiers to lower case, so a legacy schema created as `USER_ACCOUNT.USER_ID` without quotes reads back as `user_account.user_id`. To keep job code written against the legacy names working, aliases on a PostgreSQL source are upper-cased by default (`$item->U_A_USER_ID`). Every other driver keeps the case the catalog reports, as before. Set `alias_case` (or `MIGRATION_ALIAS_CASE`) to `upper`, `lower` or `preserve` to choose explicitly. Aliases are always quoted, so the case they are built in is the case your job sees.

PostgreSQL truncates identifiers longer than 63 bytes, aliases included. A very long table-initials-plus-column alias will reach the job truncated.

## 🚀 Installation

Add the repository to your `composer.json` file:
```json
"repositories": [
    {
        "type": "github",
        "url": "git@github.com:paper-leaf-tech/laravel-migration.git"
    }
],
```

Install via Composer:
```bash
composer require paper-leaf-tech/laravel-migration
```

Publish the configuration file:
```bash
php artisan migration:install
```

> **Why `migration:install` and not `laravel-migration:install`?** `spatie/laravel-package-tools` builds the install command's name from the package's *short* name, which is the package name with the `laravel-` prefix stripped. The command is also registered as hidden, so it will not show up in `php artisan list`.
>
> If you prefer to publish the config directly:
> ```bash
> php artisan vendor:publish --tag=migration-config
> ```

## 🛠 Usage

1. Examine the laravel-migration config file. You will need to add entries into the `table_job_mapping` array as you add migration jobs.

2. run `php artisan migration:new-job {MigrationJobClassName}`

Create a new migration job class with boilerplate code. Each job will migrate old database data into the new laravel database table.

Update the `handleItem()` method to process a row from the source database into the laravel database.

3. run `php artisan migration:run {OldTableName}`

While developing your migration job, it is helpful to run a single migration job ignoring the job queue system. The above command will run the single job, synchronously (not as a background job).

4. run `php artisan migration:run --all`

This command will utilize values in the `table_dependency_groups` array to run migration jobs in a specific order. Keep in mind that you will need to run the job queue in a separate command line for jobs to be processed.

> `--all` iterates `table_dependency_groups`, **not** `table_job_mapping`. A table that is mapped but not listed in a dependency group is never migrated by `--all`; the command names any such table before it starts.

### Options

| Option | Effect |
| --- | --- |
| `--all`, `-A` | Migrate every table in `table_dependency_groups`, group by group. |
| `--group=N` | Start `--all` from group `N` instead of group 0. |
| `--dry-run` | Report the tables, row counts and job counts a run would produce, and dispatch nothing. |
| `--chunk-size=N` | Override the configured chunk size — and any per-table `chunk_size` — for this run. |
| `--queue` | Push a single table onto the queue instead of running it in this process. |
| `--sync` | Run everything in this process, with no queue worker. Useful for `--all` while developing. |
| `--no-wait` | Dispatch the jobs and exit instead of blocking until the queue drains. |

Before a long run, look at what it will do:

```bash
php artisan migration:run --all --dry-run
```

```
+-----------+-----------+-------+
| Table     | Rows      | Jobs  |
+-----------+-----------+-------+
| USERS     | 1,204,338 | 2,409 |
| COMPANIES | 88,120    | 177   |
+-----------+-----------+-------+
Dry run: 1,292,458 rows across 2 tables would be migrated in 2,586 jobs. Nothing was dispatched.
```

## ✅ Example

Chunk queries select every column of the source table (and of any joined tables) under an **alias**, so the properties on `$item` are not the raw column names. Each column is prefixed with the initials of its table name, split on underscores (on a PostgreSQL source the alias is upper-cased by default; see [Alias case](#-source-and-destination-databases)):

| Source table | Source column | Property on `$item` |
| --- | --- | --- |
| `USERS` | `FNAME` | `$item->U_FNAME` |
| `USER_COMPANY` | `NAME` | `$item->U_C_NAME` |

Two selected columns must not end up with the same alias: `USERS.NAME` and `UNITS.NAME` would both be `U_NAME`, and `$item->U_NAME` would hold only one of the values. The run stops before anything is dispatched and names the colliding columns; use the table's `columns` setting (below) to select only one of each pair. On a PostgreSQL source, aliases that differ only after the 63rd byte collide too.

By default every column of the source table (and of any joined table) is selected, which is wasteful on wide legacy tables — each column is read from the source and carried in every chunk job's queue payload. Restrict the select with a `columns` key in the mapping:

```php
'USERS' => [
    'job'     => Migration\UsersMigrationJob::class,
    'columns' => ['FNAME', 'LNAME', 'EMAIL_ADDR'],
],
```

The base table's key (its primary key, or the unique index used in its place; see "How chunking works") is always included, and a table with neither gets nothing added. Qualify a name with its table (`'USERS.EMAIL_ADDR'`) when a join makes it ambiguous. An unknown column is reported by name before anything is dispatched.

Here's how a typical `handleItem` function in a migration job might look:

```php
public function handleItem(object $item): void
{
    // Prepare the data to be stored into the Laravel model
    $data = [
        'first_name' => $item->U_FNAME,
        'last_name'  => $item->U_LNAME,
        'email'      => $item->U_EMAIL_ADDR,
        'updated_at' => $item->U_EDTIME ? Carbon::parse($item->U_EDTIME) : now(),
    ];

    // Store the data, saving quietly so that any model observers don't trigger.
    $record = new User();
    $record->fill($data);
    $record->saveQuietly();
}
```

### Migrating a chunk at a time

`handleItem()` runs once per row, which means one write per row. When the destination writes can be batched, override `handleChunk()` instead — one upsert of 500 rows rather than 500 saves is usually the largest speed-up available to a migration job:

```php
public function handleChunk(iterable $items): void
{
    User::upsert(
        collect($items)->map(fn (object $item): array => [
            'legacy_id'  => $item->U_ID,
            'first_name' => $item->U_FNAME,
        ])->all(),
        ['legacy_id'],
    );
}
```

Rows are streamed from the source, so a job that only implements `handleItem()` never holds the whole chunk in memory. Collecting the chunk, as above, opts into holding it.

### Bulk inserts across a relationship

The usual reason a migration job writes one row at a time is that it needs the
new record's id for its children. `$this->writer()` removes that constraint.

You don't need the parent's id when you *decide* a child row, only when you
*write* it — so plan the whole level in memory, write it in one statement, and
read the new ids back keyed by the legacy id the source row already carries:

```php
public function handleChunk(iterable $items): void
{
    $items = collect($items);

    // One statement, then one read-back: [legacy customer id => new user id].
    $userIds = $this->writer()->insertAndMap(
        'users',
        $items->map($this->toUser(...))->all(),
        'mig_customer_id',
    );

    // Children are planned against the legacy key and resolved through the map.
    $this->writer()->insert('registrants', $items->map(fn ($item) => [
        'user_id'    => $userIds[$item->C_ID],
        'first_name' => $item->C_FNAME,
    ])->all());
}
```

Two levels cost four queries per chunk instead of several per row. Deeper
relationships repeat the pattern — `insertAndMap()` the level, then build the
next one against the map it returns.

Logic split across traits can buffer into the shared writer instead and let the
chunk flush it:

```php
$this->writer()->add('login_history', [...]);   // called per row, from a trait
```

Buffered tables are written when the chunk finishes, in the order they were
first used. A level whose ids are needed downstream still has to be flushed
explicitly with `insertAndMap()` — the buffer is for leaf writes that nothing
references.

| Method | |
| --- | --- |
| `insert($table, $rows)` | Write rows now, split across as few statements as the placeholder limit allows. |
| `insertAndMap($table, $rows, $key)` | Write rows, then return `[legacy id => new id]`. |
| `idMap($table, $key, $values)` | Read back ids for legacy keys already written. |
| `add($table, $row)` / `addMany($table, $rows)` | Buffer for the end of the chunk. |
| `flush($table = null)` | Write one buffered table, or all of them. |

The writer is **insert-only**. It assumes each run starts from a fresh
destination, which is what makes a legacy id enough to identify a row. It also
gives every row in a batch the same columns — Laravel's `insert()` takes its
column list from the first row, so a row with different keys otherwise lands in
the wrong columns silently.

## 🧩 How chunking works

Each source table is split into chunk jobs by **primary key range** (keyset chunking) rather than by `LIMIT`/`OFFSET`. Every chunk query carries an explicit `ORDER BY` (a table that runs as one chunk job issues a single unordered query, which still reads each row once), so a source row lands in exactly one chunk — no duplicates, no silent omissions, except for the joined-table-without-a-primary-key case below — and the migration avoids the `OFFSET` scan that makes deep chunks progressively slower.

Keyset chunking engages when all of these hold:

- The source table has a **single-column integer primary key**. Boundary values are inlined into the chunk SQL rather than bound, so the integer restriction is what makes the query safe to build.
- The source engine supports window functions — **MySQL 8.0+, MariaDB 10.2+, SQLite 3.25+, PostgreSQL or SQL Server**. A third-party driver not in that list falls back to offset chunking rather than risk boundary SQL it may not accept.
- No configured join has a `type` starting with `right` or `full`. Those joins return right-side rows that match no base row, whose base key is `NULL`; a key range never matches `NULL`, so keyset chunks would skip them.

Otherwise the package falls back to offset chunking with an `ORDER BY` over the base key followed by the primary key of each joined table, in join order, so rows that share a base key through a one-to-many join are ordered the same way by every chunk query. A joined table with no primary key adds nothing to that order and the command logs a warning: its rows that share a base key can still be processed twice or skipped. A table with **no primary key** uses its narrowest unique index whose columns are all `NOT NULL` as the key instead (the fewest columns wins, the first on a tie), and logs a warning naming the index. A PostgreSQL partial unique index is reported like a full one, so one that covers only some rows can be picked although it is not a true key. On PostgreSQL and MySQL an expression part of an index is dropped, so `UNIQUE (TENANT_ID, lower(EMAIL))` is reported as `TENANT_ID` alone and can be picked as a key it is not. A table with neither a primary key nor such an index cannot be split without rows being processed twice or skipped, so it runs as **one chunk job** and the command warns about it, in a normal run and in `--dry-run`. The one job carries the whole table. A job that collects the chunk (`handleChunk()` with `collect($items)`) or buffers rows with `$this->writer()->add()` until the chunk flushes holds every row in memory, and on MySQL PDO's default buffered queries hold the full result set client-side before rows stream, so a large table can hit `memory_limit`. On a non-SQLite destination the whole table is written in one transaction. If the job outruns the queue connection's `retry_after`, a second worker picks it up and both commit (see below), so a full second copy of the table is written, not just a failure. Add a primary key or unique index to the source table to split it.

Two things worth knowing:

- **Counts are in distinct keys.** When keyset chunking is active, the chunk size and the progress bar count distinct primary keys, not joined rows. A one-to-many join can therefore produce a chunk carrying more rows than `chunk_size`. This is deliberate: aligning boundaries to keys is what prevents a key from straddling two chunks.

Chunk composition differs from versions before `1.1.0`. Upgrade between full migration runs, not partway through one.

**A source table that cannot be found stops the run before anything is dispatched.** The columns of the table, and of every joined table, are read before any chunk is planned. If one has no columns, or cannot be inspected, the command reports `Table "X" was not found on connection "Y", has no columns, or could not be inspected (see the log).`, followed by the inspection error when reading the schema threw one, and exits non-zero. The schema is read once per table per run and is not cached between runs, so creating the table (or restoring the source) and running again works without clearing anything.

**Chunks are planned in the command process, not in a queued job.** Planning a large table takes longer than a worker's `--timeout` and longer than the connection's `retry_after`, and a released planning job re-dispatches chunks it had already dispatched — migrating those rows twice. Planning in the command removes that failure mode, and lets the command report row and job counts per table as it goes. Chunk jobs themselves are pushed to the queue in bulk: one multi-row insert per 500 jobs for the database driver, one pipelined transaction for Redis.

## 🔁 Chunk transactions and retries

Each chunk job runs inside one database transaction, on the connection its writer targets (the application's default connection unless the job overrides `writer()`), unless that connection is SQLite. The writer is insert-only, so a chunk that failed partway and was retried would otherwise write the rows it had already written a second time. With the transaction, an attempt that fails or is killed before it commits leaves nothing behind, and the retry starts clean. The transaction is opened by `BaseMigrationJob::handle()`, so a job that overrides `handle()` without calling `parent::handle()` gets no transaction.

**SQLite destinations run without the transaction by default.** SQLite has one writer lock for the whole database, so a transaction held for a whole chunk makes every other worker writing to that database wait for it, and fail with "database is locked" once its busy timeout runs out. With more than one worker that is worse than the duplicate rows the transaction guards against, so on SQLite a retry after a partial failure writes the rows that had already been written again. A job that wants the transaction on SQLite anyway, for example because a single worker runs the migration, overrides the method that makes the decision:

```php
protected function runsInTransaction(): bool
{
    return $this->transactional;
}
```

The transaction does not make a chunk exactly-once in every case:

- If a second worker picks the chunk up while the first is still running it, which happens when the first runs longer than the queue connection's `retry_after`, both attempts run to completion and both commit, and the rows are written twice.
- If a worker dies after the chunk has committed but before the queue has deleted the job, the job is retried and the chunk, already written, is written a second time.

The transaction also covers only writes on the writer's connection. Writes on other connections, and side effects such as mail, are not rolled back. A job dispatched from inside the chunk is pushed at once and stays queued after a rollback, unless the queue connection has `after_commit` enabled (or the job is dispatched with `afterCommit()`): the push then waits for the chunk's commit and is dropped if the chunk rolls back. A `database` queue whose connection is the writer's own connection is the other exception: there the push is itself a write inside the transaction, and is rolled back with it. The cost is one transaction held open, with its locks, for the length of the chunk.

A job can opt out by overriding the property:

```php
protected bool $transactional = false;
```

The chunk then runs without a transaction on every driver, as it did before 3.0.0, and a retry after a partial failure is the job's own problem: make its writes safe to repeat. Opting out does not change anything for writes on another connection, which the transaction never covered. Whether a chunk runs in the transaction is decided by `runsInTransaction()`: false when `$transactional` is false or the writer's connection is SQLite, true otherwise.

Three kinds of job behave differently inside the transaction:

- **A job that catches a failed statement and carries on, on a PostgreSQL destination.** PostgreSQL aborts the whole transaction when a statement fails, even if the job catches the exception, so every later statement in the chunk fails with SQLSTATE `25P02` ("current transaction is aborted") and the chunk fails. Run the statement that may fail in a nested transaction on the writer's connection, which Laravel issues as a savepoint: a failure then rolls back to the savepoint and the chunk carries on.

  ```php
  try {
      $this->writer()->getConnection()->transaction(
          fn () => $this->writer()->getConnection()->table('users')->insert($row)
      );
  } catch (QueryException $e) {
      // Skip the row; the chunk's transaction is still usable.
  }
  ```

  `DB::transaction()` does the same when the writer uses the default connection. The statement has to run inside the closure: a row buffered with `add()` is written at the chunk's flush, outside it. Alternatively, opt out of the transaction.
- **A job that runs DDL on a MySQL or MariaDB destination.** `CREATE`, `ALTER`, `DROP`, `TRUNCATE` and similar statements commit the open transaction implicitly, and the connection is then back in autocommit. The rows written before the DDL statement are committed by it, and every row written after it is committed as it is written, so nothing in the chunk can be rolled back any more. The chunk's closing commit then fails with "There is no active transaction", the job fails, and its retry writes all of those rows again. Such a job should opt out.
- **A job whose rows must be visible to other connections before the chunk ends.** Nothing is visible outside the transaction until it commits. Such a job should opt out.

## 🚨 When jobs fail

While it waits for a group to drain, the command watches `failed_jobs` for the migration queue. Anything that fails during the run is reported and the command exits non-zero:

```
2 job(s) failed on the "migrations" queue. Inspect them with `php artisan queue:failed`.
```

Without a `failed_jobs` table there is nothing to watch, and failures are invisible — a migration can lose thousands of chunks and still look like it succeeded. Run `php artisan make:queue-failed-table` if your app has no such table. A failed-jobs connection that is configured but cannot be read (`queue.failed.database`) is reported before a run that will wait on the queue starts, rather than treated as zero failures. A run that does not wait (`--sync`, `--no-wait`, `--dry-run`, or a single table run without `--queue`) never reads it and does not check it.

**Stall warning.** If the queue's depth has not changed for five minutes while the command waits, it prints `The "migrations" queue on the "redis" connection has not changed in 5 minutes. No worker appears to be processing it, or a single job is running long. Still waiting.` and keeps waiting. It warns once per stalled stretch, and again only if the depth changes and then stalls again. The count includes delayed and reserved jobs on that queue, so a count that never reaches zero can also mean something other than this migration is on it.

An after-job whose class does not exist is rejected before an `--all` run starts (only `--all` runs after-jobs), and an after-job that fails makes the command exit non-zero instead of being passed over. Every class in `table_job_mapping` must extend `PaperleafTech\LaravelMigration\Jobs\BaseMigrationJob`; one that does not is rejected before the run starts.

## 🤖 For AI agents

The package ships an agent skill covering how to write a migration job that
performs: column projection, `handleChunk()` over `handleItem()`, and the
plan / insert / resolve pattern for writing a parent level and then its
children in one statement each.

[Laravel Boost](https://github.com/laravel/boost) discovers it automatically in
any application that requires this package directly — run `php artisan
boost:install` and enable `writing-migration-jobs`. It is installed to
`.ai/skills/` and linked into your agent's skills directory.

Without Boost, point your agent at it directly:

```
vendor/paper-leaf-tech/laravel-migration/resources/boost/skills/writing-migration-jobs/SKILL.md
```

## 🧪 Testing

```bash
composer install
composer test
```

The suite runs against in-memory SQLite via `orchestra/testbench`; no application or database setup is required. SQLite is a non-MySQL source, so the suite also checks that no MySQL-only quoting reaches the source; MySQL and PostgreSQL quoting is checked against their grammars without a server.

### Integration tests

Three further test classes run against real servers. Each is skipped unless its environment variables are set, so `composer test` still needs nothing but SQLite. On Laravel 11, four more tests in `CrossDriverQuotingTest` are skipped as well: they read a schema-qualified table from an attached SQLite database, which needs Laravel 12 or later (see [Source and destination databases](#-source-and-destination-databases)). How many tests skip therefore depends on the Laravel version and on which variables are set.

| Test | Variables | Notes |
| --- | --- | --- |
| `PostgresSourceTest` | `MIGRATION_TEST_PGSQL_URL`, `MIGRATION_TEST_PGSQL_TABLE` | Reads one existing table. The session is read-only and nothing is created. |
| `MySqlSourceTest` | `MIGRATION_TEST_MYSQL_URL` | MySQL or MariaDB. Creates and drops its own `lm_it_*` tables, so point it at a disposable database. |
| `RedisQueueTest` | `MIGRATION_TEST_REDIS_HOST`, `MIGRATION_TEST_REDIS_PORT`; optional `MIGRATION_TEST_REDIS_DATABASE` (default `5`), `REDIS_CLIENT` (`phpredis` or `predis`) | Flushes that one database index, before and after: index 5 when the variable is unset or empty, otherwise the index given (`0` included). `REDIS_CLIENT` defaults to phpredis when the extension is loaded, otherwise predis. |

```bash
MIGRATION_TEST_PGSQL_URL=pgsql://user:secret@127.0.0.1:5432/legacy \
MIGRATION_TEST_PGSQL_TABLE=some_schema.some_table \
vendor/bin/phpunit --filter PostgresSourceTest

MIGRATION_TEST_MYSQL_URL=mysql://root:secret@127.0.0.1:3306/scratch \
vendor/bin/phpunit --filter MySqlSourceTest

MIGRATION_TEST_REDIS_HOST=127.0.0.1 MIGRATION_TEST_REDIS_PORT=6379 REDIS_CLIENT=predis \
vendor/bin/phpunit --filter RedisQueueTest
```

### Continuous integration

`.github/workflows/tests.yml` runs the suite on PHP 8.2 to 8.6 against Laravel 11, 12 and 13 (8.2 with 13 is excluded, because Laravel 13 requires PHP 8.3), plus a lowest-dependencies run on Laravel 11. A separate integration job runs on PHP 8.5 against MariaDB, MySQL, PostgreSQL and Redis, once with phpredis and once with predis.

## ⁉️ Common Issues

#### Running out of memory
Jobs are by default chunked to process 500 rows of data per job. If the job performs too much logic, or too many queries it may be helpful to lower this value for this job. You can do that by updating the migration job item under the laravel-migration configuration file's `table_job_mapping` key.

#### Property not fillable
The current structure requires that the model allows mass assignment of properties. You can add `protected $guarded = [];` to your model to allow all properties to be mass assigned.

#### `php artisan migration:run --all` finishes instantly
`--all` only walks `table_dependency_groups`. Populate that array — every table you want migrated needs an entry in a group, in dependency order.

#### The command hangs after dispatching jobs
`migration:run --all` waits for the queue to drain before moving to the next dependency group. Nothing drains it unless a worker is running, so start `php artisan queue:work --queue=<your migration queue>` in a separate terminal before dispatching. Use `--sync` to run without a worker, or `--no-wait` to dispatch and exit.
