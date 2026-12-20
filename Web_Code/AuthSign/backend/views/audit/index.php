<?php
/**
 * @var yii\web\View $this
 * @var array $f
 * @var array|null $result paged rows (database store)
 * @var string[] $events
 * @var array|null $rows newest rows (file store)
 */

use backend\components\Ui;
use common\components\Insights;

$this->title = Ui::t('Audit log');
$base = [
    'event' => $f['event'], 'client' => $f['client'], 'ip' => $f['ip'], 'q' => $f['q'],
    'from' => gmdate('Y-m-d', $f['from']), 'to' => gmdate('Y-m-d', $f['to'] - 1), 'per' => $f['per'] === 50 ? '' : $f['per'],
];
$q = static function (array $over) use ($base): string {
    $all = array_filter(array_merge($base, $over), static function ($v) { return $v !== '' && $v !== null; });

    return Ui::url('/audit?' . http_build_query($all));
};
$list = $result !== null ? $result['rows'] : (array) $rows;
?>
<h1><?= Ui::e(Ui::t('Audit log')) ?></h1>
<p class="sub"><?= Ui::e(Ui::t('Every administrative change and security event, newest first. No secrets, tokens or headers are ever recorded.')) ?></p>

<?php if ($result !== null): ?>
<form class="card card-body mb-3 filters" method="get" action="<?= Ui::e(Ui::url('/audit')) ?>" role="search">
<?php if ($f['per'] !== 50): ?><input type="hidden" name="per" value="<?= (int) $f['per'] ?>"><?php endif; ?>
<div class="fgrid">
<div><label class="form-label" for="a-event"><?= Ui::e(Ui::t('Event')) ?></label>
<select class="form-select" id="a-event" name="event"><option value=""><?= Ui::e(Ui::t('All events')) ?></option>
<?php foreach (array_unique(array_merge($events, $f['event'] !== '' ? [$f['event']] : [])) as $e): ?><option value="<?= Ui::e($e) ?>"<?= $f['event'] === $e ? ' selected' : '' ?>><?= Ui::e($e) ?></option><?php endforeach; ?>
</select></div>
<div><label class="form-label" for="a-client"><?= Ui::e(Ui::t('Client')) ?></label><input class="form-control" id="a-client" type="text" name="client" value="<?= Ui::e($f['client']) ?>" dir="ltr"></div>
<div><label class="form-label" for="a-ip">IP</label><input class="form-control" id="a-ip" type="text" name="ip" value="<?= Ui::e($f['ip']) ?>" dir="ltr"></div>
<div><label class="form-label" for="a-q"><?= Ui::e(Ui::t('Detail or actor contains')) ?></label><input class="form-control" id="a-q" type="text" name="q" value="<?= Ui::e($f['q']) ?>" dir="ltr"></div>
<div><label class="form-label" for="a-from"><?= Ui::e(Ui::t('From')) ?></label><input class="form-control" id="a-from" type="date" name="from" value="<?= Ui::e($base['from']) ?>" dir="ltr"></div>
<div><label class="form-label" for="a-to"><?= Ui::e(Ui::t('to')) ?></label><input class="form-control" id="a-to" type="date" name="to" value="<?= Ui::e($base['to']) ?>" dir="ltr"></div>
</div>
<div class="d-flex flex-wrap align-items-center gap-2 actions"><button class="btn btn-primary btn-sm" type="submit"><?= Ui::e(Ui::t('Filter')) ?></button><a class="btn btn-outline-secondary btn-sm" href="<?= Ui::e(Ui::url('/audit')) ?>"><?= Ui::e(Ui::t('Reset')) ?></a>
<span class="muted small"><?= Ui::e(Ui::t('At most {n} days at a time.', ['n' => Insights::MAX_RANGE_DAYS])) ?></span></div>
</form>
<p class="muted small"><?= Ui::e(Ui::t('{n} event(s) match.', ['n' => number_format($result['total']) . ($result['capped'] ? '+' : '')])) ?></p>
<?php else: ?>
<p class="muted small"><?= Ui::e(Ui::t('Most recent {n} events (filters need the database store).', ['n' => count($list)])) ?></p>
<?php endif; ?>

<?php if ($list === []): ?>
<div class="card card-body mb-3 text-body-secondary"><?= Ui::e($result !== null ? Ui::t('Nothing matches these filters.') : Ui::t('Nothing logged yet.')) ?></div>
<?php else: ?>
<div class="table-responsive">
<table class="table table-hover align-middle grid">
<thead><tr><th><?= Ui::e(Ui::t('When (UTC)')) ?></th><th><?= Ui::e(Ui::t('Event')) ?></th><th><?= Ui::e(Ui::t('Actor')) ?></th><th><?= Ui::e(Ui::t('Client')) ?></th><th>IP</th><th><?= Ui::e(Ui::t('Detail')) ?></th></tr></thead>
<tbody>
<?php foreach ($list as $r): ?>
<tr>
<td data-label="<?= Ui::e(Ui::t('When (UTC)')) ?>" class="muted nowrap" dir="ltr"><?= $r['at'] ? gmdate('Y-m-d H:i:s', (int) $r['at']) : '—' ?></td>
<td data-label="<?= Ui::e(Ui::t('Event')) ?>"><?= $result !== null ? '<a href="' . Ui::e($q(['event' => $r['event'], 'page' => null])) . '"><code>' . Ui::e($r['event']) . '</code></a>' : '<code>' . Ui::e($r['event']) . '</code>' ?></td>
<td data-label="<?= Ui::e(Ui::t('Actor')) ?>"><?= Ui::e($r['actor'] ?? '—') ?></td>
<td data-label="<?= Ui::e(Ui::t('Client')) ?>"><?= ($r['client_id'] ?? null) !== null ? ($result !== null ? '<a href="' . Ui::e($q(['client' => $r['client_id'], 'page' => null])) . '"><code>' . Ui::e($r['client_id']) . '</code></a>' : '<code>' . Ui::e($r['client_id']) . '</code>') : '<span class="muted">—</span>' ?></td>
<td data-label="IP" dir="ltr"><?= ($r['ip'] ?? null) !== null ? ($result !== null ? '<a href="' . Ui::e($q(['ip' => $r['ip'], 'page' => null])) . '">' . Ui::e($r['ip']) . '</a>' : Ui::e($r['ip'])) : '<span class="muted">—</span>' ?></td>
<td data-label="<?= Ui::e(Ui::t('Detail')) ?>" class="muted" dir="ltr"><?= Ui::e($r['reason'] ?? '') ?></td>
</tr>
<?php endforeach; ?>
</tbody>
</table>
</div>
<?php endif; ?>
<?php if ($result !== null): ?>
<?= $this->render('/site/_pager', ['page' => $f['page'], 'total' => $result['total'], 'capped' => $result['capped'], 'per' => $f['per'], 'q' => $q]) ?>
<?php endif; ?>
