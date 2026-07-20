<?php

declare(strict_types=1);

namespace Zeridion\Flare\Worker\Internal;

use Zeridion\Flare\Worker\Job;
use Zeridion\Flare\Worker\JobContext;
use Zeridion\Flare\Worker\Protocol\AckError;
use Zeridion\Flare\Worker\Protocol\PollJob;
use Zeridion\Flare\Worker\RecurringJob;

/**
 * Resolves the handler for a polled job, hydrates its payload, invokes
 * `handle`, and converts the result into a {@see JobOutcome}.
 *
 * Mirrors the .NET JobExecutor state machine:
 *   - unknown job type      → failed (recognisable error type)
 *   - normal return         → succeeded
 *   - ANY thrown exception  → failed (one-level cause unwrap on `error.type`)
 *
 * Cancellation is cooperative — a handler that honours the cancellation handle
 * and throws unwinds here as a normal failure (acked `failed`, decision D1).
 *
 * @internal
 */
final class JobExecutor
{
    public function __construct(
        private readonly JobRegistry $registry,
    ) {
    }

    public function execute(PollJob $item, JobContext $context): JobOutcome
    {
        $definition = $this->registry->get($item->jobType);
        if ($definition === null) {
            return JobOutcome::failure(new AckError(
                type:    \RuntimeException::class,
                message: "No job type registered for '{$item->jobType}'.",
            ));
        }

        try {
            $instance = ($definition->factory)();

            if ($definition->isRecurring) {
                if (!$instance instanceof RecurringJob) {
                    throw new \LogicException(sprintf(
                        '%s does not implement %s.',
                        $definition->className,
                        RecurringJob::class,
                    ));
                }
                $instance->handle($context);
            } else {
                if (!$instance instanceof Job) {
                    throw new \LogicException(sprintf(
                        '%s does not implement %s.',
                        $definition->className,
                        Job::class,
                    ));
                }
                $payload = $this->hydratePayload($item->payload, $definition->payloadClass);
                $instance->handle($payload, $context);
            }

            return JobOutcome::success();
        } catch (\Throwable $e) {
            return JobOutcome::failure(AckError::fromThrowable($e));
        }
    }

    /**
     * Bind the decoded JSON payload to the handler's expected type.
     *
     * - No `payloadClass` ⇒ pass the decoded value straight through (an
     *   associative array, scalar, or null).
     * - `payloadClass` set ⇒ hydrate an instance. A `fromArray(array): static`
     *   factory is used when present; otherwise public properties are populated
     *   by name from the decoded array.
     *
     * @param class-string|null $payloadClass
     */
    private function hydratePayload(mixed $payload, ?string $payloadClass): mixed
    {
        if ($payloadClass === null) {
            return $payload;
        }
        if ($payload === null) {
            return null;
        }
        if (!is_array($payload)) {
            // A non-object payload can't be hydrated into a class; pass through.
            return $payload;
        }

        if (method_exists($payloadClass, 'fromArray')) {
            /** @var callable $factory */
            $factory = [$payloadClass, 'fromArray'];
            return $factory($payload);
        }

        $object = new $payloadClass();
        foreach ($payload as $key => $value) {
            if (is_string($key) && property_exists($object, $key)) {
                $object->{$key} = $value;
            }
        }
        return $object;
    }
}
