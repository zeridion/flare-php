<?php

declare(strict_types=1);

namespace Zeridion\Flare\Worker\Protocol;

/**
 * A recurring schedule element sent inside a register request's
 * `recurring_schedules[]` array.
 *
 * The full six-field shape — `timezone` is part of the contract (a non-UTC
 * cron runs at the wrong wall-clock time without it). `toArray()` drops null
 * fields so the wire body never carries explicit nulls (PHP `json_encode`
 * does NOT omit nulls by itself — this filtering is load-bearing).
 */
final readonly class RecurringSchedule
{
    public function __construct(
        public string $jobType,
        public string $cronExpression,
        public ?string $queue = null,
        public ?string $timezone = null,
        public ?int $maxAttempts = null,
        public ?int $timeoutSeconds = null,
    ) {
    }

    /**
     * @return array<string,mixed>
     */
    public function toArray(): array
    {
        return array_filter([
            'job_type'        => $this->jobType,
            'cron_expression' => $this->cronExpression,
            'queue'           => $this->queue,
            'timezone'        => $this->timezone,
            'max_attempts'    => $this->maxAttempts,
            'timeout_seconds' => $this->timeoutSeconds,
        ], static fn ($v): bool => $v !== null);
    }
}
