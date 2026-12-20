<?php
/** @var yii\web\View $this */

use backend\components\Ui;

$this->title = Ui::t('Sign in');
?>
<div class="as-login">
<div class="card shadow-sm">
<div class="card-body p-4">
<h1><?= Ui::e(Ui::t('Sign in')) ?></h1>
<p class="sub"><?= Ui::e(Ui::t('AuthSign administration')) ?></p>
<form method="post" action="<?= Ui::e(Ui::url('/login')) ?>">
<?= Ui::csrf() ?>
<label class="form-label" for="u"><?= Ui::e(Ui::t('Username')) ?></label>
<input class="form-control" id="u" type="text" name="username" autocomplete="username" autofocus required dir="ltr">
<label class="form-label" for="p"><?= Ui::e(Ui::t('Password')) ?></label>
<input class="form-control" id="p" type="password" name="password" autocomplete="current-password" required dir="ltr">
<div class="actions d-grid"><button class="btn btn-primary" type="submit"><?= Ui::e(Ui::t('Sign in')) ?></button></div>
</form>
</div>
</div>
<p class="muted small text-center mt-3"><?= Ui::e(Ui::t('Internal network only. Every sign-in is recorded in the audit log.')) ?></p>
</div>
