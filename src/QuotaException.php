<?php

declare(strict_types=1);

namespace Zeridion\Flare;

/** Thrown on HTTP 402 (billing / quota). */
class QuotaException extends FlareException {}
