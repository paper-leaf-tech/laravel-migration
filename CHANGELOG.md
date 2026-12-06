# Changelog

All notable changes to `laravel-migration` will be documented in this file

## 4.0.0

Chunk planning no longer processes rows twice or skips them on tables without a primary key, on one-to-many joins without a single integer key, or on right and full joins, and columns whose aliases collide are refused instead of silently overwriting each other. Read the breaking changes before upgrading if a source table has no primary key or a join selects columns from two tables with the same initials.

### Breaking changes

- **Two selected columns that share an alias now stop the run before anything is dispatched.** A column is aliased as the initials of its table name plus the column name, so `USERS.NAME` and `UNITS.NAME` are both `U_NAME`, and the job saw whichever value the driver kept. The command now refuses that select with an error naming the colliding `table.column` pairs and the alias. A select-everything join that collides on columns the job never read used to run and now stops; add a `columns` setting that selects only one column of each pair. The base table's key is always selected, so when it is one of the pair, leave the other column out or expose it under a different name through a source view. On a PostgreSQL source, aliases are compared by their first 63 bytes, because PostgreSQL truncates longer identifiers.
- **A table with no primary key now runs as one job.** With neither a primary key nor a unique index whose columns are all `NOT NULL`, the table is planned as a single chunk job that reads every row, and the command warns about it. It used to be split into parallel `LIMIT`/`OFFSET` chunks with no `ORDER BY`, which processed some rows twice and skipped others. The single job carries the whole table. A job that collects the chunk (`handleChunk()` with `collect($items)`) or buffers rows with `$this->writer()->add()` until the chunk flushes holds every row in memory, and on MySQL PDO's default buffered queries hold the full result set client-side as well, so a large table can hit `memory_limit`. On a non-SQLite destination the whole table is written in one transaction. If the job outruns the queue connection's `retry_after`, a second worker picks it up and both commit, so a full second copy of the table is written. Adding a primary key or unique index to the source table splits it.

### Fixed

- **A failed index read on the base table now stops the run.** It used to be treated as a table with no key, so its chunks were unordered. The command now reports the inspection error, as it already did for a failed column read.
- **A table with no primary key is no longer chunked without an order.** When it has a unique index whose columns are all `NOT NULL`, the narrowest such index is used as the key, exactly as a primary key would be (the first on a tie), and a warning names it. A PostgreSQL partial unique index is reported like a full one, so one that covers only some rows can be picked although it is not a true key, and on PostgreSQL and MySQL an expression part is dropped, so `UNIQUE (TENANT_ID, lower(EMAIL))` is reported as `TENANT_ID` alone and can be picked as a key it is not. Otherwise the table runs as one job; see the breaking changes.
- **Joined rows are now chunked in a total order, and right and full joins are no longer chunked by key range.** The offset fallback ordered by the base key only, so with a one-to-many join the joined rows that share a base key could be split differently by separate `OFFSET` queries, repeating or dropping rows; it now also orders by each joined table's primary key, in join order. A joined table with no primary key is warned about, because its rows that share a base key can still repeat or drop. A `right` or `full` join (including `right outer` and `full outer`) now uses the offset fallback: its unmatched right-side rows have a `NULL` base key, which keyset chunking skipped.

## 3.0.0

Chunk jobs now run in a transaction (except on SQLite destinations), the
command's checks and error reporting were tightened, and the package is tested
against real MySQL, MariaDB, PostgreSQL and Redis. Read the breaking changes
before upgrading if your jobs catch failed statements, run DDL, or rely on
their rows being visible before the chunk ends, or if you extend
`MigrationCommand` or use `MigrationJobSpawner` directly.

### Breaking changes

