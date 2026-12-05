<?php

namespace PaperleafTech\LaravelMigration\Tests\Fixtures;

use PaperleafTech\LaravelMigration\Jobs\BaseMigrationJob;

/**
 * Inserts each source row immediately and fails on the third, using the
 * default fetchChunk() and writer().
 */
class FailingRowJob extends BaseMigrationJob
{
    public function handleItem(object $item): void
    {
        $this->writer()->insert('users', [['name' => 'n', 'mig_customer_id' => $item->ID]]);

        if ($item->ID === 3) {
            throw new \RuntimeException('row failed');
        }
    }
}
