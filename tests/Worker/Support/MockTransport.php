<?php

declare(strict_types=1);

namespace Zeridion\Flare\Tests\Worker\Support;

use Zeridion\Flare\HttpTransport;

/**
 * Route-aware in-memory transport for the worker tests.
 *
 * Unlike the thin client's FIFO MockTransport, the worker drives four distinct
 * endpoints (register / poll / heartbeat / ack) and the order they fire in is
 * not fixed, so responses are keyed by route suffix. Each route gets a closure
 * that receives the decoded request body and returns
 * `[status, responseBody, headers]` (or just `[status, responseBody]`).
 *
 * Every request is recorded so tests can assert what was sent.
 */
final class MockTransport implements HttpTransport
{
    /** @var array<string,callable> route suffix → handler(array $body): array */
    private array $routes = [];

    /** @var list<array{route:string,method:string,url:string,headers:array<string,string>,body:array<string,mixed>}> */
    public array $captured = [];

    /** @var array<string,int> route suffix → call count */
    public array $counts = [];

    /**
     * @param callable(array<string,mixed>):array $handler Returns [int status, array body, array headers?].
     */
    public function on(string $routeSuffix, callable $handler): self
    {
        $this->routes[$routeSuffix] = $handler;
        return $this;
    }

    /**
     * Convenience: a route that always returns the same status + body.
     *
     * @param array<string,mixed> $body
     */
    public function reply(string $routeSuffix, int $status, array $body = []): self
    {
        return $this->on($routeSuffix, static fn (): array => [$status, $body]);
    }

    public function send(string $method, string $url, array $headers, ?string $body, float $timeoutSeconds): array
    {
        $decoded = $body !== null && $body !== '' ? json_decode($body, true) : [];
        if (!is_array($decoded)) {
            $decoded = [];
        }

        $route = $this->matchRoute($url);
        $this->captured[] = [
            'route'   => $route ?? $url,
            'method'  => $method,
            'url'     => $url,
            'headers' => $headers,
            'body'    => $decoded,
        ];
        if ($route !== null) {
            $this->counts[$route] = ($this->counts[$route] ?? 0) + 1;
        }

        if ($route === null || !isset($this->routes[$route])) {
            throw new \RuntimeException("MockTransport: no route registered for URL {$url}");
        }

        $result = ($this->routes[$route])($decoded);
        $status  = $result[0];
        $respBody = $result[1] ?? [];
        $respHeaders = $result[2] ?? [];

        $lower = [];
        foreach ($respHeaders as $k => $v) {
            $lower[strtolower((string) $k)] = (string) $v;
        }

        return [
            'status'  => $status,
            'headers' => $lower,
            'body'    => json_encode($respBody, JSON_THROW_ON_ERROR),
        ];
    }

    /**
     * @return list<array{route:string,method:string,url:string,headers:array<string,string>,body:array<string,mixed>}>
     */
    public function requestsFor(string $routeSuffix): array
    {
        return array_values(array_filter(
            $this->captured,
            static fn (array $r): bool => str_ends_with($r['url'], $routeSuffix),
        ));
    }

    public function countFor(string $routeSuffix): int
    {
        return $this->counts[$routeSuffix] ?? 0;
    }

    private function matchRoute(string $url): ?string
    {
        foreach (array_keys($this->routes) as $suffix) {
            if (str_ends_with($url, $suffix)) {
                return $suffix;
            }
        }
        // Allow matching even before a route closure is registered, so request
        // recording still attributes the URL to a known suffix.
        foreach (['/workers/register', '/workers/poll', '/workers/heartbeat', '/workers/ack'] as $suffix) {
            if (str_ends_with($url, $suffix)) {
                return $suffix;
            }
        }
        return null;
    }
}
