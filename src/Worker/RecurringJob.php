<?php

declare(strict_types=1);

namespace Zeridion\Flare\Worker;

/**
 * A recurring job with no payload that runs on a cron schedule.
 *
 * Decorate with {@see FlareJob} and supply a `cron` expression (and, for
 * non-UTC schedules, a `timezone`). The method name is frozen to `handle`.
 *
 * @example
 *   #[FlareJob(cron: '0 3 * * *', queue: 'maintenance', timezone: 'UTC')]
 *   final class NightlyCleanup implements RecurringJob
 *   {
 *       public function handle(JobContext $ctx): void
 *       {
 *           $this->purgeExpired();
 *       }
 *   }
 */
interface RecurringJob
{
    /**
     * Execute the recurring job.
     *
     * @param JobContext $ctx Per-execution context: metadata, cancellation,
     *                        progress reporting, logger.
     */
    public function handle(JobContext $ctx): void;
}
