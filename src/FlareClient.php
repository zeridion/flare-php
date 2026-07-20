<?php

declare(strict_types=1);

namespace Zeridion\Flare;

/**
 * Synchronous PHP client for the Zeridion Flare API.
 *
 * Uses ext-curl directly — no Guzzle / Symfony HTTP dependency. To plug in
 * a custom transport (logging proxy, tests, etc.) pass an HttpTransport
 * instance to the $transport constructor argument.
 */
final class FlareClient
{
    public const VERSION = '0.2.0';

    private const DEFAULT_BASE_URL  = 'https://api.zeridion.com';
    private const API_PREFIX        = '/flare/v1';
    private const RETRYABLE_STATUSES = [429, 502, 503, 504];

    private string $apiKey;
    private string $baseUrl;
    private int $maxRetries;
    private int $retryBaseDelayMs;
    private int $retryMaxDelayMs;
    private float $timeoutSeconds;
    /** Hard cap on response body bytes (0 disables). Default 10 MiB. */
    private int $maxResponseBytes;
    private HttpTransport $transport;

    public function __construct(
        ?string $apiKey = null,
        string $baseUrl = self::DEFAULT_BASE_URL,
        int $maxRetries = 3,
        int $retryBaseDelayMs = 500,
        int $retryMaxDelayMs = 30_000,
        float $timeoutSeconds = 30.0,
        int $maxResponseBytes = 10 * 1024 * 1024,
        ?HttpTransport $transport = null,
    ) {
        $apiKey = $apiKey ?? getenv('FLARE_API_KEY') ?: null;
        if ($apiKey === null || $apiKey === '') {
            throw new \InvalidArgumentException(
                'FlareClient: apiKey is required (pass directly or set the FLARE_API_KEY environment variable)'
            );
        }
        $this->apiKey           = $apiKey;
        $this->baseUrl          = rtrim($baseUrl, '/');
        $this->maxRetries       = $maxRetries;
        $this->retryBaseDelayMs = $retryBaseDelayMs;
        $this->retryMaxDelayMs  = $retryMaxDelayMs;
        $this->timeoutSeconds   = $timeoutSeconds;
        $this->maxResponseBytes = $maxResponseBytes;
        $this->transport        = $transport ?? new CurlTransport();
    }

    // ── Jobs ────────────────────────────────────────────────────────────────

    /**
     * Enqueue a new background job.
     *
     * @param array<string,mixed> $body
     * @return array<string,mixed>
     */
    public function createJob(array $body, ?string $idempotencyKey = null, ?string $requestId = null): array
    {
        $resp = $this->request('POST', '/jobs', body: $body, idempotencyKey: $idempotencyKey, requestId: $requestId);
        $this->maybeThrow($resp);
        return $this->decode($resp);
    }

    /**
     * Retrieve a job by ID. Returns null if the job does not exist (404).
     *
     * @return array<string,mixed>|null
     */
    public function getJob(string $jobId, ?string $idempotencyKey = null, ?string $requestId = null): ?array
    {
        $resp = $this->request('GET', '/jobs/' . rawurlencode($jobId), idempotencyKey: $idempotencyKey, requestId: $requestId);
        if ($resp['status'] === 404) {
            return null;
        }
        $this->maybeThrow($resp);
        return $this->decode($resp);
    }

    /**
     * List jobs with cursor-based pagination.
     *
     * @return array<string,mixed>
     */
    public function listJobs(
        ?string $state = null,
        ?string $queue = null,
        ?string $jobType = null,
        ?string $createdAfter = null,
        ?string $createdBefore = null,
        ?int $limit = null,
        ?string $cursor = null,
        ?string $idempotencyKey = null,
        ?string $requestId = null,
    ): array {
        $query = array_filter([
            'state'          => $state,
            'queue'          => $queue,
            'job_type'       => $jobType,
            'created_after'  => $createdAfter,
            'created_before' => $createdBefore,
            'limit'          => $limit !== null ? (string) $limit : null,
            'cursor'         => $cursor,
        ], fn ($v) => $v !== null);
        $path = '/jobs' . ($query !== [] ? '?' . http_build_query($query) : '');
        $resp = $this->request('GET', $path, idempotencyKey: $idempotencyKey, requestId: $requestId);
        $this->maybeThrow($resp);
        return $this->decode($resp);
    }

