<?php

declare(strict_types=1);

namespace Zeridion\Flare\Worker;

/**
 * Configuration for a {@see FlareWorker}.
 *
 * Construct directly with named arguments, or build from the environment with
 * {@see self::fromEnv()} (reads `FLARE_API_KEY`, `FLARE_BASE_URL`,
 * `FLARE_QUEUES`, `FLARE_POLL_INTERVAL`).
 *
 * Stock PHP has no shared-memory threads, so v1 runs **one job per process**:
 * `concurrency` greater than 1 is accepted but has no effect (scale out with
 * multiple processes via a supervisor) and emits a startup warning.
 */
final class WorkerOptions
{
    /**
     * @param string|null  $apiKey            API key (falls back to FLARE_API_KEY when null).
     * @param string       $baseUrl           API base URL.
     * @param list<string> $queues            Queues this worker serves.
     * @param int          $concurrency       In-flight job cap. v1 honours only 1 per process.
     * @param float        $pollIntervalSeconds Idle delay between empty polls.
     * @param int          $defaultTimeoutSeconds Fallback per-job timeout when the server omits one.
     * @param int          $defaultMaxAttempts  Fallback max attempts.
     * @param float        $pollRequestTimeoutSeconds Read timeout the worker uses for the long-poll (> 30 s).
     * @param float        $shutdownGraceSeconds Time allowed to finish the in-flight job on SIGTERM.
     * @param int          $maxJobsPerProcess   Recycle the process after this many jobs (0 = never).
     * @param int          $maxMemoryMb         Recycle when RSS exceeds this many MiB (0 = never).
     * @param Logger       $logger              Runtime logger (defaults to a silent sink).
     * @param int|null     $heartbeatMinMs      Test seam (overrides FLARE_HEARTBEAT_MIN_MS); floor for the heartbeat cadence in ms.
     */
    public function __construct(
        public ?string $apiKey = null,
        public string $baseUrl = 'https://api.zeridion.com',
        public array $queues = ['default'],
        public int $concurrency = 1,
        public float $pollIntervalSeconds = 2.0,
        public int $defaultTimeoutSeconds = 1800,
        public int $defaultMaxAttempts = 3,
        public float $pollRequestTimeoutSeconds = 35.0,
        public float $shutdownGraceSeconds = 30.0,
        public int $maxJobsPerProcess = 0,
        public int $maxMemoryMb = 0,
        public Logger $logger = new NullLogger(),
        public ?int $heartbeatMinMs = null,
    ) {
        if ($this->queues === []) {
            $this->queues = ['default'];
        }
    }

    /**
     * Build options from environment variables, layering any explicit
     * overrides on top.
     *
     * @param array<string,mixed> $overrides Named properties to override after env parsing.
     */
    public static function fromEnv(array $overrides = []): self
    {
        $apiKey = self::env('FLARE_API_KEY');
        $baseUrl = self::env('FLARE_BASE_URL') ?? 'https://api.zeridion.com';

        $queuesRaw = self::env('FLARE_QUEUES');
        $queues = $queuesRaw !== null
            ? array_values(array_filter(array_map('trim', explode(',', $queuesRaw)), static fn ($q): bool => $q !== ''))
            : ['default'];
        if ($queues === []) {
            $queues = ['default'];
        }

        $pollRaw = self::env('FLARE_POLL_INTERVAL');
        $pollInterval = $pollRaw !== null && is_numeric($pollRaw) ? (float) $pollRaw : 2.0;

        $options = new self(
            apiKey:              $apiKey,
            baseUrl:             $baseUrl,
            queues:              $queues,
            pollIntervalSeconds: $pollInterval,
        );

        foreach ($overrides as $name => $value) {
            if (property_exists($options, $name)) {
                $options->{$name} = $value;
            }
        }

        return $options;
    }

    /**
     * Resolve the heartbeat-floor in milliseconds. Explicit option wins, then
     * the `FLARE_HEARTBEAT_MIN_MS` env seam, else the 10 s protocol floor.
     */
    public function heartbeatMinMs(): int
    {
        if ($this->heartbeatMinMs !== null) {
            return max(1, $this->heartbeatMinMs);
        }
        $env = self::env('FLARE_HEARTBEAT_MIN_MS');
        if ($env !== null && is_numeric($env)) {
            return max(1, (int) $env);
        }
        return 10_000;
    }

    private static function env(string $name): ?string
    {
        $value = getenv($name);
        if ($value === false || $value === '') {
            return null;
        }
        return $value;
    }
}
