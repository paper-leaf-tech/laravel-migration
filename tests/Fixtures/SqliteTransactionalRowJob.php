<?php

namespace PaperleafTech\LaravelMigration\Tests\Fixtures;

/**
 * FailingRowJob with the chunk transaction turned back on for a SQLite
 * writer, the override BaseMigrationJob documents for a single worker.
 */
class SqliteTransactionalRowJob extends FailingRowJob
{
    protected function runsInTransaction(): bool
    {
        return $this->transactional;
    }
}
