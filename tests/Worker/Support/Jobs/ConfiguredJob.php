<?php

declare(strict_types=1);

namespace Zeridion\Flare\Tests\Worker\Support\Jobs;

use Zeridion\Flare\Worker\FlareJob;
use Zeridion\Flare\Worker\Job;
use Zeridion\Flare\Worker\JobContext;

/**
 * A job with an explicit wire name + non-default queue / attempts / timeout, so
 * the registry's attribute reading is exercised.
 */
#[FlareJob(name: 'process_payment', queue: 'critical', maxAttempts: 5, timeoutSeconds: 600)]
final class ConfiguredJob implements Job
{
    public function handle(mixed $payload, JobContext $ctx): void
    {
    }
}
