---
name: writing-migration-jobs
description:
  Writes and speeds up legacy data migration jobs built on
  paper-leaf-tech/laravel-migration. Use when creating or modifying a class in
  app/Jobs/Migration, editing config/laravel-migration.php, running
  migration:run or migration:new-job, or when a migration is slow, is running
  out of memory, or is writing one row at a time.
---

# Writing migration jobs

`paper-leaf-tech/laravel-migration` chunks a legacy source table and hands each
chunk to a job. The source is read over the `database_connection` configured in
`config/laravel-migration.php`; everything you write goes to the application's
default connection.

Scaffold with `php artisan migration:new-job {ClassName}`, then map the source
table in `config/laravel-migration.php` under `table_job_mapping`, and list it
in `table_dependency_groups` — **`--all` iterates the dependency groups, not the
mapping**, so a mapped table that is in no group is never migrated.

## Row properties are aliased, not raw column names

Every selected column is aliased with the initials of its table name, split on
underscores. This trips people up constantly:

| Source table | Column | Property |
| --- | --- | --- |
| `USERS` | `FNAME` | `$item->U_FNAME` |
| `USER_COMPANY` | `NAME` | `$item->U_C_NAME` |

A schema qualifier is not part of the prefix: on a PostgreSQL source,
`legacy.user_account.user_id` is `$item->U_A_USER_ID`. PostgreSQL aliases
are upper-cased by default, since unquoted legacy names arrive folded to lower
case; other drivers keep the catalog's case. The `alias_case` config key
overrides both.

## Select only the columns you use

Without a `columns` key, every column of the base table and of every joined
table is read from the source and carried in each chunk job's queue payload.
On a wide legacy table that dominates the cost of the migration.

```php
'customer' => [
    'job'        => Migration\CustomerMigrationJob::class,
    'chunk_size' => 500,
    'joins'      => [
        ['table' => 'application_user', 'first' => 'application_user.id', 'second' => 'customer.application_user_id', 'type' => 'LEFT'],
    ],
    // Unqualified names belong to the base table; qualify anything a join
    // would make ambiguous.
    'columns' => ['email_address', 'phone_number', 'application_user.username'],
],
```

The base table's primary key is always included. Qualify a name with its table
when a join makes it ambiguous. An unknown column is reported by name before
anything is dispatched.

## Prefer `handleChunk()` over `handleItem()`

`handleItem()` runs once per row, so it produces one write per row. Override
`handleChunk()` when the writes can be batched — this is almost always the
largest speed-up available.

```php
public function handleChunk(iterable $items): void
{
    $this->writer()->insert('users', collect($items)->map($this->toRow(...))->all());
}
```

Rows are streamed from the source, so a job that only implements `handleItem()`
never holds the whole chunk in memory. Calling `collect($items)` opts into
holding it — fine, and necessary for batching, but that is the trade.

## Writing a parent and then its children

This is the pattern to reach for when a job currently inserts a row so it can
use the new id for related records.

**You do not need the parent's id when you decide a child row, only when you
write it.** So plan the level in memory, write it in one statement, and read
the new ids back keyed by the legacy id the source row already carries.

```php
public function handleChunk(iterable $items): void
{
    $items = collect($items);

    // One insert, then one read-back: [legacy customer id => new user id].
    $userIds = $this->writer()->insertAndMap(
        'users',
        $items->map($this->toUser(...))->all(),
        'mig_customer_id',
    );

    // Children reference the map, and go out in one statement of their own.
    $this->writer()->insert('registrants', $items->map(fn ($item) => [
        'user_id'    => $userIds[$item->C_ID],
        'first_name' => $item->C_FNAME,
    ])->all());
}
```

Deeper levels repeat it: `insertAndMap()` the level, build the next one against
the map it returns.

This requires the destination table to carry the legacy id (a `mig_*` column).
If it does not, add one — nullable and indexed — before converting the job.

### Buffering from traits

Logic split across traits can buffer into the job's shared writer instead of
each writing its own rows. Buffered tables are flushed when the chunk finishes,
in the order they were first used:

```php
$this->writer()->add('login_history', [...]);   // called per row, from a trait
```

A level whose ids are needed downstream still has to be written explicitly with
`insertAndMap()`. The buffer is for leaf writes that nothing references.

### Writer API

| Method | |
| --- | --- |
| `insert($table, $rows)` | Write now, split to stay under the bound-parameter limit |
| `insertAndMap($table, $rows, $key)` | Write, then return `[legacy id => new id]` |
| `idMap($table, $key, $values)` | Read back ids for legacy keys already written |
| `add($table, $row)` / `addMany($table, $rows)` | Buffer for the end of the chunk |
| `flush($table = null)` | Write one buffered table, or all of them |
| `pending($table)` | How many rows are waiting |

The writer is insert-only. It assumes each run starts from a fresh destination,
which is what makes a legacy id enough to identify a row.

## Each chunk runs in a transaction, except on SQLite

