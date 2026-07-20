<?php

declare(strict_types=1);

namespace Zeridion\Flare\Tests\Worker;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Zeridion\Flare\Worker\Internal\SignalGuard;

/**
 * Real OS-signal behaviour for the pcntl-backed SignalGuard. Gated behind the
 * extension (and the `pcntl` group) so the suite still passes without it. We
 * deliver signals to our own PID and assert the handler effects — no sleeps,
 * just send-then-observe.
 */
#[Group('pcntl')]
#[RequiresPhpExtension('pcntl')]
#[RequiresPhpExtension('posix')]
final class PcntlSignalTest extends TestCase
{
    public function testSigtermSetsStopFlag(): void
    {
        $guard = new SignalGuard();
        $guard->install();

        $this->assertFalse($guard->stopRequested());

        posix_kill(posix_getpid(), SIGTERM);
        // async signals are on, but force a deterministic dispatch point.
        pcntl_signal_dispatch();

        $this->assertTrue($guard->stopRequested());

        // Restore default disposition so a real SIGTERM still kills the runner.
        pcntl_signal(SIGTERM, SIG_DFL);
        pcntl_signal(SIGINT, SIG_DFL);
        pcntl_signal(SIGALRM, SIG_DFL);
    }

    public function testSigintSetsStopFlag(): void
    {
        $guard = new SignalGuard();
        $guard->install();

        posix_kill(posix_getpid(), SIGINT);
        pcntl_signal_dispatch();

        $this->assertTrue($guard->stopRequested());

        pcntl_signal(SIGTERM, SIG_DFL);
        pcntl_signal(SIGINT, SIG_DFL);
        pcntl_signal(SIGALRM, SIG_DFL);
    }

    public function testSigalrmFiresRegisteredHandler(): void
    {
        $guard = new SignalGuard();
        $guard->install();

        $fired = 0;
        $guard->onAlarm(static function () use (&$fired): void {
            $fired++;
        });

        // Send SIGALRM directly (no need to wait for pcntl_alarm to elapse).
        posix_kill(posix_getpid(), SIGALRM);
        pcntl_signal_dispatch();

        $this->assertSame(1, $fired);

        pcntl_signal(SIGTERM, SIG_DFL);
        pcntl_signal(SIGINT, SIG_DFL);
        pcntl_signal(SIGALRM, SIG_DFL);
    }

    public function testPcntlAvailableReportsTrueWhenLoaded(): void
    {
        $this->assertTrue(SignalGuard::pcntlAvailable());
    }
}
