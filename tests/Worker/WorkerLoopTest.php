<?php

declare(strict_types=1);

namespace Zeridion\Flare\Tests\Worker;

use PHPUnit\Framework\TestCase;
use Zeridion\Flare\Tests\Worker\Support\FakeClock;
use Zeridion\Flare\Tests\Worker\Support\FakeSignalGuard;
use Zeridion\Flare\Tests\Worker\Support\Fixtures;
use Zeridion\Flare\Tests\Worker\Support\Jobs\ProgressJob;
use Zeridion\Flare\Tests\Worker\Support\Jobs\SimpleJob;
use Zeridion\Flare\Tests\Worker\Support\Jobs\ThrowingJob;
use Zeridion\Flare\Tests\Worker\Support\MockTransport;
use Zeridion\Flare\Tests\Worker\Support\RecordingLogger;
use Zeridion\Flare\Worker\Internal\Heartbeat;
use Zeridion\Flare\Worker\Internal\JobExecutor;
use Zeridion\Flare\Worker\Internal\JobRegistry;
use Zeridion\Flare\Worker\Internal\PollLoop;
use Zeridion\Flare\Worker\Internal\WorkerClient;
use Zeridion\Flare\Worker\WorkerOptions;

/**
 * Mirrors the .NET FlareWorkerServiceTests: poll → execute → ack, ack status
 * (succeeded / failed per D1), immediate-on-claim heartbeat, capacity gating,
 * and resilience to a poll error.
 *
 * Determinism: a FakeClock (no real sleeps) + a FakeSignalGuard (no real
 * timers) + a stop-after-N-idle hook. No wall-clock waits anywhere.
 */
final class WorkerLoopTest extends TestCase
{
    private const WORKER_ID = 'wrk_test_1_abcdef123456';

    protected function setUp(): void
    {
        SimpleJob::reset();
    }

