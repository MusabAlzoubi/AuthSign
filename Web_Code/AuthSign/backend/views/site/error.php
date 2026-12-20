<?php
/** @var yii\web\View $this @var int $status @var string $message */

use backend\components\Ui;

$this->title = (string) $status;
?>
<h1><?= (int) $status ?></h1>
<div class="card"><?= Ui::e($message) ?></div>
<p><a href="<?= Ui::e(Ui::url('/')) ?>"><?= Ui::e(Ui::t('Back to the dashboard')) ?></a></p>
