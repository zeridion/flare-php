<?php

declare(strict_types=1);

namespace Zeridion\Flare\Tests\Worker\Support;

use Zeridion\Flare\Worker\Internal\Clock;

/**
 * Deterministic {@see Clock} for the worker tests. `now()` returns a manually
 * advanced cursor; `sleep()` advances that cursor instead of blocking and runs
 * an optional callback (used to flip the stop flag / advance scenarios), so the
 * whole suite runs in well under a second with no wall-clock waits.
 */
final class FakeClock implements Clock
{
    private float $now;

    /** @var int Number of sleep() calls so far. */
    public int $sleepCount = 0;

    /** @var (callable(int):void)|null Invoked on each sleep with the 1-based count. */
    private $onSleep = null;

    public function __construct(float $start = 1000.0)
    {
        $this->now = $start;
    }

    public function now(): float
    {
        return $this->now;
    }

    public function sleep(float $seconds): void
    {
        $this->sleepCount++;
        if ($seconds > 0) {
            $this->now += $seconds;
        }
        if ($this->onSleep !== null) {
            ($this->onSleep)($this->sleepCount);
        }
    }

    /** Advance the clock by hand (e.g. to cross a timeout deadline). */
    public function advance(float $seconds): void
    {
        $this->now += $seconds;
    }

    /**
     * Register a hook fired on every sleep(). The 1-based sleep count is passed.
     */
    public function onSleep(callable $fn): void
    {
        $this->onSleep = $fn;
    }
}
