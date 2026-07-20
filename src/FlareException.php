<?php

declare(strict_types=1);

namespace Zeridion\Flare;

/**
 * Base exception for all Flare API errors. Every other exception in this SDK
 * extends FlareException, so a single `catch (FlareException $e)` covers them.
 */
class FlareException extends \RuntimeException
{
    public function __construct(
        public readonly int $statusCode,
        // Named errorCode (not code) because PHP's \Exception base already has
        // a non-readonly int $code property that a readonly string would clash with.
        public readonly string $errorCode,
        public readonly string $requestId,
        string $message,
    ) {
        parent::__construct($message);
    }
}
