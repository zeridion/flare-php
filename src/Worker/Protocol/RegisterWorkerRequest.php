<?php

declare(strict_types=1);

namespace Zeridion\Flare\Worker\Protocol;

/**
 * Request body for `POST /workers/register`. Announces this worker's identity,
 * served queues + job types, and any recurring schedules.
 *
 * `toArray()` filters nulls and OMITS `recurring_schedules` entirely when empty
 * (the server treats an empty array differently from an absent key).
 */
final readonly class RegisterWorkerRequest
{
    /**
     * @param list<string>             $queues
     * @param list<string>             $jobTypes
     * @param list<RecurringSchedule>  $recurringSchedules
     */
    public function __construct(
        public string $workerId,
        public array $queues,
        public array $jobTypes,
        public ?string $hostname = null,
        public ?string $sdkVersion = null,
        public array $recurringSchedules = [],
    ) {
    }

    /**
     * @return array<string,mixed>
     */
    public function toArray(): array
    {
        $body = array_filter([
            'worker_id'   => $this->workerId,
            'queues'      => $this->queues,
            'job_types'   => $this->jobTypes,
            'hostname'    => $this->hostname,
            'sdk_version' => $this->sdkVersion,
        ], static fn ($v): bool => $v !== null);

        // OMIT recurring_schedules when empty — never send [].
        if ($this->recurringSchedules !== []) {
            $body['recurring_schedules'] = array_map(
                static fn (RecurringSchedule $s): array => $s->toArray(),
                $this->recurringSchedules,
            );
        }

        return $body;
    }
}
