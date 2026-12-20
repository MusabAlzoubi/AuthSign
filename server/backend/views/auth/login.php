<?php
/** @var yii\web\View $this */

use backend\components\Ui;

$this->title = Ui::t('Sign in');
?>
<div class="card auth-card">
<h1><?= Ui::e(Ui::t('Sign in')) ?></h1>
<p class="sub"><?= Ui::e(Ui::t('AuthSign administration')) ?></p>
<form method="post" action="<?= Ui::e(Ui::url('/login')) ?>">
<?= Ui::csrf() ?>
<label for="u"><?= Ui::e(Ui::t('Username')) ?></label>
<input id="u" type="text" name="username" autocomplete="username" autofocus required dir="ltr">
<label for="p"><?= Ui::e(Ui::t('Password')) ?></label>
<input id="p" type="password" name="password" autocomplete="current-password" required dir="ltr">
<div class="actions"><button class="btn block" type="submit"><?= Ui::icon('lock') ?><?= Ui::e(Ui::t('Sign in')) ?></button></div>
</form>
</div>
<p class="auth-note"><?= Ui::icon('shield') ?><span><?= Ui::e(Ui::t('Internal access only. Every sign-in is recorded in the audit log.')) ?></span></p>
