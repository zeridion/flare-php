<?php

declare(strict_types=1);

namespace Zeridion\Flare\Tests\Worker\Support\Jobs;

use Zeridion\Flare\Worker\FlareJob;
use Zeridion\Flare\Worker\Job;
use Zeridion\Flare\Worker\JobContext;

/**
 * A job with a constructor dependency — it can only be built via a custom
 * factory, so it exercises the registry's factory override path (the
 * equivalent of constructor injection).
 */
#[FlareJob(name: 'dependency_job')]
final class DependencyJob implements Job
{
    /** @var list<string> */
    public static array $seen = [];

    public function __construct(private readonly string $greeting)
    {
    }

    public function handle(mixed $payload, JobContext $ctx): void
    {
        self::$seen[] = $this->greeting;
    }
}
