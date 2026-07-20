<?php

declare(strict_types=1);

namespace Zeridion\Flare\Tests\Worker\Support\Jobs;

use Zeridion\Flare\Worker\FlareJob;
use Zeridion\Flare\Worker\JobContext;
use Zeridion\Flare\Worker\RecurringJob;

/**
 * A recurring (payloadless) job with a cron + timezone, so register's
 * recurring_schedules[] is exercised.
 */
#[FlareJob(name: 'nightly_cleanup', cron: '0 3 * * *', queue: 'maintenance', timezone: 'America/New_York')]
final class RecurringCleanup implements RecurringJob
{
    public static int $runs = 0;

    public function handle(JobContext $ctx): void
    {
        self::$runs++;
    }
}
