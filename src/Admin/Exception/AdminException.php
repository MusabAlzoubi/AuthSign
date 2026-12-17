<?php

declare(strict_types=1);

namespace AuthSign\Admin\Exception;

use RuntimeException;

/**
 * A user-facing admin error (validation, not-found, conflict). Its message is safe
 * to show in the admin UI — it never carries a secret, token or internal detail.
 */
class AdminException extends RuntimeException
{
}
