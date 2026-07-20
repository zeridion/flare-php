<?php

declare(strict_types=1);

namespace Zeridion\Flare;

/**
 * Default {@see HttpTransport} backed by ext-curl.
 *
 * Lives in its own file so PSR-4 can autoload it by class name (the worker
 * runtime builds a client with the default transport, which would otherwise
 * require HttpTransport.php to have been loaded first).
 */
class CurlTransport implements HttpTransport
{
    public function send(string $method, string $url, array $headers, ?string $body, float $timeoutSeconds): array
    {
        $ch = curl_init();
        if ($ch === false) {
            throw new \RuntimeException('flare: failed to init curl handle');
        }

        $headerLines = [];
        foreach ($headers as $name => $value) {
            $headerLines[] = $name . ': ' . $value;
        }

        curl_setopt_array($ch, [
            CURLOPT_URL            => $url,
            CURLOPT_CUSTOMREQUEST  => $method,
            CURLOPT_HTTPHEADER     => $headerLines,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => (int) ceil($timeoutSeconds),
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_HEADER         => true, // return headers in the response body
        ]);

        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }

        $raw = curl_exec($ch);
        $errno = curl_errno($ch);
        $error = curl_error($ch);
        $status = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $headerSize = curl_getinfo($ch, CURLINFO_HEADER_SIZE);
        curl_close($ch);

        if ($raw === false || $errno !== 0) {
            throw new \RuntimeException('flare: curl error ' . $errno . ': ' . $error);
        }

        /** @var string $raw */
        $rawHeaders = substr($raw, 0, $headerSize);
        $respBody   = substr($raw, $headerSize);

        $parsedHeaders = [];
        foreach (explode("\r\n", $rawHeaders) as $line) {
            $colon = strpos($line, ':');
            if ($colon === false || $colon === 0) {
                continue;
            }
            $name = strtolower(trim(substr($line, 0, $colon)));
            $val  = trim(substr($line, $colon + 1));
            $parsedHeaders[$name] = $val;
        }

        return [
            'status'  => (int) $status,
            'headers' => $parsedHeaders,
            'body'    => $respBody,
        ];
    }
}
