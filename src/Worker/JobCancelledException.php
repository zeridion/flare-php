<?php

declare(strict_types=1);

namespace Zeridion\Flare\Worker;

/**
 * Thrown by {@see Cancellation::throwIfCancelled()} when a job's cancellation
 * handle has been tripped (timeout, server cancel, or shutdown).
 *
 * A job that surfaces this exception is acked as `failed` (decision D1 — the
 * worker never acks `cancelled`).
 */
final class JobCancelledException extends \RuntimeException
{
}
