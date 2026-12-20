<?php
/** @var yii\web\View $this @var int $status @var string $message */

use backend\components\Ui;

$this->title = (string) $status;
?>
<div class="card auth-card err-card">
<p class="err-code"><?= (int) $status ?></p>
<h1 class="vh"><?= (int) $status ?></h1>
<p><?= Ui::e($message) ?></p>
<div class="actions"><a class="btn" href="<?= Ui::e(Ui::url('/')) ?>"><?= Ui::e(Ui::t('Back to the dashboard')) ?></a></div>
</div>
