<?php

declare(strict_types=1);

namespace Zeridion\Flare\Worker\Protocol;

/**
 * Request body for `POST /workers/ack` — the terminal outcome for one job.
 *
 * The worker only ever emits `succeeded` or `failed` (a cancel/timeout acks
 * `failed`, never `cancelled` — decision D1). `error` and `duration_ms` are
 * omitted from the wire when null.
 */
final readonly class AckRequest
{
    public const STATUS_SUCCEEDED = 'succeeded';
    public const STATUS_FAILED    = 'failed';

    public function __construct(
        public string $jobId,
        public string $workerId,
        public string $status,
        public ?int $durationMs = null,
        public ?AckError $error = null,
    ) {
    }

    /**
     * @return array<string,mixed>
     */
    public function toArray(): array
    {
        $body = array_filter([
            'job_id'      => $this->jobId,
            'worker_id'   => $this->workerId,
            'status'      => $this->status,
            'duration_ms' => $this->durationMs,
        ], static fn ($v): bool => $v !== null);

        if ($this->error !== null) {
            $error = $this->error->toArray();
            if ($error !== []) {
                $body['error'] = $error;
            }
        }

        return $body;
    }
}
