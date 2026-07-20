<?php

declare(strict_types=1);

namespace Zeridion\Flare\Worker\Protocol;

/**
 * Request body for `POST /workers/heartbeat`.
 *
 * `progress` is OMITTED from the wire when null — the server treats progress as
 * monotonic, so an unset value must not clobber a previously-reported one.
 */
final readonly class HeartbeatRequest
{
    public function __construct(
        public string $jobId,
        public string $workerId,
        public ?float $progress = null,
    ) {
    }

    /**
     * @return array<string,mixed>
     */
    public function toArray(): array
    {
        return array_filter([
            'job_id'    => $this->jobId,
            'worker_id' => $this->workerId,
            'progress'  => $this->progress,
        ], static fn ($v): bool => $v !== null);
    }
}
