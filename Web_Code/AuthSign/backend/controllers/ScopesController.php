<?php

declare(strict_types=1);

namespace backend\controllers;

use AuthSign\Scope\Catalog\CatalogImportException;
use backend\components\CoreMessages;
use backend\components\Ui;
use common\components\AuthSign;
use Yii;
use yii\web\Response;

/**
 * The scope catalog: browse (viewer and admin) and import from an uploaded OpenAPI
 * JSON file (admin only, CSRF). The dashboard never fetches a URL: ops can import
 * from AUTH_SCOPE_CATALOG_URL with the console command instead.
 */
final class ScopesController extends BaseController
{
    public const FIELD = 'catalog';
    private const REPORT_FLASH = 'catalog_report';

    public function actionIndex(): string
    {
        return $this->render('index', ['catalog' => $this->catalog()]);
    }

    public function actionImportForm(): string
    {
        $this->requireAdmin();
        $report = Yii::$app->getSession()->getFlash(self::REPORT_FLASH, null, true);

        return $this->render('import', [
            'catalog' => $this->catalog(),
            'report' => is_array($report) ? $report : null,
            'maxBytes' => AuthSign::scopeCatalogMaxBytes(),
        ]);
    }

    public function actionImport(): Response
    {
        $this->requireAdmin(); // BaseController already refuses every POST from a viewer
        $max = AuthSign::scopeCatalogMaxBytes();
        $file = $_FILES[self::FIELD] ?? null;
        $error = null;
        $why = null; // English reason for the audit log (QA-SP-06)
        if (!is_array($file) || !is_string($file['name'] ?? null) || !is_string($file['tmp_name'] ?? null)) {
            $error = Ui::t('Choose an OpenAPI JSON file to import.');
        } elseif (in_array((int) $file['error'], [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true) || (int) $file['size'] > $max) {
            $error = Ui::t('The file is too large (limit {n} KB).', ['n' => intdiv($max, 1024)]);
            $why = 'The file is too large (upload).';
        } elseif ((int) $file['error'] === UPLOAD_ERR_NO_FILE) {
            $error = Ui::t('Choose an OpenAPI JSON file to import.');
        } elseif ((int) $file['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'])) {
            $error = Ui::t('The upload failed. Try again.');
            $why = 'The upload failed (error ' . (int) $file['error'] . ').';
        }
        if ($error !== null) {
            if ($why !== null) {
                $this->authsign()->scopeCatalogService()->refused('upload:' . self::fileLabel((string) $file['name']), $why, (string) $this->me);
            }
            $this->flash('err', $error);

            return $this->seeOther('/scopes/import');
        }

        $json = (string) file_get_contents($file['tmp_name'], false, null, 0, $max + 1);
        @unlink($file['tmp_name']);
        try {
            $report = $this->authsign()->scopeCatalogService()->import($json, 'upload:' . self::fileLabel($file['name']), (string) $this->me);
        } catch (CatalogImportException $e) {
            $this->flash('err', Ui::t('Not imported: {reason}', ['reason' => CoreMessages::translate($e->getMessage())]));

            return $this->seeOther('/scopes/import');
        }
        $this->flash('ok', Ui::t('Scope catalog imported: {m} modules, {n} endpoints.', ['m' => $report['modules'], 'n' => $report['endpoints']]));
        Yii::$app->getSession()->setFlash(self::REPORT_FLASH, $report);

        return $this->seeOther('/scopes/import');
    }

    /** The uploaded file's name reduced to safe characters (it is shown and audited). */
    private static function fileLabel(string $name): string
    {
        return substr((string) preg_replace('/[^A-Za-z0-9._-]+/', '_', basename(str_replace('\\', '/', $name))), 0, 80);
    }

    public function actionOverrides(): string
    {
        $catalog = $this->catalog();
        $service = $this->authsign()->scopeCatalogService();

        return $this->render('overrides', [
            'catalog' => $catalog,
            'suggestions' => $catalog->isEmpty() ? [] : $service->suggestions($catalog),
            'overrides' => $service->overrides(),
            'export' => $service->exportOverrides(),
            'routesKnown' => $service->routeMapSize(),
        ]);
    }

    public function actionOverrideSet(): Response
    {
        $this->requireAdmin();
        $post = $this->request->post();
        $scope = trim((string) ($post['scope'] ?? ''));
        try {
            $this->authsign()->scopeCatalogService()->setOverride(
                (string) ($post['route'] ?? ''),
                $scope === '' ? null : $scope,
                (string) ($post['reason'] ?? ''),
                (string) $this->me
            );
            $this->flash('ok', Ui::t('Override saved. Export the map to the API for the guard to apply it.'));
        } catch (\InvalidArgumentException $e) {
            $this->flash('err', CoreMessages::translate($e->getMessage()));
        }

        return $this->seeOther('/scopes/overrides');
    }

    public function actionOverrideDelete(): Response
    {
        $this->requireAdmin();
        try {
            $this->authsign()->scopeCatalogService()->removeOverride((string) $this->request->post('route', ''), (string) $this->me);
            $this->flash('ok', Ui::t('Override removed. Export the map to the API again.'));
        } catch (\InvalidArgumentException $e) {
            $this->flash('err', CoreMessages::translate($e->getMessage()));
        }

        return $this->seeOther('/scopes/overrides');
    }

    public function actionOverrideAccept(): Response
    {
        $this->requireAdmin();
        $routes = $this->request->post('routes', []);
        $routes = is_array($routes) ? array_filter($routes, 'is_string') : [];
        $write = $this->request->post('as') !== 'reviewed';
        $n = $this->authsign()->scopeCatalogService()->acceptSuggestions($routes, $write, (string) $this->me);
        if ($n === 0) {
            $this->flash('err', Ui::t('Select at least one suggestion.'));
        } else {
            $this->flash('ok', $write
                ? Ui::t('{n} route(s) now require write. Export the map to the API.', ['n' => $n])
                : Ui::t('{n} route(s) marked as reviewed (read-only).', ['n' => $n]));
        }

        return $this->seeOther('/scopes/overrides');
    }
}
