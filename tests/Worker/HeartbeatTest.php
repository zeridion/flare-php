<?php

declare(strict_types=1);

namespace Zeridion\Flare\Tests\Worker;

use PHPUnit\Framework\TestCase;
use Zeridion\Flare\Tests\Worker\Support\Fixtures;
use Zeridion\Flare\Tests\Worker\Support\MockTransport;
use Zeridion\Flare\Worker\Cancellation;
use Zeridion\Flare\Worker\Internal\Heartbeat;
use Zeridion\Flare\Worker\Internal\WorkerClient;
use Zeridion\Flare\Worker\ProgressSlot;
use Zeridion\Flare\Worker\WorkerOptions;

/**
 * Mirrors the .NET HeartbeatIntegrationTests at the unit layer: cadence is a
 * pure asserted function, a single synchronous beat() drives progress + cancel,
 * and a transport failure is swallowed (best-effort).
 */
final class HeartbeatTest extends TestCase
{
    private function heartbeat(MockTransport $transport): Heartbeat
    {
        $options = new WorkerOptions(apiKey: Fixtures::API_KEY, baseUrl: Fixtures::BASE_URL);
        $client = new WorkerClient($options, $transport);
        return new Heartbeat($client, 'wrk_test_1_abcdef123456');
    }

    // ── Pure cadence floor ──────────────────────────────────────────────────

    /**
     * @dataProvider intervalSecondsCases
     */
    public function testIntervalSecondsFloor(int $timeout, int $expected): void
    {
        $this->assertSame($expected, Heartbeat::intervalSeconds($timeout));
    }

    /** @return list<array{int,int}> */
    public static function intervalSecondsCases(): array
    {
        return [
            [0, 10],     // floor
            [1, 10],     // floor (1/3 = 0)
            [29, 10],    // floor (29/3 = 9)
            [30, 10],    // exactly 10
            [60, 20],    // timeout/3
            [90, 30],
            [1800, 600], // 30-min default
        ];
    }

    /**
     * The FLARE_HEARTBEAT_MIN_MS seam replaces the 10 s floor, so a low seam +
     * low timeout time-compresses the cadence; a high timeout still governs.
     *
     * @dataProvider intervalMsCases
     */
    public function testIntervalMsAppliesSeam(int $timeout, int $minMs, int $expected): void
    {
        $this->assertSame($expected, Heartbeat::intervalMs($timeout, $minMs));
    }

    /** @return list<array{int,int,int}> */
    public static function intervalMsCases(): array
    {
        return [
            [0, 200, 200],       // seam floor when timeout/3 is 0
            [3, 200, 1000],      // timeout/3 = 1 s > 200 ms seam
            [30, 200, 10_000],   // timeout/3 = 10 s governs
            [60, 200, 20_000],   // timeout/3 = 20 s governs
            [0, 10_000, 10_000], // default seam == protocol floor
            [30, 10_000, 10_000],
        ];
    }

    // ── beat() seam ─────────────────────────────────────────────────────────

    public function testBeatSendsProgressAndReturnsFalseOnOk(): void
    {
        $transport = (new MockTransport())->reply('/workers/heartbeat', 200, ['status' => 'ok']);
        $hb = $this->heartbeat($transport);

        $progress = new ProgressSlot();
        $progress->set(0.5);
        $cancellation = new Cancellation();

        $cancelled = $hb->beat('job_1', $progress, $cancellation);

        $this->assertFalse($cancelled);
        $this->assertFalse($cancellation->isCancellationRequested());
        $sent = $transport->requestsFor('/workers/heartbeat')[0]['body'];
        $this->assertSame(0.5, $sent['progress']);
        $this->assertSame('job_1', $sent['job_id']);
    }

    public function testBeatOmitsProgressWhenUnset(): void
    {
        $transport = (new MockTransport())->reply('/workers/heartbeat', 200, ['status' => 'ok']);
        $hb = $this->heartbeat($transport);

        $hb->beat('job_1', new ProgressSlot(), new Cancellation());

        $sent = $transport->requestsFor('/workers/heartbeat')[0]['body'];
        // progress key OMITTED entirely when no value has been reported.
        $this->assertArrayNotHasKey('progress', $sent);
    }

    public function testBeatTripsCancellationOnCancelStatus(): void
    {
        $transport = (new MockTransport())->reply('/workers/heartbeat', 200, ['status' => 'cancel']);
        $hb = $this->heartbeat($transport);

        $cancellation = new Cancellation();
        $cancelled = $hb->beat('job_1', new ProgressSlot(), $cancellation);

        $this->assertTrue($cancelled);
        $this->assertTrue($cancellation->isCancellationRequested());
    }

    public function testBeatSwallowsTransportFailure(): void
    {
        // A 500 makes the strict client throw; the heartbeat layer must swallow.
        $transport = (new MockTransport())->reply('/workers/heartbeat', 500, ['error' => ['code' => 'x', 'message' => 'boom', 'request_id' => 'r']]);
        $hb = $this->heartbeat($transport);

        $cancellation = new Cancellation();
        $cancelled = $hb->beat('job_1', new ProgressSlot(), $cancellation);

        $this->assertFalse($cancelled);
        $this->assertFalse($cancellation->isCancellationRequested());
    }
}
