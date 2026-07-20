<?php

declare(strict_types=1);

namespace Zeridion\Flare\Worker\Internal;

/**
 * Abstraction over the OS-signal machinery the worker uses for graceful
 * shutdown (SIGTERM/SIGINT) and background heartbeats (SIGALRM).
 *
 * The production implementation is {@see SignalGuard} (backed by ext-pcntl when
 * available). Tests substitute a deterministic fake so the poll loop can be
 * driven without real signals or timers.
 *
 * @internal
 */
interface SignalHandler
{
    /** Install OS signal handlers. May be a no-op when unsupported. */
    public function install(): void;

    /** Whether a graceful stop (SIGTERM/SIGINT) has been requested. */
    public function stopRequested(): bool;

    /** Force the stop flag (CLI atexit / tests). */
    public function requestStop(): void;

    /** Register the callback fired on each background-heartbeat tick. */
    public function onAlarm(callable $handler): void;

    /** Schedule the next heartbeat tick `$seconds` from now. */
    public function scheduleAlarm(int $seconds): void;

    /** Cancel any pending heartbeat tick. */
    public function clearAlarm(): void;
}
