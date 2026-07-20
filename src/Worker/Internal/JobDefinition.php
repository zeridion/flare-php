<?php

declare(strict_types=1);

namespace Zeridion\Flare\Worker\Internal;

/**
 * Resolved registration metadata for one job class.
 *
 * @internal
 */
final readonly class JobDefinition
{
    /**
     * @param class-string         $className    The job class (implements Job or RecurringJob).
     * @param class-string|null    $payloadClass Optional payload value-object to hydrate into.
     * @param \Closure():object    $factory      Builds a fresh job instance per execution.
     */
    public function __construct(
        public string $jobType,
        public string $className,
        public bool $isRecurring,
        public ?string $payloadClass,
        public string $queue,
        public int $maxAttempts,
        public int $timeoutSeconds,
        public ?string $cron,
        public ?string $timezone,
        public \Closure $factory,
    ) {
    }
}
