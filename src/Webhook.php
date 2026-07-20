<?php

declare(strict_types=1);

namespace Zeridion\Flare;

/**
 * Verify outbound webhook signatures from Zeridion Flare.
 *
 * Each delivery is signed with HMAC-SHA256 over `<unix_timestamp>.<raw_body>`
 * using the subscription secret as the key. The signature is sent in the
 * X-Zeridion-Signature header in the form `t=<unix_timestamp>,v1=<hex>`.
 */
final class Webhook
{
    /**
     * @param string $payload         The raw request body bytes — the exact
     *                                bytes the server signed. Do NOT re-encode
     *                                parsed JSON.
     * @param string $signatureHeader Full value of the X-Zeridion-Signature header.
     * @param string $secret          The subscription secret returned at creation.
     * @param int|null $toleranceSeconds If set, reject signatures whose timestamp
     *                                   differs from the current time by more
     *                                   than this many seconds. Useful for replay
     *                                   protection; recommended: 300.
     * @return bool true iff the signature is valid (and within tolerance, if set).
     */
    public static function verify(
        string $payload,
        string $signatureHeader,
        string $secret,
        ?int $toleranceSeconds = null,
    ): bool {
        if ($signatureHeader === '' || $secret === '') {
            return false;
        }

        $timestamp = null;
        /** @var list<string> $signatures */
        $signatures = [];
        foreach (explode(',', $signatureHeader) as $part) {
            $trimmed = trim($part);
            $eq = strpos($trimmed, '=');
            if ($eq === false || $eq === 0) {
                continue;
            }
            $key   = substr($trimmed, 0, $eq);
            $value = substr($trimmed, $eq + 1);
            if ($key === 't' && ctype_digit($value)) {
                $timestamp = (int) $value;
            } elseif ($key === 'v1') {
                $signatures[] = strtolower($value);
            }
        }

        if ($timestamp === null || $signatures === []) {
            return false;
        }

        if ($toleranceSeconds !== null) {
            $now = time();
            if (abs($now - $timestamp) > $toleranceSeconds) {
                return false;
            }
        }

        $signingInput = $timestamp . '.' . $payload;
        $expected = hash_hmac('sha256', $signingInput, $secret);

        foreach ($signatures as $provided) {
            if (hash_equals($expected, $provided)) {
                return true;
            }
        }
        return false;
    }
}
