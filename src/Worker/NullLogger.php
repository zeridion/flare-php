<?php

declare(strict_types=1);

namespace Zeridion\Flare\Worker;

/**
 * Silent {@see Logger} — the library default. Discards every record.
 */
final class NullLogger implements Logger
{
    public function log(string $level, string $message, array $context = []): void
    {
        // intentionally no-op
    }
}
