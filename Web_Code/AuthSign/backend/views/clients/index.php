<?php
/** @var yii\web\View $this @var array $clients */

use backend\components\Ui;

$this->title = Ui::t('Clients');
$canWrite = $this->context->canWrite();
?>
<div class="d-flex flex-wrap justify-content-between align-items-start gap-2">
<div><h1><?= Ui::e(Ui::t('Clients')) ?></h1><p class="sub"><?= Ui::e(Ui::t('Registered applications: {n}', ['n' => count($clients)])) ?></p></div>
<?php if ($canWrite): ?><a class="btn btn-primary" href="<?= Ui::e(Ui::url('/clients/new')) ?>">+ <?= Ui::e(Ui::t('New client')) ?></a><?php endif; ?>
</div>

<?php if ($clients === []): ?>
<div class="card card-body mb-3 text-body-secondary"><?= Ui::e(Ui::t('No clients yet. Create one to issue it a secret.')) ?></div>
<?php else: ?>
<div class="table-responsive">
<table class="table table-hover align-middle">
<thead><tr><th><?= Ui::e(Ui::t('Client')) ?></th><th><?= Ui::e(Ui::t('Scopes')) ?></th><th><?= Ui::e(Ui::t('TTL')) ?></th><th><?= Ui::e(Ui::t('Secrets')) ?></th><th><?= Ui::e(Ui::t('Status')) ?></th></tr></thead>
<tbody>
<?php foreach ($clients as $c): ?>
<tr>
<td><a href="<?= Ui::e(Ui::url('/clients/' . rawurlencode($c['id']))) ?>"><code><?= Ui::e($c['id']) ?></code></a><br><span class="muted"><?= Ui::e($c['name']) ?></span></td>
<td dir="ltr"><?php foreach ($c['scopes'] as $s): ?><code><?= Ui::e($s) ?></code> <?php endforeach; ?></td>
<td><?= (int) $c['token_ttl'] ?>s</td>
<td><?= (int) $c['secret_count'] ?></td>
<td><?= $this->render('_status', ['c' => $c]) ?></td>
</tr>
<?php endforeach; ?>
</tbody>
</table>
</div>
<?php endif; ?>
