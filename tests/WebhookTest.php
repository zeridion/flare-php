<?php

declare(strict_types=1);

namespace Zeridion\Flare\Tests;

use PHPUnit\Framework\TestCase;
use Zeridion\Flare\Webhook;

final class WebhookTest extends TestCase
{
    private const SECRET = 'whsec_test_secret_64chars_xxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxx';
    private const BODY   = '{"id":"wh_evt_test","type":"job.succeeded","data":{"id":"job_test"}}';

    private static function sign(int $ts, string $body, string $secret): string
    {
        return hash_hmac('sha256', $ts . '.' . $body, $secret);
    }

    public function testValidSignature(): void
    {
        $ts = 1700000000;
        $header = "t={$ts},v1=" . self::sign($ts, self::BODY, self::SECRET);
        $this->assertTrue(Webhook::verify(self::BODY, $header, self::SECRET));
    }

    public function testWrongSignature(): void
    {
        $ts = 1700000000;
        $header = "t={$ts},v1=" . str_repeat('0', 64);
        $this->assertFalse(Webhook::verify(self::BODY, $header, self::SECRET));
    }

    public function testWrongSecret(): void
    {
        $ts = 1700000000;
        $header = "t={$ts},v1=" . self::sign($ts, self::BODY, self::SECRET);
        $this->assertFalse(Webhook::verify(self::BODY, $header, 'wrong_secret'));
    }

    public function testTamperedBody(): void
    {
        $ts = 1700000000;
        $header = "t={$ts},v1=" . self::sign($ts, self::BODY, self::SECRET);
        $this->assertFalse(Webhook::verify(self::BODY . 'tampered', $header, self::SECRET));
    }

    public function testHeaderMissingTimestamp(): void
    {
        $header = 'v1=' . self::sign(1700000000, self::BODY, self::SECRET);
        $this->assertFalse(Webhook::verify(self::BODY, $header, self::SECRET));
    }

    public function testHeaderMissingV1(): void
    {
        $this->assertFalse(Webhook::verify(self::BODY, 't=1700000000', self::SECRET));
    }

    public function testEmptyInputs(): void
    {
        $this->assertFalse(Webhook::verify(self::BODY, '', self::SECRET));
        $this->assertFalse(Webhook::verify(self::BODY, 't=1,v1=00', ''));
    }

    public function testRejectsOldTimestampWhenToleranceSet(): void
    {
        $ts = 1000;
        $header = "t={$ts},v1=" . self::sign($ts, self::BODY, self::SECRET);
        $this->assertFalse(Webhook::verify(self::BODY, $header, self::SECRET, toleranceSeconds: 300));
    }

    public function testAcceptsRecentTimestampWhenToleranceSet(): void
    {
        $ts = time();
        $header = "t={$ts},v1=" . self::sign($ts, self::BODY, self::SECRET);
        $this->assertTrue(Webhook::verify(self::BODY, $header, self::SECRET, toleranceSeconds: 300));
    }

    public function testAcceptsMultipleV1IfAnyMatch(): void
    {
        $ts = 1700000000;
        $valid = self::sign($ts, self::BODY, self::SECRET);
        $header = "t={$ts},v1=" . str_repeat('0', 64) . ",v1={$valid}";
        $this->assertTrue(Webhook::verify(self::BODY, $header, self::SECRET));
    }
}
