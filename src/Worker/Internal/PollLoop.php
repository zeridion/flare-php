<?php

declare(strict_types=1);

namespace Zeridion\Flare\Worker\Internal;

use Zeridion\Flare\Worker\Cancellation;
use Zeridion\Flare\Worker\JobContext;
use Zeridion\Flare\Worker\Logger;
use Zeridion\Flare\Worker\NullLogger;
use Zeridion\Flare\Worker\ProgressSlot;
use Zeridion\Flare\Worker\Protocol\AckRequest;
use Zeridion\Flare\Worker\Protocol\PollJob;
use Zeridion\Flare\Worker\Protocol\PollRequest;
use Zeridion\Flare\Worker\WorkerOptions;

/**
 * The serial poll → execute → ack loop for the one-job-per-process worker.
 *
 * Per cycle: poll with `capacity = 1`; if a job arrives, emit one heartbeat
 * immediately (so a long job lands in the server reaper's forgiving window),
 * arm the background-heartbeat timer (when pcntl is present), execute the
 * handler against a per-job timeout deadline, then ack the outcome. SIGTERM is
 * observed at the top of each cycle (finish-current-then-exit).
 *
 * The loop is bounded by {@see WorkerOptions::$maxJobsPerProcess} /
 * {@see WorkerOptions::$maxMemoryMb} (process recycling) and by the stop flag
 * the {@see SignalGuard} owns.
 *
 * @internal
 */
final class PollLoop
{
    private int $jobsProcessed = 0;

    public function __construct(
        private readonly WorkerClient $client,
        private readonly JobRegistry $registry,
        private readonly JobExecutor $executor,
        private readonly Heartbeat $heartbeat,
        private readonly SignalHandler $signals,
        private readonly WorkerOptions $options,
        private readonly string $workerId,
        private readonly Clock $clock,
        private readonly Logger $logger = new NullLogger(),
    ) {
    }

    /**
     * Run the loop until the stop flag is set, the process should recycle, or
     * (in tests) the injected clock signals exhaustion. Returns the number of
     * jobs processed.
     */
    public function run(): int
    {
        $queues   = $this->registry->queues();
        $jobTypes = $this->registry->jobTypes();

        while (!$this->signals->stopRequested()) {
            $jobs = $this->pollOnce($queues, $jobTypes);

            if ($jobs === []) {
                $this->clock->sleep($this->options->pollIntervalSeconds);
                continue;
            }

            $this->logger->log('debug', 'polled_jobs', ['count' => count($jobs)]);

            // capacity is 1 → at most one job, but guard defensively.
            foreach ($jobs as $job) {
                $this->processJob($job);
                $this->jobsProcessed++;

                if ($this->shouldRecycle()) {
                    $this->logger->log('info', 'worker_recycling', [
                        'jobs_processed' => $this->jobsProcessed,
                    ]);
                    return $this->jobsProcessed;
                }
                if ($this->signals->stopRequested()) {
                    break;
                }
            }
        }

        return $this->jobsProcessed;
    }

    /**
     * One poll. Errors are non-fatal — they are logged and the caller idles the
     * poll interval (the loop is resilient to a transient API failure).
     *
     * @param list<string> $queues
     * @param list<string> $jobTypes
     * @return list<PollJob>
     */
    private function pollOnce(array $queues, array $jobTypes): array
    {
        try {
            return $this->client->poll(new PollRequest(
                workerId: $this->workerId,
                queues:   $queues,
                capacity: 1,
                jobTypes: $jobTypes,
            ));
        } catch (\Throwable $e) {
            // Non-fatal: log and return empty — the run loop idles the poll
            // interval before the next cycle (no double-sleep here).
            $this->logger->log('error', 'poll_failed', ['error_message' => $e->getMessage()]);
            return [];
        }
    }

