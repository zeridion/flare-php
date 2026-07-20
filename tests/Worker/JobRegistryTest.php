<?php

declare(strict_types=1);

namespace Zeridion\Flare\Tests\Worker;

use PHPUnit\Framework\TestCase;
use Zeridion\Flare\Tests\Worker\Support\Jobs\ConfiguredJob;
use Zeridion\Flare\Tests\Worker\Support\Jobs\DependencyJob;
use Zeridion\Flare\Tests\Worker\Support\Jobs\NoAttributeJob;
use Zeridion\Flare\Tests\Worker\Support\Jobs\NotAJob;
use Zeridion\Flare\Tests\Worker\Support\Jobs\RecurringCleanup;
use Zeridion\Flare\Tests\Worker\Support\Jobs\SimpleJob;
use Zeridion\Flare\Worker\Internal\JobRegistry;

/**
 * Mirrors the .NET JobTypeRegistryTests: discovery, attribute reading, defaults,
 * recurring detection, duplicate guard, and the explicit-vs-FQCN job-type rule.
 */
final class JobRegistryTest extends TestCase
{
    private function registry(): JobRegistry
    {
        return new JobRegistry();
    }

    public function testRegistersPayloadJobWithFqcnDefaultName(): void
    {
        $reg = $this->registry();
        $def = $reg->register(SimpleJob::class);

        // No explicit name → wire job_type is the FQCN (D2: explicit string,
        // FQCN is the only safe default).
        $this->assertSame(SimpleJob::class, $def->jobType);
        $this->assertFalse($def->isRecurring);
        $this->assertNull($def->payloadClass);
    }

    public function testReadsExplicitNameAndConfig(): void
    {
        $def = $this->registry()->register(ConfiguredJob::class);

        $this->assertSame('process_payment', $def->jobType);
        $this->assertSame('critical', $def->queue);
        $this->assertSame(5, $def->maxAttempts);
        $this->assertSame(600, $def->timeoutSeconds);
    }

    public function testUsesDefaultsWhenAttributeBare(): void
    {
        $def = $this->registry()->register(SimpleJob::class);

        $this->assertSame('default', $def->queue);
        $this->assertSame(3, $def->maxAttempts);
        $this->assertSame(1800, $def->timeoutSeconds);
        $this->assertNull($def->cron);
        $this->assertNull($def->timezone);
    }

    public function testDiscoversRecurringJobWithCronAndTimezone(): void
    {
        $def = $this->registry()->register(RecurringCleanup::class);

        $this->assertTrue($def->isRecurring);
        $this->assertNull($def->payloadClass);
        $this->assertSame('0 3 * * *', $def->cron);
        $this->assertSame('America/New_York', $def->timezone);
        $this->assertSame('maintenance', $def->queue);
    }

    public function testGetReturnsNullForUnknownType(): void
    {
        $this->assertNull($this->registry()->get('nonexistent.job.type'));
    }

    public function testDuplicateJobTypeThrows(): void
    {
        $reg = $this->registry();
        $reg->register(ConfiguredJob::class);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Duplicate job type');
        // ConfiguredJob and a re-register collide on 'process_payment'.
        $reg->register(ConfiguredJob::class);
    }

    public function testRejectsClassMissingAttribute(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('#[FlareJob]');
        $this->registry()->register(NoAttributeJob::class);
    }

    public function testRejectsClassNotImplementingJobInterface(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('must implement');
        $this->registry()->register(NotAJob::class);
    }

    public function testRejectsNonexistentClass(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        /** @phpstan-ignore-next-line intentional bad class name */
        $this->registry()->register('Totally\\Missing\\Class');
    }

    public function testQueuesAreDistinct(): void
    {
        $reg = $this->registry();
        $reg->register(SimpleJob::class);       // default
        $reg->register(ConfiguredJob::class);   // critical
        $reg->register(RecurringCleanup::class); // maintenance

        $queues = $reg->queues();
        sort($queues);
        $this->assertSame(['critical', 'default', 'maintenance'], $queues);
    }

    public function testJobTypesListsEveryRegistration(): void
    {
        $reg = $this->registry();
        $reg->register(SimpleJob::class);
        $reg->register(ConfiguredJob::class);

        $types = $reg->jobTypes();
        $this->assertContains(SimpleJob::class, $types);
        $this->assertContains('process_payment', $types);
        $this->assertCount(2, $reg->all());
    }

    public function testEmptyRegistryReportsEmpty(): void
    {
        $this->assertTrue($this->registry()->isEmpty());
    }

    public function testCustomFactoryIsUsed(): void
    {
        $reg = $this->registry();
        $def = $reg->register(DependencyJob::class, static fn (): DependencyJob => new DependencyJob('hi'));

        $instance = ($def->factory)();
        $this->assertInstanceOf(DependencyJob::class, $instance);
    }
}
