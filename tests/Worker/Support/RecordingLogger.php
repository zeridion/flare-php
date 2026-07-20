<?php

declare(strict_types=1);

namespace Zeridion\Flare\Tests\Worker\Support;

use Zeridion\Flare\Worker\Logger;

/**
 * A {@see Logger} that records every record so tests can assert event names,
 * levels, and structured fields against the frozen observability contract.
 */
final class RecordingLogger implements Logger
{
    /** @var list<array{level:string,message:string,context:array<string,mixed>}> */
    public array $records = [];

    public function log(string $level, string $message, array $context = []): void
    {
        $this->records[] = ['level' => $level, 'message' => $message, 'context' => $context];
    }

    /**
     * @return list<array{level:string,message:string,context:array<string,mixed>}>
     */
    public function withMessage(string $message): array
    {
        return array_values(array_filter(
            $this->records,
            static fn (array $r): bool => $r['message'] === $message,
        ));
    }

    public function has(string $message): bool
    {
        return $this->withMessage($message) !== [];
    }
}
