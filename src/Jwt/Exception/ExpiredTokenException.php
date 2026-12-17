<?php

declare(strict_types=1);

namespace AuthSign\Jwt\Exception;

/** The token is well-formed and correctly signed but past its exp. */
class ExpiredTokenException extends InvalidTokenException
{
}
