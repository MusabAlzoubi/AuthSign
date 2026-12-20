<?php
/** @var yii\web\View $this @var array $client @var int $graceHours @var int $maxTtl @var AuthSign\Scope\Catalog\ScopeCatalog $catalog */

use AuthSign\Scope\Scope;
use backend\components\Ui;

$id = (string) $client['id'];
$u = '/clients/' . rawurlencode($id);
$this->title = $id;
$canWrite = $this->context->canWrite();
$post = static function (string $path, string $label, string $class = 'btn btn-primary', string $confirm = '', string $extra = '') use ($canWrite): string {
    if (!$canWrite) {
        return '';
    }
    return '<form class="inline" method="post" action="' . Ui::e(Ui::url($path)) . '"'
        . ($confirm !== '' ? ' data-confirm="' . Ui::e($confirm) . '"' : '') . '>' . Ui::csrf() . $extra
        . '<button class="' . Ui::e($class) . '" type="submit">' . Ui::e($label) . '</button></form>';
};
?>
<div class="d-flex flex-wrap justify-content-between align-items-start gap-2">
<div><h1><code><?= Ui::e($id) ?></code></h1><p class="sub"><?= Ui::e($client['name']) ?><?= $client['owner'] ? ' · ' . Ui::e($client['owner']) : '' ?></p></div>
<div><?= $this->render('_status', ['c' => $client]) ?></div>
</div>

<div class="card card-body mb-3">
<h2><?= Ui::e(Ui::t('Settings')) ?></h2>
<?php if ($canWrite): ?>
<form method="post" action="<?= Ui::e(Ui::url($u)) ?>">
<?= Ui::csrf() ?>
<label class="form-label" for="name"><?= Ui::e(Ui::t('Name')) ?></label>
<input class="form-control" id="name" type="text" name="name" value="<?= Ui::e($client['name']) ?>" required>
<label class="form-label" for="owner"><?= Ui::e(Ui::t('Owner')) ?></label>
<input class="form-control" id="owner" type="text" name="owner" value="<?= Ui::e($client['owner'] ?? '') ?>">
<?= $this->render('_scopes', ['value' => implode(' ', $client['scopes']), 'catalog' => $catalog]) ?>
<label class="form-label" for="ttl"><?= Ui::e(Ui::t('Token TTL (seconds)')) ?></label>
<input class="form-control" id="ttl" type="number" name="token_ttl" value="<?= (int) $client['token_ttl'] ?>" min="60" max="<?= (int) $maxTtl ?>" required dir="ltr">
<div class="actions"><button class="btn btn-primary" type="submit"><?= Ui::e(Ui::t('Save changes')) ?></button></div>
</form>
<?php else: ?>
<dl class="kv">
<dt><?= Ui::e(Ui::t('Allowed scopes')) ?></dt><dd dir="ltr"><?php foreach ($client['scopes'] as $s): ?><code><?= Ui::e($s) ?></code> <?php endforeach; ?></dd>
<dt><?= Ui::e(Ui::t('Token TTL (seconds)')) ?></dt><dd><?= (int) $client['token_ttl'] ?></dd>
</dl>
<?php endif; ?>
</div>

<?php if (!$catalog->isEmpty()):
    $granted = Scope::fromArray($client['scopes']);
    $cov = $catalog->coverage($granted);
?>
<div class="card card-body mb-3" id="reach">
<h2><?= Ui::e(Ui::t('What this client can reach')) ?></h2>
<p class="muted small"><?= Ui::e(Ui::t('Endpoints of the scope catalog covered by the saved scopes ({n} endpoints in {m} modules).', ['n' => $cov['endpoints'], 'm' => count($cov['modules'])])) ?></p>
<?php if ($cov['unknown'] !== []): ?>
<p class="sc-warn"><?= Ui::e(Ui::t('Scopes not in the catalog (kept as they are):')) ?> <span dir="ltr"><?php foreach ($cov['unknown'] as $s): ?><code class="chip warn"><?= Ui::e($s) ?></code> <?php endforeach; ?></span></p>
<?php endif; ?>
<?php if ($cov['endpoints'] === 0): ?>
<p class="muted"><?= Ui::e(Ui::t('None of the catalog\'s endpoints.')) ?></p>
<?php else: ?>
<?= $this->render('//scopes/_catalog', ['catalog' => $catalog, 'mode' => 'reach', 'granted' => $granted, 'prefix' => 'rc']) ?>
<?php endif; ?>
</div>
<?php endif; ?>

