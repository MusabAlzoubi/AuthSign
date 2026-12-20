<?php
/** @var yii\web\View $this @var int $status @var string $message */

use backend\components\Ui;

$this->title = (string) $status;
?>
<div class="as-login">
<div class="card shadow-sm">
<div class="card-body p-4">
<h1 class="as-error-code"><?= (int) $status ?></h1>
<p class="mt-3 mb-4"><?= Ui::e($message) ?></p>
<a class="btn btn-primary" href="<?= Ui::e(Ui::url('/')) ?>"><?= Ui::e(Ui::t('Back to the dashboard')) ?></a>
</div>
</div>
</div>
