<?php
/** @var yii\web\View $this */

use backend\components\Ui;

$this->title = Ui::t('Sign in');
?>
<h1><?= Ui::e(Ui::t('Sign in')) ?></h1>
<p class="sub"><?= Ui::e(Ui::t('AuthSign administration')) ?></p>
<div class="card narrow">
<form method="post" action="<?= Ui::e(Ui::url('/login')) ?>">
<?= Ui::csrf() ?>
<label for="u"><?= Ui::e(Ui::t('Username')) ?></label>
<input id="u" type="text" name="username" autocomplete="username" autofocus required dir="ltr">
<label for="p"><?= Ui::e(Ui::t('Password')) ?></label>
<input id="p" type="password" name="password" autocomplete="current-password" required dir="ltr">
<div class="actions"><button class="btn" type="submit"><?= Ui::e(Ui::t('Sign in')) ?></button></div>
</form>
</div>
