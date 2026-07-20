<?php

declare(strict_types=1);

namespace Zeridion\Flare\Tests\Worker;

use PHPUnit\Framework\TestCase;
use Zeridion\Flare\Worker\Cancellation;
use Zeridion\Flare\Worker\JobCancelledException;

/**
 * Cooperative cancellation handle (D6).
 */
final class CancellationTest extends TestCase
{
    public function testStartsNotCancelled(): void
    {
        $c = new Cancellation();
        $this->assertFalse($c->isCancellationRequested());
        $c->throwIfCancelled(); // no throw
        $this->addToAssertionCount(1);
    }

    public function testCancelTripsTheFlag(): void
    {
        $c = new Cancellation();
        $c->cancel();
        $this->assertTrue($c->isCancellationRequested());
    }

    public function testThrowIfCancelledThrowsAfterCancel(): void
    {
        $c = new Cancellation();
        $c->cancel();
        $this->expectException(JobCancelledException::class);
        $c->throwIfCancelled();
    }
}
