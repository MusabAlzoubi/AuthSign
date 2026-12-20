<?php

declare(strict_types=1);

namespace console\controllers;

use AuthSign\Client\Cache\FileCache;
use AuthSign\Issuer\Repository\PdoSecurityEventLog;
use common\components\Env;
use yii\console\Controller;
use yii\console\ExitCode;

/**
 * Housekeeping.
 *
 *   ./yii cleanup/rate-limits [--dir=PATH]
 *       Deletes expired rate-limit counter files (and stale temp files) from the
 *       node-local counter directory AUTH_CACHE_DIR — the only store with Redis off,
 *       and the fallback while Redis is down. Run it from cron on every node, e.g.
 *       every 10 minutes. Redis counters expire by themselves (TTL).
 *       Must run as the same user as the web server (the directory is 0700).
 *
 *   ./yii cleanup/tokens [--days=N]
 *       Deletes issued-token rows (migration 007) that expired more than N days ago
 *       (default AUTH_TOKEN_RETENTION_DAYS, 30; at least 1), in small batches. Run it
 *       daily from cron on ONE node. Revoked tokens are never needed after they expire
 *       (the guards drop them by themselves); the audit log keeps who revoked what.
 *       Also deletes guard denials (migration 008) older than
 *       AUTH_GUARD_EVENTS_RETENTION_DAYS (default 90; at least 1), and the issuer-failure
 *       rows of audit_log (refused token/introspection/guard-event requests, rate limits;
 *       written by unauthenticated callers) older than AUTH_AUDIT_FAILURE_RETENTION_DAYS
 *       (default 90; at least 1). Dashboard and console actions in audit_log are kept.
 */
final class CleanupController extends Controller
{
    /** @var string counter directory (default: AUTH_CACHE_DIR or the api runtime dir) */
    public $dir = '';

    /** @var int|null retention in days for cleanup/tokens */
    public $days;

    public function options($actionID)
    {
        return array_merge(parent::options($actionID), $actionID === 'tokens' ? ['days'] : ['dir']);
    }

    public function actionTokens(): int
    {
        $days = $this->days !== null ? (int) $this->days : Env::int('AUTH_TOKEN_RETENTION_DAYS', 30);
        if ($days < 1) {
            $this->stderr("Retention must be at least 1 day.\n");

            return ExitCode::USAGE;
        }
        $before = time() - $days * 86400;
        $removed = \Yii::$app->get('authsign')->issuedTokens()->purgeExpired($before);
        $this->stdout("{$removed} issued-token row(s) that expired before " . gmdate('Y-m-d H:i', $before) . " UTC removed (retention {$days} days).\n");

        $guardDays = max(1, Env::int('AUTH_GUARD_EVENTS_RETENTION_DAYS', 90));
        $guardBefore = time() - $guardDays * 86400;
        $removed = \Yii::$app->get('authsign')->guardEvents()->purge($guardBefore);
        $this->stdout("{$removed} guard denial row(s) older than " . gmdate('Y-m-d H:i', $guardBefore) . " UTC removed (retention {$guardDays} days).\n");

        $auditDays = max(1, Env::int('AUTH_AUDIT_FAILURE_RETENTION_DAYS', 90));
        $auditBefore = time() - $auditDays * 86400;
        $removed = (new PdoSecurityEventLog(\Yii::$app->get('authsign')->pdo()))->purge($auditBefore);
        $this->stdout("{$removed} issuer-failure audit row(s) older than " . gmdate('Y-m-d H:i', $auditBefore) . " UTC removed (retention {$auditDays} days).\n");

        return ExitCode::OK;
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
