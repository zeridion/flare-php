<?php

declare(strict_types=1);

namespace Zeridion\Flare;

/**
 * Internal HTTP transport contract. Callers normally use the default
 * {@see CurlTransport}, but tests can inject a fake by implementing this
 * interface.
 *
 * @phpstan-type FlareHttpResponse array{status:int,headers:array<string,string>,body:string}
 */
interface HttpTransport
{
    /**
     * @param array<string,string> $headers
     * @return array{status:int,headers:array<string,string>,body:string}
     */
    public function send(string $method, string $url, array $headers, ?string $body, float $timeoutSeconds): array;
}
