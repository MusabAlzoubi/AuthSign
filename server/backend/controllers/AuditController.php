<?php

declare(strict_types=1);

namespace backend\controllers;

use common\components\Insights;
use Yii;

/**
 * The audit log: filters (event, client, IP, text, dates) kept in the URL, newest first,
 * 25/50/100 per page. With the file store (no database) the newest 150 rows are shown.
 */
final class AuditController extends BaseController
{
    public function actionIndex(): string
    {
        $now = time();
        $f = Insights::auditFilters($this->request->get(), $now);
        $insights = $this->authsign()->insights();
        if ($insights !== null) {
            try {
                return $this->render('index', [
                    'f' => $f,
                    'result' => $insights->audit($f),
                    'events' => $insights->auditEventNames($now - Insights::MAX_RANGE_DAYS * 86400),
                    'rows' => null,
                ]);
            } catch (\Throwable $e) {
                Yii::warning('audit query unavailable: ' . get_class($e), __METHOD__);
            }
        }

        return $this->render('index', ['f' => $f, 'result' => null, 'events' => [], 'rows' => $this->service()->recentAudit(150)]);
    }
}
