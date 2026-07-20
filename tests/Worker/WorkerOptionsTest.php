<?php

declare(strict_types=1);

namespace Zeridion\Flare\Tests\Worker;

use PHPUnit\Framework\TestCase;
use Zeridion\Flare\Worker\WorkerOptions;

/**
 * Option construction, env parsing, and the FLARE_HEARTBEAT_MIN_MS seam (D8).
 */
final class WorkerOptionsTest extends TestCase
{
    protected function tearDown(): void
    {
        foreach (['FLARE_API_KEY', 'FLARE_BASE_URL', 'FLARE_QUEUES', 'FLARE_POLL_INTERVAL', 'FLARE_HEARTBEAT_MIN_MS'] as $k) {
            putenv($k);
        }
    }

    public function testDefaults(): void
    {
        $o = new WorkerOptions();
        $this->assertSame(['default'], $o->queues);
        $this->assertSame(1, $o->concurrency);
        $this->assertSame(1800, $o->defaultTimeoutSeconds);
        $this->assertGreaterThan(30.0, $o->pollRequestTimeoutSeconds);
        $this->assertSame(10_000, $o->heartbeatMinMs());
    }

    public function testEmptyQueuesFallBackToDefault(): void
    {
        $o = new WorkerOptions(queues: []);
        $this->assertSame(['default'], $o->queues);
    }

    public function testFromEnvParsesQueuesAndPollInterval(): void
    {
        putenv('FLARE_API_KEY=zf_env_key');
        putenv('FLARE_BASE_URL=https://api.dev.example');
        putenv('FLARE_QUEUES=email, maintenance ,reports');
        putenv('FLARE_POLL_INTERVAL=0.5');

        $o = WorkerOptions::fromEnv();

        $this->assertSame('zf_env_key', $o->apiKey);
        $this->assertSame('https://api.dev.example', $o->baseUrl);
        $this->assertSame(['email', 'maintenance', 'reports'], $o->queues);
        $this->assertSame(0.5, $o->pollIntervalSeconds);
    }

    public function testFromEnvAppliesOverrides(): void
    {
        putenv('FLARE_API_KEY=zf_env_key');
        $o = WorkerOptions::fromEnv(['concurrency' => 7, 'defaultMaxAttempts' => 9]);
        $this->assertSame(7, $o->concurrency);
        $this->assertSame(9, $o->defaultMaxAttempts);
    }

    public function testHeartbeatMinMsExplicitWins(): void
    {
        putenv('FLARE_HEARTBEAT_MIN_MS=99');
        $o = new WorkerOptions(heartbeatMinMs: 250);
        // Explicit option beats the env var.
        $this->assertSame(250, $o->heartbeatMinMs());
    }

    public function testHeartbeatMinMsFromEnvSeam(): void
    {
        putenv('FLARE_HEARTBEAT_MIN_MS=200');
        $o = new WorkerOptions();
        $this->assertSame(200, $o->heartbeatMinMs());
    }

    public function testFromEnvDefaultsWhenUnset(): void
    {
        // No env vars set.
        $o = WorkerOptions::fromEnv();
        $this->assertNull($o->apiKey);
        $this->assertSame('https://api.zeridion.com', $o->baseUrl);
        $this->assertSame(['default'], $o->queues);
        $this->assertSame(2.0, $o->pollIntervalSeconds);
    }
}
