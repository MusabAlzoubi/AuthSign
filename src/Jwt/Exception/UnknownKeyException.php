<?php

declare(strict_types=1);

namespace AuthSign\Jwt\Exception;

/**
 * The token names a `kid` that is not in the trusted set. A guard catches this
 * to refetch the JWKS once before giving up (the issuer may have rotated keys).
 */
class UnknownKeyException extends InvalidTokenException
{
}
