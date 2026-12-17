<?php

declare(strict_types=1);

namespace AuthSign\Jwt\Exception;

/** The signature did not verify against the expected key. */
class SignatureException extends InvalidTokenException
{
}
