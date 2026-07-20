<?php

declare(strict_types=1);

namespace Zeridion\Flare\Tests\Worker\Support\Jobs;

use Zeridion\Flare\Worker\FlareJob;
use Zeridion\Flare\Worker\Job;
use Zeridion\Flare\Worker\JobContext;

/**
 * Throws a RuntimeException wrapping an underlying LogicException, so the
 * one-level cause unwrap in AckError::fromThrowable can be asserted (the ack
 * should report the inner LogicException's type).
 */
#[FlareJob(name: 'wrapped_throw_job')]
final class WrappedThrowJob implements Job
{
    public function handle(mixed $payload, JobContext $ctx): void
    {
        throw new \RuntimeException(
            'outer wrapper',
            0,
            new \LogicException('the real cause'),
        );
    }
}
