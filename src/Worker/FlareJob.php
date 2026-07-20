<?php

declare(strict_types=1);

namespace Zeridion\Flare\Worker;

/**
 * Configures a {@see Job} or {@see RecurringJob} implementation.
 *
 * The wire `job_type` is an explicit string — either `name:` (recommended for
 * cross-language routing, since another SDK enqueuing onto a shared queue must
 * use the same key) or, when `name` is empty, the fully-qualified class name.
 */
#[\Attribute(\Attribute::TARGET_CLASS)]
final class FlareJob
{
    /**
     * @param string      $name           Explicit wire job type. Empty ⇒ use the FQCN.
     * @param string      $queue          Queue this job runs on.
     * @param int         $maxAttempts    Server-side max attempts before dead-letter.
     * @param int         $timeoutSeconds Per-attempt timeout (drives the soft deadline + heartbeat cadence).
     * @param string      $cron           Cron expression (recurring jobs only).
     * @param string      $timezone       Cron timezone (recurring jobs only; default server TZ when empty).
     * @param string|null $payloadClass   Hydrate the payload into this class instead of an array.
     */
    public function __construct(
        public string $name = '',
        public string $queue = 'default',
        public int $maxAttempts = 3,
        public int $timeoutSeconds = 1800,
        public string $cron = '',
        public string $timezone = '',
        public ?string $payloadClass = null,
    ) {
    }
}
