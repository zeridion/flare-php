<?php

declare(strict_types=1);

namespace Zeridion\Flare\Tests\Worker\Support\Jobs;

use Zeridion\Flare\Worker\FlareJob;
use Zeridion\Flare\Worker\Job;
use Zeridion\Flare\Worker\JobContext;

/**
 * A job that records each payload it receives in a static spy, so tests can
 * assert dispatch + payload binding without any IO. Uses default config (queue
 * "default", 3 attempts, 1800 s) — job_type defaults to the FQCN.
 */
#[FlareJob]
final class SimpleJob implements Job
{
    /** @var list<mixed> */
    public static array $received = [];

    public static function reset(): void
    {
        self::$received = [];
    }

    public function handle(mixed $payload, JobContext $ctx): void
    {
        self::$received[] = $payload;
    }
}
