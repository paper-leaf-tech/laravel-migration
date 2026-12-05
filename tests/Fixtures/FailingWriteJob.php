<?php

namespace PaperleafTech\LaravelMigration\Tests\Fixtures;

use Illuminate\Support\LazyCollection;
use PaperleafTech\LaravelMigration\Jobs\BaseMigrationJob;
use PaperleafTech\LaravelMigration\Support\BulkWriter;

/**
 * Writes a parent level immediately, then optionally fails before the
 * children, which is the partial-chunk state a retry would otherwise repeat.
 */
class FailingWriteJob extends BaseMigrationJob
{
    public bool $fail = true;

    public ?string $destination = null;

    public function makeNonTransactional(): static
    {
        $this->transactional = false;

        return $this;
    }

    /**
     * Whether handle() would wrap this job's chunk in a transaction.
     */
    public function wouldRunInTransaction(): bool
    {
        return $this->runsInTransaction();
    }

    protected function writer(): BulkWriter
    {
        return $this->writer ??= new BulkWriter($this->destination);
    }

    protected function fetchChunk(): LazyCollection
    {
        return LazyCollection::make([]);
    }

    public function handleChunk(iterable $items): void
    {
        $this->writer()->insert('users', [['name' => 'parent', 'mig_customer_id' => 1]]);

        if ($this->fail) {
            throw new \RuntimeException('chunk failed');
        }

        $this->writer()->add('users', ['name' => 'child', 'mig_customer_id' => 2]);
    }
}
