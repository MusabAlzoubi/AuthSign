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

        $rangeKey = Insights::rangeKey($this->request->get('range'));
        $range = Insights::RANGES[$rangeKey];
        $data = null;
        $insights = $this->authsign()->insights();
        if ($insights !== null) {
            try {
                $data = [
                    'counters' => $insights->counters($now),
                    'summary' => $insights->summary($now, $range),
                    'series' => $insights->series($now, $rangeKey),
                    'topClients' => $insights->topClients($now - $range, 8),
                    'topReasons' => $insights->topDenialReasons($now - $range, 6),
                    'unauthorized' => $insights->unauthorized($now - $range),
                    'offenders' => $insights->offenders($now - $range, 8),
                    'denials' => $insights->recentEvents(Insights::FAILURE_EVENTS, $now, 8, max(1, intdiv($range, 86400))),
                    'actions' => $insights->recentEvents(Insights::ADMIN_EVENTS, $now, 8, 30),
                ];
            } catch (\Throwable $e) {
                // e.g. migrations m261220_000007/000008 not applied yet: show what the store can tell.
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
            'rangeKey' => $rangeKey,
        ]);
    }
}
