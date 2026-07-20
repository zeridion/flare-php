<?php

declare(strict_types=1);

namespace Zeridion\Flare\Worker;

/**
 * Per-execution context handed to every job's `handle` method.
 *
 * Constructed by the worker runtime — never instantiated by application code.
 * Carries job metadata, the cooperative cancellation handle, progress
 * reporting, and a logger pre-bound with this job's identity.
 */
final class JobContext
{
    /**
     * @param string       $jobId        Unique id for this execution.
     * @param int          $attempt      1-based attempt number.
     * @param int          $maxAttempts  Configured max attempts.
     * @param string       $enqueuedAt   Raw RFC-3339 enqueue timestamp (parse with care; never assumed well-formed).
     * @param string       $jobType      The wire job type.
     * @param Cancellation $cancellation Cooperative cancellation handle.
     */
    public function __construct(
        public readonly string $jobId,
        public readonly int $attempt,
        public readonly int $maxAttempts,
        public readonly string $enqueuedAt,
        public readonly string $jobType,
        public readonly Cancellation $cancellation,
        private readonly ProgressSlot $progressSlot,
        private readonly Logger $logger = new NullLogger(),
    ) {
    }

    /**
     * Report progress (0.0–1.0) for display in the dashboard.
     *
     * Values are clamped (`> 1` → `1`) and `<= 0` / `NaN` / infinite values are
     * dropped. The reported value rides the next heartbeat — calling this does
     * not itself make an HTTP request.
     */
    public function reportProgress(float $progress): void
    {
        $this->progressSlot->set($progress);
    }

    /**
     * Whether cancellation (timeout, server cancel, or shutdown) has been
     * requested. Poll this in long-running handlers and unwind cooperatively.
     */
    public function cancellationRequested(): bool
    {
        return $this->cancellation->isCancellationRequested();
    }

    /**
     * @throws JobCancelledException if cancellation has been requested.
     */
    public function throwIfCancelled(): void
    {
        $this->cancellation->throwIfCancelled();
    }

    /**
     * Logger scoped to this job execution (pre-bound with the job id / type).
     */
    public function logger(): Logger
    {
        return $this->logger;
    }
}
