<?php

declare(strict_types=1);

namespace Zeridion\Flare\Tests\Worker;

use PHPUnit\Framework\TestCase;
use Zeridion\Flare\Worker\Protocol\AckError;
use Zeridion\Flare\Worker\Protocol\AckRequest;
use Zeridion\Flare\Worker\Protocol\HeartbeatRequest;
use Zeridion\Flare\Worker\Protocol\PollJob;
use Zeridion\Flare\Worker\Protocol\PollRequest;
use Zeridion\Flare\Worker\Protocol\RecurringSchedule;
use Zeridion\Flare\Worker\Protocol\RegisterWorkerRequest;

/**
 * The frozen wire shapes (§1, D7): snake_case keys, nulls OMITTED, recurring
 * schedules carry timezone, empty recurring_schedules dropped, PollJob tolerates
 * extra fields (children_activated lives on the ack response, not here) and a
 * malformed enqueued_at.
 */
final class ProtocolDtoTest extends TestCase
{
    public function testRegisterOmitsEmptyRecurringAndNulls(): void
    {
        $req = new RegisterWorkerRequest(
            workerId: 'wrk_h_1_abcdef123456',
            queues:   ['default'],
            jobTypes: ['t1'],
        );
        $body = $req->toArray();

        $this->assertSame([
            'worker_id' => 'wrk_h_1_abcdef123456',
            'queues'    => ['default'],
            'job_types' => ['t1'],
        ], $body);
        // never send recurring_schedules: [] or hostname: null.
        $this->assertArrayNotHasKey('recurring_schedules', $body);
        $this->assertArrayNotHasKey('hostname', $body);
    }

    public function testRegisterIncludesRecurringWithTimezone(): void
    {
        $req = new RegisterWorkerRequest(
            workerId:           'wrk_h_1_abcdef123456',
            queues:             ['maintenance'],
            jobTypes:           ['nightly'],
            hostname:           'host',
            sdkVersion:         '0.2.0',
            recurringSchedules: [
                new RecurringSchedule(
                    jobType:        'nightly',
                    cronExpression: '0 3 * * *',
                    queue:          'maintenance',
                    timezone:       'America/New_York',
                    maxAttempts:    2,
                    timeoutSeconds: 120,
                ),
            ],
        );
        $body = $req->toArray();

        $this->assertSame('host', $body['hostname']);
        $this->assertSame('0.2.0', $body['sdk_version']);
        $this->assertCount(1, $body['recurring_schedules']);
        $schedule = $body['recurring_schedules'][0];
        $this->assertSame('nightly', $schedule['job_type']);
        $this->assertSame('0 3 * * *', $schedule['cron_expression']);
        $this->assertSame('America/New_York', $schedule['timezone']);
        $this->assertSame(2, $schedule['max_attempts']);
        $this->assertSame(120, $schedule['timeout_seconds']);
    }

    public function testRecurringScheduleOmitsNullOptionalFields(): void
    {
        $schedule = new RecurringSchedule(jobType: 'j', cronExpression: '* * * * *');
        $this->assertSame([
            'job_type'        => 'j',
            'cron_expression' => '* * * * *',
        ], $schedule->toArray());
    }

    public function testPollRequestShape(): void
    {
        $req = new PollRequest(workerId: 'wrk_h_1_abcdef123456', queues: ['default'], capacity: 1, jobTypes: ['t']);
        $this->assertSame([
            'worker_id' => 'wrk_h_1_abcdef123456',
            'queues'    => ['default'],
            'capacity'  => 1,
            'job_types' => ['t'],
        ], $req->toArray());
    }

    public function testPollRequestOmitsNullJobTypes(): void
    {
        $req = new PollRequest(workerId: 'w', queues: ['default'], capacity: 3);
        $this->assertArrayNotHasKey('job_types', $req->toArray());
    }

    public function testHeartbeatOmitsNullProgress(): void
    {
        $req = new HeartbeatRequest(jobId: 'j', workerId: 'w');
        $this->assertSame(['job_id' => 'j', 'worker_id' => 'w'], $req->toArray());
    }

    public function testHeartbeatIncludesProgressWhenSet(): void
    {
        $req = new HeartbeatRequest(jobId: 'j', workerId: 'w', progress: 0.5);
        $this->assertSame(0.5, $req->toArray()['progress']);
    }

    public function testAckSucceededOmitsErrorAndNullDuration(): void
    {
        $req = new AckRequest(jobId: 'j', workerId: 'w', status: AckRequest::STATUS_SUCCEEDED);
        $body = $req->toArray();
        $this->assertSame('succeeded', $body['status']);
        $this->assertArrayNotHasKey('error', $body);
        $this->assertArrayNotHasKey('duration_ms', $body);
    }

    public function testAckFailedIncludesError(): void
    {
        $req = new AckRequest(
            jobId:      'j',
            workerId:   'w',
            status:     AckRequest::STATUS_FAILED,
            durationMs: 1234,
            error:      new AckError(type: 'RuntimeException', message: 'boom'),
        );
        $body = $req->toArray();
        $this->assertSame('failed', $body['status']);
        $this->assertSame(1234, $body['duration_ms']);
        $this->assertSame('RuntimeException', $body['error']['type']);
        $this->assertSame('boom', $body['error']['message']);
        $this->assertArrayNotHasKey('stack_trace', $body['error']);
    }

    public function testAckStatusConstantsAreOnlySucceededOrFailed(): void
    {
        // D1: the worker never emits "cancelled".
        $this->assertSame('succeeded', AckRequest::STATUS_SUCCEEDED);
        $this->assertSame('failed', AckRequest::STATUS_FAILED);
    }

    public function testAckErrorUnwrapsOneCauseLevel(): void
    {
        $error = AckError::fromThrowable(
            new \RuntimeException('outer', 0, new \LogicException('inner'))
        );
        $this->assertSame(\LogicException::class, $error->type);
        $this->assertSame('inner', $error->message);
    }

    public function testPollJobParsesAllFields(): void
    {
        $job = PollJob::fromArray([
            'id'              => 'job_x',
            'job_type'        => 'send_email',
            'payload'         => ['email' => 'a@b.c'],
            'attempt'         => 2,
            'max_attempts'    => 5,
            'timeout_seconds' => 60,
            'enqueued_at'     => '2026-06-15T12:00:00+00:00',
        ]);

        $this->assertSame('job_x', $job->id);
        $this->assertSame('send_email', $job->jobType);
        $this->assertSame(['email' => 'a@b.c'], $job->payload);
        $this->assertSame(2, $job->attempt);
        $this->assertSame(5, $job->maxAttempts);
        $this->assertSame(60, $job->timeoutSeconds);
        $this->assertSame('2026-06-15T12:00:00+00:00', $job->enqueuedAt);
    }

    public function testPollJobToleratesMalformedTimestampAndNullPayload(): void
    {
        // Defensive parse — a bad enqueued_at must NOT throw into dispatch.
        $job = PollJob::fromArray([
            'id'              => 'job_x',
            'job_type'        => 't',
            'payload'         => null,
            'attempt'         => 1,
            'max_attempts'    => 1,
            'timeout_seconds' => 30,
            'enqueued_at'     => 'not-a-real-timestamp',
        ]);
        $this->assertSame('not-a-real-timestamp', $job->enqueuedAt);
        $this->assertNull($job->payload);
    }
}
