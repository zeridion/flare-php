<?php

declare(strict_types=1);

namespace Zeridion\Flare\Tests\Worker;

use PHPUnit\Framework\TestCase;
use Zeridion\Flare\FlareClient;
use Zeridion\Flare\FlareException;
use Zeridion\Flare\Tests\Worker\Support\Fixtures;
use Zeridion\Flare\Tests\Worker\Support\MockTransport;

/**
 * The two NEW client methods (registerWorker / heartbeat) are STRICT — they
 * raise on any non-2xx (D4: best-effort policy lives in the worker layer, not
 * the client). They hit the correct routes and round-trip the response body.
 */
final class ClientWorkerEndpointsTest extends TestCase
{
    private function client(MockTransport $transport): FlareClient
    {
        return new FlareClient(
            apiKey:     Fixtures::API_KEY,
            baseUrl:    Fixtures::BASE_URL,
            maxRetries: 0,
            transport:  $transport,
        );
    }

    public function testRegisterWorkerHitsRouteAndReturnsBody(): void
    {
        $transport = (new MockTransport())->reply('/workers/register', 200, ['status' => 'registered']);
        $result = $this->client($transport)->registerWorker([
            'worker_id' => 'wrk_h_1_abcdef123456',
            'queues'    => ['default'],
            'job_types' => ['t'],
        ]);

        $this->assertSame(['status' => 'registered'], $result);
        $sent = $transport->requestsFor('/workers/register');
        $this->assertCount(1, $sent);
        $this->assertSame('POST', $sent[0]['method']);
        $this->assertStringEndsWith('/flare/v1/workers/register', $sent[0]['url']);
    }

    public function testHeartbeatHitsRouteAndReturnsStatus(): void
    {
        $transport = (new MockTransport())->reply('/workers/heartbeat', 200, ['status' => 'cancel']);
        $result = $this->client($transport)->heartbeat([
            'job_id'    => 'job_1',
            'worker_id' => 'wrk_h_1_abcdef123456',
        ]);

        $this->assertSame(['status' => 'cancel'], $result);
        $sent = $transport->requestsFor('/workers/heartbeat');
        $this->assertStringEndsWith('/flare/v1/workers/heartbeat', $sent[0]['url']);
    }

    public function testRegisterWorkerRaisesOnNon2xx(): void
    {
        $transport = (new MockTransport())->reply('/workers/register', 422, ['error' => ['code' => 'validation_error', 'message' => 'bad', 'request_id' => 'r']]);
        $this->expectException(FlareException::class);
        $this->client($transport)->registerWorker(['worker_id' => 'x', 'queues' => [], 'job_types' => []]);
    }

    public function testHeartbeatRaisesOnNon2xx(): void
    {
        $transport = (new MockTransport())->reply('/workers/heartbeat', 500, ['error' => ['code' => 'internal_error', 'message' => 'boom', 'request_id' => 'r']]);
        $this->expectException(FlareException::class);
        $this->client($transport)->heartbeat(['job_id' => 'j', 'worker_id' => 'w']);
    }

    public function testAuthHeaderInjectedOnWorkerEndpoints(): void
    {
        $transport = (new MockTransport())->reply('/workers/register', 200, ['status' => 'registered']);
        $this->client($transport)->registerWorker(['worker_id' => 'x', 'queues' => ['default'], 'job_types' => ['t']]);
        $headers = $transport->requestsFor('/workers/register')[0]['headers'];
        $this->assertSame('Bearer ' . Fixtures::API_KEY, $headers['Authorization']);
    }
}
