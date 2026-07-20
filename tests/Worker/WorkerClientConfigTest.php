<?php

declare(strict_types=1);

namespace Zeridion\Flare\Tests\Worker;

use PHPUnit\Framework\TestCase;
use Zeridion\Flare\CurlTransport;
use Zeridion\Flare\FlareClient;
use Zeridion\Flare\Tests\Worker\Support\Fixtures;
use Zeridion\Flare\Tests\Worker\Support\MockTransport;
use Zeridion\Flare\Worker\Internal\WorkerClient;
use Zeridion\Flare\Worker\Protocol\PollRequest;
use Zeridion\Flare\Worker\WorkerOptions;

/**
 * The worker owns its HTTP client (D5): a long poll read-timeout the runtime
 * passes through to the transport, and a default transport that actually
 * autoloads (guards the CurlTransport-in-its-own-file regression).
 */
final class WorkerClientConfigTest extends TestCase
{
    public function testDefaultTransportAutoloads(): void
    {
        // Regression guard: constructing a client with the default curl
        // transport must not fail to autoload CurlTransport by class name.
        $client = new FlareClient(apiKey: Fixtures::API_KEY);
        $this->assertInstanceOf(FlareClient::class, $client);
        $this->assertTrue(class_exists(CurlTransport::class));
    }

    public function testWorkerBuildsWithDefaultTransport(): void
    {
        $options = new WorkerOptions(apiKey: Fixtures::API_KEY, baseUrl: Fixtures::BASE_URL);
        $client = new WorkerClient($options); // no injected transport
        $this->assertInstanceOf(WorkerClient::class, $client);
    }

    /**
     * The poll path uses the configured long read-timeout (> 30 s) so it never
     * races the ~30 s long-poll. We observe the timeout the transport receives.
     */
    public function testPollUsesLongReadTimeout(): void
    {
        $seenTimeout = null;
        $transport = new class ($seenTimeout) implements \Zeridion\Flare\HttpTransport {
            public function __construct(public ?float &$seen)
            {
            }

            public function send(string $method, string $url, array $headers, ?string $body, float $timeoutSeconds): array
            {
                $this->seen = $timeoutSeconds;
                return ['status' => 200, 'headers' => [], 'body' => json_encode(['jobs' => []])];
            }
        };

        $options = new WorkerOptions(
            apiKey:                    Fixtures::API_KEY,
            baseUrl:                   Fixtures::BASE_URL,
            pollRequestTimeoutSeconds: 42.0,
        );
        $client = new WorkerClient($options, $transport);
        $client->poll(new PollRequest('w', ['default'], 1));

        $this->assertNotNull($seenTimeout);
        $this->assertGreaterThan(30.0, $seenTimeout);
        $this->assertSame(42.0, $seenTimeout);
    }
}
