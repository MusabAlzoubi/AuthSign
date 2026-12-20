<?php

declare(strict_types=1);

namespace backend\controllers;

use common\components\Insights;
use Yii;

/**
 * Refused token requests and other security events from the audit log, with filters,
 * counts by reason and per IP. Read-only (admins and viewers). Rows hold only the event,
 * a known client id, the IP and a short reason: never secrets, tokens or headers.
 */
final class FailuresController extends BaseController
{
    public function actionIndex(): string
    {
        $now = time();
        $f = Insights::failureFilters($this->request->get(), $now);
        $insights = $this->authsign()->insights();
        $result = null;
        if ($insights !== null) {
            try {
                $result = $insights->failures($f, $f['per']);
            } catch (\Throwable $e) {
                Yii::warning('failures unavailable: ' . get_class($e), __METHOD__);
            }
        }

        return $this->render('index', ['f' => $f, 'result' => $result]);
    }
}
