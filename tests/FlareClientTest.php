<?php

declare(strict_types=1);

namespace Zeridion\Flare\Tests;

use PHPUnit\Framework\TestCase;
use Zeridion\Flare\AuthException;
use Zeridion\Flare\ConflictException;
use Zeridion\Flare\FlareClient;
use Zeridion\Flare\FlareException;
use Zeridion\Flare\HttpTransport;
use Zeridion\Flare\NotFoundException;
use Zeridion\Flare\QuotaException;
use Zeridion\Flare\RateLimitException;

/**
 * In-memory transport that returns a queue of canned responses and captures
 * every request that flowed through it. Used by every test in this file —
 * no real HTTP calls.
 */
final class MockTransport implements HttpTransport
{
    /** @var list<array{method:string,url:string,headers:array<string,string>,body:?string}> */
    public array $captured = [];

    /** @var list<array{status:int,headers:array<string,string>,body:string}> */
    public array $queue = [];

    /** @param ?\Throwable $exception will be thrown on next send() */
    public ?\Throwable $throwOnce = null;

    public function send(string $method, string $url, array $headers, ?string $body, float $timeoutSeconds): array
    {
        $this->captured[] = ['method' => $method, 'url' => $url, 'headers' => $headers, 'body' => $body];
        if ($this->throwOnce !== null) {
            $e = $this->throwOnce;
            $this->throwOnce = null;
            throw $e;
        }
        if ($this->queue === []) {
            throw new \RuntimeException('MockTransport: no response queued');
        }
        return array_shift($this->queue);
    }

    public function queue(int $status, array $body = [], array $headers = []): self
    {
        $headers = array_change_key_case($headers, CASE_LOWER);
        $this->queue[] = [
            'status'  => $status,
            'headers' => $headers,
            'body'    => json_encode($body, JSON_THROW_ON_ERROR),
        ];
        return $this;
    }

    public function queueRaw(int $status, string $body, array $headers = []): self
    {
        $headers = array_change_key_case($headers, CASE_LOWER);
        $this->queue[] = ['status' => $status, 'headers' => $headers, 'body' => $body];
        return $this;
    }
}

final class FlareClientTest extends TestCase
{
    private const API_KEY = 'zf_test_sk_local_development_key';
    private const BASE_URL = 'https://api.example.com';

    private MockTransport $transport;
    private FlareClient $client;

    protected function setUp(): void
    {
        $this->transport = new MockTransport();
        // Disable retries here — retry behavior has its own dedicated tests.
        $this->client = new FlareClient(
            apiKey: self::API_KEY,
            baseUrl: self::BASE_URL,
            maxRetries: 0,
            transport: $this->transport,
        );
    }

    // ── Constructor ─────────────────────────────────────────────────────────

    public function testRaisesIfApiKeyEmpty(): void
    {
        putenv('FLARE_API_KEY=');
        $this->expectException(\InvalidArgumentException::class);
        new FlareClient(apiKey: '');
    }

    public function testFallsBackToEnvVar(): void
    {
        putenv('FLARE_API_KEY=zf_test_sk_env');
        try {
            $c = new FlareClient(transport: new MockTransport());
            $ref = new \ReflectionProperty($c, 'apiKey');
            $this->assertSame('zf_test_sk_env', $ref->getValue($c));
        } finally {
            putenv('FLARE_API_KEY=');
        }
    }

    public function testExplicitApiKeyBeatsEnvVar(): void
    {
        putenv('FLARE_API_KEY=from_env');
        try {
            $c = new FlareClient(apiKey: 'explicit', transport: new MockTransport());
            $ref = new \ReflectionProperty($c, 'apiKey');
            $this->assertSame('explicit', $ref->getValue($c));
        } finally {
            putenv('FLARE_API_KEY=');
        }
    }

    // ── Headers ─────────────────────────────────────────────────────────────

    public function testCreateJobInjectsAuthHeader(): void
    {
        $this->transport->queue(200, ['id' => 'job_x', 'state' => 'pending']);
        $this->client->createJob(['job_type' => 'x']);
        $this->assertSame('Bearer ' . self::API_KEY, $this->transport->captured[0]['headers']['Authorization']);
    }

    public function testCreateJobInjectsContentTypeAndAccept(): void
    {
        $this->transport->queue(200, ['id' => 'job_x', 'state' => 'pending']);
        $this->client->createJob(['job_type' => 'x']);
        $this->assertSame('application/json', $this->transport->captured[0]['headers']['Content-Type']);
        $this->assertSame('application/json', $this->transport->captured[0]['headers']['Accept']);
    }

    public function testInjectsIdempotencyKeyWhenProvided(): void
    {
        $this->transport->queue(200, ['id' => 'job_x', 'state' => 'pending']);
        $this->client->createJob(['job_type' => 'x'], idempotencyKey: 'idem-abc-123');
        $this->assertSame('idem-abc-123', $this->transport->captured[0]['headers']['Idempotency-Key']);
    }

