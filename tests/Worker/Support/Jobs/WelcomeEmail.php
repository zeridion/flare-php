<?php

declare(strict_types=1);

namespace Zeridion\Flare\Tests\Worker\Support\Jobs;

/**
 * A typed payload value-object hydrated from a wire array via property
 * population (no fromArray factory — exercises the property-binding path).
 */
final class WelcomeEmail
{
    public string $userId = '';
    public string $email = '';
}
