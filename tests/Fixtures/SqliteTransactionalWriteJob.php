<?php

namespace PaperleafTech\LaravelMigration\Tests\Fixtures;

/**
 * FailingWriteJob with the chunk transaction turned back on for a SQLite
 * writer, the override BaseMigrationJob documents for a single worker.
 */
class SqliteTransactionalWriteJob extends FailingWriteJob
{
    protected function runsInTransaction(): bool
    {
        return $this->transactional;
    }
}
