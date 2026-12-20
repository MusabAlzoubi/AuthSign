<?php

declare(strict_types=1);

namespace backend\controllers;

use AuthSign\Admin\Exception\AdminException;
use backend\components\CoreMessages;
use backend\components\Reveal;
use backend\components\Ui;
use common\components\Env;
use yii\web\Response;

/** Signing keys: generate (private PEM shown once), activate, retire, delete — with the core's guards. */
final class KeysController extends BaseController
{
    public function actionIndex(): string
    {
        return $this->render('index', [
            'keys' => $this->service()->listKeys(),
            'signingKid' => Env::get('AUTH_SIGNING_KID'),
        ]);
    }

    public function actionGenerate(): Response
    {
        $res = $this->service()->generateKey((string) $this->me);
        $this->flash('ok', Ui::t('Key {kid} generated as "next".', ['kid' => $res['kid']]));
        $rid = Reveal::put([
            'label' => Ui::t('Private key for {kid}', ['kid' => $res['kid']]),
            'note' => Ui::t("Put this in the issuer's AUTH_SIGNING_KEY (and AUTH_SIGNING_KID={kid}) on every api node, then Activate. Shown once.", ['kid' => $res['kid']]),
            'value' => $res['private_pem'],
            'back' => '/keys',
        ]);

        return $this->seeOther('/reveal/' . $rid);
    }

    public function actionOp(string $kid, string $op): Response
    {
        $kid = rawurldecode($kid);
        $me = (string) $this->me;
        try {
            if ($op === 'activate') {
                $this->service()->activateKey($kid, $me);
                $this->flash('ok', Ui::t('Key {kid} is now active.', ['kid' => $kid]));
            } elseif ($op === 'retire') {
                $this->service()->retireKey($kid, $me);
                $this->flash('ok', Ui::t('Key {kid} retired.', ['kid' => $kid]));
            } else {
                $this->service()->deleteKey($kid, $me, (string) $this->request->post('compromised', '') === '1');
                $this->flash('ok', Ui::t('Key {kid} removed.', ['kid' => $kid]));
            }
        } catch (AdminException $e) {
            $this->flash('err', CoreMessages::translate($e->getMessage()));
        }

        return $this->seeOther('/keys');
    }
}
