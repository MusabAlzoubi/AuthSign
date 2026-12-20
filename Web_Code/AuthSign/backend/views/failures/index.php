<?php
/** @var yii\web\View $this @var array $f @var array|null $result */

use backend\components\Ui;
use common\components\Insights;

$this->title = Ui::t('Failures');
$base = [
    'client' => $f['client'], 'reason' => $f['reason'], 'ip' => $f['ip'], 'event' => $f['event'],
    'from' => gmdate('Y-m-d', $f['from']), 'to' => gmdate('Y-m-d', $f['to'] - 1), 'per' => $f['per'] === 50 ? '' : $f['per'],
];
$q = static function (array $over) use ($base): string {
    $all = array_filter(array_merge($base, $over), static function ($v) { return $v !== '' && $v !== null; });

    return Ui::url('/failures?' . http_build_query($all));
};
$labels = [
    'token_denied' => Ui::t('Token request denied'),
    'introspect_denied' => Ui::t('Introspection denied'),
    'rate_limited' => Ui::t('Rate limited'),
    'admin_login_failed' => Ui::t('Dashboard sign-in failed'),
    'admin_login_rate_limited' => Ui::t('Dashboard sign-in limited'),
    'admin_forbidden' => Ui::t('Dashboard action not permitted'),
    'guard_events_denied' => Ui::t('Guard report refused'),
];
?>
<h1><?= Ui::e(Ui::t('Failures')) ?></h1>
<p class="sub"><?= Ui::e(Ui::t('Refused token requests and other security events. Secrets, tokens and request headers are never recorded.')) ?></p>

<form class="card card-body mb-3 filters" method="get" action="<?= Ui::e(Ui::url('/failures')) ?>" role="search">
<?php if ($f['per'] !== 50): ?><input type="hidden" name="per" value="<?= (int) $f['per'] ?>"><?php endif; ?>
<div class="fgrid">
<div><label class="form-label" for="f-event"><?= Ui::e(Ui::t('Event')) ?></label>
<select class="form-select" id="f-event" name="event"><option value=""><?= Ui::e(Ui::t('All security events')) ?></option>
<?php foreach (Insights::FAILURE_EVENTS as $e): ?><option value="<?= Ui::e($e) ?>"<?= $f['event'] === $e ? ' selected' : '' ?>><?= Ui::e($labels[$e]) ?></option><?php endforeach; ?>
</select></div>
<div><label class="form-label" for="f-client"><?= Ui::e(Ui::t('Client')) ?></label><input class="form-control" id="f-client" type="text" name="client" value="<?= Ui::e($f['client']) ?>" dir="ltr"></div>
<div><label class="form-label" for="f-reason"><?= Ui::e(Ui::t('Reason contains')) ?></label><input class="form-control" id="f-reason" type="text" name="reason" value="<?= Ui::e($f['reason']) ?>" dir="ltr" placeholder="invalid_client"></div>
<div><label class="form-label" for="f-ip">IP</label><input class="form-control" id="f-ip" type="text" name="ip" value="<?= Ui::e($f['ip']) ?>" dir="ltr"></div>
<div><label class="form-label" for="f-from"><?= Ui::e(Ui::t('From')) ?></label><input class="form-control" id="f-from" type="date" name="from" value="<?= Ui::e($base['from']) ?>" dir="ltr"></div>
<div><label class="form-label" for="f-to"><?= Ui::e(Ui::t('to')) ?></label><input class="form-control" id="f-to" type="date" name="to" value="<?= Ui::e($base['to']) ?>" dir="ltr"></div>
</div>
<div class="d-flex flex-wrap align-items-center gap-2 actions"><button class="btn btn-primary btn-sm" type="submit"><?= Ui::e(Ui::t('Filter')) ?></button><a class="btn btn-outline-secondary btn-sm" href="<?= Ui::e(Ui::url('/failures')) ?>"><?= Ui::e(Ui::t('Reset')) ?></a>
<span class="muted small"><?= Ui::e(Ui::t('At most {n} days at a time.', ['n' => Insights::MAX_RANGE_DAYS])) ?></span></div>
</form>

