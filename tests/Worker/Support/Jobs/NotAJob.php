<?php

declare(strict_types=1);

namespace Zeridion\Flare\Tests\Worker\Support\Jobs;

use Zeridion\Flare\Worker\FlareJob;

/**
 * Carries the attribute but implements neither Job nor RecurringJob —
 * registering it must fail.
 */
#[FlareJob(name: 'not_a_job')]
final class NotAJob
{
}
