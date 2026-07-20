<?php

declare(strict_types=1);

namespace Zeridion\Flare\Worker\Protocol;

/**
 * Structured error reported alongside a `failed` ack.
 *
 * `type` is the language-native fully-qualified error class name (a one-level
 * `getPrevious()` unwrap, matching the .NET reference's single-level unwrap).
 */
final readonly class AckError
{
    public function __construct(
        public ?string $type = null,
        public ?string $message = null,
        public ?string $stackTrace = null,
    ) {
    }

    /**
     * Build an AckError from a throwable, unwrapping a single `getPrevious()`
     * level (so a wrapper exception reports the underlying cause's type).
     */
    public static function fromThrowable(\Throwable $e): self
    {
        $unwrapped = $e->getPrevious() ?? $e;

        return new self(
            type:       $unwrapped::class,
            message:    $unwrapped->getMessage(),
            stackTrace: $unwrapped->getTraceAsString(),
        );
    }

    /**
     * @return array<string,mixed>
     */
    public function toArray(): array
    {
        return array_filter([
            'type'        => $this->type,
            'message'     => $this->message,
            'stack_trace' => $this->stackTrace,
        ], static fn ($v): bool => $v !== null);
    }
}
