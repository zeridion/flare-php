<?php

declare(strict_types=1);

namespace Zeridion\Flare;

/** Thrown on HTTP 409 (idempotency conflict / invalid state). */
class ConflictException extends FlareException {}
