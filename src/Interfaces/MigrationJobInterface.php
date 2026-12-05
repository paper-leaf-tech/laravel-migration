<?php

namespace PaperleafTech\LaravelMigration\Interfaces;

/**
 * Optional. Kept so existing jobs that implement it keep working.
 *
 * It only documents handleItem(); nothing checks for it. A mapped job must
 * extend BaseMigrationJob, which is what the command verifies before a run,
 * and may override handleChunk() instead of implementing handleItem().
 */
interface MigrationJobInterface
{
    public function handleItem(object $item): void;
}
