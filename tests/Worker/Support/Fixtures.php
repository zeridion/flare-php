<?php

declare(strict_types=1);

namespace Zeridion\Flare\Tests\Worker\Support;

use Zeridion\Flare\Worker\Protocol\PollJob;

/**
 * Small builders shared by the worker tests.
 */
final class Fixtures
{
    public const API_KEY  = 'zf_conformance_test_key';
    public const BASE_URL = 'https://api.test.example';

    /**
     * @param array<string,mixed> $overrides
     */
    public static function pollJob(array $overrides = []): PollJob
    {
        return PollJob::fromArray([
            'id'              => $overrides['id'] ?? 'job_1',
            'job_type'        => $overrides['job_type'] ?? 'simple',
            'payload'         => $overrides['payload'] ?? null,
            'attempt'         => $overrides['attempt'] ?? 1,
            'max_attempts'    => $overrides['max_attempts'] ?? 3,
            'timeout_seconds' => $overrides['timeout_seconds'] ?? 30,
            'enqueued_at'     => $overrides['enqueued_at'] ?? '2026-06-15T12:00:00Z',
        ]);
    }

    /**
     * The raw poll-response shape for one job (what the server returns).
     *
     * @param array<string,mixed> $overrides
     * @return array<string,mixed>
     */
    public static function pollJobRow(array $overrides = []): array
    {
        return [
            'id'              => $overrides['id'] ?? 'job_1',
            'job_type'        => $overrides['job_type'] ?? 'simple',
            'payload'         => $overrides['payload'] ?? null,
            'attempt'         => $overrides['attempt'] ?? 1,
            'max_attempts'    => $overrides['max_attempts'] ?? 3,
            'timeout_seconds' => $overrides['timeout_seconds'] ?? 30,
            'enqueued_at'     => $overrides['enqueued_at'] ?? '2026-06-15T12:00:00Z',
        ];
    }
}
