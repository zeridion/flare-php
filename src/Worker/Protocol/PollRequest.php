<?php

declare(strict_types=1);

namespace Zeridion\Flare\Worker\Protocol;

/**
 * Request body for `POST /workers/poll`.
 *
 * `capacity` is the number of free slots, clamped 1–50 client-side by the
 * runtime before this object is built (the server's validator rejects
 * out-of-range values with a 422 before clamping).
 */
final readonly class PollRequest
{
    /**
     * @param list<string>      $queues
     * @param list<string>|null $jobTypes
     */
    public function __construct(
        public string $workerId,
        public array $queues,
        public int $capacity,
        public ?array $jobTypes = null,
    ) {
    }

    /**
     * @return array<string,mixed>
     */
    public function toArray(): array
    {
        return array_filter([
            'worker_id' => $this->workerId,
            'queues'    => $this->queues,
            'capacity'  => $this->capacity,
            'job_types' => $this->jobTypes,
        ], static fn ($v): bool => $v !== null);
    }
}
