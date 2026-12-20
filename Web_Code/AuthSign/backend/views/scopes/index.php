<?php
/** @var yii\web\View $this @var AuthSign\Scope\Catalog\ScopeCatalog $catalog */

use backend\components\Ui;

$this->title = Ui::t('Scope catalog');
$canWrite = $this->context->canWrite();
?>
<div class="d-flex flex-wrap justify-content-between align-items-start gap-2">
<div>
<h1><?= Ui::e(Ui::t('Scope catalog')) ?></h1>
<p class="sub"><?= Ui::e(Ui::t('Modules and endpoints of the API, and the scope each endpoint needs. A module:write scope also grants module:read.')) ?></p>
</div>
<div class="d-flex flex-wrap align-items-center gap-2">
<a class="btn btn-outline-secondary" href="<?= Ui::e(Ui::url('/scopes/overrides')) ?>"><?= Ui::e(Ui::t('Route overrides')) ?></a>
<?php if ($canWrite): ?>
<a class="btn btn-primary" href="<?= Ui::e(Ui::url('/scopes/import')) ?>"><?= Ui::e(Ui::t('Import')) ?></a>
<?php endif; ?>
</div>
</div>
<?php if ($catalog->isEmpty()): ?>
<div class="card card-body mb-3">
<p><?= Ui::e(Ui::t('The scope catalog is empty.')) ?></p>
<p class="muted small"><?= Ui::e(Ui::t('An admin imports it from the API\'s OpenAPI file (swagger.json) on the Import page, or with ./yii scope-catalog/import.')) ?></p>
</div>
<?php else: ?>
<p class="muted small sc-meta"><?= Ui::e(Ui::t('{m} modules, {n} endpoints.', ['m' => count($catalog->modules()), 'n' => $catalog->endpointCount()])) ?> · <?= Ui::e(Ui::t('Source:')) ?> <code dir="ltr"><?= Ui::e($catalog->source()) ?></code> · <?= Ui::e(Ui::t('Imported:')) ?> <span dir="ltr"><?= Ui::e(gmdate('Y-m-d H:i', (int) $catalog->importedAt())) ?> UTC</span></p>
<?php $suspects = 0; foreach ($catalog->modules() as $m) { foreach ($m['endpoints'] as $e) { $suspects += !empty($e['suspect']) ? 1 : 0; } } ?>
<?php if ($suspects > 0): ?>
<p class="sc-warn small"><?= Ui::e(Ui::t('{n} GET endpoint(s) look like they change data but need only :read.', ['n' => $suspects])) ?> <a href="<?= Ui::e(Ui::url('/scopes/overrides')) ?>"><?= Ui::e(Ui::t('Review route overrides')) ?></a></p>
<?php endif; ?>
<?= $this->render('_catalog', ['catalog' => $catalog, 'mode' => 'browse', 'granted' => null, 'prefix' => 'cat']) ?>
<?php endif; ?>
