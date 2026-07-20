<?php

declare(strict_types=1);

namespace Zeridion\Flare\Worker;

use Zeridion\Flare\HttpTransport;
use Zeridion\Flare\Worker\Internal\Clock;
use Zeridion\Flare\Worker\Internal\Heartbeat;
use Zeridion\Flare\Worker\Internal\JobExecutor;
use Zeridion\Flare\Worker\Internal\JobRegistry;
use Zeridion\Flare\Worker\Internal\PollLoop;
use Zeridion\Flare\Worker\Internal\SignalGuard;
use Zeridion\Flare\Worker\Internal\SignalHandler;
use Zeridion\Flare\Worker\Internal\SystemClock;
use Zeridion\Flare\Worker\Internal\WorkerClient;
use Zeridion\Flare\Worker\Internal\WorkerId;
use Zeridion\Flare\Worker\Protocol\RecurringSchedule;
use Zeridion\Flare\Worker\Protocol\RegisterWorkerRequest;

/**
 * The built-in background-job worker host for the Zeridion Flare PHP SDK.
 *
 * Register your `#[FlareJob]` classes, then call {@see self::run()}: the worker
 * announces itself, long-polls for jobs, dispatches each to its handler with a
 * heartbeating context, honours server cancellation and a per-job timeout, acks
 * the outcome, and drains the in-flight job on SIGTERM before exiting.
 *
 * Stock PHP has no shared-memory threads, so this host runs **one job per
 * process**. Scale throughput by running multiple processes under a supervisor
 * (`numprocs`). The worker MUST NOT enqueue its own work.
 *
 * @example
 *   $worker = new FlareWorker(WorkerOptions::fromEnv());
 *   $worker->register(SendWelcomeEmail::class);
 *   $worker->register(NightlyCleanup::class);
 *   exit($worker->run());
 */
final class FlareWorker
{
    private readonly JobRegistry $registry;
    private readonly WorkerClient $client;
    private readonly JobExecutor $executor;
    private readonly Heartbeat $heartbeat;
    private readonly SignalHandler $signals;
    private readonly Clock $clock;
    private readonly string $workerId;
    private bool $started = false;

    public function __construct(
        private readonly WorkerOptions $options = new WorkerOptions(),
        ?HttpTransport $transport = null,
        ?Clock $clock = null,
        ?SignalHandler $signals = null,
        ?WorkerClient $client = null,
    ) {
        $this->registry = new JobRegistry();
        $this->clock    = $clock ?? new SystemClock();
        $this->signals  = $signals ?? new SignalGuard();
        $this->client   = $client ?? new WorkerClient($options, $transport);
        $this->executor = new JobExecutor($this->registry);
        $this->workerId = WorkerId::generate();
        $this->heartbeat = new Heartbeat($this->client, $this->workerId, $options->logger);
    }

    /**
     * Register a job class (reads its {@see FlareJob} attribute).
     *
     * @param class-string             $className
     * @param (callable():object)|null $factory Custom per-execution instance factory.
     */
    public function register(string $className, ?callable $factory = null): self
    {
        $this->registry->register($className, $factory);
        return $this;
    }

    /**
     * Register many job classes at once.
     *
     * @param iterable<class-string> $classNames
     */
    public function registerAll(iterable $classNames): self
    {
        foreach ($classNames as $className) {
            $this->register($className);
        }
        return $this;
    }

    public function workerId(): string
    {
        return $this->workerId;
    }

    /**
     * Run the worker until shutdown. Returns a process exit code (0 = clean).
     *
     * On return the host should `exit()` the code so a supervisor restarts a
     * fresh process (which also resolves a recycle).
     */
    public function run(): int
    {
        if ($this->registry->isEmpty()) {
            $this->options->logger->log('warning', 'no_job_types', []);
            return 0;
        }

        $this->signals->install();
        $this->started = true;

        if ($this->options->concurrency > 1) {
            $this->options->logger->log('warning', 'concurrency_ignored', [
                'requested'  => $this->options->concurrency,
                'effective'  => 1,
            ]);
        }
        if (!SignalGuard::pcntlAvailable()) {
            $this->options->logger->log('warning', 'pcntl_unavailable', []);
        }

        $this->options->logger->log('info', 'worker_starting', [
            'worker_id'      => $this->workerId,
            'job_type_count' => count($this->registry->jobTypes()),
            'queues'         => implode(', ', $this->registry->queues()),
        ]);

        $this->registerWorker();

        $loop = new PollLoop(
            client:    $this->client,
            registry:  $this->registry,
            executor:  $this->executor,
            heartbeat: $this->heartbeat,
            signals:   $this->signals,
            options:   $this->options,
            workerId:  $this->workerId,
            clock:     $this->clock,
            logger:    $this->options->logger,
        );

        $loop->run();

        $this->options->logger->log('info', 'worker_stopped', ['worker_id' => $this->workerId]);
        return 0;
    }

    /**
     * Announce the worker (best-effort — a failed register never blocks the
     * poll loop).
     */
    private function registerWorker(): void
    {
        $recurring = [];
        foreach ($this->registry->all() as $def) {
            if ($def->cron !== null) {
                $recurring[] = new RecurringSchedule(
                    jobType:        $def->jobType,
                    cronExpression: $def->cron,
                    queue:          $def->queue,
                    timezone:       $def->timezone,
                    maxAttempts:    $def->maxAttempts,
                    timeoutSeconds: $def->timeoutSeconds,
                );
            }
        }

        $request = new RegisterWorkerRequest(
            workerId:           $this->workerId,
            queues:             $this->registry->queues(),
            jobTypes:           $this->registry->jobTypes(),
            hostname:           gethostname() ?: null,
            sdkVersion:         \Zeridion\Flare\FlareClient::VERSION,
            recurringSchedules: $recurring,
        );

        $result = $this->client->register($request);
        if ($result !== null) {
            $this->options->logger->log('info', 'worker_registered', ['worker_id' => $this->workerId]);
        } else {
            $this->options->logger->log('warning', 'registration_failed', ['worker_id' => $this->workerId]);
        }
    }

    // ── Internals exposed for the conformance harness / tests ───────────────

    /**
     * Expose the internal poll loop with the wired collaborators. Used by tests
     * to drive a single job deterministically (with an injected fake clock).
     *
     * @internal
     */
    public function newPollLoop(): PollLoop
    {
        return new PollLoop(
            client:    $this->client,
            registry:  $this->registry,
            executor:  $this->executor,
            heartbeat: $this->heartbeat,
            signals:   $this->signals,
            options:   $this->options,
            workerId:  $this->workerId,
            clock:     $this->clock,
            logger:    $this->options->logger,
        );
    }

    /** @internal */
    public function registryForTesting(): JobRegistry
    {
        return $this->registry;
    }
}