- **Chunk jobs are transactional by default, except on a SQLite destination.** Each chunk runs in one transaction on its writer's connection; see "Chunk transactions and retries" in the README. A SQLite writer gets no transaction by default: SQLite has one writer lock for the whole database, so a chunk-long transaction makes concurrent workers wait and fail with "database is locked", which is worse than the duplicate rows the transaction guards against. A job that wants the transaction on SQLite anyway (a single worker, say) overrides `runsInTransaction()` to return `$this->transactional`. A job that cannot run inside one, or that needs its rows visible to other connections before the chunk ends, can opt out with `protected bool $transactional = false;` and make its writes safe to repeat. Writes on other connections are not covered by the transaction, with or without the opt-out. The transaction is opened by `BaseMigrationJob::handle()`, so a job that overrides `handle()` without calling `parent::handle()` gets none. Three cases fail where they did not before:
  - **PostgreSQL destination, a job that catches a failed statement and carries on.** PostgreSQL aborts the transaction when a statement fails, even if the job catches the exception, so every later statement in the chunk fails with SQLSTATE `25P02` and the chunk fails. Run the risky statement in a nested transaction on the writer's connection (`$this->writer()->getConnection()->transaction(...)`, or `DB::transaction(...)` when the writer uses the default connection), which Laravel issues as a savepoint, so a failure rolls back only that statement; or opt out.
  - **MySQL or MariaDB destination, a job that runs DDL inside a chunk.** DDL commits the open transaction implicitly and leaves the connection in autocommit, so the rows written before it and every row written after it are committed. The closing commit then fails with "There is no active transaction", the job fails, and its retry writes all of those rows again. Such a job should opt out.
  - **A job that relies on its rows being visible to other connections before the chunk ends.** They are not visible until the transaction commits. Such a job should opt out.
- **`BaseMigrationJob` has a new protected method, `runsInTransaction(): bool`,** which decides whether `handle()` opens the chunk transaction. A job that already declares a method of that name must make it compatible.
- **Mapped job classes must extend `BaseMigrationJob`.** The generated stub already does; it no longer implements `MigrationJobInterface`, which is now documented as optional.
- **Queue support is judged by driver.** Only `database` and `redis` drivers are accepted, whatever the connection is called. A connection that was accepted only because it was named `redis` or `database` is now rejected.
- **The source schema is no longer cached across runs.** There is one schema read per table per run, and nothing is written to the application cache. Entries 2.3.0 left under `laravel-migration:schema:*` are no longer read and can be cleared.
- **A table that cannot be inspected stops the run.** This includes every joined table: one that is missing, has no columns, or whose inspection throws is now a fatal configuration error before any chunk is planned, where it was previously logged and the run went on.
- **`MigrationJobSpawner` is no longer queueable.** It no longer implements `ShouldQueue` or uses the queue traits (`Batchable`, `Dispatchable`, `InteractsWithQueue`, `Queueable`, `SerializesModels`), so `MigrationJobSpawner::dispatch()` and `onQueue()` are gone. The command has planned chunks in process since 2.0.0.
- **`MigrationCommand` subclasses:**
  - `SUPPORTED_QUEUE_CONNECTIONS` is replaced by `SUPPORTED_QUEUE_DRIVERS`.
  - `migrateJobGroup(array $group, ProgressBar $progressBar)` is now `migrateJobGroup(array $group, ProgressBar $progressBar, ?bool $sync = null)`, and `shouldWait()` is now `shouldWait(?bool $sync = null)`. An override must accept the new parameter.
  - `runAfterJobs()` now declares a `bool` return type (whether every after job was dispatched and none failed). An override must declare it too.
  - `$dependancyMapping` is renamed `$dependencyMapping`.
  - `handle()` now calls `loadConfiguration()` at the start of every run, which sets `$queueName`, `$queueConnection`, `$connection`, `$chunkSize`, `$mapping`, `$dependencyMapping` and `$afterJobs` from config. A subclass that sets any of them in its constructor silently gets the configured values back on a run. Override `loadConfiguration()` instead: call `parent::loadConfiguration()`, then adjust.
  - New protected members a subclass may collide with: `loadConfiguration()`, `queueDriver()`, `redisIsReachable()`, `isRedisPong()`, `now()`, `pause()`, `STALL_WARNING_SECONDS`, `$migratingAll` and `$waitsOnQueue`. `verifyEnvironment()` reads the last two, which `handle()` sets from the run's options.
- A failing after-job now makes the run exit non-zero, and an unreadable failed-jobs connection is reported before a run that will wait on the queue starts; a run in either state previously reported success or counted zero failures.

### Fixed

