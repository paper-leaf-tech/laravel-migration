<?php

namespace PaperleafTech\LaravelMigration\Tests\Fixtures;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;

/**
 * An after job that does nothing, for exercising how the command dispatches
 * and waits on after jobs. It deliberately does not extend BaseMigrationJob.
 */
class NoopAfterJob implements ShouldQueue
{
    use Dispatchable, Queueable;

    public function handle(): void
    {
    }
}