    /**
     * Cancel a pending or scheduled job. Returns null if the job is in a
     * non-cancellable state (HTTP 409).
     *
     * @return array<string,mixed>|null
     */
    public function cancelJob(string $jobId, ?string $idempotencyKey = null, ?string $requestId = null): ?array
    {
        $resp = $this->request('POST', '/jobs/' . rawurlencode($jobId) . '/cancel', idempotencyKey: $idempotencyKey, requestId: $requestId);
        if ($resp['status'] === 409) {
            return null;
        }
        $this->maybeThrow($resp);
        return $this->decode($resp);
    }

    /**
     * Retry a failed or dead-lettered job. Returns null if the job is not
     * in a retryable state (HTTP 409).
     *
     * @return array<string,mixed>|null
     */
    public function retryJob(string $jobId, ?string $idempotencyKey = null, ?string $requestId = null): ?array
    {
        $resp = $this->request('POST', '/jobs/' . rawurlencode($jobId) . '/retry', idempotencyKey: $idempotencyKey, requestId: $requestId);
        if ($resp['status'] === 409) {
            return null;
        }
        $this->maybeThrow($resp);
        return $this->decode($resp);
    }

    // ── Workers ─────────────────────────────────────────────────────────────

    /**
     * Register a worker (identity, served queues + job types, recurring
     * schedules). Worker-side. Strict — raises on any non-2xx response (the
     * built-in worker runtime swallows failures itself; see the Worker package).
     *
     * @param array<string,mixed> $body
     * @return array<string,mixed>
     */
    public function registerWorker(array $body, ?string $idempotencyKey = null, ?string $requestId = null): array
    {
        $resp = $this->request('POST', '/workers/register', body: $body, idempotencyKey: $idempotencyKey, requestId: $requestId);
        $this->maybeThrow($resp);
        return $this->decode($resp);
    }

    /**
     * Long-poll for available jobs (worker-side).
     *
     * @param array<string,mixed> $body
     * @return array<string,mixed>
     */
    public function pollWorkers(array $body, ?string $idempotencyKey = null, ?string $requestId = null): array
    {
        $resp = $this->request('POST', '/workers/poll', body: $body, idempotencyKey: $idempotencyKey, requestId: $requestId);
        $this->maybeThrow($resp);
        return $this->decode($resp);
    }

    /**
     * Send a heartbeat for one in-flight job (liveness + optional progress).
     * Worker-side. Strict — raises on any non-2xx response. The response
     * carries `status: "ok" | "cancel"`.
     *
     * @param array<string,mixed> $body
     * @return array<string,mixed>
     */
    public function heartbeat(array $body, ?string $idempotencyKey = null, ?string $requestId = null): array
    {
        $resp = $this->request('POST', '/workers/heartbeat', body: $body, idempotencyKey: $idempotencyKey, requestId: $requestId);
        $this->maybeThrow($resp);
        return $this->decode($resp);
    }

    /**
     * Acknowledge a job result (worker-side).
     *
     * @param array<string,mixed> $body
     * @return array<string,mixed>
     */
    public function ackWorker(array $body, ?string $idempotencyKey = null, ?string $requestId = null): array
    {
        $resp = $this->request('POST', '/workers/ack', body: $body, idempotencyKey: $idempotencyKey, requestId: $requestId);
        $this->maybeThrow($resp);
        return $this->decode($resp);
    }

    // ── Internals ───────────────────────────────────────────────────────────

