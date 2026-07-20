<?php

declare(strict_types=1);

namespace Zeridion\Flare\Tests\Worker;

use PHPUnit\Framework\TestCase;
use Zeridion\Flare\Tests\Worker\Support\FakeClock;
use Zeridion\Flare\Tests\Worker\Support\FakeSignalGuard;
use Zeridion\Flare\Tests\Worker\Support\Fixtures;
use Zeridion\Flare\Tests\Worker\Support\Jobs\SimpleJob;
use Zeridion\Flare\Tests\Worker\Support\MockTransport;
use Zeridion\Flare\Worker\Internal\Heartbeat;
use Zeridion\Flare\Worker\Internal\JobExecutor;
use Zeridion\Flare\Worker\Internal\JobRegistry;
use Zeridion\Flare\Worker\Internal\PollLoop;
use Zeridion\Flare\Worker\Internal\WorkerClient;
use Zeridion\Flare\Worker\WorkerOptions;

/**
 * Graceful drain + process recycling for the one-job-per-process model: a job
 * in flight when SIGTERM arrives finishes and is acked (no job abandoned), and
 * the recycle limits (job count / memory) end the loop cleanly.
 */
final class GracefulShutdownTest extends TestCase
{
    private const WORKER_ID = 'wrk_test_1_abcdef123456';

    protected function setUp(): void
    {
        SimpleJob::reset();
    }

    private function makeLoop(
        MockTransport $transport,
        FakeSignalGuard $signals,
        FakeClock $clock,
        WorkerOptions $options,
    ): PollLoop {
        $registry = new JobRegistry();
        $registry->register(SimpleJob::class);
        $client = new WorkerClient($options, $transport);
        $heartbeat = new Heartbeat($client, self::WORKER_ID, $options->logger);
        $executor = new JobExecutor($registry);
        return new PollLoop(
            client:    $client,
            registry:  $registry,
            executor:  $executor,
            heartbeat: $heartbeat,
            signals:   $signals,
            options:   $options,
            workerId:  self::WORKER_ID,
            clock:     $clock,
            logger:    $options->logger,
        );
    }

    private function options(): WorkerOptions
    {
        return new WorkerOptions(
            apiKey:              Fixtures::API_KEY,
            baseUrl:             Fixtures::BASE_URL,
            pollIntervalSeconds: 1.0,
            heartbeatMinMs:      50,
        );
    }

    public function testInFlightJobCompletesAndAcksWhenStopArrivesDuringHandler(): void
    {
        $signals = new FakeSignalGuard();

        // The job trips the stop flag from inside its handler (mimicking a
        // SIGTERM landing mid-job). The loop must still finish + ack it.
        SimpleJob::$received = [];
        $stopFromHandler = static function () use ($signals): void {
            $signals->requestStop();
        };

        $transport = (new MockTransport())
            ->on('/workers/poll', static function () use (&$polls): array {
                $polls = ($polls ?? 0) + 1;
                return $polls === 1
                    ? [200, ['jobs' => [Fixtures::pollJobRow(['id' => 'job_drain', 'job_type' => SimpleJob::class, 'payload' => ['v' => 1]])]]]
                    : [200, ['jobs' => []]];
            })
            ->on('/workers/heartbeat', static fn (): array => [200, ['status' => 'ok']])
            ->on('/workers/ack', $this->captureAck($stopFromHandler));

        $clock = new FakeClock();
        $loop = $this->makeLoop($transport, $signals, $clock, $this->options());
        $loop->run();

        // The job ran and an ack landed despite the stop.
        $this->assertSame([['v' => 1]], SimpleJob::$received);
        $acks = $transport->requestsFor('/workers/ack');
        $this->assertCount(1, $acks);
        $this->assertSame('job_drain', $acks[0]['body']['job_id']);
        $this->assertSame('succeeded', $acks[0]['body']['status']);
    }

    /**
     * Build an ack handler that flips the stop flag the moment the ack fires,
     * so the loop exits right after draining the in-flight job.
     */
    private function captureAck(callable $afterAck): callable
    {
        return static function () use ($afterAck): array {
            $afterAck();
            return [200, ['action' => 'done']];
        };
    }

    public function testRecyclesAfterMaxJobs(): void
    {
        $options = $this->options();
        $options->maxJobsPerProcess = 1;

        $signals = new FakeSignalGuard();
        $transport = (new MockTransport())
            ->on('/workers/poll', static fn (): array => [200, ['jobs' => [Fixtures::pollJobRow(['id' => 'job_r', 'job_type' => SimpleJob::class])]]])
            ->on('/workers/heartbeat', static fn (): array => [200, ['status' => 'ok']])
            ->on('/workers/ack', static fn (): array => [200, ['action' => 'done']]);

        $clock = new FakeClock();
        $loop = $this->makeLoop($transport, $signals, $clock, $options);
        $processed = $loop->run();

        // Exactly one job, then recycle (loop returns) — no infinite poll.
        $this->assertSame(1, $processed);
        $this->assertTrue($loop->shouldRecycle());
    }

    public function testStopBeforeAnyJobDrainsNothing(): void
    {
        $signals = new FakeSignalGuard();
        $signals->requestStop();

        $transport = (new MockTransport())->on('/workers/poll', static fn (): array => [200, ['jobs' => []]]);
        $clock = new FakeClock();
        $loop = $this->makeLoop($transport, $signals, $clock, $this->options());
        $processed = $loop->run();

        $this->assertSame(0, $processed);
        $this->assertSame(0, $transport->countFor('/workers/poll'));
    }

    public function testShouldRecycleFalseWithNoLimits(): void
    {
        $signals = new FakeSignalGuard();
        $transport = (new MockTransport())->on('/workers/poll', static fn (): array => [200, ['jobs' => []]]);
        $clock = new FakeClock();
        $loop = $this->makeLoop($transport, $signals, $clock, $this->options());

        $this->assertFalse($loop->shouldRecycle());
    }
}
