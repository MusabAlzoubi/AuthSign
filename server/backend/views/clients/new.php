<?php
/** @var yii\web\View $this @var array $old @var AuthSign\Scope\Catalog\ScopeCatalog $catalog */

use backend\components\Ui;

$this->title = Ui::t('New client');
?>
<h1><?= Ui::e(Ui::t('New client')) ?></h1>
<p class="sub"><?= Ui::e(Ui::t('A secret is generated and shown once after you create the client.')) ?></p>
<div class="card<?= $catalog->isEmpty() ? ' medium' : '' ?>">
<form method="post" action="<?= Ui::e(Ui::url('/clients')) ?>">
<?= Ui::csrf() ?>
<label for="id"><?= Ui::e(Ui::t('Client id')) ?></label>
<input id="id" type="text" name="id" value="<?= Ui::e($old['id'] ?? '') ?>" placeholder="my-hakeem-web" required dir="ltr">
<small class="hint"><?= Ui::e(Ui::t('Lowercase: a letter then letters, digits, dot, dash or underscore (2–100).')) ?></small>
<label for="name"><?= Ui::e(Ui::t('Name')) ?></label>
<input id="name" type="text" name="name" value="<?= Ui::e($old['name'] ?? '') ?>" placeholder="My Hakeem Web" required>
<label for="owner"><?= Ui::e(Ui::t('Owner')) ?> <span class="muted">(<?= Ui::e(Ui::t('optional')) ?>)</span></label>
<input id="owner" type="text" name="owner" value="<?= Ui::e($old['owner'] ?? '') ?>">
<?= $this->render('_scopes', ['value' => (string) ($old['scopes'] ?? ''), 'catalog' => $catalog]) ?>
<label for="ttl"><?= Ui::e(Ui::t('Token TTL (seconds)')) ?></label>
<input id="ttl" type="number" name="token_ttl" value="<?= Ui::e($old['token_ttl'] ?? '600') ?>" min="60" required dir="ltr">
<div class="actions row">
<button class="btn" type="submit"><?= Ui::e(Ui::t('Create client')) ?></button>
<a class="btn ghost" href="<?= Ui::e(Ui::url('/clients')) ?>"><?= Ui::e(Ui::t('Cancel')) ?></a>
</div>
</form>
</div>
