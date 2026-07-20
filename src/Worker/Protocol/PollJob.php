<?php

declare(strict_types=1);

namespace Zeridion\Flare\Worker\Protocol;

/**
 * A single job returned by `POST /workers/poll`.
 *
 * Constructed from the raw decoded server array via {@see self::fromArray()}.
 * Parsing is defensive — a malformed `enqueued_at` never throws into dispatch
 * (it is kept as the raw string and exposed through {@see JobContext}).
 */
final readonly class PollJob
{
    /**
     * @param mixed $payload Decoded JSON payload (array|scalar|null).
     */
    public function __construct(
        public string $id,
        public string $jobType,
        public mixed $payload,
        public int $attempt,
        public int $maxAttempts,
        public int $timeoutSeconds,
        public string $enqueuedAt,
    ) {
    }

    /**
     * @param array<string,mixed> $row
     */
    public static function fromArray(array $row): self
    {
        return new self(
            id:             (string) ($row['id'] ?? ''),
            jobType:        (string) ($row['job_type'] ?? ''),
            payload:        $row['payload'] ?? null,
            attempt:        (int) ($row['attempt'] ?? 1),
            maxAttempts:    (int) ($row['max_attempts'] ?? 1),
            timeoutSeconds: (int) ($row['timeout_seconds'] ?? 0),
            enqueuedAt:     (string) ($row['enqueued_at'] ?? ''),
        );
    }
}
