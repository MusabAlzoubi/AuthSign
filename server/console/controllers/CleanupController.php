<?php

declare(strict_types=1);

namespace console\controllers;

use AuthSign\Client\Cache\FileCache;
use common\components\Env;
use yii\console\Controller;
use yii\console\ExitCode;

/**
 * Housekeeping (QA-AS-03).
 *
 *   ./yii cleanup/rate-limits [--dir=PATH]
 *       Deletes expired rate-limit counter files (and stale temp files) from the
 *       node-local counter directory AUTH_CACHE_DIR — the only store with Redis off,
 *       and the fallback while Redis is down. Run it from cron on every node, e.g.
 *       every 10 minutes. Redis counters expire by themselves (TTL).
 *       Must run as the same user as the web server (the directory is 0700).
 */
final class CleanupController extends Controller
{
    /** @var string counter directory (default: AUTH_CACHE_DIR or the api runtime dir) */
    public $dir = '';

    public function options($actionID)
    {
        return array_merge(parent::options($actionID), ['dir']);
    }

    public function actionRateLimits(): int
    {
        $dirs = $this->dir !== '' ? [$this->dir] : array_unique([
            Env::get('AUTH_CACHE_DIR', \Yii::getAlias('@api/runtime') . '/authsign-cache'),
            Env::get('AUTH_CACHE_DIR', \Yii::getAlias('@backend/runtime') . '/authsign-cache'),
        ]);
        $total = 0;
        foreach ($dirs as $dir) {
            if (!is_dir((string) $dir)) {
                continue;
            }
            try {
                $removed = (new FileCache((string) $dir))->purgeExpired();
            } catch (\RuntimeException $e) {
                $this->stderr($e->getMessage() . "\n");

                return ExitCode::IOERR;
            }
            $this->stdout("{$dir}: {$removed} expired file(s) removed\n");
            $total += $removed;
        }
        if (Env::redisEnabled()) {
            $this->stdout("Redis counters expire by TTL; nothing to do there.\n");
        }

        return ExitCode::OK;
    }
}
