<?php

declare(strict_types=1);

namespace Zeridion\Flare\Worker\Internal;

use Zeridion\Flare\Worker\Protocol\AckError;

/**
 * Result of executing one polled job: success, or a structured error for the
 * `failed` ack.
 *
 * @internal
 */
final readonly class JobOutcome
{
    private function __construct(
        public bool $succeeded,
        public ?AckError $error,
    ) {
    }

    public static function success(): self
    {
        return new self(true, null);
    }

    public static function failure(AckError $error): self
    {
        return new self(false, $error);
    }
}
