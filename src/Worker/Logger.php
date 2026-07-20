<?php

declare(strict_types=1);

namespace Zeridion\Flare\Worker;

/**
 * Minimal structured logging contract for the worker runtime.
 *
 * Deliberately self-contained so the SDK pulls in **no** logging dependency.
 * The method shape matches the PSR-3 log levels, so a PSR-3 `LoggerInterface`
 * can be adapted with a one-line wrapper if you prefer to route worker logs
 * through your application's logger.
 *
 * The library default is {@see NullLogger} (a silent sink) — nothing is ever
 * written unless you pass your own logger to {@see WorkerOptions}.
 */
interface Logger
{
    /**
     * @param string               $level   One of: debug, info, notice, warning, error, critical, alert, emergency.
     * @param string               $message Human-readable message.
     * @param array<string,mixed>  $context Structured key/value fields.
     */
    public function log(string $level, string $message, array $context = []): void;
}
