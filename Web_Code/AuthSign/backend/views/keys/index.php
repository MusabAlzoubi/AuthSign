<?php
/** @var yii\web\View $this @var array $keys @var string|null $signingKid */

use backend\components\Ui;

$this->title = Ui::t('Signing keys');
$canWrite = $this->context->canWrite();
?>
<div class="d-flex flex-wrap justify-content-between align-items-start gap-2">
<div><h1><?= Ui::e(Ui::t('Signing keys')) ?></h1><p class="sub"><?= Ui::e(Ui::t('ES256 (P-256). Published in the JWKS while active or next, and while retired for one max token lifetime.')) ?></p></div>
<?php if ($canWrite): ?>
<form class="inline" method="post" action="<?= Ui::e(Ui::url('/keys/generate')) ?>"><?= Ui::csrf() ?><button class="btn btn-primary" type="submit">+ <?= Ui::e(Ui::t('Generate next key')) ?></button></form>
<?php endif; ?>
</div>
<ol class="steps">
<li><?= Ui::e(Ui::t('Generate a key: its private PEM is shown once.')) ?></li>
<li><?= Ui::e(Ui::t('Put it in AUTH_SIGNING_KEY / AUTH_SIGNING_KID on every api node and redeploy.')) ?></li>
<li><?= Ui::e(Ui::t('Activate it: the old active key becomes retired and stays published until its tokens expire.')) ?></li>
<li><?= Ui::e(Ui::t('Delete the retired key after its grace window. Tick "compromised" to unpublish a key immediately.')) ?></li>
</ol>
<?php if ($signingKid !== null): ?>
<p class="muted small"><?= Ui::e(Ui::t('Issuer signing key (AUTH_SIGNING_KID):')) ?> <code><?= Ui::e($signingKid) ?></code> — <?= Ui::e(Ui::t('it cannot be retired or deleted here.')) ?></p>
<?php endif; ?>

<?php if ($keys === []): ?>
<div class="card card-body mb-3 text-body-secondary"><?= Ui::e(Ui::t('No keys recorded yet. The issuer publishes its configured signing key until the first key is recorded here.')) ?></div>
<?php else: ?>
<div class="table-responsive">
<table class="table table-hover align-middle">
<thead><tr><th>kid</th><th><?= Ui::e(Ui::t('Status')) ?></th><th><?= Ui::e(Ui::t('Created (UTC)')) ?></th><th><?= Ui::e(Ui::t('Retired (UTC)')) ?></th><?php if ($canWrite): ?><th><?= Ui::e(Ui::t('Actions')) ?></th><?php endif; ?></tr></thead>
<tbody>
<?php foreach ($keys as $k): $kid = (string) $k['kid']; $ku = '/keys/' . rawurlencode($kid); $st = (string) $k['status']; ?>
<tr>
<td><code><?= Ui::e($kid) ?></code></td>
<td><span class="badge rounded-pill <?= $st === 'active' ? 'text-bg-success' : ($st === 'retired' ? 'text-bg-secondary' : 'text-bg-info') ?>"><?= Ui::e(Ui::t($st)) ?></span></td>
<td class="muted" dir="ltr"><?= $k['created_at'] ? gmdate('Y-m-d H:i', (int) $k['created_at']) : '—' ?></td>
<td class="muted" dir="ltr"><?= !empty($k['retired_at']) ? gmdate('Y-m-d H:i', (int) $k['retired_at']) : '—' ?></td>
<?php if ($canWrite): ?>
<td><div class="d-flex flex-wrap align-items-center gap-2">
<?php if ($st !== 'active'): ?><form class="inline" method="post" action="<?= Ui::e(Ui::url($ku . '/activate')) ?>" data-confirm="<?= Ui::e(Ui::t('Activate key {kid}? Only the issuer\'s AUTH_SIGNING_KID can be activated.', ['kid' => $kid])) ?>"><?= Ui::csrf() ?><button class="btn btn-primary btn-sm" type="submit"><?= Ui::e(Ui::t('Activate')) ?></button></form><?php endif; ?>
<?php if ($st !== 'retired'): ?><form class="inline" method="post" action="<?= Ui::e(Ui::url($ku . '/retire')) ?>"><?= Ui::csrf() ?><button class="btn btn-outline-secondary btn-sm" type="submit"><?= Ui::e(Ui::t('Retire')) ?></button></form><?php endif; ?>
<form class="inline" method="post" action="<?= Ui::e(Ui::url($ku . '/delete')) ?>" data-confirm="<?= Ui::e(Ui::t('Remove key {kid}? Tokens signed by it stop verifying once it is gone from the JWKS.', ['kid' => $kid])) ?>"><?= Ui::csrf() ?><label class="check muted"><input type="checkbox" name="compromised" value="1"> <?= Ui::e(Ui::t('compromised')) ?></label> <button class="btn btn-outline-secondary btn-sm" type="submit"><?= Ui::e(Ui::t('Delete')) ?></button></form>
</div></td>
<?php endif; ?>
</tr>
<?php endforeach; ?>
</tbody>
</table>
</div>
<?php endif; ?>
