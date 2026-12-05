<?php

namespace PaperleafTech\LaravelMigration\Tests\Fixtures;

/**
 * A scripted-queue command that does not wait out the poll interval. Kept
 * separate from ScriptedQueueCommand because the progress tests depend on
 * real time passing between polls for the bar's redraw throttle.
 */
class InstantQueueCommand extends ScriptedQueueCommand
{
    protected function pause(int $seconds): void
    {
    }
}
