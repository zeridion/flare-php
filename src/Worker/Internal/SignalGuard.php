<?php

declare(strict_types=1);

namespace Zeridion\Flare\Worker\Internal;

/**
 * Wraps the optional `ext-pcntl` / `ext-posix` machinery the worker uses for
 * graceful shutdown (SIGTERM/SIGINT) and background heartbeats (SIGALRM).
 *
 * When pcntl is unavailable the worker still runs in a degraded mode:
 *   - shutdown is observed only at the top of each poll cycle (no mid-job
 *     interrupt), and
 *   - there is no background heartbeat — liveness comes solely from the
 *     immediate on-claim beat plus any cooperative `reportProgress` beats.
 *     A long opaque handler is then reaped and re-run, which is why the
 *     no-pcntl path emits a loud startup warning.
 *
 * @internal
 */
final class SignalGuard implements SignalHandler
{
    private bool $stopRequested = false;

    /** @var (callable():void)|null Invoked when SIGALRM fires (background beat). */
    private $alarmHandler = null;

    public static function pcntlAvailable(): bool
    {
        return \extension_loaded('pcntl');
    }

    /**
     * Install SIGTERM / SIGINT handlers (graceful stop) and the SIGALRM handler
     * (background heartbeat). No-op when pcntl is missing.
     */
    public function install(): void
    {
        if (!self::pcntlAvailable()) {
            return;
        }

        // Async signals deliver between any two VM instructions, so we don't
        // need declare(ticks=1) (which would slow every statement).
        pcntl_async_signals(true);

        $stop = function (): void {
            $this->stopRequested = true;
        };
        pcntl_signal(SIGTERM, $stop);
        pcntl_signal(SIGINT, $stop);

        pcntl_signal(SIGALRM, function (): void {
            if ($this->alarmHandler !== null) {
                ($this->alarmHandler)();
            }
        });
    }

    public function stopRequested(): bool
    {
        // Without async signals (no pcntl) the flag flips only via requestStop()
        // / an explicit dispatch; with pcntl the handler set it asynchronously.
        return $this->stopRequested;
    }

    /**
     * Force the stop flag (used by the CLI shim's atexit path and by tests).
     */
    public function requestStop(): void
    {
        $this->stopRequested = true;
    }

    /**
     * Register the callback fired on each SIGALRM tick.
     */
    public function onAlarm(callable $handler): void
    {
        $this->alarmHandler = $handler;
    }

    /**
     * Schedule the next SIGALRM `$seconds` from now (rounded up to whole
     * seconds — `pcntl_alarm` has 1 s granularity). No-op without pcntl.
     */
    public function scheduleAlarm(int $seconds): void
    {
        if (!self::pcntlAvailable()) {
            return;
        }
        pcntl_alarm(max(1, $seconds));
    }

    /**
     * Cancel any pending SIGALRM. No-op without pcntl.
     */
    public function clearAlarm(): void
    {
        if (!self::pcntlAvailable()) {
            return;
        }
        pcntl_alarm(0);
    }
}