    public function testOmitsIdempotencyKeyWhenNotProvided(): void
    {
        $this->transport->queue(200, ['id' => 'job_x', 'state' => 'pending']);
        $this->client->createJob(['job_type' => 'x']);
        $this->assertArrayNotHasKey('Idempotency-Key', $this->transport->captured[0]['headers']);
    }

    public function testInjectsXRequestIdWhenProvided(): void
    {
        $this->transport->queue(200, ['id' => 'job_x', 'state' => 'pending']);
        $this->client->createJob(['job_type' => 'x'], requestId: 'trace-abc-123');
        $this->assertSame('trace-abc-123', $this->transport->captured[0]['headers']['X-Request-Id']);
    }

    // ── URL construction ────────────────────────────────────────────────────

    public function testCreateJobPostsToCorrectUrl(): void
    {
        $this->transport->queue(200, ['id' => 'job_x', 'state' => 'pending']);
        $this->client->createJob(['job_type' => 'x']);
        $this->assertSame('POST', $this->transport->captured[0]['method']);
        $this->assertStringEndsWith('/flare/v1/jobs', $this->transport->captured[0]['url']);
    }

    public function testGetJobEncodesIdInPath(): void
    {
        $this->transport->queue(200, ['id' => 'job/with space']);
        $this->client->getJob('job/with space');
        $this->assertStringContainsString('job%2Fwith%20space', $this->transport->captured[0]['url']);
    }

    public function testListJobsBuildsQueryString(): void
    {
        $this->transport->queue(200, ['jobs' => [], 'has_more' => false]);
        $this->client->listJobs(state: 'failed', queue: 'critical', limit: 25);
        $this->assertStringContainsString('state=failed', $this->transport->captured[0]['url']);
        $this->assertStringContainsString('queue=critical', $this->transport->captured[0]['url']);
        $this->assertStringContainsString('limit=25', $this->transport->captured[0]['url']);
    }

    // ── 404 / 409 short-circuit ─────────────────────────────────────────────

    public function testGetJobReturnsNullOn404(): void
    {
        $this->transport->queue(404, ['error' => ['code' => 'job_not_found', 'message' => 'nope', 'request_id' => 'r']]);
        $this->assertNull($this->client->getJob('missing'));
    }

    public function testCancelJobReturnsNullOn409(): void
    {
        $this->transport->queue(409, ['error' => ['code' => 'invalid_state', 'message' => 'no', 'request_id' => 'r']]);
        $this->assertNull($this->client->cancelJob('j'));
    }

    public function testRetryJobReturnsNullOn409(): void
    {
        $this->transport->queue(409, ['error' => ['code' => 'invalid_state', 'message' => 'no', 'request_id' => 'r']]);
        $this->assertNull($this->client->retryJob('j'));
    }

    // ── Error classes ───────────────────────────────────────────────────────

    public function testAuthExceptionOn401(): void
    {
        $this->transport->queue(401, ['error' => ['code' => 'unauthorized', 'message' => 'bad key', 'request_id' => 'r1']]);
        try {
            $this->client->createJob(['job_type' => 'x']);
            $this->fail('expected AuthException');
        } catch (AuthException $e) {
            $this->assertSame(401, $e->statusCode);
            $this->assertSame('unauthorized', $e->errorCode);
        }
    }

    public function testQuotaExceptionOn402(): void
    {
        $this->transport->queue(402, ['error' => ['code' => 'billing_state_blocked', 'message' => 'pay up', 'request_id' => 'r2']]);
        $this->expectException(QuotaException::class);
        $this->client->createJob(['job_type' => 'x']);
    }

    public function testNotFoundExceptionOnDirect404(): void
    {
        // CreateJob does NOT short-circuit on 404; only GetJob does.
        $this->transport->queue(404, ['error' => ['code' => 'unknown_route', 'message' => 'nope', 'request_id' => 'r3']]);
        $this->expectException(NotFoundException::class);
        $this->client->createJob(['job_type' => 'x']);
    }

    public function testConflictExceptionOnDirect409(): void
    {
        // CreateJob does NOT short-circuit on 409; only Cancel/Retry do.
        $this->transport->queue(409, ['error' => ['code' => 'idempotency_key_reuse', 'message' => 'no', 'request_id' => 'r4']]);
        $this->expectException(ConflictException::class);
        $this->client->createJob(['job_type' => 'x']);
    }

    public function testRateLimitExceptionOn429ParsesHeaders(): void
    {
        $this->transport->queue(429,
            ['error' => ['code' => 'rate_limit_exceeded', 'message' => 'slow', 'request_id' => 'r5']],
            ['X-RateLimit-Limit' => '100', 'X-RateLimit-Remaining' => '0', 'X-RateLimit-Reset' => '1700000000'],
        );
        try {
            $this->client->createJob(['job_type' => 'x']);
            $this->fail('expected RateLimitException');
        } catch (RateLimitException $e) {
            $this->assertSame(100, $e->limit);
            $this->assertSame(0, $e->remaining);
            $this->assertSame(1700000000, $e->retryAfter);
        }
    }