    /**
     * Execute a single job end-to-end: on-claim heartbeat → armed background
     * heartbeat → handler → ack.
     */
    public function processJob(PollJob $job): void
    {
        $timeoutSeconds = $job->timeoutSeconds > 0
            ? $job->timeoutSeconds
            : $this->options->defaultTimeoutSeconds;

        $cancellation = new Cancellation();
        $progress     = new ProgressSlot();
        $context      = $this->buildContext($job, $cancellation, $progress);

        $this->logger->log('info', 'job_executing', [
            'job_id'       => $job->id,
            'job_type'     => $job->jobType,
            'attempt'      => $job->attempt,
            'max_attempts' => $job->maxAttempts,
        ]);

        $startedAt = $this->clock->now();
        $deadline  = $startedAt + $timeoutSeconds;

        // G4: emit ONE heartbeat immediately on claim so a long job lands in
        // the reaper's forgiving (heartbeated) window. A cancel here trips the
        // token before the handler even runs.
        $this->heartbeat->beat($job->id, $progress, $cancellation);

        // Arm the background heartbeat (pcntl only). The alarm handler beats,
        // enforces the soft timeout deadline, and re-arms.
        $intervalMs = Heartbeat::intervalMs($timeoutSeconds, $this->options->heartbeatMinMs());
        $intervalSeconds = max(1, (int) ceil($intervalMs / 1000));
        $this->armHeartbeat($job->id, $progress, $cancellation, $deadline, $intervalSeconds);

        try {
            $outcome = $this->executor->execute($job, $context);
        } finally {
            $this->signals->clearAlarm();
        }

        $durationMs = (int) round(($this->clock->now() - $startedAt) * 1000);

        if ($outcome->succeeded) {
            $this->logger->log('info', 'job_succeeded', [
                'job_id'      => $job->id,
                'duration_ms' => $durationMs,
            ]);
            $this->ack(new AckRequest(
                jobId:      $job->id,
                workerId:   $this->workerId,
                status:     AckRequest::STATUS_SUCCEEDED,
                durationMs: $durationMs,
            ));
        } else {
            $this->logger->log('warning', 'job_failed', [
                'job_id'        => $job->id,
                'error_message' => $outcome->error?->message ?? 'unknown error',
            ]);
            // D1: cancel / timeout / any failure acks "failed" (never "cancelled").
            $this->ack(new AckRequest(
                jobId:      $job->id,
                workerId:   $this->workerId,
                status:     AckRequest::STATUS_FAILED,
                durationMs: $durationMs,
                error:      $outcome->error,
            ));
        }
    }

    /**
     * Wire the SIGALRM handler to beat + enforce the deadline + re-arm. Without
     * pcntl this is a no-op (degraded liveness — see {@see SignalGuard}).
     */
    private function armHeartbeat(
        string $jobId,
        ProgressSlot $progress,
        Cancellation $cancellation,
        float $deadline,
        int $intervalSeconds,
    ): void {
        $this->signals->onAlarm(function () use ($jobId, $progress, $cancellation, $deadline, $intervalSeconds): void {
            // Soft timeout: trip cancellation once the deadline passes. The
            // handler must cooperate; we never force-kill it.
            if ($this->clock->now() >= $deadline) {
                $cancellation->cancel();
            }

            $this->heartbeat->beat($jobId, $progress, $cancellation);

            // Re-arm only while the job is still running and not cancelled.
            if (!$cancellation->isCancellationRequested()) {
                $this->signals->scheduleAlarm($intervalSeconds);
            }
        });
        $this->signals->scheduleAlarm($intervalSeconds);
    }

    /**
     * Ack with at-most-one retry already applied by the worker client. A failed
     * ack is logged, not fatal — the server redelivers (at-least-once), which
     * is why handlers must be idempotent.
     */
    private function ack(AckRequest $request): void
    {
        try {
            $this->client->ack($request);
        } catch (\Throwable $e) {
            $this->logger->log('error', 'ack_failed', [
                'job_id' => $request->jobId,
                'status' => $request->status,
            ]);
        }
    }

    private function buildContext(PollJob $job, Cancellation $cancellation, ProgressSlot $progress): JobContext
    {
        $bound = new BoundLogger($this->options->logger, [
            'job_id'   => $job->id,
            'job_type' => $job->jobType,
            'attempt'  => $job->attempt,
        ]);

        return new JobContext(
            jobId:        $job->id,
            attempt:      $job->attempt,
            maxAttempts:  $job->maxAttempts,
            enqueuedAt:   $job->enqueuedAt,
            jobType:      $job->jobType,
            cancellation: $cancellation,
            progressSlot: $progress,
            logger:       $bound,
        );
    }

    /**
     * Whether the process has hit a recycle limit (job count or memory). The
     * CLI shim acts on the return value of {@see run()} by exiting cleanly so a
     * supervisor restarts a fresh process.
     */
    public function shouldRecycle(): bool
    {
        if ($this->options->maxJobsPerProcess > 0 && $this->jobsProcessed >= $this->options->maxJobsPerProcess) {
            return true;
        }
        if ($this->options->maxMemoryMb > 0) {
            $usedMb = memory_get_usage(true) / (1024 * 1024);
            if ($usedMb >= $this->options->maxMemoryMb) {
                return true;
            }
        }
        return false;
    }

    public function jobsProcessed(): int
    {
        return $this->jobsProcessed;
    }
}