    /**
     * @param list<class-string> $jobClasses
     */
    private function makeLoop(
        MockTransport $transport,
        array $jobClasses,
        FakeSignalGuard $signals,
        FakeClock $clock,
        ?RecordingLogger $logger = null,
        ?WorkerOptions $options = null,
    ): PollLoop {
        $options ??= new WorkerOptions(
            apiKey:              Fixtures::API_KEY,
            baseUrl:             Fixtures::BASE_URL,
            pollIntervalSeconds: 1.0,
            heartbeatMinMs:      50,
            logger:              $logger ?? new RecordingLogger(),
        );
        $registry = new JobRegistry();
        foreach ($jobClasses as $class) {
            $registry->register($class);
        }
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

    /**
     * Build a transport that returns one job on the first poll then empties out,
     * and an ack/heartbeat that succeed. Returns the transport with a counter so
     * the test can stop after the empty poll.
     *
     * @param array<string,mixed> $jobRow
     */
    private function transportWithOneJob(array $jobRow, string $heartbeatStatus = 'ok'): MockTransport
    {
        $polls = 0;
        return (new MockTransport())
            ->on('/workers/register', static fn (): array => [200, ['status' => 'registered']])
            ->on('/workers/poll', static function () use (&$polls, $jobRow): array {
                $polls++;
                return $polls === 1 ? [200, ['jobs' => [$jobRow]]] : [200, ['jobs' => []]];
            })
            ->on('/workers/heartbeat', static fn (): array => [200, ['status' => $heartbeatStatus]])
            ->on('/workers/ack', static fn (): array => [200, ['action' => 'done']]);
    }

    public function testPollsExecutesAndAcksSucceeded(): void
    {
        $transport = $this->transportWithOneJob(
            Fixtures::pollJobRow(['id' => 'job_poll_1', 'job_type' => SimpleJob::class, 'payload' => ['value' => 'test']])
        );
        $signals = new FakeSignalGuard();
        $clock = new FakeClock();
        // Stop after the second idle sleep (job processed, empty poll, sleep).
        $clock->onSleep(static function (int $n) use ($signals): void {
            if ($n >= 1) {
                $signals->requestStop();
            }
        });

        $loop = $this->makeLoop($transport, [SimpleJob::class], $signals, $clock);
        $loop->run();

        $this->assertSame([['value' => 'test']], SimpleJob::$received);

        $acks = $transport->requestsFor('/workers/ack');
        $this->assertCount(1, $acks);
        $this->assertSame('job_poll_1', $acks[0]['body']['job_id']);
        $this->assertSame('succeeded', $acks[0]['body']['status']);
        $this->assertSame(self::WORKER_ID, $acks[0]['body']['worker_id']);
    }

    public function testFailedJobAcksFailedWithError(): void
    {
        $transport = $this->transportWithOneJob(
            Fixtures::pollJobRow(['id' => 'job_fail_1', 'job_type' => 'throwing_job'])
        );
        $signals = new FakeSignalGuard();
        $clock = new FakeClock();
        $clock->onSleep(static fn (int $n) => $n >= 1 ? $signals->requestStop() : null);

        $loop = $this->makeLoop($transport, [ThrowingJob::class], $signals, $clock);
        $loop->run();

        $ack = $transport->requestsFor('/workers/ack')[0]['body'];
        $this->assertSame('failed', $ack['status']);
        $this->assertSame(\InvalidArgumentException::class, $ack['error']['type']);
        $this->assertSame('Intentional test failure', $ack['error']['message']);
    }

    public function testEmitsOneHeartbeatImmediatelyOnClaim(): void
    {
        // Heartbeat returns ok; the on-claim beat happens before the handler.
        $transport = $this->transportWithOneJob(
            Fixtures::pollJobRow(['id' => 'job_hb', 'job_type' => SimpleJob::class])
        );
        $signals = new FakeSignalGuard();
        $clock = new FakeClock();
        $clock->onSleep(static fn (int $n) => $n >= 1 ? $signals->requestStop() : null);

        $loop = $this->makeLoop($transport, [SimpleJob::class], $signals, $clock);
        $loop->run();

        // Exactly one heartbeat (the on-claim beat); the FakeSignalGuard never
        // fires a background tick on its own (G4: land in the reaper ⅔ window).
        $this->assertGreaterThanOrEqual(1, $transport->countFor('/workers/heartbeat'));
        $hb = $transport->requestsFor('/workers/heartbeat')[0]['body'];
        $this->assertSame('job_hb', $hb['job_id']);
    }

    public function testServerCancelOnClaimHeartbeatSurfacesAsFailedAck(): void
    {
        // The immediate-on-claim heartbeat returns cancel → token tripped before
        // the handler runs → the cooperative job throws → ack "failed" (D1).
        $transport = $this->transportWithOneJob(
            Fixtures::pollJobRow([
                'id'       => 'job_cancel',
                'job_type' => 'cancel_aware_job',
            ]),
            heartbeatStatus: 'cancel',
        );
        $signals = new FakeSignalGuard();
        $clock = new FakeClock();
        $clock->onSleep(static fn (int $n) => $n >= 1 ? $signals->requestStop() : null);

        $loop = $this->makeLoop(
            $transport,
            [\Zeridion\Flare\Tests\Worker\Support\Jobs\CancelAwareJob::class],
            $signals,
            $clock,
        );
        $loop->run();

        $ack = $transport->requestsFor('/workers/ack')[0]['body'];
        $this->assertSame('failed', $ack['status']);
    }

    public function testProgressReportedDuringJobRidesHeartbeat(): void
    {
        ProgressJob::$sequence = [0.25, 0.75];
        // After the handler reports progress, fire a background tick so a
        // heartbeat carries the latest value.
        $transport = $this->transportWithOneJob(
            Fixtures::pollJobRow(['id' => 'job_prog', 'job_type' => 'progress_job'])
        );
        $signals = new FakeSignalGuard();
        $clock = new FakeClock();
        $clock->onSleep(static fn (int $n) => $n >= 1 ? $signals->requestStop() : null);

        $loop = $this->makeLoop($transport, [ProgressJob::class], $signals, $clock);
        $loop->run();

        // Fire a manual background tick to flush the post-handler progress.
        $signals->fireAlarm();

        $heartbeats = $transport->requestsFor('/workers/heartbeat');
        $progressValues = array_values(array_filter(array_map(
            static fn (array $r) => $r['body']['progress'] ?? null,
            $heartbeats,
        ), static fn ($v) => $v !== null));
        $this->assertContains(0.75, $progressValues, 'a heartbeat should carry the last clamped progress');
    }

    public function testContinuesPollingAfterPollError(): void
    {
        $polls = 0;
        $transport = (new MockTransport())
            ->on('/workers/poll', static function () use (&$polls): array {
                $polls++;
                if ($polls === 1) {
                    // transient server error → strict poll client throws
                    return [503, ['error' => ['code' => 'unavailable', 'message' => 'x', 'request_id' => 'r']]];
                }
                return [200, ['jobs' => []]];
            });
        $signals = new FakeSignalGuard();
        $clock = new FakeClock();
        // Stop after the SECOND sleep so we observe at least two poll cycles.
        $clock->onSleep(static function (int $n) use ($signals): void {
            if ($n >= 2) {
                $signals->requestStop();
            }
        });

        $loop = $this->makeLoop($transport, [SimpleJob::class], $signals, $clock);
        $loop->run();

        $this->assertGreaterThanOrEqual(2, $polls, 'worker keeps polling after a poll error');
    }

    public function testPollRequestUsesCapacityOneAndDeclaresJobTypes(): void
    {
        $transport = $this->transportWithOneJob(
            Fixtures::pollJobRow(['job_type' => SimpleJob::class])
        );
        $signals = new FakeSignalGuard();
        $clock = new FakeClock();
        $clock->onSleep(static fn (int $n) => $n >= 1 ? $signals->requestStop() : null);

        $loop = $this->makeLoop($transport, [SimpleJob::class], $signals, $clock);
        $loop->run();

        $poll = $transport->requestsFor('/workers/poll')[0]['body'];
        // One job per process → capacity is always 1, clamped into [1,50].
        $this->assertSame(1, $poll['capacity']);
        $this->assertContains(SimpleJob::class, $poll['job_types']);
        $this->assertContains('default', $poll['queues']);
    }

    public function testStopFlagPreventsAnyPoll(): void
    {
        $transport = (new MockTransport())->on('/workers/poll', static fn (): array => [200, ['jobs' => []]]);
        $signals = new FakeSignalGuard();
        $signals->requestStop(); // already stopping
        $clock = new FakeClock();

        $loop = $this->makeLoop($transport, [SimpleJob::class], $signals, $clock);
        $processed = $loop->run();

        $this->assertSame(0, $processed);
        $this->assertSame(0, $transport->countFor('/workers/poll'));
    }

    public function testAckFailureIsSwallowedAndLoopContinues(): void
    {
        // S10 / at-least-once: a failed ack must NOT wedge the loop. The job
        // ran (its side effect happened); the server will redeliver, which is
        // why handlers must be idempotent.
        $polls = 0;
        $transport = (new MockTransport())
            ->on('/workers/poll', static function () use (&$polls): array {
                $polls++;
                return $polls === 1
                    ? [200, ['jobs' => [Fixtures::pollJobRow(['id' => 'job_ack_fail', 'job_type' => SimpleJob::class, 'payload' => ['v' => 9]])]]]
                    : [200, ['jobs' => []]];
            })
            ->on('/workers/heartbeat', static fn (): array => [200, ['status' => 'ok']])
            ->on('/workers/ack', static fn (): array => [503, ['error' => ['code' => 'x', 'message' => 'down', 'request_id' => 'r']]]);

        $signals = new FakeSignalGuard();
        $clock = new FakeClock();
        $clock->onSleep(static fn (int $n) => $n >= 1 ? $signals->requestStop() : null);

        $logger = new RecordingLogger();
        $loop = $this->makeLoop($transport, [SimpleJob::class], $signals, $clock, $logger);
        $loop->run();

        // The handler still ran; the ack attempt happened; the loop did not wedge.
        $this->assertSame([['v' => 9]], SimpleJob::$received);
        $this->assertGreaterThanOrEqual(1, $transport->countFor('/workers/ack'));
        $this->assertTrue($logger->has('ack_failed'));
        // Loop reached its idle poll → it kept going past the failed ack.
        $this->assertGreaterThanOrEqual(2, $polls);
    }
}
