<?php

declare(strict_types=1);

namespace Zeridion\Flare\Worker;

/**
 * A background job that processes a decoded payload.
 *
 * Decorate the implementing class with {@see FlareJob} to configure its queue,
 * retry count, timeout, and (for recurring jobs) cron schedule. The method name
 * is frozen to `handle`.
 *
 * By default `$payload` is the decoded associative array straight off the wire;
 * set `payloadClass` on the {@see FlareJob} attribute to receive a hydrated
 * value object instead.
 *
 * Jobs run **at-least-once** (an ack lost after the work completes re-delivers
 * the job), so `handle` MUST be idempotent — guard side effects on
 * `$ctx->jobId`.
 *
 * @example
 *   #[FlareJob(queue: 'email', maxAttempts: 5, timeoutSeconds: 60)]
 *   final class SendWelcomeEmail implements Job
 *   {
 *       public function handle(mixed $payload, JobContext $ctx): void
 *       {
 *           if ($this->alreadySent($ctx->jobId)) {
 *               return; // at-least-once → idempotent
 *           }
 *           $this->mailer->send($payload['email']);
 *           $ctx->reportProgress(1.0);
 *       }
 *   }
 */
interface Job
{
    /**
     * Execute the job.
     *
     * @param mixed      $payload Decoded payload (array by default, or a hydrated
     *                            object when `payloadClass` is set on the attribute).
     * @param JobContext $ctx     Per-execution context: metadata, cancellation,
     *                            progress reporting, logger.
     */
    public function handle(mixed $payload, JobContext $ctx): void;
}
