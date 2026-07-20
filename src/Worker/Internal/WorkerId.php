<?php

declare(strict_types=1);

namespace Zeridion\Flare\Worker\Internal;

/**
 * Builds a worker id of the form `wrk_{host}_{pid}_{rand}`.
 *
 * - `host` is sanitised to `[A-Za-z0-9_-]` (dots → `-`, everything else
 *   stripped) so a raw FQDN like `web-01.prod.internal` can't violate the
 *   server's `^[A-Za-z0-9_\-]+$` regex (which would 422-reject register AND
 *   poll). The host segment is truncated so the whole id stays `<= 200`.
 * - `rand` is 16 hex chars (64 bits) from a CSPRNG, well above the 48-bit
 *   floor, so two workers — even with the same container hostname and PID 1 —
 *   do not collide.
 *
 * @internal
 */
final class WorkerId
{
    private const MAX_LENGTH = 200;
    private const RAND_HEX   = 16; // 64 bits of CSPRNG entropy

    public static function generate(?string $hostname = null, ?int $pid = null): string
    {
        $host = self::sanitizeHost($hostname ?? (gethostname() ?: 'host'));
        $pid ??= getmypid();
        if ($pid === false) {
            $pid = 0;
        }

        $rand = bin2hex(random_bytes(self::RAND_HEX / 2));

        // Reserve room for the fixed pieces so the host truncation keeps the
        // whole id under the server cap: "wrk_" + host + "_" + pid + "_" + rand.
        $fixed = strlen('wrk_') + 1 + strlen((string) $pid) + 1 + strlen($rand);
        $maxHost = self::MAX_LENGTH - $fixed;
        if ($maxHost < 1) {
            $maxHost = 1;
        }
        if (strlen($host) > $maxHost) {
            $host = substr($host, 0, $maxHost);
        }
        if ($host === '') {
            $host = 'host';
        }

        return sprintf('wrk_%s_%d_%s', $host, $pid, $rand);
    }

    /**
     * Replace `.` with `-`, drop anything outside `[A-Za-z0-9_-]`.
     */
    public static function sanitizeHost(string $host): string
    {
        $host = str_replace('.', '-', $host);
        return (string) preg_replace('/[^A-Za-z0-9_-]/', '', $host);
    }
}