<div class="card card-body mb-3">
<div class="d-flex flex-wrap justify-content-between align-items-start gap-2">
<h2><?= Ui::e(Ui::t('Secrets')) ?></h2>
<?= $post($u . '/rotate-secret', Ui::t('Rotate (add new)'), 'btn btn-primary btn-sm', Ui::t('Issue a new secret? Older secrets will stop working in {n} hour(s).', ['n' => $graceHours])) ?>
</div>
<p class="muted small"><?= Ui::e(Ui::t('Only the SHA-256 is stored. Rotating gives older secrets an expiry ({n} h) so callers can switch over.', ['n' => $graceHours])) ?></p>
<?php $secrets = $client['secrets'] ?? []; if ($secrets === []): ?>
<p class="muted"><?= Ui::e(Ui::t('No active secrets — rotate to add one.')) ?></p>
<?php else: ?>
<div class="table-responsive">
<table class="table table-hover align-middle">
<thead><tr><th><?= Ui::e(Ui::t('Id')) ?></th><th><?= Ui::e(Ui::t('Label')) ?></th><th><?= Ui::e(Ui::t('Created (UTC)')) ?></th><th><?= Ui::e(Ui::t('Expires (UTC)')) ?></th><th></th></tr></thead>
<tbody>
<?php foreach ($secrets as $s): ?>
<tr>
<td><code><?= Ui::e($s['id']) ?></code></td>
<td><?= Ui::e($s['label'] ?? '—') ?></td>
<td class="muted" dir="ltr"><?= $s['created_at'] ? gmdate('Y-m-d H:i', (int) $s['created_at']) : '—' ?></td>
<td class="muted" dir="ltr"><?= $s['expires_at'] !== null ? gmdate('Y-m-d H:i', (int) $s['expires_at']) : '—' ?></td>
<td><?= $post($u . '/secrets/' . rawurlencode((string) $s['id']) . '/delete', Ui::t('Delete'), 'btn btn-outline-secondary btn-sm', Ui::t('Delete this secret? Any client still using it will stop working.')) ?></td>
</tr>
<?php endforeach; ?>
</tbody>
</table>
</div>
<?php endif; ?>
</div>

<?php if ($canWrite): ?>
<div class="card card-body mb-3">
<h2><?= Ui::e(Ui::t('Access')) ?></h2>
<div class="d-flex flex-wrap align-items-center gap-2">
<?php if ($client['enabled']): ?>
<?= $post($u . '/disable', Ui::t('Disable client'), 'btn btn-outline-secondary', Ui::t('Disable this client? All its tokens are revoked.')) ?>
<?php else: ?>
<?= $post($u . '/enable', Ui::t('Enable client')) ?>
<?php endif; ?>
<?= $post($u . '/revoke', Ui::t('Revoke all tokens'), 'btn btn-danger', Ui::t('Revoke all tokens issued so far? Takes effect within the guard poll interval (~60s).')) ?>
<?php if ($client['revoked_before'] !== null): ?>
<?= $post($u . '/clear-revocation', Ui::t('Clear revocation'), 'btn btn-outline-secondary') ?>
<span class="muted small" dir="ltr"><?= Ui::e(Ui::t('revoked before {t} UTC', ['t' => gmdate('Y-m-d H:i', (int) $client['revoked_before'])])) ?></span>
<?php endif; ?>
</div>
</div>

<div class="card card-body mb-3 border-danger danger-zone">
<h2><?= Ui::e(Ui::t('Delete')) ?></h2>
<p class="muted"><?= Ui::e(Ui::t('Allowed only once the client is disabled and its tokens have expired. Removes the client and all its secrets permanently.')) ?></p>
<?= $post($u . '/delete', Ui::t('Delete client'), 'btn btn-danger', Ui::t('Delete client {id} and all its secrets? This cannot be undone.', ['id' => $id])) ?>
</div>
<?php elseif ($client['revoked_before'] !== null): ?>
<p class="muted small" dir="ltr"><?= Ui::e(Ui::t('revoked before {t} UTC', ['t' => gmdate('Y-m-d H:i', (int) $client['revoked_before'])])) ?></p>
<?php endif; ?>

<p class="d-flex flex-wrap align-items-center gap-2"><a href="<?= Ui::e(Ui::url('/clients')) ?>"><?= Ui::e(Ui::t('Back to clients')) ?></a> · <a href="<?= Ui::e(Ui::url('/tokens?client=' . rawurlencode($id))) ?>"><?= Ui::e(Ui::t('Tokens of this client')) ?></a> · <a href="<?= Ui::e(Ui::url('/failures?client=' . rawurlencode($id))) ?>"><?= Ui::e(Ui::t('Failures of this client')) ?></a> · <a href="<?= Ui::e(Ui::url('/denials?client=' . rawurlencode($id))) ?>"><?= Ui::e(Ui::t('API requests denied for this client')) ?></a></p>
