<?php
/**
 * @var yii\web\View $this
 * @var array $f filters
 * @var array|null $result
 * @var int $now
 * @var string[] $clients
 * @var int $cap
 */

use backend\components\Ui;

$this->title = Ui::t('Tokens');
$isAdmin = $this->context->canWrite();
$base = [
    'client' => $f['client'], 'status' => $f['status'], 'scope' => $f['scope'], 'jti' => $f['jti'],
    'from' => gmdate('Y-m-d', $f['from']), 'to' => gmdate('Y-m-d', $f['to'] - 1), 'per' => $f['per'] === 50 ? '' : $f['per'], 'sort' => $f['sort'], 'dir' => $f['dir'],
];
$q = static function (array $over) use ($base): string {
    $all = array_filter(array_merge($base, $over), static function ($v) { return $v !== '' && $v !== null; });

    return Ui::url('/tokens?' . http_build_query($all));
};
$sortLink = static function (string $col, string $label) use ($f, $q): string {
    $on = $f['sort'] === $col;
    $dir = $on && $f['dir'] === 'desc' ? 'asc' : 'desc';
    $arrow = $on ? ($f['dir'] === 'desc' ? ' ▾' : ' ▴') : '';

    return '<a class="sort" href="' . Ui::e($q(['sort' => $col, 'dir' => $dir, 'page' => null])) . '"'
        . ($on ? ' aria-sort="' . ($f['dir'] === 'desc' ? 'descending' : 'ascending') . '"' : '') . '>' . Ui::e($label) . $arrow . '</a>';
};
?>
<div class="d-flex flex-wrap justify-content-between align-items-start gap-2">
<div><h1><?= Ui::e(Ui::t('Tokens')) ?></h1><p class="sub"><?= Ui::e(Ui::t('Every issued access token, by its id (jti). The token itself is never stored.')) ?></p></div>
<?php if ($isAdmin && $result !== null): ?><a class="btn btn-outline-secondary" href="<?= Ui::e(str_replace('/tokens?', '/tokens/export?', $q(['page' => null]))) ?>"><?= Ui::e(Ui::t('Export CSV')) ?></a><?php endif; ?>
</div>

<form class="card card-body mb-3 filters" method="get" action="<?= Ui::e(Ui::url('/tokens')) ?>" role="search">
<?php if ($f['per'] !== 50): ?><input type="hidden" name="per" value="<?= (int) $f['per'] ?>"><?php endif; ?>
<div class="fgrid">
<div><label class="form-label" for="f-client"><?= Ui::e(Ui::t('Client')) ?></label>
<select class="form-select" id="f-client" name="client"><option value=""><?= Ui::e(Ui::t('All clients')) ?></option>
<?php foreach ($clients as $cid): ?><option value="<?= Ui::e($cid) ?>"<?= $cid === $f['client'] ? ' selected' : '' ?>><?= Ui::e($cid) ?></option><?php endforeach; ?>
<?php if ($f['client'] !== '' && !in_array($f['client'], $clients, true)): ?><option value="<?= Ui::e($f['client']) ?>" selected><?= Ui::e($f['client']) ?></option><?php endif; ?>
</select></div>
<div><label class="form-label" for="f-status"><?= Ui::e(Ui::t('Status')) ?></label>
<select class="form-select" id="f-status" name="status">
<option value=""><?= Ui::e(Ui::t('Any')) ?></option>
<?php foreach (['active', 'expired', 'revoked'] as $s): ?><option value="<?= $s ?>"<?= $f['status'] === $s ? ' selected' : '' ?>><?= Ui::e(Ui::t($s)) ?></option><?php endforeach; ?>
</select></div>
<div><label class="form-label" for="f-from"><?= Ui::e(Ui::t('Issued from')) ?></label><input class="form-control" id="f-from" type="date" name="from" value="<?= Ui::e($base['from']) ?>" dir="ltr"></div>
<div><label class="form-label" for="f-to"><?= Ui::e(Ui::t('to')) ?></label><input class="form-control" id="f-to" type="date" name="to" value="<?= Ui::e($base['to']) ?>" dir="ltr"></div>
<div><label class="form-label" for="f-scope"><?= Ui::e(Ui::t('Scope contains')) ?></label><input class="form-control" id="f-scope" type="text" name="scope" value="<?= Ui::e($f['scope']) ?>" dir="ltr" placeholder="adt:read"></div>
<div><label class="form-label" for="f-jti"><?= Ui::e(Ui::t('Token id (jti) starts with')) ?></label><input class="form-control" id="f-jti" type="text" name="jti" value="<?= Ui::e($f['jti']) ?>" dir="ltr"></div>
</div>
<input type="hidden" name="sort" value="<?= Ui::e($f['sort']) ?>"><input type="hidden" name="dir" value="<?= Ui::e($f['dir']) ?>">
<div class="d-flex flex-wrap align-items-center gap-2 actions"><button class="btn btn-primary btn-sm" type="submit"><?= Ui::e(Ui::t('Filter')) ?></button><a class="btn btn-outline-secondary btn-sm" href="<?= Ui::e(Ui::url('/tokens')) ?>"><?= Ui::e(Ui::t('Reset')) ?></a>
<span class="muted small"><?= Ui::e(Ui::t('At most {n} days at a time.', ['n' => \common\components\Insights::MAX_RANGE_DAYS])) ?></span></div>
</form>