    public function testGenericFlareExceptionOn500(): void
    {
        $this->transport->queue(500, ['error' => ['code' => 'internal_error', 'message' => 'boom', 'request_id' => 'r6']]);
        $this->expectException(FlareException::class);
        $this->client->createJob(['job_type' => 'x']);
    }

    public function testHandlesNonJsonErrorBody(): void
    {
        $this->transport->queueRaw(502, 'plain-text 502');
        $this->expectException(FlareException::class);
        $this->client->createJob(['job_type' => 'x']);
    }

    // ── Retry policy ────────────────────────────────────────────────────────

    public function testRetries503ThenSucceeds(): void
    {
        $transport = new MockTransport();
        $transport->queue(503)
                  ->queue(200, ['id' => 'job_x', 'state' => 'pending']);
        $client = new FlareClient(
            apiKey: self::API_KEY,
            baseUrl: self::BASE_URL,
            maxRetries: 3,
            retryBaseDelayMs: 1,
            retryMaxDelayMs: 1,
            transport: $transport,
        );
        $result = $client->createJob(['job_type' => 'x']);
        $this->assertSame('job_x', $result['id']);
        $this->assertCount(2, $transport->captured);
    }

    /** @dataProvider nonRetryableStatuses */
    public function testDoesNotRetryNonRetryableStatus(int $status): void
    {
        $transport = new MockTransport();
        $transport->queue($status, ['error' => ['code' => 'x', 'message' => 'x', 'request_id' => 'r']]);
        $client = new FlareClient(
            apiKey: self::API_KEY, baseUrl: self::BASE_URL,
            maxRetries: 3, retryBaseDelayMs: 1, retryMaxDelayMs: 1,
            transport: $transport,
        );
        try {
            $client->createJob(['job_type' => 'x']);
        } catch (FlareException) {
            // expected
        }
        $this->assertCount(1, $transport->captured, "expected 1 call for status $status");
    }

    /** @return list<array{int}> */
    public static function nonRetryableStatuses(): array
    {
        return [[400], [401], [402], [404], [409], [500]];
    }

    public function testMaxRetriesZeroDisablesRetries(): void
    {
        $transport = new MockTransport();
        $transport->queue(503);
        $client = new FlareClient(apiKey: self::API_KEY, baseUrl: self::BASE_URL, maxRetries: 0, transport: $transport);
        try {
            $client->createJob(['job_type' => 'x']);
        } catch (FlareException) {
            // expected
        }
        $this->assertCount(1, $transport->captured);
    }

    public function testStopsAfterMaxRetries(): void
    {
        $transport = new MockTransport();
        for ($i = 0; $i < 5; $i++) {
            $transport->queue(503, ['error' => ['code' => 'unavailable', 'message' => 'x', 'request_id' => 'r']]);
        }
        $client = new FlareClient(
            apiKey: self::API_KEY, baseUrl: self::BASE_URL,
            maxRetries: 2, retryBaseDelayMs: 1, retryMaxDelayMs: 1,
            transport: $transport,
        );
        try {
            $client->createJob(['job_type' => 'x']);
            $this->fail('expected FlareException');
        } catch (FlareException) {
            // 1 initial + 2 retries = 3 total
            $this->assertCount(3, $transport->captured);
        }
    }

    public function testHonorsRetryAfterZero(): void
    {
        $transport = new MockTransport();
        $transport->queue(429, [], ['Retry-After' => '0'])
                  ->queue(200, ['id' => 'job_x', 'state' => 'pending']);
        $client = new FlareClient(
            apiKey: self::API_KEY, baseUrl: self::BASE_URL,
            maxRetries: 3, retryBaseDelayMs: 1, retryMaxDelayMs: 1,
            transport: $transport,
        );
        $start = microtime(true);
        $client->createJob(['job_type' => 'x']);
        $elapsed = microtime(true) - $start;
        $this->assertLessThan(0.1, $elapsed);
        $this->assertCount(2, $transport->captured);
    }

    public function testNetworkErrorIsRetried(): void
    {
        $transport = new MockTransport();
        $transport->throwOnce = new \RuntimeException('simulated network failure');
        $transport->queue(200, ['id' => 'job_x', 'state' => 'pending']);
        $client = new FlareClient(
            apiKey: self::API_KEY, baseUrl: self::BASE_URL,
            maxRetries: 3, retryBaseDelayMs: 1, retryMaxDelayMs: 1,
            transport: $transport,
        );
        $result = $client->createJob(['job_type' => 'x']);
        $this->assertSame('job_x', $result['id']);
        $this->assertCount(2, $transport->captured);
    }
}
