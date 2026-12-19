<?php

declare(strict_types=1);

namespace backend\controllers;

/** The audit log (newest 150 administrative events). */
final class AuditController extends BaseController
{
    public function actionIndex(): string
    {
        return $this->render('index', ['rows' => $this->service()->recentAudit(150)]);
    }
}
