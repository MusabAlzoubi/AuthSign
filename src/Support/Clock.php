<?php

declare(strict_types=1);

namespace AuthSign\Support;

/**
 * Current time as a Unix timestamp. Injectable so tests control "now".
 */
interface Clock
{
    public function now(): int;
}