`handle()` wraps the chunk, including the final flush of buffered writes, in one
transaction on the writer's connection. The writer is insert-only, so without
it a chunk that failed partway and was retried would write its first rows
twice; with it, an attempt that fails or is killed before it commits leaves
nothing behind. A job that overrides `handle()` must call `parent::handle()`,
which opens the transaction; without it the chunk runs in none.

On a SQLite writer the transaction is off by default. SQLite has one writer
lock for the whole database, so a chunk-long transaction makes every other
worker writing to it wait, and fail with "database is locked" once its busy
timeout runs out, which is worse than the duplicates the transaction prevents.
A job that wants it on SQLite anyway, such as one run by a single worker,
overrides the method that decides:

```php
protected function runsInTransaction(): bool
{
    return $this->transactional;
}
```

The transaction covers only writes on the writer's connection. Writes on
another connection, and
side effects such as mail, are not rolled back. A job dispatched from the chunk
is pushed at once and survives a rollback, unless the queue connection has
`after_commit` enabled (or the dispatch uses `afterCommit()`), which defers the
push to the commit and drops it on rollback, or the queue is a `database` queue
on the writer's own connection, whose push is a write inside the transaction.

Nor does it make a chunk exactly-once. A second worker that takes the chunk
while the first is still running past the queue connection's `retry_after`
commits it again, and a worker that dies after the commit but before the queue
deletes the job leaves a retry that writes the committed chunk again. A chunk
that holds locks for a long time is the cost.

A job whose writes cannot run in one transaction, or that manages its own
transactions, opts out on the job class and makes its writes safe to repeat:

```php
protected bool $transactional = false;
```

Opting out does not make writes on another connection safe: the transaction
never covered them, with or without it. Three cases need care:

- **Catching a failed statement and carrying on, on a PostgreSQL destination.**
  PostgreSQL aborts the whole transaction when a statement fails, even if the
  job catches the exception, so every later statement in the chunk fails with
  SQLSTATE `25P02` and the chunk fails. Run the statement that may fail in a
  nested transaction on the writer's connection, which Laravel issues as a
  savepoint; a failure then rolls back only that statement:

  ```php
  try {
      $this->writer()->getConnection()->transaction(
          fn () => $this->writer()->getConnection()->table('users')->insert($row)
      );
  } catch (QueryException $e) {
      // Skip the row; the chunk's transaction is still usable.
  }
  ```

  `DB::transaction()` does the same when the writer uses the default
  connection. The statement has to run inside the closure: a row buffered with
  `add()` is written at the chunk's flush, outside it. Opting out also works.
- **DDL on a MySQL or MariaDB destination.** `CREATE`, `ALTER`, `DROP`,
  `TRUNCATE` and similar statements commit the open transaction implicitly and
  leave the connection in autocommit. The rows written before the DDL are
  committed by it and every row after it is committed as it is written, the
  chunk's closing commit fails with "There is no active transaction", and the
  retry writes all of those rows again. Such a job should opt out.
- **Rows that must be visible to other connections before the chunk ends.**
  Nothing is visible outside the transaction until it commits. Such a job
  should opt out.

## Do not

- **Do not save one model per row** inside `handleItem()` when the rows could be
  collected and inserted together. This is the single most common reason a
  migration takes hours.
- **Do not call `insertGetId()` per parent** to get an id for children. Use
  `insertAndMap()` — that is what it is for.
- **Do not derive ids from `LAST_INSERT_ID()`** after a bulk insert. MySQL 8
  defaults to `innodb_autoinc_lock_mode=2`, where inserted ids are not
  guaranteed to be consecutive. Read them back by legacy key.
- **Do not pass rows with differing keys to the query builder's own `insert()`.**
  It takes its column list from the first row and sorts each row's values by
  key, so a row with a different key set lands in the wrong columns with nothing
  raised. `$this->writer()` gives every row in a batch the same columns; a
  missing value becomes an explicit null.
- **Do not query the source once per row** to enrich it. Prefetch what the whole
  chunk needs in `handleChunk()` with a single `whereIn`, then index it in
  memory.

## Running and checking

```bash
php artisan migration:run --all --dry-run      # tables, row counts, job counts
php artisan migration:run TABLE                # one table, in this process
php artisan migration:run TABLE --queue        # one table, onto the queue
php artisan migration:run --all                # every group, in order
php artisan migration:run --all --sync         # no queue worker needed
php artisan migration:run --all --chunk-size=50
```

`--all` waits for each dependency group to drain before starting the next, so a
worker must be running unless you pass `--sync` or `--no-wait`. Failures are
reported from `failed_jobs` and make the command exit non-zero; inspect them
with `php artisan queue:failed`.

The wait counts everything on the queue named by `queue_name`, delayed and
reserved jobs included. On a development machine the default queue is usually
idle and this never comes up. If a run does sit at a steady count with no
migration work left, something else is on that queue — wait it out, or set
`MIGRATION_QUEUE_NAME` to give the migration a queue of its own.

Lower `chunk_size` for jobs that do a lot of work per row; raise it for jobs
that batch their writes.
