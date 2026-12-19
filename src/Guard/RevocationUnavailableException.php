<?php

declare(strict_types=1);

namespace AuthSign\Guard;

use RuntimeException;

/**
 * The revocation list could not be fetched and no last-known-good copy exists, so
 * the guard cannot tell whether a token has been revoked. The guard fails closed
 * on this (503), it never treats "unknown" as "not revoked".
 */
class RevocationUnavailableException extends RuntimeException
{
}
