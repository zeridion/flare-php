<?php

declare(strict_types=1);

namespace Zeridion\Flare;

/** Thrown on HTTP 429. Carries the rate-limit headers. */
class RateLimitException extends FlareException
{
    public function __construct(
        int $statusCode,
        string $errorCode,
        string $requestId,
        string $message,
        public readonly int $limit,
        public readonly int $remaining,
        public readonly ?int $retryAfter,
    ) {
        parent::__construct($statusCode, $errorCode, $requestId, $message);
    }
}
