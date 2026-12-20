<?php
/** @var yii\web\View $this @var array $rows @var string $me */

use backend\components\Ui;

$this->title = Ui::t('Admin users');
$form = static function (string $op, string $user, string $label, string $class, string $confirm = '', string $extra = ''): string {
    return '<form class="inline" method="post" action="' . Ui::e(Ui::url('/admins/' . $op)) . '"'
        . ($confirm !== '' ? ' data-confirm="' . Ui::e($confirm) . '"' : '') . '>' . Ui::csrf()
        . '<input type="hidden" name="username" value="' . Ui::e($user) . '">' . $extra
        . '<button class="' . Ui::e($class) . '" type="submit">' . Ui::e($label) . '</button></form>';
};
?>
<h1><?= Ui::e(Ui::t('Admin users')) ?></h1>
<p class="sub"><?= Ui::e(Ui::t('Dashboard accounts. Admins change things; viewers only read. Password changes, disabling and role changes end the account\'s open sessions.')) ?></p>

<div class="table-responsive">
<table class="table table-hover align-middle grid">
<thead><tr><th><?= Ui::e(Ui::t('Username')) ?></th><th><?= Ui::e(Ui::t('Role')) ?></th><th><?= Ui::e(Ui::t('Status')) ?></th><th><?= Ui::e(Ui::t('Last sign-in (UTC)')) ?></th><th><?= Ui::e(Ui::t('Actions')) ?></th></tr></thead>
<tbody>
<?php foreach ($rows as $r): $u = (string) $r['username']; $self = $u === $me; ?>
<tr>
<td data-label="<?= Ui::e(Ui::t('Username')) ?>"><strong><?= Ui::e($u) ?></strong><?= $self ? ' <span class="muted small">(' . Ui::e(Ui::t('you')) . ')</span>' : '' ?></td>
<td data-label="<?= Ui::e(Ui::t('Role')) ?>"><?= Ui::e(Ui::t($r['role'] === 'admin' ? 'admin' : 'viewer')) ?></td>
<td data-label="<?= Ui::e(Ui::t('Status')) ?>"><?= $r['enabled'] ? '<span class="badge rounded-pill text-bg-success">' . Ui::e(Ui::t('active')) . '</span>' : '<span class="badge rounded-pill text-bg-secondary">' . Ui::e(Ui::t('disabled')) . '</span>' ?>
<?= $r['locked'] ? ' <span class="badge rounded-pill text-bg-danger">' . Ui::e(Ui::t('locked')) . '</span>' : '' ?></td>
<td data-label="<?= Ui::e(Ui::t('Last sign-in (UTC)')) ?>" class="nowrap" dir="ltr"><?= $r['last_login_at'] ? Ui::e(gmdate('Y-m-d H:i', (int) $r['last_login_at'])) : '—' ?></td>
<td data-label="<?= Ui::e(Ui::t('Actions')) ?>">
<?php if ($self): ?>
<span class="muted small"><?= Ui::e(Ui::t('Use ./yii admin/add to change your own password.')) ?></span>
<?php else: ?>
<div class="d-flex flex-wrap align-items-center gap-2">
<?= $form('role', $u, Ui::t('Change role'), 'btn btn-outline-secondary btn-sm', Ui::t('Change the role of {u}? Their open sessions end.', ['u' => $u]),
    '<label class="vh" for="role-' . Ui::e(md5($u)) . '">' . Ui::e(Ui::t('Role')) . '</label><select class="form-select" id="role-' . Ui::e(md5($u)) . '" name="role"><option value="admin"' . ($r['role'] === 'admin' ? ' selected' : '') . '>' . Ui::e(Ui::t('admin')) . '</option><option value="viewer"' . ($r['role'] !== 'admin' ? ' selected' : '') . '>' . Ui::e(Ui::t('viewer')) . '</option></select> ') ?>
<?= $r['enabled']
    ? $form('disable', $u, Ui::t('Disable'), 'btn btn-outline-secondary btn-sm', Ui::t('Disable {u}? They are signed out at once.', ['u' => $u]))
    : $form('enable', $u, Ui::t('Enable'), 'btn btn-outline-secondary btn-sm') ?>
<?= $form('reset-password', $u, Ui::t('Reset password'), 'btn btn-outline-secondary btn-sm', Ui::t('Reset the password of {u}? A new one is generated and shown once.', ['u' => $u])) ?>
<?= $r['locked'] ? $form('unlock', $u, Ui::t('Unlock'), 'btn btn-primary btn-sm') : '' ?>
</div>
<?php endif; ?>
</td>
</tr>
<?php endforeach; ?>
</tbody>
</table>
</div>

<div class="card card-body mb-3 medium">
<h2><?= Ui::e(Ui::t('New account')) ?></h2>
<form method="post" action="<?= Ui::e(Ui::url('/admins')) ?>" autocomplete="off">
<?= Ui::csrf() ?>
<label class="form-label" for="nu"><?= Ui::e(Ui::t('Username')) ?></label>
<input class="form-control" id="nu" type="text" name="username" maxlength="190" required dir="ltr" pattern="[!-~]{1,190}">
<small class="form-text"><?= Ui::e(Ui::t('1–190 printable characters, no spaces.')) ?></small>
<label class="form-label" for="nr"><?= Ui::e(Ui::t('Role')) ?></label>
<select class="form-select" id="nr" name="role"><option value="viewer"><?= Ui::e(Ui::t('viewer')) ?> — <?= Ui::e(Ui::t('read only')) ?></option><option value="admin"><?= Ui::e(Ui::t('admin')) ?> — <?= Ui::e(Ui::t('full access')) ?></option></select>
<fieldset class="plain">
<legend><?= Ui::e(Ui::t('Password')) ?></legend>
<label class="check"><input type="radio" name="mode" value="generate" checked> <?= Ui::e(Ui::t('Generate (shown once)')) ?></label><br>
<label class="check"><input type="radio" name="mode" value="set"> <?= Ui::e(Ui::t('Set it myself (at least 12 characters)')) ?></label>
<input class="form-control" type="password" name="password" minlength="12" maxlength="1024" autocomplete="new-password" aria-label="<?= Ui::e(Ui::t('Password')) ?>">
</fieldset>
<div class="actions"><button class="btn btn-primary" type="submit"><?= Ui::e(Ui::t('Create account')) ?></button></div>
</form>
<p class="muted small"><?= Ui::e(Ui::t('There is no e-mail reset: this dashboard is internal and sends no mail. An admin resets the password here, or an operator with ./yii admin/add.')) ?></p>
</div>
