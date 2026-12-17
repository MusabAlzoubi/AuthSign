<?php

declare(strict_types=1);

namespace AuthSign\Yii\Lock;

use AuthSign\Client\Lock;
use yii\mutex\Mutex;

/**
 * Adapts a Yii mutex component to the package's Lock interface, giving the token
 * client true single-flight refresh across workers when a shared mutex is set up.
 */
final class YiiMutexLock implements Lock
{
    private Mutex $mutex;

    public function __construct(Mutex $mutex)
    {
        $this->mutex = $mutex;
    }

    public function acquire(string $key, int $timeoutSeconds): bool
    {
        return $this->mutex->acquire($key, $timeoutSeconds);
    }

    public function release(string $key): void
    {
        $this->mutex->release($key);
    }
}
