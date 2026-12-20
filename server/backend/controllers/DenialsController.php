<?php

declare(strict_types=1);

namespace backend\controllers;

use common\components\Insights;
use Yii;

/**
 * Access denied (API): requests the API guards refused and reported through the
 * optional DenyReporter (POST /guard/events, table guard_denials). Filters, grouping by
 * route, client and reason, pagination. Read-only (admins and viewers).
 */
final class DenialsController extends BaseController
{
    public function actionIndex(): string
    {
        $f = Insights::denialFilters($this->request->get(), time());
        $insights = $this->authsign()->insights();
        $result = null;
        if ($insights !== null) {
            try {
                $result = $insights->denials($f);
            } catch (\Throwable $e) {
                Yii::warning('denials unavailable: ' . get_class($e), __METHOD__);
            }
        }

        return $this->render('index', ['f' => $f, 'result' => $result]);
    }
}
