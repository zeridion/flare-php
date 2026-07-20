<?php

declare(strict_types=1);

namespace Zeridion\Flare\Tests\Worker\Support\Jobs;

use Zeridion\Flare\Worker\FlareJob;
use Zeridion\Flare\Worker\Job;
use Zeridion\Flare\Worker\JobContext;

/**
 * Always throws — exercises the failed-ack path and error capture.
 */
#[FlareJob(name: 'throwing_job')]
final class ThrowingJob implements Job
{
    public function handle(mixed $payload, JobContext $ctx): void
    {
        throw new \InvalidArgumentException('Intentional test failure');
    }
}