- A MySQL or MariaDB table whose name contains a dot works again on Laravel 12 and 13. From Laravel 12 the framework's schema builder reads every dotted name as `schema.table`, so a table literally named `LEGACY.USERS` was looked up as `USERS` in database `LEGACY`, came back with no columns, and the package then produced invalid SQL. On these drivers the package now reads columns and indexes itself with the whole name, so behaviour is the same on Laravel 11, 12 and 13.
- Source schema is no longer cached across runs. It was stored in the application cache with no expiry, so a table created or altered after a first failed or stale run kept being reported as it had been. The schema is now read once per table per run.
- A table that does not exist on the source (or a joined table that does not) stops the run before any chunk is planned, with `Table "X" was not found on connection "Y", has no columns, or could not be inspected (see the log).` and a non-zero exit, instead of failing later in chunk SQL. When the inspection threw, its message is appended.
- The Redis reachability check no longer reports a healthy phpredis server as unreachable. It tested `$ping instanceof bool`, which is never true, so phpredis's `true` reply was judged by whether Predis was installed: without predis the check failed, and with it a phpredis reply was never actually checked. It now accepts `true`, a `PONG` string, or a predis status, and a ping that throws is reported as "Redis server is not reachable or not running", followed by the exception's message, instead of a stack trace.
- A queue connection is judged by its configured driver, not by its name. A redis queue under a name other than `redis` is accepted, and a connection named `redis` whose driver is something else is rejected. The error names the connection and its driver.
- An after-job that fails now makes the command exit non-zero, and an after-job class that does not exist is reported before an `--all` run starts instead of being skipped. Only `--all` runs after jobs, so a single-table run does not check them.
- A `queue.failed.database` connection that cannot be read is reported before a run that will wait on the queue starts. It was treated as zero failed jobs. A run that does not wait (`--sync`, `--no-wait`, `--dry-run`, or a single table without `--queue`) never reads it and does not check it.
- `migration:run TABLE --queue` whose table cannot be planned stops at the error, as the in-process run does, instead of also printing "Migrated 0 rows from 0 tables in 0 jobs".
- A single-table run now goes through the same planning, progress and summary path as `--all`, and the command's configuration is reloaded on every run, so a second `Artisan::call('migration:run')` in one process sees current config.

### Added

- A warning, once per stalled stretch, when the queue depth has not changed for five minutes while the command waits. The wait continues.
- Mapped job classes are validated before a run: each must exist and extend `BaseMigrationJob`.
- A guard against bound parameters in the chunk and boundary queries, which are shipped as SQL without their bindings. No configuration can produce one today (mapping `wheres` are applied with `whereRaw()` and joins compare columns), so nothing users could hit is fixed; it stops a future change, or a `MigrationJobSpawner` subclass that adds a bound constraint, from silently dropping the value. The spawner refuses such a constraint when it is built, and the command reports it as an error before any chunk is planned.
- GitHub Actions: the suite runs on PHP 8.2 to 8.6 against Laravel 11, 12 and 13, plus a lowest-dependencies run on Laravel 11, and an integration job on PHP 8.5 against MariaDB, MySQL, PostgreSQL and Redis (phpredis and predis). It runs on pushes to `main` and on pull requests, cancels a pull request run that a newer push to it supersedes (runs on `main` are never cancelled), and checks formatting with Pint pinned to an exact version.
- Env-gated integration tests for MySQL/MariaDB (`MIGRATION_TEST_MYSQL_URL`) and Redis (`MIGRATION_TEST_REDIS_HOST`, `MIGRATION_TEST_REDIS_PORT`, `MIGRATION_TEST_REDIS_DATABASE`, `REDIS_CLIENT`). They are skipped by default; the suite still needs nothing but SQLite. `predis/predis` is a dev dependency.
- README badges, and a README section on running the integration tests.

### Changed

- Each chunk job runs in a database transaction on its writer's connection, so an attempt that fails or is killed before it commits leaves nothing behind and the retry starts clean. It does not prevent duplicates when a second worker takes a chunk while the first is still running past the queue connection's `retry_after` (both then commit), or when a worker dies after the commit but before the queue deletes the job (the retry writes the chunk again). Jobs dispatched from the chunk are pushed at once and survive a rollback, unless the queue connection has `after_commit` enabled, which defers them to the commit and drops them on rollback, or the queue is a `database` queue on the writer's own connection. On a SQLite writer the transaction is off by default, because SQLite's single database-wide writer lock makes a chunk-long transaction block concurrent workers until they fail with "database is locked"; override `runsInTransaction()` to turn it on. A job that cannot run in one can opt out with `protected bool $transactional = false;` and make its writes safe to repeat; see the breaking changes above and "Chunk transactions and retries" in the README.
- The package description in `composer.json` now says what the package does.
- `MigrationJobSpawner` is marked `@internal`.

