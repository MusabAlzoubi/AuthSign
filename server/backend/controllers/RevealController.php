<?php

declare(strict_types=1);

namespace backend\controllers;

use backend\components\Reveal;
use backend\components\Ui;
use yii\web\Response;

/** GET /reveal/{id}: the one-time value, once (see backend\components\Reveal). */
final class RevealController extends BaseController
{
    /** @return string|Response */
    public function actionView(string $rid)
    {
        $data = Reveal::take($rid);
        if ($data === null) {
            $this->flash('err', Ui::t('This one-time value was already shown or has expired. Rotate again if you did not copy it.'));

            return $this->seeOther('/');
        }

        return $this->render('view', ['once' => $data]);
    }
}
