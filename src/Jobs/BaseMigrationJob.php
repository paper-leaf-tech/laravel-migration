<?php

namespace PaperleafTech\LaravelMigration\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\LazyCollection;
use PaperleafTech\LaravelMigration\Support\BulkWriter;

class BaseMigrationJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    /**
     * The query which we can use to fetch the current set of data from.
     */
    protected string $query;

    /**
     * The name of the connection we are migrating data from.
     * Named "conn" due to property conflict
     */
    protected string $conn;

    /**
     * The table which we are migrating.
     */
    protected string $table;

    /**
     * Buffered destination writes for this chunk.
     */
    protected ?BulkWriter $writer = null;

    /**
     * Whether handle() runs the whole chunk in one transaction.
     *
     * BulkWriter is insert-only, so a chunk that fails partway and is retried
     * would write its already-written rows again. The transaction makes an
     * attempt that fails or is killed before it commits leave nothing
     * behind, so the retry starts clean. It does not cover a second worker
     * picking the chunk up while the first is still running past the
     * queue's retry_after: both attempts then run to completion and commit,
     * and the rows are written twice. Nor does it cover a worker that dies
     * after the commit but before the queue deletes the job: the retry
     * writes the committed chunk a second time.
     *
     * It covers writes on the connection this job's writer targets, and
     * nothing else: writes on other connections, and side effects such as
     * mail, are not rolled back. A job dispatched from the chunk is pushed at
     * once and survives a rollback, with two exceptions. When the queue
     * connection has after_commit enabled, or the job is dispatched with
     * afterCommit(), the push waits for the commit and is dropped on
     * rollback. A database queue on the writer's own connection pushes with
     * a write inside the transaction, which rolls back with it.
     *
     * On MySQL and MariaDB, DDL in the chunk commits the transaction
     * implicitly and leaves the connection in autocommit, so the rows written
     * before it and every row written after it are committed, and the
     * closing commit fails with "There is no active transaction".
     *
     * The cost is a single transaction held open for the length of the
     * chunk, with its locks. Set this to false to run the chunk without one.
     *
     * The transaction is opened by handle(), so a job that overrides handle()
     * without calling parent::handle() gets none.
     *
     * True does not mean every chunk gets one: on a SQLite writer the
     * transaction is off by default. See runsInTransaction(), which makes
     * the decision.
     */
    protected bool $transactional = true;

    public function setQuery(string $query): static
    {
        $this->query = $query;

        return $this;
    }

    public function setConnection(string $conn): static
    {
        $this->conn = $conn;

        return $this;
    }

    public function setTable(string $table): static
    {
        $this->table = $table;

        return $this;
    }

    /**
     * Execute the job: run the chunk, in a transaction when
     * runsInTransaction() says so.
     *
     * An override that does not call parent::handle() runs no transaction
     * and does not flush the writer's buffered rows.
     */
    public function handle(): void
    {
        if (! $this->runsInTransaction()) {
            $this->runChunk();

            return;
        }

        // Rolls back and rethrows on failure, so the queue still records it.
        $this->writer()->getConnection()->transaction($this->runChunk(...));
    }

    /**
     * Whether handle() wraps this chunk in a transaction on the writer's
     * connection.
     *
     * False when $transactional is false, and false when the writer's
     * connection is SQLite. SQLite has a single writer lock for the whole
     * database, so a transaction held for a whole chunk makes every other
     * worker writing to that database wait for it, and fail with "database
     * is locked" once its busy timeout runs out. Under concurrent workers
     * that is worse than the duplicate rows the transaction guards against.
     * Every other driver gets the transaction unless the job opts out.
     *
     * A job that wants the transaction on SQLite anyway, for example because
     * a single worker runs the migration, overrides this:
     *
     *     protected function runsInTransaction(): bool
     *     {
     *         return $this->transactional;
     *     }
     */
    protected function runsInTransaction(): bool
    {
        if (! $this->transactional) {
            return false;
        }

        return $this->writer()->getConnection()->getDriverName() !== 'sqlite';
    }

    protected function runChunk(): void
    {
        $this->handleChunk($this->fetchChunk());

        // Anything a job buffered but did not flush itself. Levels whose ids
        // are needed downstream have to be flushed explicitly mid-chunk; this
        // covers the leaf writes that nothing references.
        $this->writer()->flush();
    }

    /**
     * The buffered bulk writer for this chunk.
     *
     * Shared for the life of the job so that logic split across traits can
     * buffer into one place, and flushed when the chunk finishes.
     */
    protected function writer(): BulkWriter
    {
        return $this->writer ??= new BulkWriter;
    }

    /**
     * Handle every row in this chunk.
     *
     * Override this instead of handleItem() when the destination writes can be
     * batched — one insert of 500 rows rather than 500 saves is typically the
     * largest single speed-up available to a migration job:
     *
     *     public function handleChunk(iterable $items): void
     *     {
     *         $this->writer()->insert('users', collect($items)->map($this->toRow(...))->all());
     *     }
     *
     * See BulkWriter for writing a parent level and then its children.
     *
     * @param  iterable<object>  $items
     */
    public function handleChunk(iterable $items): void
    {
        foreach ($items as $item) {
            $this->handleItem($item);
        }
    }

    /**
     * Stream this chunk's rows from the source connection.
     *
     * A lazy collection rather than an array, so a job that only implements
     * handleItem() never holds the whole chunk in memory at once, and a job
     * that wants the whole chunk can still collect() it.
     *
     * @return LazyCollection<int, object>
     */
    protected function fetchChunk(): LazyCollection
    {
        return LazyCollection::make(fn () => yield from DB::connection($this->conn)->cursor($this->query));
    }

    /**
     * This function is implemented in child class.
     */
    public function handleItem(object $item): void {}

    /**
     * Sanitize a text string from the old database.
     */
    public function sanitizeText(?string $text): string
    {
        if (! is_string($text)) {
            return '';
        }

        return trim(strip_tags(htmlspecialchars_decode($text)));
    }
}
