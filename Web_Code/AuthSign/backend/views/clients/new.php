<?php
/** @var yii\web\View $this @var array $old @var AuthSign\Scope\Catalog\ScopeCatalog $catalog */

use backend\components\Ui;

$this->title = Ui::t('New client');
?>
<h1><?= Ui::e(Ui::t('New client')) ?></h1>
<p class="sub"><?= Ui::e(Ui::t('A secret is generated and shown once after you create the client.')) ?></p>
<div class="card card-body mb-3<?= $catalog->isEmpty() ? ' medium' : '' ?>">
<form method="post" action="<?= Ui::e(Ui::url('/clients')) ?>">
<?= Ui::csrf() ?>
<label class="form-label" for="id"><?= Ui::e(Ui::t('Client id')) ?></label>
<input class="form-control" id="id" type="text" name="id" value="<?= Ui::e($old['id'] ?? '') ?>" placeholder="my-hakeem-web" required dir="ltr">
<small class="form-text"><?= Ui::e(Ui::t('Lowercase: a letter then letters, digits, dot, dash or underscore (2–100).')) ?></small>
<label class="form-label" for="name"><?= Ui::e(Ui::t('Name')) ?></label>
<input class="form-control" id="name" type="text" name="name" value="<?= Ui::e($old['name'] ?? '') ?>" placeholder="My Hakeem Web" required>
<label class="form-label" for="owner"><?= Ui::e(Ui::t('Owner')) ?> <span class="muted">(<?= Ui::e(Ui::t('optional')) ?>)</span></label>
<input class="form-control" id="owner" type="text" name="owner" value="<?= Ui::e($old['owner'] ?? '') ?>">
<?= $this->render('_scopes', ['value' => (string) ($old['scopes'] ?? ''), 'catalog' => $catalog]) ?>
<label class="form-label" for="ttl"><?= Ui::e(Ui::t('Token TTL (seconds)')) ?></label>
<input class="form-control" id="ttl" type="number" name="token_ttl" value="<?= Ui::e($old['token_ttl'] ?? '600') ?>" min="60" required dir="ltr">
<div class="actions row">
<button class="btn btn-primary" type="submit"><?= Ui::e(Ui::t('Create client')) ?></button>
<a class="btn btn-outline-secondary" href="<?= Ui::e(Ui::url('/clients')) ?>"><?= Ui::e(Ui::t('Cancel')) ?></a>
</div>
</form>
</div>
