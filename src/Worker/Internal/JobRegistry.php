<?php

declare(strict_types=1);

namespace Zeridion\Flare\Worker\Internal;

use Zeridion\Flare\Worker\FlareJob;
use Zeridion\Flare\Worker\Job;
use Zeridion\Flare\Worker\RecurringJob;

/**
 * Holds the worker's job definitions, keyed by wire `job_type`.
 *
 * Definitions are added explicitly — either a class name (the registry reads
 * its {@see FlareJob} attribute and default-constructs it per execution) or a
 * fully-formed {@see JobDefinition} with a custom factory. There is no
 * filesystem / classpath scan; discovery from a directory is a helper the CLI
 * shim uses, never an implicit behaviour of the runtime.
 *
 * @internal
 */
final class JobRegistry
{
    /** @var array<string,JobDefinition> */
    private array $byType = [];

    /**
     * Register a job by class name. Reads its {@see FlareJob} attribute for
     * configuration; the wire job type is the attribute's `name`, or the FQCN
     * when `name` is empty.
     *
     * @param class-string         $className
     * @param (callable():object)|null $factory Custom instance factory (defaults to `new $className()`).
     *
     * @throws \InvalidArgumentException if the class is not a Job/RecurringJob, lacks the attribute, or collides.
     */
    public function register(string $className, ?callable $factory = null): JobDefinition
    {
        $definition = $this->buildDefinition($className, $factory);
        $this->add($definition);
        return $definition;
    }

    /**
     * Add a pre-built definition (used by tests and the directory discovery
     * helper). Rejects a duplicate wire job type.
     *
     * @throws \InvalidArgumentException on duplicate job type.
     */
    public function add(JobDefinition $definition): void
    {
        if (isset($this->byType[$definition->jobType])) {
            throw new \InvalidArgumentException(sprintf(
                "Duplicate job type '%s' (already registered by %s; cannot also register %s).",
                $definition->jobType,
                $this->byType[$definition->jobType]->className,
                $definition->className,
            ));
        }
        $this->byType[$definition->jobType] = $definition;
    }

    public function get(string $jobType): ?JobDefinition
    {
        return $this->byType[$jobType] ?? null;
    }

    /**
     * @return list<JobDefinition>
     */
    public function all(): array
    {
        return array_values($this->byType);
    }

    public function isEmpty(): bool
    {
        return $this->byType === [];
    }

    /**
     * @return list<string>
     */
    public function jobTypes(): array
    {
        return array_keys($this->byType);
    }

    /**
     * Distinct queue names across all registered jobs.
     *
     * @return list<string>
     */
    public function queues(): array
    {
        $queues = [];
        foreach ($this->byType as $def) {
            $queues[$def->queue] = true;
        }
        return array_keys($queues);
    }

    /**
     * @param class-string             $className
     * @param (callable():object)|null $factory
     */
    private function buildDefinition(string $className, ?callable $factory): JobDefinition
    {
        if (!class_exists($className)) {
            throw new \InvalidArgumentException("Job class '{$className}' does not exist.");
        }

        $isJob       = is_subclass_of($className, Job::class);
        $isRecurring = is_subclass_of($className, RecurringJob::class);
        if (!$isJob && !$isRecurring) {
            throw new \InvalidArgumentException(sprintf(
                "Job class '%s' must implement %s or %s.",
                $className,
                Job::class,
                RecurringJob::class,
            ));
        }

        $reflection = new \ReflectionClass($className);
        $attributes = $reflection->getAttributes(FlareJob::class);
        if ($attributes === []) {
            throw new \InvalidArgumentException(
                "Job class '{$className}' is missing the #[FlareJob] attribute."
            );
        }

        /** @var FlareJob $config */
        $config = $attributes[0]->newInstance();

        // D2: wire job_type is an explicit string — the attribute name when
        // set, otherwise the fully-qualified class name. A short-name default
        // is never derived (it would silently fail to match jobs enqueued by
        // another language onto a shared queue).
        $jobType = $config->name !== '' ? $config->name : $className;

        return new JobDefinition(
            jobType:        $jobType,
            className:      $className,
            isRecurring:    $isRecurring,
            payloadClass:   $isRecurring ? null : $config->payloadClass,
            queue:          $config->queue,
            maxAttempts:    $config->maxAttempts,
            timeoutSeconds: $config->timeoutSeconds,
            cron:           $config->cron !== '' ? $config->cron : null,
            timezone:       $config->timezone !== '' ? $config->timezone : null,
            factory:        $factory !== null
                ? \Closure::fromCallable($factory)
                : static fn (): object => new $className(),
        );
    }
}
