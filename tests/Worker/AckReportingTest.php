<?php

declare(strict_types=1);

namespace Zeridion\Flare\Tests\Worker;

use PHPUnit\Framework\TestCase;
use Zeridion\Flare\Tests\Worker\Support\Fixtures;
use Zeridion\Flare\Tests\Worker\Support\MockTransport;
use Zeridion\Flare\Worker\Internal\WorkerClient;
use Zeridion\Flare\Worker\Protocol\AckRequest;
use Zeridion\Flare\Worker\Protocol\HeartbeatRequest;
use Zeridion\Flare\Worker\Protocol\PollRequest;
use Zeridion\Flare\Worker\Protocol\RegisterWorkerRequest;
use Zeridion\Flare\Worker\WorkerOptions;

/**
 * The worker's per-verb HTTP policy (D4 / D5):
 *   - register / heartbeat are best-effort → swallow to null
 *   - poll / ack propagate
 *   - the poll client retries NOTHING (a poll timeout must not be re-issued)
 *   - ack retries at most once.
 */
final class AckReportingTest extends TestCase
{
    private function client(MockTransport $transport): WorkerClient
    {
        $options = new WorkerOptions(apiKey: Fixtures::API_KEY, baseUrl: Fixtures::BASE_URL);
        return new WorkerClient($options, $transport);
    }

    public function testRegisterSwallowsFailureToNull(): void
    {
        $transport = (new MockTransport())->reply('/workers/register', 503, ['error' => ['code' => 'x', 'message' => 'down', 'request_id' => 'r']]);
        $result = $this->client($transport)->register(new RegisterWorkerRequest('w', ['default'], ['t']));
        $this->assertNull($result);
    }

    public function testRegisterReturnsBodyOnSuccess(): void
    {
        $transport = (new MockTransport())->reply('/workers/register', 200, ['status' => 'registered']);
        $result = $this->client($transport)->register(new RegisterWorkerRequest('w', ['default'], ['t']));
        $this->assertSame('registered', $result['status']);
    }

    public function testHeartbeatSwallowsFailureToNull(): void
    {
        $transport = (new MockTransport())->reply('/workers/heartbeat', 500, ['error' => ['code' => 'x', 'message' => 'boom', 'request_id' => 'r']]);
        $result = $this->client($transport)->heartbeat(new HeartbeatRequest('j', 'w'));
        $this->assertNull($result);
    }

    public function testHeartbeatReturnsStatusOnSuccess(): void
    {
        $transport = (new MockTransport())->reply('/workers/heartbeat', 200, ['status' => 'ok']);
        $result = $this->client($transport)->heartbeat(new HeartbeatRequest('j', 'w'));
        $this->assertSame('ok', $result['status']);
    }

    public function testAckPropagatesError(): void
    {
        $transport = (new MockTransport())->reply('/workers/ack', 404, ['error' => ['code' => 'job_not_found', 'message' => 'gone', 'request_id' => 'r']]);
        $this->expectException(\Zeridion\Flare\NotFoundException::class);
        $this->client($transport)->ack(new AckRequest('j', 'w', AckRequest::STATUS_SUCCEEDED));
    }

    public function testAckParsesChildrenActivatedWithoutFailing(): void
    {
        // children_activated MAY appear on the ack response — tolerate it.
        $transport = (new MockTransport())->reply('/workers/ack', 200, [
            'action'             => 'done',
            'children_activated' => 3,
        ]);
        $result = $this->client($transport)->ack(new AckRequest('j', 'w', AckRequest::STATUS_SUCCEEDED));
        $this->assertSame('done', $result['action']);
        $this->assertSame(3, $result['children_activated']);
    }

    public function testPollDoesNotRetryOnServerError(): void
    {
        // maxRetries=0 on the poll client → a single 503 surfaces immediately
        // (no retry storm racing the long-poll window).
        $transport = (new MockTransport())->reply('/workers/poll', 503, ['error' => ['code' => 'x', 'message' => 'down', 'request_id' => 'r']]);
        try {
            $this->client($transport)->poll(new PollRequest('w', ['default'], 1));
            $this->fail('expected the poll to raise');
        } catch (\Zeridion\Flare\FlareException) {
            // exactly one attempt — no retry.
            $this->assertSame(1, $transport->countFor('/workers/poll'));
        }
    }

    public function testAckRetriesAtMostOnce(): void
    {
        $attempts = 0;
        $transport = (new MockTransport())->on('/workers/ack', static function () use (&$attempts): array {
            $attempts++;
            // Always 503 → the at-most-one-retry budget means 2 total attempts.
            return [503, ['error' => ['code' => 'x', 'message' => 'down', 'request_id' => 'r']]];
        });
        try {
            $this->client($transport)->ack(new AckRequest('j', 'w', AckRequest::STATUS_FAILED));
        } catch (\Zeridion\Flare\FlareException) {
            // 1 initial + 1 retry.
            $this->assertSame(2, $attempts);
        }
    }

    public function testPollMapsJobsToValueObjects(): void
    {
        $transport = (new MockTransport())->reply('/workers/poll', 200, [
            'jobs' => [Fixtures::pollJobRow(['id' => 'job_a', 'job_type' => 'send'])],
        ]);
        $jobs = $this->client($transport)->poll(new PollRequest('w', ['default'], 1));
        $this->assertCount(1, $jobs);
        $this->assertSame('job_a', $jobs[0]->id);
        $this->assertSame('send', $jobs[0]->jobType);
    }
}
