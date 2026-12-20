<?php

declare(strict_types=1);

namespace backend\controllers;

use AuthSign\Admin\Exception\AdminException;
use backend\components\CoreMessages;
use backend\components\Csv;
use backend\components\Ui;
use common\components\Insights;
use Yii;
use yii\web\NotFoundHttpException;
use yii\web\Response;

/**
 * Issued tokens (migration 007): list with filters, one token's detail, per-token
 * revoke (admin, POST + CSRF, reason required, audited) and CSV export (admin, audited).
 * There is no "delete": the register is the audit trail; expired rows are purged by
 * ./yii cleanup/tokens after AUTH_TOKEN_RETENTION_DAYS.
 */
final class TokensController extends BaseController
{
    public function actionIndex(): string
    {
        $now = time();
        $filters = Insights::tokenFilters($this->request->get(), $now);
        $insights = $this->authsign()->insights();
        $result = null;
        if ($insights !== null) {
            try {
                $result = $insights->tokens($filters, $now, $filters['per']);
            } catch (\Throwable $e) {
                Yii::warning('token list unavailable: ' . get_class($e), __METHOD__);
            }
        }

        return $this->render('index', [
            'f' => $filters,
            'result' => $result,
            'now' => $now,
            'clients' => array_column($this->service()->listClients(), 'id'),
            'cap' => $this->authsign()->tokenAdminCap(),
        ]);
    }

    public function actionView(string $jti): string
    {
        $row = null;
        try {
            $row = $this->authsign()->issuedTokens()->findToken($jti);
        } catch (\Throwable $e) {
            Yii::warning('token lookup failed: ' . get_class($e), __METHOD__);
        }
        if ($row === null) {
            throw new NotFoundHttpException(Ui::t('Unknown token.'));
        }

        return $this->render('view', ['t' => $row, 'now' => time()]);
    }

    public function actionRevoke(string $jti): Response
    {
        try {
            $this->authsign()->tokenAdmin()->revoke($jti, (string) $this->me, (string) $this->request->post('reason', ''));
            $this->flash('ok', Ui::t('Token revoked. Guards deny it within their poll interval (at most 60 s); introspection reports it inactive now.'));
        } catch (AdminException $e) {
            $this->flash('err', CoreMessages::translate($e->getMessage()));
        }

        return $this->seeOther('/tokens/' . $jti);
    }

    /** CSV of the current filters (at most Insights::EXPORT_MAX rows). Admin only, audited. */
    public function actionExport(): Response
    {
        $this->requireAdmin();
        $insights = $this->authsign()->insights();
        if ($insights === null) {
            throw new NotFoundHttpException(Ui::t('Token statistics need the database store.'));
        }
        $now = time();
        $f = Insights::tokenFilters($this->request->get(), $now);
        $rows = $insights->tokens($f, $now, 0, Insights::EXPORT_MAX)['rows'];
        $this->authsign()->adminStore()->audit('tokens_exported', (string) $this->me, $f['client'] !== '' ? mb_substr($f['client'], 0, 100) : null, mb_substr(sprintf(
            'rows=%d from=%s to=%s status=%s',
            count($rows),
            gmdate('Y-m-d', $f['from']),
            gmdate('Y-m-d', $f['to'] - 1),
            $f['status'] === '' ? 'any' : $f['status']
        ), 0, 190));

        $lines = [Csv::line(['jti', 'client_id', 'scope', 'issued_at_utc', 'expires_at_utc', 'ip', 'status', 'revoked_at_utc', 'revoked_by', 'revoke_reason'])];
        foreach ($rows as $r) {
            $lines[] = Csv::line([
                $r['jti'], $r['client_id'], $r['scope'],
                gmdate('Y-m-d H:i:s', $r['issued_at']), gmdate('Y-m-d H:i:s', $r['expires_at']),
                $r['ip'] ?? '',
                $r['revoked_at'] !== null ? 'revoked' : ($r['expires_at'] < $now ? 'expired' : 'active'),
                $r['revoked_at'] !== null ? gmdate('Y-m-d H:i:s', $r['revoked_at']) : '',
                $r['revoked_by'] ?? '', $r['revoke_reason'] ?? '',
            ]);
        }
        $response = Yii::$app->getResponse();
        $response->format = Response::FORMAT_RAW;
        $response->getHeaders()->set('Content-Type', 'text/csv; charset=utf-8');
        $response->getHeaders()->set('Content-Disposition', 'attachment; filename="authsign-tokens-' . gmdate('Ymd-His', $now) . '.csv"');
        $response->content = "\xEF\xBB\xBF" . implode('', $lines); // BOM: Excel opens UTF-8 (Arabic) correctly

        return $response;
    }
}
