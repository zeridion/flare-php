<?php

declare(strict_types=1);

namespace Zeridion\Flare\Worker\Internal;

/**
 * Real {@see Clock} backed by {@see hrtime()} for elapsed-time measurement and
 * {@see usleep()} for sleeping.
 *
 * @internal
 */
final class SystemClock implements Clock
{
    public function now(): float
    {
        return hrtime(true) / 1_000_000_000;
    }

    public function sleep(float $seconds): void
    {
        if ($seconds <= 0) {
            return;
        }
        usleep((int) round($seconds * 1_000_000));
    }
}
