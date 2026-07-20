<?php

declare(strict_types=1);

namespace Zeridion\Flare\Tests\Worker\Support\Jobs;

use Zeridion\Flare\Worker\Job;
use Zeridion\Flare\Worker\JobContext;

/**
 * Implements Job but has NO #[FlareJob] attribute — registering it must fail.
 */
final class NoAttributeJob implements Job
{
    public function handle(mixed $payload, JobContext $ctx): void
    {
    }
}
