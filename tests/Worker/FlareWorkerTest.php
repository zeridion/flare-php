<?php

declare(strict_types=1);

namespace Zeridion\Flare\Tests\Worker;

use PHPUnit\Framework\TestCase;
use Zeridion\Flare\Tests\Worker\Support\FakeClock;
use Zeridion\Flare\Tests\Worker\Support\FakeSignalGuard;
use Zeridion\Flare\Tests\Worker\Support\Fixtures;
use Zeridion\Flare\Tests\Worker\Support\Jobs\RecurringCleanup;
use Zeridion\Flare\Tests\Worker\Support\Jobs\SimpleJob;
use Zeridion\Flare\Tests\Worker\Support\MockTransport;
use Zeridion\Flare\Tests\Worker\Support\RecordingLogger;
use Zeridion\Flare\Worker\FlareWorker;
use Zeridion\Flare\Worker\Internal\WorkerClient;
use Zeridion\Flare\Worker\WorkerOptions;

/**
 * The public FlareWorker facade: registration, worker-id shape, the
 * no-job-types early exit, best-effort register-on-startup (incl. recurring
 * schedules with timezone), and the degraded-mode startup warnings.
 */
final class FlareWorkerTest extends TestCase
{
    protected function setUp(): void
    {
        SimpleJob::reset();
    }

    private function worker(
        MockTransport $transport,
        FakeSignalGuard $signals,
        FakeClock $clock,
        RecordingLogger $logger,
        ?WorkerOptions $options = null,
    ): FlareWorker {
        $options ??= new WorkerOptions(
            apiKey:              Fixtures::API_KEY,
            baseUrl:             Fixtures::BASE_URL,
            pollIntervalSeconds: 1.0,
            heartbeatMinMs:      50,
            logger:              $logger,
        );
        $options->logger = $logger;
        $client = new WorkerClient($options, $transport);
        return new FlareWorker(
            options:   $options,
            transport: $transport,
            clock:     $clock,
            signals:   $signals,
            client:    $client,
        );
    }

    public function testWorkerIdHasCorrectShape(): void
    {
        $worker = new FlareWorker(new WorkerOptions(apiKey: Fixtures::API_KEY));
        $this->assertMatchesRegularExpression('/^wrk_[A-Za-z0-9_-]+_[0-9]+_[0-9a-f]{12,}$/', $worker->workerId());
    }

    public function testNoJobTypesExitsCleanlyWithoutHttp(): void
    {
        $logger = new RecordingLogger();
        $transport = new MockTransport(); // no routes registered → any call would throw
        $signals = new FakeSignalGuard();
        $clock = new FakeClock();

        $worker = $this->worker($transport, $signals, $clock, $logger);
        $code = $worker->run(); // no jobs registered

        $this->assertSame(0, $code);
        $this->assertTrue($logger->has('no_job_types'));
        $this->assertSame([], $transport->captured, 'no HTTP calls when there are no jobs');
    }

    public function testRegistersWorkerOnStartupWithRecurringSchedule(): void
    {
        $logger = new RecordingLogger();
        $signals = new FakeSignalGuard();
        $clock = new FakeClock();
        // Stop after the first idle poll so run() returns.
        $clock->onSleep(static fn (int $n) => $n >= 1 ? $signals->requestStop() : null);

        $transport = (new MockTransport())
            ->on('/workers/register', static fn (): array => [200, ['status' => 'registered']])
            ->on('/workers/poll', static fn (): array => [200, ['jobs' => []]]);

        $worker = $this->worker($transport, $signals, $clock, $logger);
        $worker->register(SimpleJob::class);
        $worker->register(RecurringCleanup::class);
        $worker->run();

        $register = $transport->requestsFor('/workers/register');
        $this->assertCount(1, $register);
        $body = $register[0]['body'];

        $this->assertStringStartsWith('wrk_', $body['worker_id']);
        $this->assertContains(SimpleJob::class, $body['job_types']);
        $this->assertContains('nightly_cleanup', $body['job_types']);

        // recurring_schedules present, carrying cron + timezone (D7/G3).
        $this->assertArrayHasKey('recurring_schedules', $body);
        $schedule = $body['recurring_schedules'][0];
        $this->assertSame('nightly_cleanup', $schedule['job_type']);
        $this->assertSame('0 3 * * *', $schedule['cron_expression']);
        $this->assertSame('America/New_York', $schedule['timezone']);

        $this->assertTrue($logger->has('worker_registered'));
        $this->assertTrue($logger->has('worker_starting'));
    }

    public function testRegistrationFailureIsNonFatal(): void
    {
        $logger = new RecordingLogger();
        $signals = new FakeSignalGuard();
        $clock = new FakeClock();
        $clock->onSleep(static fn (int $n) => $n >= 1 ? $signals->requestStop() : null);

        // register fails (503) but poll still proceeds → worker runs anyway.
        $transport = (new MockTransport())
            ->on('/workers/register', static fn (): array => [503, ['error' => ['code' => 'x', 'message' => 'down', 'request_id' => 'r']]])
            ->on('/workers/poll', static fn (): array => [200, ['jobs' => []]]);

        $worker = $this->worker($transport, $signals, $clock, $logger);
        $worker->register(SimpleJob::class);
        $code = $worker->run();

        $this->assertSame(0, $code);
        $this->assertTrue($logger->has('registration_failed'));
        $this->assertGreaterThanOrEqual(1, $transport->countFor('/workers/poll'), 'poll proceeds despite failed register');
    }

    public function testConcurrencyAboveOneLogsIgnoredWarning(): void
    {
        $logger = new RecordingLogger();
        $signals = new FakeSignalGuard();
        $signals->requestStop(); // exit immediately after startup logs
        $clock = new FakeClock();

        $options = new WorkerOptions(
            apiKey:      Fixtures::API_KEY,
            baseUrl:     Fixtures::BASE_URL,
            concurrency: 5,
            logger:      $logger,
        );
        $transport = (new MockTransport())
            ->on('/workers/register', static fn (): array => [200, ['status' => 'registered']])
            ->on('/workers/poll', static fn (): array => [200, ['jobs' => []]]);

        $worker = $this->worker($transport, $signals, $clock, $logger, $options);
        $worker->register(SimpleJob::class);
        $worker->run();

        $warnings = $logger->withMessage('concurrency_ignored');
        $this->assertNotEmpty($warnings);
        $this->assertSame(5, $warnings[0]['context']['requested']);
        $this->assertSame(1, $warnings[0]['context']['effective']);
    }

    public function testRegisterAllRegistersEveryClass(): void
    {
        $worker = new FlareWorker(new WorkerOptions(apiKey: Fixtures::API_KEY));
        $worker->registerAll([SimpleJob::class, RecurringCleanup::class]);

        $registry = $worker->registryForTesting();
        $this->assertContains(SimpleJob::class, $registry->jobTypes());
        $this->assertContains('nightly_cleanup', $registry->jobTypes());
    }
}