    /**
     * Send a request with retry-on-429/5xx + network-error retry. Returns the
     * final HttpTransport response; non-2xx will already have been mapped to
     * a thrown exception EXCEPT for 404/409 (which callers short-circuit).
     *
     * @param array<string,mixed>|null $body
     * @return array{status:int,headers:array<string,string>,body:string}
     */
    private function request(
        string $method,
        string $path,
        ?array $body = null,
        ?string $idempotencyKey = null,
        ?string $requestId = null,
    ): array {
        $url = $this->baseUrl . self::API_PREFIX . $path;
        $headers = [
            'Authorization' => 'Bearer ' . $this->apiKey,
            'Accept'        => 'application/json',
            'User-Agent'    => 'zeridion-flare-php/' . self::VERSION,
        ];
        $bodyString = null;
        if ($body !== null) {
            $bodyString = json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
            $headers['Content-Type'] = 'application/json';
        }
        if ($idempotencyKey !== null) {
            $headers['Idempotency-Key'] = $idempotencyKey;
        }
        if ($requestId !== null) {
            $headers['X-Request-Id'] = $requestId;
        }

        $lastException = null;
        for ($attempt = 0; $attempt <= $this->maxRetries; $attempt++) {
            try {
                $resp = $this->transport->send($method, $url, $headers, $bodyString, $this->timeoutSeconds);
            } catch (\Throwable $e) {
                if ($attempt === $this->maxRetries) {
                    throw $e;
                }
                $lastException = $e;
                usleep($this->computeBackoffUs($attempt, null));
                continue;
            }

            $status = $resp['status'];
            if (!in_array($status, self::RETRYABLE_STATUSES, true) || $attempt === $this->maxRetries) {
                return $resp;
            }
            usleep($this->computeBackoffUs($attempt, $resp['headers']['retry-after'] ?? null));
        }

        // Unreachable in practice — loop returns or throws on every path.
        throw $lastException ?? new \RuntimeException('flare: retry loop exhausted without response');
    }

    private function computeBackoffUs(int $attempt, ?string $retryAfter): int
    {
        if ($retryAfter !== null && ctype_digit($retryAfter)) {
            $seconds = (int) $retryAfter;
            if ($seconds >= 0) {
                return min($seconds * 1_000_000, $this->retryMaxDelayMs * 1000);
            }
        }
        $expMs = min($this->retryBaseDelayMs * (1 << $attempt), $this->retryMaxDelayMs);
        return random_int(0, $expMs * 1000);
    }

    /**
     * @param array{status:int,headers:array<string,string>,body:string} $resp
     */
    private function maybeThrow(array $resp): void
    {
        $status = $resp['status'];
        if ($status >= 200 && $status < 300) {
            return;
        }
        $code = 'unknown';
        $message = 'HTTP ' . $status;
        $requestId = '';
        if ($resp['body'] !== '') {
            $decoded = json_decode($resp['body'], true);
            if (is_array($decoded) && isset($decoded['error']) && is_array($decoded['error'])) {
                $code      = (string) ($decoded['error']['code'] ?? $code);
                $message   = (string) ($decoded['error']['message'] ?? $message);
                $requestId = (string) ($decoded['error']['request_id'] ?? $requestId);
            }
        }
        switch ($status) {
            case 401:
                throw new AuthException($status, $code, $requestId, $message);
            case 402:
                throw new QuotaException($status, $code, $requestId, $message);
            case 404:
                throw new NotFoundException($status, $code, $requestId, $message);
            case 409:
                throw new ConflictException($status, $code, $requestId, $message);
            case 429:
                $limit     = (int) ($resp['headers']['x-ratelimit-limit'] ?? 0);
                $remaining = (int) ($resp['headers']['x-ratelimit-remaining'] ?? 0);
                $retryAfterRaw = $resp['headers']['x-ratelimit-reset'] ?? null;
                $retryAfter = $retryAfterRaw !== null && ctype_digit($retryAfterRaw) ? (int) $retryAfterRaw : null;
                throw new RateLimitException($status, $code, $requestId, $message, $limit, $remaining, $retryAfter);
            default:
                throw new FlareException($status, $code, $requestId, $message);
        }
    }

    /**
     * @param array{status:int,headers:array<string,string>,body:string} $resp
     * @return array<string,mixed>
     */
    private function decode(array $resp): array
    {
        if ($resp['body'] === '') {
            return [];
        }
        // Cap the response body size we will parse so a misbehaving or
        // malicious server can't blow PHP memory with a multi-GiB payload.
        // When maxResponseBytes is 0 the cap is disabled (operator escape
        // hatch for legitimate bulk-export consumers).
        if ($this->maxResponseBytes > 0 && strlen($resp['body']) > $this->maxResponseBytes) {
            throw new \RuntimeException(sprintf(
                'flare: response body %d bytes exceeds maxResponseBytes=%d',
                strlen($resp['body']),
                $this->maxResponseBytes,
            ));
        }
        $decoded = json_decode($resp['body'], true, flags: JSON_THROW_ON_ERROR);
        if (!is_array($decoded)) {
            throw new \RuntimeException('flare: expected JSON object response, got: ' . gettype($decoded));
        }
        return $decoded;
    }
}
