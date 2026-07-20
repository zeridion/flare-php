<?php

declare(strict_types=1);

namespace Zeridion\Flare\Worker;

/**
 * Holds the most-recently-reported progress value for an in-flight job.
 *
 * Clamp-only, last-write-wins: the server enforces monotonicity, so the client
 * applies no "non-decreasing" guard. A value of `> 1` is clamped to `1`; `<= 0`,
 * `NaN`, and infinite values are dropped (the slot stays unset so the next
 * heartbeat OMITS the `progress` key entirely).
 *
 * Returns `null` until a valid value is set so callers can omit the field.
 */
final class ProgressSlot
{
    private ?float $value = null;

    public function get(): ?float
    {
        return $this->value;
    }

    public function set(float $value): void
    {
        if (is_nan($value) || is_infinite($value) || $value <= 0.0) {
            return;
        }
        if ($value > 1.0) {
            $value = 1.0;
        }
        $this->value = $value;
    }
}
