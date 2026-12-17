<?php

declare(strict_types=1);

namespace AuthSign\Client\Exception;

use RuntimeException;

/** Base type for client-side (token acquisition) errors. */
class AuthClientException extends RuntimeException
{
}
