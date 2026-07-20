<?php

declare(strict_types=1);

namespace Zeridion\Flare\Worker\Internal;

/**
 * Monotonic-ish time source the runtime depends on, so tests can inject a fake
 * and assert cadence / duration deterministically without wall-clock sleeps.
 *
 * @internal
 */
interface Clock
{
    /** Seconds since an arbitrary epoch, fractional. Monotonic where available. */
    public function now(): float;

    /** Sleep for the given number of seconds (no-op in the fake). */
    public function sleep(float $seconds): void;
}
