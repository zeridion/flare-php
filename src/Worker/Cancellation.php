<?php

declare(strict_types=1);

namespace Zeridion\Flare\Worker;

/**
 * Cooperative cancellation handle for an in-flight job.
 *
 * Cancellation in PHP is **cooperative only** — there is no safe way to abort a
 * blocking syscall or a CPU-bound loop mid-frame from the outside. A handler
 * must poll {@see self::isCancellationRequested()} (or call
 * {@see self::throwIfCancelled()}) at safe points and unwind on its own. A
 * handler that never yields is uninterruptible and is bounded only by the
 * server reaper reclaiming the job.
 *
 * The token is tripped by either:
 *   - the job's soft timeout deadline, or
 *   - the server returning `{"status":"cancel"}` to a heartbeat, or
 *   - host shutdown.
 */
final class Cancellation
{
    private bool $cancelled = false;

    public function isCancellationRequested(): bool
    {
        return $this->cancelled;
    }

    /**
     * @throws JobCancelledException if cancellation has been requested.
     */
    public function throwIfCancelled(): void
    {
        if ($this->cancelled) {
            throw new JobCancelledException('Job execution was cancelled.');
        }
    }

    /**
     * Trip the token. Internal — invoked by the runtime, never by handlers.
     *
     * @internal
     */
    public function cancel(): void
    {
        $this->cancelled = true;
    }
}