## 2.3.0

Any source driver now works with any destination driver: MySQL/MariaDB, PostgreSQL and SQLite on either side.

### Fixed

- Chunk SQL no longer hard-codes MySQL backticks. Every identifier — the table, qualified key columns, `ORDER BY` columns, selected columns and their aliases — is quoted by the source connection's own query grammar, so a PostgreSQL (or SQL Server) source no longer fails on its first query. SQLite only worked before because it tolerates backticks.
- A schema-qualified table name works on PostgreSQL. `legacy.user_account` is read as table `user_account` in schema `legacy`, for the chunk queries, joins and primary-key detection alike; the alias prefix is built from the table name alone (`U_A_*`, not `L_U_A_*`).
- Column aliases are quoted, so PostgreSQL no longer folds them to lower case. Aliases on a PostgreSQL source are upper-cased by default, so job code written against legacy `UPPER_CASE` names (`$item->U_A_USER_ID`) keeps working when the source's unquoted names have been folded to lower case.
- Window-function support is judged per driver: MySQL 8.0+, MariaDB 10.2+ (under either the `mysql` or `mariadb` driver), SQLite 3.25+, PostgreSQL and SQL Server use keyset chunking. A driver the package does not know now falls back to ordered offset chunking instead of being assumed to accept the boundary SQL.
- `BulkWriter` respects the destination's bound-parameter limit: 60,000 per statement on MySQL, MariaDB and PostgreSQL as before, 32,000 on SQLite 3.32+ (990 before it), and 2,000 on SQL Server. Id read-backs are capped the same way.

### Added

- An `alias_case` config key (`MIGRATION_ALIAS_CASE`): `upper`, `lower` or `preserve`, or `null` for the driver default (`upper` on PostgreSQL, `preserve` elsewhere). An unknown value is reported before anything is dispatched.
- `MigrationCommand::getTableNameExpression()` takes an optional connection name and defaults to the configured source connection.
- An optional, env-gated test that reads a real PostgreSQL table read-only (`MIGRATION_TEST_PGSQL_URL`, `MIGRATION_TEST_PGSQL_TABLE`). It is skipped by default; the suite still needs nothing but SQLite.

### Compatibility

- **MySQL and MariaDB sources are unchanged**: a dot in a table name is still part of one identifier, and aliases keep the catalog's case. The one difference is that the base table is now quoted (`` `USERS` `` rather than `USERS`) and the source connection's table prefix, if it has one, is applied to it, as it already was to joined tables.
- **A SQLite source now reads a dot as `schema.table`** (an attached database) rather than as part of one table name.
- `MigrationJobSpawner::qualifyColumn()` is no longer static.

## 2.2.0

### Performance

- The chunk boundary query no longer applies `DISTINCT` when the table has no joins. Only a join can repeat the key, so an unjoined table was paying for a dedup pass over a column that is unique by definition. Measured against a real 941k-row MariaDB table: 0.431s to 0.350s, and one fewer derived table in the plan.
- `BulkWriter` now caps a statement by payload size as well as placeholder count. The placeholder ceiling alone does not bound bytes: a few hundred rows carrying a large text column could exceed `max_allowed_packet`, which defaults to 16MB on some servers, and fail the whole statement.

### Experience

- A `--sync` run now shows progress. It never reaches a queue, so nothing could be counted from the outside and the command sat silent for the length of the run; chunks now report completion as they finish.
- Dependency group banners are no longer drawn as rows of asterisks. Groups and per-table counts use the standard Laravel console components, and per-table counts are pluralised (`1 job`, not `1 jobs`).
- A run ends with what actually moved — rows, tables, jobs and elapsed time — instead of just "Migration completed."
- A dry run no longer prints group dispatch headers, which claimed to be dispatching work it was not.

### Fixed

- Per-run state (the dry-run plan, the start time) is reset when the command runs. Artisan resolves a command once and reuses it, so a second `Artisan::call('migration:run')` in the same process reported doubled totals.

