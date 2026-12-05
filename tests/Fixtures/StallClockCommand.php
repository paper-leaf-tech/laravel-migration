<?php

namespace PaperleafTech\LaravelMigration\Tests\Fixtures;

/**
 * A scripted-queue command with a controllable clock. Each pause advances the
 * clock by $secondsPerPause instead of sleeping, so a five-minute stall can be
 * simulated instantly.
 */
class StallClockCommand extends ScriptedQueueCommand
{
    public static float $clock = 0.0;

    public static int $secondsPerPause = 100;

    protected function now(): float
    {
        return static::$clock;
    }

    protected function pause(int $seconds): void
    {
        static::$clock += static::$secondsPerPause;
    }
}
