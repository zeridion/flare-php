<?php

declare(strict_types=1);

namespace Zeridion\Flare\Tests\Worker\Support\Jobs;

use Zeridion\Flare\Worker\FlareJob;
use Zeridion\Flare\Worker\Job;
use Zeridion\Flare\Worker\JobContext;

/**
 * Receives a hydrated {@see WelcomeEmail} via the attribute's payloadClass.
 */
#[FlareJob(name: 'typed_payload_job', payloadClass: WelcomeEmail::class)]
final class TypedPayloadJob implements Job
{
    public static ?WelcomeEmail $last = null;

    public function handle(mixed $payload, JobContext $ctx): void
    {
        self::$last = $payload;
    }
}