## 2.1.1

- The agent skill no longer tells developers to give migrations a dedicated queue. The wait counting delayed and reserved jobs is real but conditional, and on a development machine the default queue is usually idle — so it now describes the mechanism and the symptom, and offers `MIGRATION_QUEUE_NAME` as a remedy if a run actually stalls.

## 2.1.0

- Added an agent skill at `resources/boost/skills/writing-migration-jobs/`, covering column projection, `handleChunk()` over `handleItem()`, the plan/insert/resolve pattern, and the anti-patterns that make a migration slow. Laravel Boost discovers it automatically in any application requiring this package directly; other setups can point an agent at the file. A test pins its location and checks that every writer method it documents still exists.
- Added `BulkWriter` and `BaseMigrationJob::writer()`, for migration jobs that write a parent row so they can use its new id for child rows. `insertAndMap()` writes a level in one statement and returns `[legacy id => new id]`, so the next level can be planned in memory and written in one statement too. `add()`/`addMany()` buffer into a shared writer that the chunk flushes when it finishes, so logic split across traits does not each write its own rows.
- `BulkWriter` gives every row in a batch the same columns. Laravel's `insert()` takes its column list from the first row and sorts each row's values by key, so a row with a different key set lands in the wrong columns without raising anything; a missing value is now an explicit null.
- Batches are split to stay under MySQL's 65,535 bound-parameter ceiling, and id read-backs are split into `IN ()` lists of 5,000.
- Dropped elapsed time, the estimated-time reading and the memory reading from the queue progress bar. The times rendered as `< 1 ms` with ragged padding and told you nothing useful — progress here is driven by queue depth, which moves in bursts as workers pick chunks up, so a linear extrapolation is noise. The memory figure was the command process's own, not the workers' doing the migrating. The bar now reads `1204/2409 jobs [=====>----] 49%`.
- The progress bar is redrawn after each poll rather than before it, so the figure shown is the depth just observed instead of the previous round's.

## 2.0.0

Correctness, performance and reporting work across the command and the chunk
spawner. Applications only using the `migration:run` / `migration:new-job`
commands should upgrade cleanly; read the breaking changes first if you call
the package's classes directly or run it unattended.

### Breaking changes

- **`MigrationCommand::waitForEmptyQueue()` is now `awaitQueue()`** and returns `bool` (whether the queue drained without failures) instead of `void`.
- **`migrateTable()`, `migrateJobGroup()` and `migrateAllTables()` return `bool`** instead of `void`, reporting whether the work succeeded.
- **`migration:run` exits non-zero** when a table is unmapped, its job class is missing, a configured column does not exist, or any job failed while the run was waiting. It previously printed the error and exited `0`.
- **The queue-wait loop is scoped to the configured queue name** and, on Redis, also counts the `:delayed` set. If the migration queue is shared with the rest of the application, a delayed or released job on that queue will now hold the run until it clears. `MIGRATION_QUEUE_NAME` gives the migration a queue of its own if that becomes a problem.
- **A `queue_connection` other than `database` or `redis` is rejected** during environment verification rather than throwing partway through a run.
- **Chunk jobs are pushed with the queue driver's bulk API**, which bypasses the Bus dispatcher. Job middleware, `ShouldBeUnique` and `after_commit` do not apply to chunk jobs.
- **Laravel 11 is the minimum.** The package uses the Laravel 11 schema inspection API (`getIndexes()` / `getColumns()`); on Laravel 10 those throw, get swallowed, and the package silently degrades to unordered chunking.
- Protected members of `MigrationJobSpawner` were renamed: `getChunkBoundaries()` → `computeChunkBoundaries()`, `dispatchChunk()` → `dispatchChunks()`, `dispatchOffsetChunks()` → `offsetChunkQueries()`.

### Fixed

