<?php
/** @var yii\web\View $this @var array $f @var array|null $result */

use backend\components\Ui;
use common\components\Insights;

$this->title = Ui::t('Access denied (API)');
$base = [
    'client' => $f['client'], 'reason' => $f['reason'], 'route' => $f['route'], 'ip' => $f['ip'],
    'from' => gmdate('Y-m-d', $f['from']), 'to' => gmdate('Y-m-d', $f['to'] - 1), 'per' => $f['per'] === 50 ? '' : $f['per'],
];
$q = static function (array $over) use ($base): string {
    $all = array_filter(array_merge($base, $over), static function ($v) { return $v !== '' && $v !== null; });

    return Ui::url('/denials?' . http_build_query($all));
};
$labels = [
    'missing_token' => Ui::t('No token'),
    'token_expired' => Ui::t('Token expired'),
    'token_invalid' => Ui::t('Token not valid'),
    'verification_unavailable' => Ui::t('Verification unavailable'),
    'revocation_unavailable' => Ui::t('Revocation status unavailable'),
    'token_revoked' => Ui::t('Token revoked'),
    'insufficient_scope' => Ui::t('Scope not granted'),
    'guard_error' => Ui::t('Guard error'),
];
$group = static function (array $rows, string $key, string $empty) use ($q, $labels): string {
    if ($rows === []) {
        return '<p class="muted small">' . Ui::e(Ui::t('Nothing in this period.')) . '</p>';
    }
    $out = '<div class="table-responsive">
<table class="table table-sm align-middle mini"><tbody>';
    foreach ($rows as $r) {
        $text = $r['label'] === '' ? $empty : ($key === 'reason' ? ($labels[$r['label']] ?? $r['label']) : $r['label']);
        $out .= '<tr><td><a href="' . Ui::e($q([$key => $r['label'] === '' ? null : $r['label'], 'page' => null])) . '"' . ($key === 'reason' ? '' : ' dir="ltr"') . '>'
            . ($key === 'reason' ? Ui::e($text) : '<code>' . Ui::e($text) . '</code>') . '</a></td><td class="n">' . number_format($r['n']) . '</td>'
            . '<td class="muted nowrap" dir="ltr">' . Ui::e(gmdate('m-d H:i', $r['last_at'])) . '</td></tr>';
    }

    return $out . '</tbody></table>
</div>';
};
?>
<h1><?= Ui::e(Ui::t('Access denied (API)')) ?></h1>
<p class="sub"><?= Ui::e(Ui::t('Requests the API guards refused, as reported by guards that have deny reporting switched on (optional). Only the route, method, reason, required scope and source IP are kept; the client and token id only when the token was valid. Never a token, header, URL query or body.')) ?></p>

<form class="card card-body mb-3 filters" method="get" action="<?= Ui::e(Ui::url('/denials')) ?>" role="search">
<?php if ($f['per'] !== 50): ?><input type="hidden" name="per" value="<?= (int) $f['per'] ?>"><?php endif; ?>
<div class="fgrid">
<div><label class="form-label" for="d-client"><?= Ui::e(Ui::t('Client')) ?></label><input class="form-control" id="d-client" type="text" name="client" value="<?= Ui::e($f['client']) ?>" dir="ltr"></div>
<div><label class="form-label" for="d-reason"><?= Ui::e(Ui::t('Reason')) ?></label>
<select class="form-select" id="d-reason" name="reason"><option value=""><?= Ui::e(Ui::t('All reasons')) ?></option>
<?php foreach (Insights::DENIAL_REASONS as $r): ?><option value="<?= Ui::e($r) ?>"<?= $f['reason'] === $r ? ' selected' : '' ?>><?= Ui::e($labels[$r] ?? $r) ?></option><?php endforeach; ?>
</select></div>
<div><label class="form-label" for="d-route"><?= Ui::e(Ui::t('Route starts with')) ?></label><input class="form-control" id="d-route" type="text" name="route" value="<?= Ui::e($f['route']) ?>" dir="ltr" placeholder="orders/"></div>
<div><label class="form-label" for="d-ip">IP</label><input class="form-control" id="d-ip" type="text" name="ip" value="<?= Ui::e($f['ip']) ?>" dir="ltr"></div>
<div><label class="form-label" for="d-from"><?= Ui::e(Ui::t('From')) ?></label><input class="form-control" id="d-from" type="date" name="from" value="<?= Ui::e($base['from']) ?>" dir="ltr"></div>
<div><label class="form-label" for="d-to"><?= Ui::e(Ui::t('to')) ?></label><input class="form-control" id="d-to" type="date" name="to" value="<?= Ui::e($base['to']) ?>" dir="ltr"></div>
</div>
<div class="d-flex flex-wrap align-items-center gap-2 actions"><button class="btn btn-primary btn-sm" type="submit"><?= Ui::e(Ui::t('Filter')) ?></button><a class="btn btn-outline-secondary btn-sm" href="<?= Ui::e(Ui::url('/denials')) ?>"><?= Ui::e(Ui::t('Reset')) ?></a>
<span class="muted small"><?= Ui::e(Ui::t('At most {n} days at a time.', ['n' => Insights::MAX_RANGE_DAYS])) ?></span></div>
</form>

