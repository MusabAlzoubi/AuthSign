<?php
/** @var yii\web\View $this @var array $keys @var string|null $signingKid */

use backend\components\Ui;

$this->title = Ui::t('Signing keys');
$canWrite = $this->context->canWrite();
?>
<div class="page-head">
<div><h1><?= Ui::e(Ui::t('Signing keys')) ?></h1><p class="sub"><?= Ui::e(Ui::t('ES256 (P-256). Published in the JWKS while active or next, and while retired for one max token lifetime.')) ?></p></div>
<?php if ($canWrite): ?>
<div class="page-actions"><form class="inline" method="post" action="<?= Ui::e(Ui::url('/keys/generate')) ?>"><?= Ui::csrf() ?><button class="btn" type="submit"><?= Ui::icon('plus') ?><?= Ui::e(Ui::t('Generate next key')) ?></button></form></div>
<?php endif; ?>
</div>
<?php
$byStatus = ['next' => 0, 'active' => 0, 'retired' => 0];
foreach ($keys as $k) {
    $byStatus[(string) $k['status']] = ($byStatus[(string) $k['status']] ?? 0) + 1;
}
/* The rotation as a flow: each step names the action, what it does, and the key state it leads to (with today's count). */
$steps = [
    ['plus', Ui::t('Generate'), Ui::t('Generate a key: its private PEM is shown once.'), 'next', 'next', ''],
    ['rocket', Ui::t('Deploy'), Ui::t('Put it in AUTH_SIGNING_KEY / AUTH_SIGNING_KID on every api node and redeploy.'), '', '', $byStatus['next'] > 0 ? Ui::t('A next key is waiting to be deployed and activated.') : ''],
    ['check', Ui::t('Activate'), Ui::t('Activate it: the old active key becomes retired and stays published until its tokens expire.'), 'active', 'on', ''],
    ['trash', Ui::t('Clean up'), Ui::t('Delete the retired key after its grace window. Tick "compromised" to unpublish a key immediately.'), 'retired', 'off', $byStatus['retired'] > 0 ? Ui::t('Retired keys can be deleted once their grace window ends.') : ''],
];
?>
<section class="card flow-card" aria-labelledby="flow-h">
<div class="card-h"><h2 id="flow-h"><?= Ui::e(Ui::t('Key rotation')) ?></h2><span class="muted small"><?= Ui::e(Ui::t('Four steps, in order')) ?></span></div>
<ol class="flow">
<?php foreach ($steps as $i => [$icon, $title, $text, $state, $pill, $todo]): ?>
<li class="flow-step<?= $i === 3 ? ' caution' : '' ?><?= $todo !== '' ? ' todo' : '' ?>">
<span class="flow-node"><span class="flow-n"><?= $i + 1 ?></span><?= Ui::icon($icon) ?></span>
<span class="flow-body">
<b class="flow-t"><?= Ui::e($title) ?></b>
<span class="flow-d"><?= Ui::e($text) ?></span>
<?php if ($state !== ''): ?><span class="flow-s"><?= Ui::e(Ui::t('Key state:')) ?> <span class="pill <?= $pill ?>"><?= Ui::e(Ui::t($state)) ?></span> <span class="muted small"><?= Ui::e(Ui::t('{n} now', ['n' => $byStatus[$state]])) ?></span></span><?php endif; ?>
<?php if ($todo !== ''): ?><span class="flow-todo"><?= Ui::icon('alert') ?><span><?= Ui::e($todo) ?></span></span><?php endif; ?>
</span>
</li>
<?php endforeach; ?>
</ol>
</section>
<?php if ($signingKid !== null): ?>
<p class="muted small"><?= Ui::e(Ui::t('Issuer signing key (AUTH_SIGNING_KID):')) ?> <code><?= Ui::e($signingKid) ?></code> — <?= Ui::e(Ui::t('it cannot be retired or deleted here.')) ?></p>
<?php endif; ?>

<?php if ($keys === []): ?>
<div class="card muted"><?= Ui::e(Ui::t('No keys recorded yet. The issuer publishes its configured signing key until the first key is recorded here.')) ?></div>
<?php else: ?>
<div class="scroll">
<table class="grid">
<thead><tr><th>kid</th><th><?= Ui::e(Ui::t('Status')) ?></th><th><?= Ui::e(Ui::t('Created (UTC)')) ?></th><th><?= Ui::e(Ui::t('Retired (UTC)')) ?></th><?php if ($canWrite): ?><th><?= Ui::e(Ui::t('Actions')) ?></th><?php endif; ?></tr></thead>
<tbody>
<?php foreach ($keys as $k): $kid = (string) $k['kid']; $ku = '/keys/' . rawurlencode($kid); $st = (string) $k['status']; ?>
<tr>
<td data-label="kid"><code><?= Ui::e($kid) ?></code></td>
<td data-label="<?= Ui::e(Ui::t('Status')) ?>"><span class="pill <?= $st === 'active' ? 'on' : ($st === 'retired' ? 'off' : 'next') ?>"><?= Ui::e(Ui::t($st)) ?></span></td>
<td data-label="<?= Ui::e(Ui::t('Created (UTC)')) ?>" class="muted" dir="ltr"><?= $k['created_at'] ? gmdate('Y-m-d H:i', (int) $k['created_at']) : '—' ?></td>
<td data-label="<?= Ui::e(Ui::t('Retired (UTC)')) ?>" class="muted" dir="ltr"><?= !empty($k['retired_at']) ? gmdate('Y-m-d H:i', (int) $k['retired_at']) : '—' ?></td>
<?php if ($canWrite): ?>
<td data-label="<?= Ui::e(Ui::t('Actions')) ?>"><div class="row">
<?php if ($st !== 'active'): ?><form class="inline" method="post" action="<?= Ui::e(Ui::url($ku . '/activate')) ?>" data-confirm="<?= Ui::e(Ui::t('Activate key {kid}? Only the issuer\'s AUTH_SIGNING_KID can be activated.', ['kid' => $kid])) ?>"><?= Ui::csrf() ?><button class="btn sm" type="submit"><?= Ui::e(Ui::t('Activate')) ?></button></form><?php endif; ?>
<?php if ($st !== 'retired'): ?><form class="inline" method="post" action="<?= Ui::e(Ui::url($ku . '/retire')) ?>"><?= Ui::csrf() ?><button class="btn ghost sm" type="submit"><?= Ui::e(Ui::t('Retire')) ?></button></form><?php endif; ?>
<form class="inline" method="post" action="<?= Ui::e(Ui::url($ku . '/delete')) ?>" data-confirm="<?= Ui::e(Ui::t('Remove key {kid}? Tokens signed by it stop verifying once it is gone from the JWKS.', ['kid' => $kid])) ?>"><?= Ui::csrf() ?><label class="check muted"><input type="checkbox" name="compromised" value="1"> <?= Ui::e(Ui::t('compromised')) ?></label> <button class="btn ghost sm" type="submit"><?= Ui::e(Ui::t('Delete')) ?></button></form>
</div></td>
<?php endif; ?>
</tr>
<?php endforeach; ?>
</tbody>
</table>
</div>
<?php endif; ?>
