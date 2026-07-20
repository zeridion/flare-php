<?php

declare(strict_types=1);

namespace Zeridion\Flare\Tests\Worker\Support\Jobs;

use Zeridion\Flare\Worker\FlareJob;
use Zeridion\Flare\Worker\Job;
use Zeridion\Flare\Worker\JobContext;

/**
 * Reports a configurable sequence of progress values, so the clamp / omit
 * semantics and heartbeat-carried progress can be asserted.
 */
#[FlareJob(name: 'progress_job')]
final class ProgressJob implements Job
{
    /** @var list<float> */
    public static array $sequence = [0.5, 1.0];

    public function handle(mixed $payload, JobContext $ctx): void
    {
        foreach (self::$sequence as $p) {
            $ctx->reportProgress($p);
        }
    }
}