<?php if ($result === null): ?>
<div class="card card-body mb-3 sc-warn"><?= Ui::e(Ui::t('Token and failure statistics need the database store and migration 007 (./yii migrate).')) ?></div>
<?php else: ?>
<div class="grid2">
<div class="card card-body mb-3">
<h2><?= Ui::e(Ui::t('By reason')) ?></h2>
<?php if ($result['reasons'] === []): ?><p class="muted small"><?= Ui::e(Ui::t('No refused issuer requests in this window.')) ?></p><?php else: ?>
<div class="table-responsive">
<table class="table table-sm align-middle mini"><thead><tr><th><?= Ui::e(Ui::t('Event')) ?></th><th><?= Ui::e(Ui::t('Reason')) ?></th><th><?= Ui::e(Ui::t('Count')) ?></th></tr></thead><tbody>
<?php foreach ($result['reasons'] as $r): ?>
<tr><td><?= Ui::e($labels[$r['event']] ?? $r['event']) ?></td><td><a href="<?= Ui::e($q(['event' => $r['event'], 'reason' => $r['reason'], 'page' => null])) ?>"><code><?= Ui::e($r['reason'] === '' ? '—' : $r['reason']) ?></code></a></td><td><?= number_format($r['n']) ?></td></tr>
<?php endforeach; ?>
</tbody></table>
</div>
<?php endif; ?>
</div>
<div class="card card-body mb-3">
<h2><?= Ui::e(Ui::t('By IP address')) ?></h2>
<?php if ($result['ips'] === []): ?><p class="muted small"><?= Ui::e(Ui::t('No addresses recorded in this window.')) ?></p><?php else: ?>
<div class="table-responsive">
<table class="table table-sm align-middle mini"><thead><tr><th>IP</th><th><?= Ui::e(Ui::t('Count')) ?></th><th><?= Ui::e(Ui::t('Last (UTC)')) ?></th></tr></thead><tbody>
<?php foreach ($result['ips'] as $r): ?>
<tr><td dir="ltr"><a href="<?= Ui::e($q(['ip' => $r['ip'], 'page' => null])) ?>"><?= Ui::e($r['ip']) ?></a></td><td><?= number_format($r['n']) ?></td><td dir="ltr" class="nowrap"><?= Ui::e(gmdate('m-d H:i', $r['last_at'])) ?></td></tr>
<?php endforeach; ?>
</tbody></table>
</div>
<?php endif; ?>
</div>
</div>

<?php if ($result['rows'] === []): ?>
<div class="card card-body mb-3 text-body-secondary"><?= Ui::e(Ui::t('Nothing matches these filters.')) ?></div>
<?php else: ?>
<p class="muted small"><?= Ui::e(Ui::t('{n} event(s) match.', ['n' => number_format($result['total']) . ($result['capped'] ? '+' : '')])) ?></p>
<div class="table-responsive">
<table class="table table-hover align-middle grid">
<thead><tr><th><?= Ui::e(Ui::t('When (UTC)')) ?></th><th><?= Ui::e(Ui::t('Event')) ?></th><th><?= Ui::e(Ui::t('Client')) ?></th><th>IP</th><th><?= Ui::e(Ui::t('Reason')) ?></th></tr></thead>
<tbody>
<?php foreach ($result['rows'] as $r): ?>
<tr>
<td data-label="<?= Ui::e(Ui::t('When (UTC)')) ?>" class="nowrap" dir="ltr"><?= Ui::e(gmdate('Y-m-d H:i:s', $r['at'])) ?></td>
<td data-label="<?= Ui::e(Ui::t('Event')) ?>"><?= Ui::e($labels[$r['event']] ?? $r['event']) ?><br><code class="small"><?= Ui::e($r['event']) ?></code></td>
<td data-label="<?= Ui::e(Ui::t('Client')) ?>"><?= $r['client_id'] !== null ? '<a href="' . Ui::e($q(['client' => $r['client_id'], 'page' => null])) . '"><code>' . Ui::e($r['client_id']) . '</code></a>' : ($r['actor'] !== null ? Ui::e($r['actor']) : '<span class="muted">—</span>') ?></td>
<td data-label="<?= Ui::e('IP') ?>" dir="ltr"><?= $r['ip'] !== null ? '<a href="' . Ui::e($q(['ip' => $r['ip'], 'page' => null])) . '">' . Ui::e($r['ip']) . '</a>' : '<span class="muted">—</span>' ?></td>
<td data-label="<?= Ui::e(Ui::t('Reason')) ?>" dir="ltr"><code><?= Ui::e($r['reason'] ?? '') ?></code></td>
</tr>
<?php endforeach; ?>
</tbody>
</table>
</div>
<?= $this->render('/site/_pager', ['page' => $f['page'], 'total' => $result['total'], 'capped' => $result['capped'], 'per' => $f['per'], 'q' => $q]) ?>
<?php endif; ?>
<?php endif; ?>