<?php if ($result === null): ?>
<div class="card card-body mb-3 sc-warn"><?= Ui::e(Ui::t('Token and failure statistics need the database store and migration 007 (./yii migrate).')) ?></div>
<?php elseif ($result['rows'] === []): ?>
<div class="card card-body mb-3 text-body-secondary"><?= Ui::e(Ui::t('No tokens match these filters.')) ?></div>
<?php else: ?>
<p class="muted small"><?= Ui::e(Ui::t('{n} token(s) match.', ['n' => number_format($result['total']) . ($result['capped'] ? '+' : '')])) ?>
 <?= Ui::e(Ui::t('Single-token revocations still listed for the guards: limit {cap}.', ['cap' => $cap])) ?></p>
<div class="table-responsive">
<table class="table table-hover align-middle grid">
<thead><tr>
<th><?= Ui::e(Ui::t('Token id (jti)')) ?></th>
<th><?= $sortLink('client_id', Ui::t('Client')) ?></th>
<th><?= Ui::e(Ui::t('Scopes')) ?></th>
<th><?= $sortLink('issued_at', Ui::t('Issued (UTC)')) ?></th>
<th><?= $sortLink('expires_at', Ui::t('Expires (UTC)')) ?></th>
<th>IP</th>
<th><?= Ui::e(Ui::t('Status')) ?></th>
</tr></thead>
<tbody>
<?php foreach ($result['rows'] as $t): ?>
<tr>
<td data-label="<?= Ui::e(Ui::t('Token id (jti)')) ?>"><a href="<?= Ui::e(Ui::url('/tokens/' . rawurlencode($t['jti']))) ?>"><code><?= Ui::e($t['jti']) ?></code></a></td>
<td data-label="<?= Ui::e(Ui::t('Client')) ?>"><a href="<?= Ui::e(Ui::url('/clients/' . rawurlencode($t['client_id']))) ?>"><code><?= Ui::e($t['client_id']) ?></code></a></td>
<td data-label="<?= Ui::e(Ui::t('Scopes')) ?>" dir="ltr" class="scopes"><?php foreach (array_slice(preg_split('/\s+/', trim($t['scope'])) ?: [], 0, 4) as $s): ?><code><?= Ui::e($s) ?></code> <?php endforeach; ?><?= substr_count(trim($t['scope']), ' ') >= 4 ? '<span class="muted">+' . (substr_count(trim($t['scope']), ' ') - 3) . '</span>' : '' ?></td>
<td data-label="<?= Ui::e(Ui::t('Issued (UTC)')) ?>" class="nowrap" dir="ltr"><?= Ui::e(gmdate('Y-m-d H:i:s', $t['issued_at'])) ?></td>
<td data-label="<?= Ui::e(Ui::t('Expires (UTC)')) ?>" class="nowrap" dir="ltr"><?= Ui::e(gmdate('Y-m-d H:i:s', $t['expires_at'])) ?></td>
<td data-label="<?= Ui::e('IP') ?>" dir="ltr"><?= Ui::e($t['ip'] ?? '—') ?></td>
<td data-label="<?= Ui::e(Ui::t('Status')) ?>"><?= $this->render('_status', ['t' => $t, 'now' => $now]) ?><?php if ($isAdmin && $t['revoked_at'] === null && $t['expires_at'] >= $now): ?> <a class="small" href="<?= Ui::e(Ui::url('/tokens/' . rawurlencode($t['jti']))) ?>#revoke"><?= Ui::e(Ui::t('Revoke…')) ?></a><?php endif; ?></td>
</tr>
<?php endforeach; ?>
</tbody>
</table>
</div>
<?= $this->render('/site/_pager', ['page' => $f['page'], 'total' => $result['total'], 'capped' => $result['capped'], 'per' => $f['per'], 'q' => $q]) ?>
<?php endif; ?>
