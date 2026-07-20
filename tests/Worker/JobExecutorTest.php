<?php

declare(strict_types=1);

namespace Zeridion\Flare\Tests\Worker;

use PHPUnit\Framework\TestCase;
use Zeridion\Flare\Tests\Worker\Support\Fixtures;
use Zeridion\Flare\Tests\Worker\Support\Jobs\DependencyJob;
use Zeridion\Flare\Tests\Worker\Support\Jobs\ProgressJob;
use Zeridion\Flare\Tests\Worker\Support\Jobs\RecurringCleanup;
use Zeridion\Flare\Tests\Worker\Support\Jobs\SimpleJob;
use Zeridion\Flare\Tests\Worker\Support\Jobs\ThrowingJob;
use Zeridion\Flare\Tests\Worker\Support\Jobs\TypedPayloadJob;
use Zeridion\Flare\Tests\Worker\Support\Jobs\WelcomeEmail;
use Zeridion\Flare\Tests\Worker\Support\Jobs\WrappedThrowJob;
use Zeridion\Flare\Worker\Cancellation;
use Zeridion\Flare\Worker\Internal\JobExecutor;
use Zeridion\Flare\Worker\Internal\JobRegistry;
use Zeridion\Flare\Worker\JobContext;
use Zeridion\Flare\Worker\ProgressSlot;
use Zeridion\Flare\Worker\Protocol\PollJob;

/**
 * Mirrors the .NET JobExecutorTests: success, recurring, unknown-type, exception
 * capture (incl. one-level unwrap), payload binding, and cooperative cancel.
 */
final class JobExecutorTest extends TestCase
{
    /** @var list<class-string> */
    private const JOB_CLASSES = [
        SimpleJob::class,
        ThrowingJob::class,
        RecurringCleanup::class,
        ProgressJob::class,
        TypedPayloadJob::class,
        WrappedThrowJob::class,
    ];

    protected function setUp(): void
    {
        SimpleJob::reset();
        TypedPayloadJob::$last = null;
        RecurringCleanup::$runs = 0;
    }

    private function executor(): JobExecutor
    {
        $registry = new JobRegistry();
        foreach (self::JOB_CLASSES as $class) {
            $registry->register($class);
        }
        return new JobExecutor($registry);
    }

    private function context(PollJob $job, ?Cancellation $cancellation = null, ?ProgressSlot $progress = null): JobContext
    {
        return new JobContext(
            jobId:        $job->id,
            attempt:      $job->attempt,
            maxAttempts:  $job->maxAttempts,
            enqueuedAt:   $job->enqueuedAt,
            jobType:      $job->jobType,
            cancellation: $cancellation ?? new Cancellation(),
            progressSlot: $progress ?? new ProgressSlot(),
        );
    }

    public function testExecutesPayloadJobSuccessfully(): void
    {
        $job = Fixtures::pollJob(['job_type' => SimpleJob::class, 'payload' => ['k' => 'v']]);
        $outcome = $this->executor()->execute($job, $this->context($job));

        $this->assertTrue($outcome->succeeded);
        $this->assertNull($outcome->error);
        $this->assertSame([['k' => 'v']], SimpleJob::$received);
    }

    public function testExecutesRecurringJobSuccessfully(): void
    {
        $job = Fixtures::pollJob(['job_type' => 'nightly_cleanup', 'payload' => null]);
        $outcome = $this->executor()->execute($job, $this->context($job));

        $this->assertTrue($outcome->succeeded);
        $this->assertSame(1, RecurringCleanup::$runs);
    }

    public function testUnknownJobTypeFailsWithRecognisableError(): void
    {
        $job = Fixtures::pollJob(['job_type' => 'no.such.type']);
        $outcome = $this->executor()->execute($job, $this->context($job));

        $this->assertFalse($outcome->succeeded);
        $this->assertNotNull($outcome->error);
        $this->assertStringContainsString('No job type registered', (string) $outcome->error->message);
        $this->assertSame(\RuntimeException::class, $outcome->error->type);
    }

    public function testCapturesExceptionAsFailure(): void
    {
        $job = Fixtures::pollJob(['job_type' => 'throwing_job']);
        $outcome = $this->executor()->execute($job, $this->context($job));

        $this->assertFalse($outcome->succeeded);
        $this->assertNotNull($outcome->error);
        $this->assertSame(\InvalidArgumentException::class, $outcome->error->type);
        $this->assertSame('Intentional test failure', $outcome->error->message);
        $this->assertNotEmpty($outcome->error->stackTrace);
    }

    public function testUnwrapsOneCauseLevelForErrorType(): void
    {
        $job = Fixtures::pollJob(['job_type' => 'wrapped_throw_job']);
        $outcome = $this->executor()->execute($job, $this->context($job));

        $this->assertFalse($outcome->succeeded);
        // The inner LogicException's type is reported, not the outer wrapper.
        $this->assertSame(\LogicException::class, $outcome->error?->type);
        $this->assertSame('the real cause', $outcome->error?->message);
    }

    public function testHydratesTypedPayload(): void
    {
        $job = Fixtures::pollJob([
            'job_type' => 'typed_payload_job',
            'payload'  => ['userId' => 'u_1', 'email' => 'a@example.com'],
        ]);
        $outcome = $this->executor()->execute($job, $this->context($job));

        $this->assertTrue($outcome->succeeded);
        $this->assertInstanceOf(WelcomeEmail::class, TypedPayloadJob::$last);
        $this->assertSame('u_1', TypedPayloadJob::$last->userId);
        $this->assertSame('a@example.com', TypedPayloadJob::$last->email);
    }

    public function testNullPayloadPassesThroughAsNull(): void
    {
        $job = Fixtures::pollJob(['job_type' => SimpleJob::class, 'payload' => null]);
        $outcome = $this->executor()->execute($job, $this->context($job));

        $this->assertTrue($outcome->succeeded);
        $this->assertSame([null], SimpleJob::$received);
    }

    public function testCooperativeCancellationSurfacesAsFailure(): void
    {
        $cancellation = new Cancellation();
        $cancellation->cancel();

        $registry = new JobRegistry();
        $registry->register(\Zeridion\Flare\Tests\Worker\Support\Jobs\CancelAwareJob::class);
        $executor = new JobExecutor($registry);

        $job = Fixtures::pollJob(['job_type' => 'cancel_aware_job']);
        $outcome = $executor->execute($job, $this->context($job, $cancellation));

        // D1: a cancelled job surfaces as a normal failure (acked "failed").
        $this->assertFalse($outcome->succeeded);
        $this->assertSame(
            \Zeridion\Flare\Worker\JobCancelledException::class,
            $outcome->error?->type,
        );
    }

    public function testCustomFactoryInstanceIsInvoked(): void
    {
        DependencyJob::$seen = [];
        $registry = new JobRegistry();
        $registry->register(DependencyJob::class, static fn (): DependencyJob => new DependencyJob('injected'));
        $executor = new JobExecutor($registry);

        $job = Fixtures::pollJob(['job_type' => 'dependency_job']);
        $outcome = $executor->execute($job, $this->context($job));

        $this->assertTrue($outcome->succeeded);
        $this->assertSame(['injected'], DependencyJob::$seen);
    }
}
