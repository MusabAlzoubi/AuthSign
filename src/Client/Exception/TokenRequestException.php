<?php

declare(strict_types=1);

namespace AuthSign\Client\Exception;

/** The issuer could not be reached, or returned something other than a token. */
class TokenRequestException extends AuthClientException
{
}
