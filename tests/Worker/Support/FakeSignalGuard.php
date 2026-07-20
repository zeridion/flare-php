<?php

declare(strict_types=1);

namespace Zeridion\Flare\Tests\Worker\Support;

use Zeridion\Flare\Worker\Internal\SignalHandler;

/**
 * A {@see SignalHandler} that never touches real OS signals or alarms, so the
 * poll-loop tests are fully deterministic regardless of whether pcntl is
 * loaded. Tests trip the stop flag by hand and fire the background-heartbeat
 * tick synchronously via {@see self::fireAlarm()}.
 */
final class FakeSignalGuard implements SignalHandler
{
    private bool $stop = false;

    /** @var (callable():void)|null */
    private $alarm = null;

    public int $scheduledAlarms = 0;
    public int $clearedAlarms = 0;

    public function install(): void
    {
        // no-op: never install real handlers in tests
    }

    public function stopRequested(): bool
    {
        return $this->stop;
    }

    public function requestStop(): void
    {
        $this->stop = true;
    }

    public function onAlarm(callable $handler): void
    {
        $this->alarm = $handler;
    }

    public function scheduleAlarm(int $seconds): void
    {
        $this->scheduledAlarms++;
    }

    public function clearAlarm(): void
    {
        $this->clearedAlarms++;
    }

    /**
     * Synchronously invoke the registered SIGALRM handler — the test's hook for
     * "a heartbeat tick fired" without any real timer.
     */
    public function fireAlarm(): void
    {
        if ($this->alarm !== null) {
            ($this->alarm)();
        }
    }
}
