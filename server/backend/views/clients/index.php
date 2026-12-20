<?php
/** @var yii\web\View $this @var array $clients */

use backend\components\Ui;

$this->title = Ui::t('Clients');
$canWrite = $this->context->canWrite();
?>
<div class="row between">
<div><h1><?= Ui::e(Ui::t('Clients')) ?></h1><p class="sub"><?= Ui::e(Ui::t('Registered applications: {n}', ['n' => count($clients)])) ?></p></div>
<?php if ($canWrite): ?><a class="btn" href="<?= Ui::e(Ui::url('/clients/new')) ?>"><?= Ui::icon('plus') ?><?= Ui::e(Ui::t('New client')) ?></a><?php endif; ?>
</div>

<?php if ($clients === []): ?>
<div class="card muted"><?= Ui::e(Ui::t('No clients yet. Create one to issue it a secret.')) ?></div>
<?php else: ?>
<div class="scroll">
<table class="grid">
<thead><tr><th><?= Ui::e(Ui::t('Client')) ?></th><th><?= Ui::e(Ui::t('Scopes')) ?></th><th><?= Ui::e(Ui::t('TTL')) ?></th><th><?= Ui::e(Ui::t('Secrets')) ?></th><th><?= Ui::e(Ui::t('Status')) ?></th></tr></thead>
<tbody>
<?php foreach ($clients as $c): ?>
<tr>
<td data-label="<?= Ui::e(Ui::t('Client')) ?>"><span class="cell-2"><a href="<?= Ui::e(Ui::url('/clients/' . rawurlencode($c['id']))) ?>"><code><?= Ui::e($c['id']) ?></code></a><span class="muted small"><?= Ui::e($c['name']) ?></span></span></td>
<td data-label="<?= Ui::e(Ui::t('Scopes')) ?>" class="scopes" dir="ltr"><?php foreach ($c['scopes'] as $s): ?><code><?= Ui::e($s) ?></code> <?php endforeach; ?></td>
<td data-label="<?= Ui::e(Ui::t('TTL')) ?>" class="nowrap"><?= (int) $c['token_ttl'] ?>s</td>
<td data-label="<?= Ui::e(Ui::t('Secrets')) ?>"><?= (int) $c['secret_count'] ?></td>
<td data-label="<?= Ui::e(Ui::t('Status')) ?>"><?= $this->render('_status', ['c' => $c]) ?></td>
</tr>
<?php endforeach; ?>
</tbody>
</table>
</div>
<?php endif; ?>
