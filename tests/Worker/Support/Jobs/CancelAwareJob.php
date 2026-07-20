<?php

declare(strict_types=1);

namespace Zeridion\Flare\Tests\Worker\Support\Jobs;

use Zeridion\Flare\Worker\FlareJob;
use Zeridion\Flare\Worker\Job;
use Zeridion\Flare\Worker\JobContext;

/**
 * A cooperative long-running job: it loops, invokes the supplied tick callback
 * (which the test uses to advance the fake clock / trip cancellation), and
 * bails out by throwing when cancellation is requested — mirroring how a real
 * handler honours the cancellation handle.
 *
 * The tick callback is injected via a static so the registry's default
 * zero-arg factory can still construct it.
 */
#[FlareJob(name: 'cancel_aware_job', timeoutSeconds: 30)]
final class CancelAwareJob implements Job
{
    /** @var (callable(JobContext,int):void)|null */
    public static $onTick = null;

    public static int $maxIterations = 100;

    public static bool $threwOnCancel = false;

    public static function reset(): void
    {
        self::$onTick = null;
        self::$maxIterations = 100;
        self::$threwOnCancel = false;
    }

    public function handle(mixed $payload, JobContext $ctx): void
    {
        for ($i = 0; $i < self::$maxIterations; $i++) {
            if (self::$onTick !== null) {
                (self::$onTick)($ctx, $i);
            }
            if ($ctx->cancellationRequested()) {
                self::$threwOnCancel = true;
                $ctx->throwIfCancelled();
            }
        }
    }
}
