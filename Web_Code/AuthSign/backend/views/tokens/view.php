<?php
/** @var yii\web\View $this @var array $t @var int $now */

use backend\components\Ui;

$this->title = Ui::t('Token');
$isAdmin = $this->context->canWrite();
$live = $t['revoked_at'] === null && $t['expires_at'] >= $now;
?>
<p><a href="<?= Ui::e(Ui::url('/tokens')) ?>">← <?= Ui::e(Ui::t('All tokens')) ?></a></p>
<div class="d-flex flex-wrap justify-content-between align-items-start gap-2">
<div><h1><?= Ui::e(Ui::t('Token')) ?> <code><?= Ui::e($t['jti']) ?></code></h1></div>
<div><?= $this->render('_status', ['t' => $t, 'now' => $now]) ?></div>
</div>
<div class="card card-body mb-3">
<dl class="kv">
<dt><?= Ui::e(Ui::t('Client')) ?></dt><dd><a href="<?= Ui::e(Ui::url('/clients/' . rawurlencode($t['client_id']))) ?>"><code><?= Ui::e($t['client_id']) ?></code></a></dd>
<dt><?= Ui::e(Ui::t('Scopes')) ?></dt><dd dir="ltr"><?php foreach (preg_split('/\s+/', trim($t['scope'])) ?: [] as $s): ?><code><?= Ui::e($s) ?></code> <?php endforeach; ?></dd>
<dt><?= Ui::e(Ui::t('Issued (UTC)')) ?></dt><dd dir="ltr"><?= Ui::e(gmdate('Y-m-d H:i:s', $t['issued_at'])) ?></dd>
<dt><?= Ui::e(Ui::t('Expires (UTC)')) ?></dt><dd dir="ltr"><?= Ui::e(gmdate('Y-m-d H:i:s', $t['expires_at'])) ?></dd>
<dt>IP</dt><dd dir="ltr"><?= Ui::e($t['ip'] ?? '—') ?></dd>
<?php if ($t['revoked_at'] !== null): ?>
<dt><?= Ui::e(Ui::t('Revoked (UTC)')) ?></dt><dd dir="ltr"><?= Ui::e(gmdate('Y-m-d H:i:s', $t['revoked_at'])) ?></dd>
<dt><?= Ui::e(Ui::t('Revoked by')) ?></dt><dd><?= Ui::e($t['revoked_by'] ?? '—') ?></dd>
<dt><?= Ui::e(Ui::t('Reason')) ?></dt><dd><?= Ui::e($t['revoke_reason'] ?? '—') ?></dd>
<?php endif; ?>
</dl>
</div>
<?php if ($isAdmin && $live): ?>
<div class="card card-body mb-3 border-danger danger-zone medium" id="revoke">
<h2><?= Ui::e(Ui::t('Revoke this token')) ?></h2>
<p class="muted small"><?= Ui::e(Ui::t('Only this token stops working: guards deny it within their poll interval (at most 60 s), introspection at once. Other tokens of the client keep working; to stop them all, use "Revoke all tokens" on the client page.')) ?></p>
<form method="post" action="<?= Ui::e(Ui::url('/tokens/' . rawurlencode($t['jti']) . '/revoke')) ?>" data-confirm="<?= Ui::e(Ui::t('Revoke this token now?')) ?>">
<?= Ui::csrf() ?>
<label class="form-label" for="reason"><?= Ui::e(Ui::t('Reason (required, recorded in the audit log)')) ?></label>
<input class="form-control" id="reason" type="text" name="reason" maxlength="190" required>
<div class="actions"><button class="btn btn-danger" type="submit"><?= Ui::e(Ui::t('Revoke token')) ?></button></div>
</form>
</div>
<?php endif; ?>
