<?php

declare(strict_types=1);

namespace Zeridion\Flare\Worker\Internal;

use Zeridion\Flare\Worker\Logger;

/**
 * Wraps a {@see Logger}, merging a fixed set of structured fields (e.g. the
 * job id / type) into every record so a handler's own log lines automatically
 * carry the same correlation keys the runtime emits.
 *
 * @internal
 */
final class BoundLogger implements Logger
{
    /**
     * @param array<string,mixed> $bound
     */
    public function __construct(
        private readonly Logger $inner,
        private readonly array $bound,
    ) {
    }

    public function log(string $level, string $message, array $context = []): void
    {
        $this->inner->log($level, $message, $this->bound + $context);
    }
}
