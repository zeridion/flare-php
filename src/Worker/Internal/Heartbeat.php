<?php

declare(strict_types=1);

namespace Zeridion\Flare\Worker\Internal;

use Zeridion\Flare\Worker\Cancellation;
use Zeridion\Flare\Worker\Logger;
use Zeridion\Flare\Worker\NullLogger;
use Zeridion\Flare\Worker\ProgressSlot;
use Zeridion\Flare\Worker\Protocol\HeartbeatRequest;

/**
 * Owns the liveness loop for ONE in-flight job: computes the cadence, sends
 * heartbeats (carrying the latest progress), and trips cancellation when the
 * server replies `{"status":"cancel"}`.
 *
 * Two layers, kept separate so the cadence logic is unit-testable without any
 * timers or signals:
 *
 *   - {@see self::intervalSeconds()} — a pure `int → int` function asserted
 *     directly (`max(10, intdiv(timeout, 3))`).
 *   - {@see self::beat()} — sends a single heartbeat synchronously and returns
 *     whether the server asked to cancel; the SIGALRM handler and tests both
 *     drive it.
 *
 * The actual wall-clock interval honours the `FLARE_HEARTBEAT_MIN_MS` seam so
 * conformance/cadence tests can time-compress the 10 s protocol floor.
 *
 * @internal
 */
final class Heartbeat
{
    private bool $beating = false;

    public function __construct(
        private readonly WorkerClient $client,
        private readonly string $workerId,
        private readonly Logger $logger = new NullLogger(),
    ) {
    }

    /**
     * Protocol cadence in whole seconds: `max(10, floor(timeout / 3))`.
     *
     * This is the pure floor; the live loop separately applies the
     * `FLARE_HEARTBEAT_MIN_MS` test seam for time compression.
     */
    public static function intervalSeconds(int $timeoutSeconds): int
    {
        return max(10, intdiv(max(0, $timeoutSeconds), 3));
    }

    /**
     * Effective interval in milliseconds, with the test seam applied.
     *
     * The protocol cadence is `max(10s, timeout/3)`. The `FLARE_HEARTBEAT_MIN_MS`
     * seam ($minMs) replaces the hard 10 s floor, letting tests time-compress
     * the cadence: `effective = max(minMs, floor(timeout/3) * 1000)`. With the
     * default $minMs of 10000 this is exactly the protocol floor.
     */
    public static function intervalMs(int $timeoutSeconds, int $minMs): int
    {
        $thirdMs = intdiv(max(0, $timeoutSeconds), 3) * 1000;
        return max(1, max(max(1, $minMs), $thirdMs));
    }

    /**
     * Send one heartbeat for the job. Best-effort: a transport failure is
     * swallowed (the job keeps running). Returns true iff the server asked to
     * cancel — in which case the cancellation handle is tripped here.
     *
     * Re-entrant calls (e.g. a SIGALRM arriving mid-beat) are ignored.
     */
    public function beat(string $jobId, ProgressSlot $progress, Cancellation $cancellation): bool
    {
        if ($this->beating) {
            return false;
        }
        $this->beating = true;
        try {
            $response = $this->client->heartbeat(new HeartbeatRequest(
                jobId:    $jobId,
                workerId: $this->workerId,
                progress: $progress->get(),
            ));

            if (is_array($response) && ($response['status'] ?? null) === 'cancel') {
                $this->logger->log('warning', 'heartbeat_cancel', ['job_id' => $jobId]);
                $cancellation->cancel();
                return true;
            }

            $this->logger->log('debug', 'heartbeat_sent', ['job_id' => $jobId]);
            return false;
        } finally {
            $this->beating = false;
        }
    }
}
