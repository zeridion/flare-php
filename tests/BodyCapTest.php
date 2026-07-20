<?php

declare(strict_types=1);

namespace Zeridion\Flare\Tests;

use PHPUnit\Framework\TestCase;
use Zeridion\Flare\FlareClient;
use Zeridion\Flare\HttpTransport;

/**
 * Minimal transport that returns a single canned response. Kept local to this
 * file so the body-cap tests do not depend on MockTransport's load order in
 * FlareClientTest.php (PSR-4 only autoloads on per-file class names).
 */
final class BodyCapFakeTransport implements HttpTransport
{
    public function __construct(
        public int $status,
        /** @var array<string,string> */
        public array $headers,
        public string $body,
    ) {
    }

    public function send(string $method, string $url, array $headers, ?string $body, float $timeoutSeconds): array
    {
        $lower = [];
        foreach ($this->headers as $name => $value) {
            $lower[strtolower($name)] = $value;
        }
        return ['status' => $this->status, 'headers' => $lower, 'body' => $this->body];
    }
}

final class BodyCapTest extends TestCase
{
    private const API_KEY = 'zf_test_sk_local_development_key';
    private const BASE_URL = 'https://api.example.com';

    /**
     * Content-Length advertises a huge payload AND the transport returns a
     * body larger than the configured cap. The SDK enforces the cap on the
     * actual returned body length (not the declared Content-Length), so this
     * mirrors the "advertised-large + delivered-large" worst case.
     */
    public function testThrowsWhenContentLengthExceedsCap(): void
    {
        $cap  = 1024;             // 1 KiB cap
        $body = str_repeat('a', 2048); // 2 KiB body
        $transport = new BodyCapFakeTransport(
            status:  200,
            headers: ['Content-Length' => '999999'],
            body:    $body,
        );
        $client = new FlareClient(
            apiKey:           self::API_KEY,
            baseUrl:          self::BASE_URL,
            maxRetries:       0,
            maxResponseBytes: $cap,
            transport:        $transport,
        );

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('flare: response body 2048 bytes exceeds maxResponseBytes=1024');
        $client->createJob(['job_type' => 'x']);
    }

    /**
     * Server omits Content-Length entirely (chunked / streaming case) but the
     * delivered body still exceeds the cap. The SDK only inspects the actual
     * body length, so this path is treated identically to the declared-length
     * case — the cap still fires.
     */
    public function testThrowsWhenStreamingBodyExceedsCap(): void
    {
        $cap  = 512;
        $body = str_repeat('b', 4096);
        $transport = new BodyCapFakeTransport(
            status:  200,
            headers: [], // no Content-Length advertised
            body:    $body,
        );
        $client = new FlareClient(
            apiKey:           self::API_KEY,
            baseUrl:          self::BASE_URL,
            maxRetries:       0,
            maxResponseBytes: $cap,
            transport:        $transport,
        );

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('flare: response body 4096 bytes exceeds maxResponseBytes=512');
        $client->createJob(['job_type' => 'x']);
    }

    /**
     * maxResponseBytes: 0 is the documented escape hatch ("operator escape
     * hatch for legitimate bulk-export consumers"). A payload that would
     * otherwise blow the cap must decode cleanly. Also verifies a small,
     * well-formed JSON body still decodes — i.e. cap=0 doesn't accidentally
     * short-circuit the happy path.
     */
    public function testCapOfZeroDisablesEnforcement(): void
    {
        // Build a JSON document larger than any sensible default cap so the
        // assertion isn't trivially satisfied by a small body. 20 KiB of
        // payload inside a JSON object.
        $bigValue = str_repeat('z', 20 * 1024);
        $bigJson  = json_encode(['id' => 'job_big', 'state' => 'pending', 'payload' => $bigValue], JSON_THROW_ON_ERROR);
        $transport = new BodyCapFakeTransport(
            status:  200,
            headers: ['Content-Length' => (string) strlen($bigJson)],
            body:    $bigJson,
        );
        $client = new FlareClient(
            apiKey:           self::API_KEY,
            baseUrl:          self::BASE_URL,
            maxRetries:       0,
            maxResponseBytes: 0, // disabled
            transport:        $transport,
        );

        $result = $client->createJob(['job_type' => 'x']);
        $this->assertSame('job_big', $result['id']);
        $this->assertSame('pending', $result['state']);
        $this->assertSame($bigValue, $result['payload']);
    }
}
