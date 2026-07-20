<?php

declare(strict_types=1);

namespace Zeridion\Flare\Worker\Internal;

use Zeridion\Flare\FlareClient;
use Zeridion\Flare\HttpTransport;
use Zeridion\Flare\Worker\Protocol\AckRequest;
use Zeridion\Flare\Worker\Protocol\HeartbeatRequest;
use Zeridion\Flare\Worker\Protocol\PollJob;
use Zeridion\Flare\Worker\Protocol\PollRequest;
use Zeridion\Flare\Worker\Protocol\RegisterWorkerRequest;
use Zeridion\Flare\Worker\WorkerOptions;

/**
 * Worker-side wrapper over the thin {@see FlareClient}, applying the per-verb
 * HTTP policy the protocol assigns to a worker (distinct from the thin client):
 *
 *  - **poll** owns a client with a read-timeout > 30 s and retry DISABLED, so a
 *    503-storm or a transient retry can't race the ~30 s long-poll window.
 *  - **register** and **heartbeat** are best-effort: any failure (including a
 *    thrown {@see \Throwable}) is swallowed and reported as `null`. The runtime
 *    keeps polling / keeps the job running regardless.
 *  - **ack** propagates (the caller decides how to handle a failed ack; the
 *    runtime logs it and relies on server at-least-once redelivery).
 *
 * Composition over inheritance — the thin client stays the single transport
 * with all auth/retry/body-cap behaviour; this class only re-tunes timeouts and
 * the best-effort policy.
 *
 * @internal
 */
final class WorkerClient
{
    private FlareClient $pollClient;
    private FlareClient $controlClient;

    public function __construct(
        WorkerOptions $options,
        ?HttpTransport $transport = null,
    ) {
        $apiKey = $options->apiKey;

        // Poll path: long read-timeout, NO retry (a poll timeout is normal —
        // the long-poll simply returned empty — and must not be re-issued).
        $this->pollClient = new FlareClient(
            apiKey:         $apiKey,
            baseUrl:        $options->baseUrl,
            maxRetries:     0,
            timeoutSeconds: $options->pollRequestTimeoutSeconds,
            transport:      $transport,
        );

        // Control path (register / heartbeat / ack): standard short timeout.
        // Heartbeat and register are best-effort here; ack retries at most once
        // (we rely on server at-least-once rather than amplifying with backoff).
        $this->controlClient = new FlareClient(
            apiKey:         $apiKey,
            baseUrl:        $options->baseUrl,
            maxRetries:     1,
            timeoutSeconds: 30.0,
            transport:      $transport,
        );
    }

    /**
     * Best-effort register. Returns the decoded response, or null on any error.
     */
    public function register(RegisterWorkerRequest $request): ?array
    {
        try {
            return $this->controlClient->registerWorker($request->toArray());
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Long-poll for jobs. Propagates errors to the caller (the runtime backs
     * off the poll interval and retries on the next cycle).
     *
     * @return list<PollJob>
     */
    public function poll(PollRequest $request): array
    {
        $response = $this->pollClient->pollWorkers($request->toArray());
        $rows = $response['jobs'] ?? [];
        if (!is_array($rows)) {
            return [];
        }

        $jobs = [];
        foreach ($rows as $row) {
            if (is_array($row)) {
                $jobs[] = PollJob::fromArray($row);
            }
        }
        return $jobs;
    }

    /**
     * Best-effort heartbeat. Returns the decoded response (carrying
     * `status: ok|cancel`), or null on any error.
     *
     * @return array<string,mixed>|null
     */
    public function heartbeat(HeartbeatRequest $request): ?array
    {
        try {
            return $this->controlClient->heartbeat($request->toArray());
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Acknowledge a job outcome. Propagates errors (caller logs + relies on
     * server redelivery).
     *
     * @return array<string,mixed>
     */
    public function ack(AckRequest $request): array
    {
        return $this->controlClient->ackWorker($request->toArray());
    }
}