- The published config no longer maps `USERS` to `App\Jobs\Migration\UsersMigrationJob`. That class does not exist in a freshly installed app, so environment verification failed and every `migration:run` aborted until the entry was commented out by hand.
- The queue-wait loop now counts only jobs on the configured migration queue, on the queue driver's own database connection and table (`queue.connections.*.connection` / `.table`). It previously ran `DB::table('jobs')->count()` against the default connection, so unrelated application jobs kept it spinning and a renamed or relocated jobs table broke it outright.
- `composer.json` declares its `illuminate/*` constraints (`^11.0|^12.0|^13.0`), and the suite runs against all three. The package uses the Laravel 11 schema inspection API (`getIndexes()` / `getColumns()`); on Laravel 10 those throw, get swallowed, and the package silently degrades to unordered chunking.
- Selected columns are now emitted as pre-quoted expressions, so a source table whose name contains a dot stays one identifier. Column aliases are unchanged (`USERS.FNAME` is still `U_FNAME`).
- Join definitions only require `table`, `first` and `second`. `operator` defaults to `=` and `type` defaults to `inner`, matching what the config comments already promised; omitting either previously raised an undefined-key error.
- The generated job stub no longer calls `fill()` on an undefined `$record`, which made every freshly scaffolded job fatal on first run.
- `--all` warns when `table_dependency_groups` is empty instead of reporting "Migration completed." having dispatched nothing.
- Added a test suite (`composer test`) covering the above, plus the 1.1.0 chunking behaviour.

### Performance

- Chunks are now planned in the command process instead of in a queued spawner job. Planning a large table outran the worker's `--timeout` (60s) and the connection's `retry_after` (90s); a released spawner then re-dispatched chunks it had already dispatched, migrating those rows twice.
- Chunk jobs are pushed through the queue driver's bulk API in batches of 500 — one multi-row insert for the database driver, one pipelined transaction for Redis — instead of one round trip per chunk. Dispatching 50 chunks went from 50 writes to 1.
- Added an optional `columns` key to the table mapping. Chunk queries previously selected every column of every table involved, on the source read and in each job's queue payload. Projecting 4 of 60 columns cut the queued payload for one table by 77%.
- The keyset boundary query now reports the distinct key count via `COUNT(*) OVER ()`, removing the separate `count(distinct ...)` scan. A table is walked once before dispatch, not twice.
- Source schema (columns and indexes) is read once per table and cached, instead of once in the constructor and again when building the select. Per-table pre-flight queries went from 7 to 4.
- `BaseMigrationJob::handle()` streams the chunk with a cursor rather than materialising it. A 5,000-row chunk handled row by row peaks at ~128 KB instead of ~14 MB.
- The queue-wait loop backs off from 1s towards 10s while the queue is not moving and drops back to 1s as soon as it is, instead of counting rows every second for the length of the migration.

### Experience

- Failures are reported. The command watches `failed_jobs` for the migration queue while a group runs, names the count at the end, and exits non-zero. Previously a run could lose every chunk and still print "Migration completed."
- Added `--dry-run`, which reports the tables, row counts and job counts a run would produce without dispatching anything.
- Added `--chunk-size=N`, `--queue`, `--sync` and `--no-wait`. `--queue` makes the previously unreachable queued single-table path usable; `--sync` runs everything without a worker.
- Added `BaseMigrationJob::handleChunk()`, a per-chunk hook for jobs that can batch their destination writes. `handleItem()` still works unchanged.
- Mapped tables missing from every dependency group are named at the start of `--all` instead of being silently skipped.
- The progress bar shows elapsed time, an ETA and memory, and tracks completed jobs directly rather than inferring them from queue-depth deltas.

## 1.1.0

Deterministic chunking. This is a behavioural change, not a bugfix only patch — chunk composition changes and `jobCount` semantics shift from rows to distinct keys. Apply it between full migration runs, never mid-migration.

- Chunk jobs are now split by primary key range (keyset chunking) instead of `LIMIT`/`OFFSET` with no `ORDER BY`. Offset chunking without a total order let the database return a different row sequence per chunk query, which could process a source row twice or skip it silently. Range chunks also drop the `OFFSET m` scan, whose cost grew quadratically across a full table walk.
- Keyset chunking engages when the source table has a single column integer primary key and the engine supports window functions (MySQL 8.0+ / MariaDB 10.2+; every other supported driver qualifies).
- Tables that do not qualify keep offset chunking, but now carry an `ORDER BY` over the primary key. Tables with no primary key at all keep the previous behaviour and log a warning naming the table.
- `MigrationJobSpawner::$totalCount` counts distinct keys rather than joined rows when keyset chunking is active, so the progress bar and `jobCount` stay accurate under a one to many join.

## 1.0.0

- initial release
