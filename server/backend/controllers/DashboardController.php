<?php

declare(strict_types=1);

namespace backend\controllers;

use AuthSign\Admin\AdminDirectory;
use common\components\Env;
use common\components\Insights;
use Yii;

/** The landing page: counters, charts and recent activity (admins and viewers). */
final class DashboardController extends BaseController
{
    public function actionIndex(): string
    {
        $now = time();
        $clients = $this->service()->listClients();
        $keys = $this->service()->listKeys();
        $store = $this->authsign()->adminStore();
        $admins = $store instanceof AdminDirectory ? $store->listAdmins() : [];
        $catalog = $this->catalog();

        $active = null;
        foreach ($keys as $k) {
            if ($k['status'] === 'active') {
                $active = $k;
                break;
            }
        }
        $rotationDays = max(1, Env::int('AUTH_KEY_ROTATION_DAYS', 90));

        $data = null;
        $insights = $this->authsign()->insights();
        if ($insights !== null) {
            try {
                $data = [
                    'counters' => $insights->counters($now),
                    'daily' => $insights->daily($now, 14),
                    'topClients' => $insights->topClients($now - 7 * 86400, 8),
                    'topReasons' => $insights->topDenialReasons($now - 7 * 86400, 6),
                    'denials' => $insights->recentEvents(['token_denied', 'introspect_denied', 'rate_limited', 'admin_login_failed', 'admin_login_rate_limited'], $now, 8, 7),
                    'actions' => $insights->recentEvents(Insights::ADMIN_EVENTS, $now, 8, 30),
                ];
            } catch (\Throwable $e) {
                // e.g. migration 007 not applied yet: show what the store can tell.
                Yii::warning('dashboard insights unavailable: ' . get_class($e), __METHOD__);
            }
        }

        return $this->render('index', [
            'now' => $now,
            'clients' => $clients,
            'activeKey' => $active,
            'rotationDays' => $rotationDays,
            'admins' => $admins,
            'catalog' => $catalog,
            'data' => $data,
        ]);
    }
}
