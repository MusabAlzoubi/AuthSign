<?php
/** @var yii\web\View $this @var array $once */

use backend\components\Ui;

$this->title = $once['label'];
?>
<div class="alert alert-warning once" role="alert">
<strong><?= Ui::e($once['label']) ?></strong> — <?= Ui::e($once['note']) ?>
<pre class="v" dir="ltr"><?= Ui::e($once['value']) ?></pre>
</div>
<p class="muted small"><?= Ui::e(Ui::t('This page cannot be shown again: reloading it will not display the value or repeat the action.')) ?></p>
<p><a class="btn btn-primary" href="<?= Ui::e(Ui::url($once['back'])) ?>"><?= Ui::e(Ui::t('Done — I have copied it')) ?></a></p>
