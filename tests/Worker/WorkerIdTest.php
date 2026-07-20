<?php

declare(strict_types=1);

namespace Zeridion\Flare\Tests\Worker;

use PHPUnit\Framework\TestCase;
use Zeridion\Flare\Worker\Internal\WorkerId;

/**
 * Worker-id contract (§2): `wrk_{sanitized-host}_{pid}_{>=12-hex}`; sanitised to
 * the server's `^[A-Za-z0-9_\-]+$`; total ≤ 200; CSPRNG suffix collision-safe.
 */
final class WorkerIdTest extends TestCase
{
    private const SERVER_REGEX = '/^[A-Za-z0-9_\-]+$/';

    public function testShape(): void
    {
        $id = WorkerId::generate('myhost', 4242);
        $this->assertMatchesRegularExpression('/^wrk_myhost_4242_[0-9a-f]{12,}$/', $id);
    }

    public function testSanitisesDottedFqdn(): void
    {
        $id = WorkerId::generate('web-01.prod.internal', 7);
        // dots → dashes, nothing else stripped.
        $this->assertStringContainsString('wrk_web-01-prod-internal_7_', $id);
        $this->assertMatchesRegularExpression(self::SERVER_REGEX, $id);
    }

    public function testStripsIllegalCharacters(): void
    {
        $id = WorkerId::generate('host name!@#$%^&*()', 1);
        $this->assertMatchesRegularExpression(self::SERVER_REGEX, $id);
        $this->assertStringContainsString('wrk_hostname_1_', $id);
    }

    public function testMatchesServerRegex(): void
    {
        $id = WorkerId::generate();
        $this->assertMatchesRegularExpression(self::SERVER_REGEX, $id);
    }

    public function testStaysUnder200Chars(): void
    {
        $longHost = str_repeat('abcdefghij', 40); // 400 chars
        $id = WorkerId::generate($longHost, 999999);
        $this->assertLessThanOrEqual(200, strlen($id));
        $this->assertMatchesRegularExpression(self::SERVER_REGEX, $id);
    }

    public function testRandomSuffixIsAtLeast48Bits(): void
    {
        $id = WorkerId::generate('h', 1);
        $suffix = substr($id, (int) strrpos($id, '_') + 1);
        // 16 hex chars = 64 bits, comfortably above the 48-bit floor.
        $this->assertGreaterThanOrEqual(12, strlen($suffix));
        $this->assertMatchesRegularExpression('/^[0-9a-f]+$/', $suffix);
    }

    public function testTwoIdsDifferUnderSameHostAndPid(): void
    {
        // Container PID-1 collision guard: same host + pid must still differ.
        $a = WorkerId::generate('container', 1);
        $b = WorkerId::generate('container', 1);
        $this->assertNotSame($a, $b);
    }

    public function testSanitizeHostHelper(): void
    {
        $this->assertSame('a-b-c', WorkerId::sanitizeHost('a.b.c'));
        $this->assertSame('hostname', WorkerId::sanitizeHost('host name'));
        $this->assertSame('keep_under-scores', WorkerId::sanitizeHost('keep_under-scores'));
    }
}