<?php if ($result === null): ?>
<div class="card card-body mb-3 sc-warn"><?= Ui::e(Ui::t('This page needs the database store and migration 008 (./yii migrate).')) ?></div>
<?php else: ?>
<div class="grid2">
<div class="card card-body mb-3"><h2><?= Ui::e(Ui::t('By route')) ?></h2><?= $group($result['routes'], 'route', '—') ?></div>
<div class="card card-body mb-3"><h2><?= Ui::e(Ui::t('By client')) ?></h2><?= $group($result['clients'], 'client', Ui::t('(no valid token)')) ?></div>
</div>
<div class="card card-body mb-3"><h2><?= Ui::e(Ui::t('By reason')) ?></h2><?= $group($result['reasons'], 'reason', '—') ?></div>

<p class="muted small"><?= Ui::e(Ui::t('{n} denied request(s) match.', ['n' => number_format($result['total']) . ($result['capped'] ? '+' : '')])) ?></p>
<?php if ($result['rows'] === []): ?>
<div class="card card-body mb-3 text-body-secondary"><?= Ui::e(Ui::t('Nothing matches these filters.')) ?></div>
<?php else: ?>
<div class="table-responsive">
<table class="table table-hover align-middle grid">
<thead><tr><th><?= Ui::e(Ui::t('When (UTC)')) ?></th><th><?= Ui::e(Ui::t('Reason')) ?></th><th><?= Ui::e(Ui::t('Route')) ?></th><th><?= Ui::e(Ui::t('Client')) ?></th><th>IP</th><th><?= Ui::e(Ui::t('API')) ?></th></tr></thead>
<tbody>
<?php foreach ($result['rows'] as $r): ?>
<tr>
<td data-label="<?= Ui::e(Ui::t('When (UTC)')) ?>" class="muted nowrap" dir="ltr"><?= Ui::e(gmdate('Y-m-d H:i:s', $r['at'])) ?></td>
<td data-label="<?= Ui::e(Ui::t('Reason')) ?>"><a href="<?= Ui::e($q(['reason' => $r['reason'], 'page' => null])) ?>"><?= Ui::e($labels[$r['reason']] ?? $r['reason']) ?></a><?= $r['required_scope'] !== null ? '<br><span class="muted small">' . Ui::e(Ui::t('needs')) . ' <code dir="ltr">' . Ui::e($r['required_scope']) . '</code></span>' : '' ?></td>
<td data-label="<?= Ui::e(Ui::t('Route')) ?>" dir="ltr"><code><?= Ui::e($r['method']) ?></code> <a href="<?= Ui::e($q(['route' => $r['route'], 'page' => null])) ?>"><code><?= Ui::e($r['route']) ?></code></a></td>
<td data-label="<?= Ui::e(Ui::t('Client')) ?>"><?= $r['client_id'] !== null ? '<a href="' . Ui::e($q(['client' => $r['client_id'], 'page' => null])) . '"><code>' . Ui::e($r['client_id']) . '</code></a>' . ($r['jti'] !== null ? '<br><a class="small" href="' . Ui::e(Ui::url('/tokens/' . rawurlencode($r['jti']))) . '" dir="ltr">' . Ui::e(Ui::t('token')) . ' ' . Ui::e(substr($r['jti'], 0, 10)) . '…</a>' : '') : '<span class="muted">—</span>' ?></td>
<td data-label="IP" dir="ltr"><?= $r['ip'] !== null ? '<a href="' . Ui::e($q(['ip' => $r['ip'], 'page' => null])) . '">' . Ui::e($r['ip']) . '</a>' : '<span class="muted">—</span>' ?></td>
<td data-label="<?= Ui::e(Ui::t('API')) ?>" class="muted small" dir="ltr"><?= Ui::e(trim($r['api'] . ' ' . $r['api_version'])) ?: '—' ?><br><?= Ui::e(Ui::t('via')) ?> <code><?= Ui::e($r['reporter']) ?></code></td>
</tr>
<?php endforeach; ?>
</tbody>
</table>
</div>
<?php endif; ?>
<?= $this->render('/site/_pager', ['page' => $f['page'], 'total' => $result['total'], 'capped' => $result['capped'], 'per' => $f['per'], 'q' => $q]) ?>
<?php endif; ?>
