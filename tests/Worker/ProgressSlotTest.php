<?php

declare(strict_types=1);

namespace Zeridion\Flare\Tests\Worker;

use PHPUnit\Framework\TestCase;
use Zeridion\Flare\Worker\ProgressSlot;

/**
 * Clamp-only, last-write-wins progress (D3): omit null/≤0/NaN/>1, clamp >1→1.
 */
final class ProgressSlotTest extends TestCase
{
    public function testUnsetReturnsNull(): void
    {
        $this->assertNull((new ProgressSlot())->get());
    }

    public function testStoresValidValue(): void
    {
        $slot = new ProgressSlot();
        $slot->set(0.42);
        $this->assertSame(0.42, $slot->get());
    }

    public function testClampsAboveOne(): void
    {
        $slot = new ProgressSlot();
        $slot->set(1.5);
        $this->assertSame(1.0, $slot->get());
    }

    public function testDropsZeroAndNegative(): void
    {
        $slot = new ProgressSlot();
        $slot->set(0.0);
        $this->assertNull($slot->get());
        $slot->set(-0.3);
        $this->assertNull($slot->get());
    }

    public function testDropsNanAndInfinite(): void
    {
        $slot = new ProgressSlot();
        $slot->set(NAN);
        $this->assertNull($slot->get());
        $slot->set(INF);
        $this->assertNull($slot->get());
    }

    public function testLastWriteWinsWithoutMonotonicGuard(): void
    {
        $slot = new ProgressSlot();
        $slot->set(0.8);
        // A lower value still overwrites — the server enforces monotonicity,
        // not the client.
        $slot->set(0.3);
        $this->assertSame(0.3, $slot->get());
    }

    public function testInvalidValueDoesNotClobberPrevious(): void
    {
        $slot = new ProgressSlot();
        $slot->set(0.6);
        $slot->set(NAN);   // dropped
        $slot->set(-1.0);  // dropped
        $this->assertSame(0.6, $slot->get());
    }
}
