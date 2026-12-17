<?php

declare(strict_types=1);

namespace AuthSign\Jwt\Exception;

use RuntimeException;

/** Base type for every JWT/crypto error raised by the package. */
class JwtException extends RuntimeException
{
}
