<?php

declare(strict_types=1);

namespace backend\controllers;

use AuthSign\Admin\Exception\AdminException;
use backend\components\CoreMessages;
use backend\components\Reveal;
use backend\components\Ui;
use common\components\Env;
use Yii;
use yii\web\NotFoundHttpException;
use yii\web\Response;

/** Clients: list, create (one-time secret), edit, enable/disable, revoke, rotate, delete. */
final class ClientsController extends BaseController
{
    public function actionIndex(): string
    {
        return $this->render('index', ['clients' => $this->service()->listClients(), 'catalog' => $this->catalog()]);
    }

    public function actionNew(): string
    {
        $old = Yii::$app->getSession()->getFlash('old', [], true);

        return $this->render('new', ['old' => is_array($old) ? $old : [], 'catalog' => $this->catalog()]);
    }

    public function actionCreate(): Response
    {
        $post = $this->request->post();
        $id = strtolower(trim((string) ($post['id'] ?? '')));
        try {
            $secret = $this->service()->createClient(
                $id,
                (string) ($post['name'] ?? ''),
                (string) ($post['owner'] ?? ''),
                self::scopes((string) ($post['scopes'] ?? '')),
                (int) ($post['token_ttl'] ?? 600),
                (string) $this->me
            );
        } catch (AdminException $e) {
            Yii::$app->getSession()->setFlash('old', array_intersect_key($post, array_flip(['id', 'name', 'owner', 'scopes', 'token_ttl'])));
            $this->flash('err', CoreMessages::translate($e->getMessage()));

            return $this->seeOther('/clients/new');
        }
        $this->flash('ok', Ui::t("Client '{id}' created.", ['id' => $id]));
        $rid = Reveal::put([
            'label' => Ui::t('Client secret for {id}', ['id' => $id]),
            'note' => Ui::t('Copy it now — it is shown only once.'),
            'value' => $secret,
            'back' => '/clients/' . rawurlencode($id),
        ]);

        return $this->seeOther('/reveal/' . $rid);
    }

    public function actionView(string $id): string
    {
        $id = rawurldecode($id);
        $detail = $this->service()->clientDetail($id);
        if ($detail === null) {
            throw new NotFoundHttpException(Ui::t('Unknown client.'));
        }

        return $this->render('view', [
            'client' => $detail,
            'graceHours' => intdiv(Env::int('AUTH_SECRET_ROTATION_GRACE', 86400) + 3599, 3600),
            'maxTtl' => Env::int('AUTH_MAX_TTL', 3600),
            'catalog' => $this->catalog(),
        ]);
    }

    public function actionUpdate(string $id): Response
    {
        $id = rawurldecode($id);
        $post = $this->request->post();
        try {
            $this->service()->updateClient(
                $id,
                (string) ($post['name'] ?? ''),
                (string) ($post['owner'] ?? ''),
                self::scopes((string) ($post['scopes'] ?? '')),
                (int) ($post['token_ttl'] ?? 600),
                (string) $this->me
            );
            $this->flash('ok', Ui::t('Client updated.'));
        } catch (AdminException $e) {
            $this->flash('err', CoreMessages::translate($e->getMessage()));
        }

        return $this->seeOther('/clients/' . rawurlencode($id));
    }

    public function actionOp(string $id, string $op): Response
    {
        $id = rawurldecode($id);
        $service = $this->service();
        $me = (string) $this->me;
        try {
            switch ($op) {
                case 'enable':
                    $service->setEnabled($id, true, $me);
                    $this->flash('ok', Ui::t('Client enabled.'));
                    break;
                case 'disable':
                    $service->setEnabled($id, false, $me);
                    $this->flash('ok', Ui::t('Client disabled. Its tokens are revoked.'));
                    break;
                case 'revoke':
                    $service->revokeTokens($id, $me);
                    $this->flash('ok', Ui::t('All tokens revoked.'));
                    break;
                case 'clear-revocation':
                    $service->clearRevocation($id, $me);
                    $this->flash('ok', Ui::t('Revocation cleared.'));
                    break;
                case 'delete':
                    $service->deleteClient($id, $me);
                    $this->flash('ok', Ui::t("Client '{id}' deleted.", ['id' => $id]));

                    return $this->seeOther('/clients');
            }
        } catch (AdminException $e) {
            $this->flash('err', CoreMessages::translate($e->getMessage()));
        }

        return $this->seeOther('/clients/' . rawurlencode($id));
    }

    public function actionRotate(string $id): Response
    {
        $id = rawurldecode($id);
        $grace = Env::int('AUTH_SECRET_ROTATION_GRACE', 86400);
        try {
            $secret = $this->service()->rotateSecret($id, (string) $this->me, $grace);
        } catch (AdminException $e) {
            $this->flash('err', CoreMessages::translate($e->getMessage()));

            return $this->seeOther('/clients/' . rawurlencode($id));
        }
        $this->flash('ok', Ui::t('New secret issued. Older secrets stop working in {n} hour(s).', ['n' => intdiv($grace + 3599, 3600)]));
        $rid = Reveal::put([
            'label' => Ui::t('New secret for {id}', ['id' => $id]),
            'note' => Ui::t('Copy it now — it is shown only once.'),
            'value' => $secret,
            'back' => '/clients/' . rawurlencode($id),
        ]);

        return $this->seeOther('/reveal/' . $rid);
    }

    public function actionDeleteSecret(string $id, string $sid): Response
    {
        $id = rawurldecode($id);
        try {
            $this->service()->deleteSecret($id, rawurldecode($sid), (string) $this->me);
            $this->flash('ok', Ui::t('Secret deleted.'));
        } catch (AdminException $e) {
            $this->flash('err', CoreMessages::translate($e->getMessage()));
        }

        return $this->seeOther('/clients/' . rawurlencode($id));
    }
}
