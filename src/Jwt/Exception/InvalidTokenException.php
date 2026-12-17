<?php

declare(strict_types=1);

namespace AuthSign\Jwt\Exception;

/** The token is malformed or a claim (iss, aud, nbf, typ, kid) is unacceptable. */
class InvalidTokenException extends JwtException
{
}
