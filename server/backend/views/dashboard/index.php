<?php
/**
 * @var yii\web\View $this
 * @var int $now
 * @var array $clients
 * @var array|null $activeKey
 * @var int $rotationDays
 * @var array $admins
 * @var AuthSign\Scope\Catalog\ScopeCatalog $catalog
 * @var array|null $data
 * @var string $rangeKey 24h|7d|30d
 */

use backend\components\Bootstrap;
use backend\components\Charts;
use backend\components\Ui;
use common\components\Insights;

$this->title = Ui::t('Dashboard');
$rtl = Bootstrap::isArabic();
$isAdmin = $this->context->canWrite();
$enabled = count(array_filter($clients, static function ($c) { return $c['enabled']; }));
$disabled = count($clients) - $enabled;
$revokedClients = count(array_filter($clients, static function ($c) { return $c['revoked_before'] !== null; }));
$adminCount = count(array_filter($admins, static function ($a) { return $a['role'] === 'admin' && $a['enabled']; }));
$viewerCount = count(array_filter($admins, static function ($a) { return $a['role'] !== 'admin' && $a['enabled']; }));
$disabledAdmins = count(array_filter($admins, static function ($a) { return !$a['enabled']; }));
$c = $data['counters'] ?? null;
$n = static function (int $v): string { return Ui::e(number_format($v)); };
$sum = $data['summary'] ?? null;
$rangeLabels = ['24h' => Ui::t('Last 24 hours'), '7d' => Ui::t('Last 7 days'), '30d' => Ui::t('Last 30 days')];
$rangeShort = ['24h' => Ui::t('previous 24 hours'), '7d' => Ui::t('previous 7 days'), '30d' => Ui::t('previous 30 days')];
$since = gmdate('Y-m-d', $now - Insights::RANGES[$rangeKey]);
/** "↑ 12% vs previous 7 days", as text (not colour alone); $bad: a rise is bad news. */
$trend = static function (array $m, bool $bad) use ($rangeKey, $rangeShort): string {
    $pct = Insights::trend($m['cur'], $m['prev']);
    if ($pct === null) {
        return '<span class="tr na">' . Ui::e($m['cur'] > 0 ? Ui::t('new vs {p}', ['p' => $rangeShort[$rangeKey]]) : Ui::t('no change vs {p}', ['p' => $rangeShort[$rangeKey]])) . '</span>';
    }
    if ($pct === 0) {
        return '<span class="tr flat">→ 0% ' . Ui::e(Ui::t('vs {p}', ['p' => $rangeShort[$rangeKey]])) . '</span>';
    }
    $up = $pct > 0;

    return '<span class="tr ' . ($up ? 'up' : 'down') . ($bad ? ' bad' : '') . '"><span aria-hidden="true">' . ($up ? '↑' : '↓') . '</span> '
        . Ui::e(Ui::t($up ? 'up {n}%' : 'down {n}%', ['n' => number_format(abs($pct))])) . ' ' . Ui::e(Ui::t('vs {p}', ['p' => $rangeShort[$rangeKey]])) . '</span>';
};
$unauthLabels = [
    'token_denied:invalid_client' => Ui::t('Token requests with wrong or unknown credentials'),
    'token_denied:invalid_scope' => Ui::t('Token requests for scopes not allowed'),
    'token_denied:other' => Ui::t('Other refused token requests'),
    'introspect_denied' => Ui::t('Introspection without valid client credentials'),
    'admin_login_failed' => Ui::t('Dashboard sign-in failures'),
    'admin_login_rate_limited' => Ui::t('Dashboard sign-in lockouts'),
    'admin_forbidden' => Ui::t('Dashboard actions without permission'),
    'guard_events_denied' => Ui::t('Guard reports without a valid token'),
    'api_denied' => Ui::t('API requests denied by the guards'),
];
$keyAge = $activeKey !== null && $activeKey['created_at'] ? intdiv($now - (int) $activeKey['created_at'], 86400) : null;

/** Where an audit row leads. */
$link = static function (array $r) use ($isAdmin): string {
    $e = (string) $r['event'];
    if ($e === 'token_revoked' && preg_match('/^jti=([A-Za-z0-9_-]{1,64})/', (string) $r['reason'], $m) === 1) {
        return '/tokens/' . $m[1];
    }
    if (strpos($e, 'key_') === 0) {
        return '/keys';
    }
    if (strpos($e, 'admin_') === 0 && !in_array($e, Insights::FAILURE_EVENTS, true)) {
        return $isAdmin ? '/admins' : '/audit';
    }
    if (strpos($e, 'scope_override') === 0 || $e === 'scope_routes_imported') {
        return '/scopes/overrides';
    }
    if (strpos($e, 'scope_') === 0) {
        return '/scopes';
    }
    if ($e === 'tokens_exported') {
        return '/tokens';
    }
    if (in_array($e, Insights::FAILURE_EVENTS, true)) {
        $q = [];
        if ($r['ip'] !== null) {
            $q['ip'] = $r['ip'];
        }
        if ($r['client_id'] !== null && $r['client_id'] !== '(unknown client)') {
            $q['client'] = $r['client_id'];
        }
        $q['event'] = $e;

        return '/failures?' . http_build_query($q);
    }
    if ($r['client_id'] !== null && $e !== 'client_deleted') {
        return '/clients/' . rawurlencode((string) $r['client_id']);
    }

    return '/audit';
};
/** A stat card: icon, label, value, detail lines, optional trend; $warn adds an attention marker (with text, not colour alone). */
$kpi = static function (string $href, string $icon, string $label, string $value, string $detail, string $trendHtml = '', bool $warn = false, string $tone = 'brand'): string {
    return '<a class="kpi' . ($warn ? ' warn' : '') . '" href="' . Ui::e($href) . '">'
        . '<span class="kpi-top"><span class="kl">' . Ui::e($label) . '</span><span class="kpi-ic tone-' . $tone . '">' . Ui::icon($icon) . '</span></span>'
        . '<span class="kv">' . $value . '</span>'
        . ($detail !== '' ? '<span class="ks">' . $detail . '</span>' : '')
        . $trendHtml
        . '</a>';
};
?>
<div class="page-head">
<div><h1><?= Ui::e(Ui::t('Dashboard')) ?></h1><p class="sub"><?= Ui::e(Ui::t('Overview of clients, tokens and security events. Times are UTC.')) ?></p></div>
<div class="page-actions">
<nav aria-label="<?= Ui::e(Ui::t('Time range')) ?>">
<div class="seg">
<?php foreach ($rangeLabels as $k => $label): ?><a href="<?= Ui::e(Ui::url($k === '7d' ? '/' : '/?range=' . $k)) ?>"<?= $k === $rangeKey ? ' aria-current="true"' : '' ?>><?= Ui::e($label) ?></a><?php endforeach; ?>
</div>
</nav>
<?php if ($isAdmin): ?><a class="btn" href="<?= Ui::e(Ui::url('/clients/new')) ?>"><?= Ui::icon('plus') ?><?= Ui::e(Ui::t('New client')) ?></a><?php endif; ?>
</div>
</div>

<?php if ($data === null): ?>
<div class="card sc-warn"><?= Ui::e(Ui::t('Token and failure statistics need the database store and migration 007 (./yii migrate).')) ?></div>
<?php endif; ?>

<h2 class="section-h"><?= Ui::e(Ui::t('Activity')) ?> <span class="muted"><?= Ui::e($rangeLabels[$rangeKey]) ?></span></h2>
<section class="kpis" aria-label="<?= Ui::e(Ui::t('Activity')) ?>">
<?= $kpi(Ui::url('/tokens?from=' . $since), 'tokens', Ui::t('Tokens issued'), $sum !== null ? $n($sum['issued']['cur']) : '—', Ui::e($rangeLabels[$rangeKey]), $sum !== null ? $trend($sum['issued'], false) : '', false, 'brand') ?>
<?= $kpi(Ui::url('/failures?event=token_denied&from=' . $since), 'failures', Ui::t('Denied token requests'), $sum !== null ? $n($sum['denied']['cur']) : '—', Ui::e($rangeLabels[$rangeKey]), $sum !== null ? $trend($sum['denied'], true) : '', $sum !== null && $sum['denied']['cur'] > 0, 'warn') ?>
<?= $kpi('#unauth', 'lock', Ui::t('Unauthorized attempts'), $sum !== null ? $n($sum['unauthorized']['cur']) : '—', Ui::e(Ui::t('issuer and dashboard')) . ' · ' . Ui::e($rangeLabels[$rangeKey]), $sum !== null ? $trend($sum['unauthorized'], true) : '', $sum !== null && $sum['unauthorized']['cur'] > 0, 'danger') ?>
<?= $kpi(Ui::url('/denials?from=' . $since), 'denials', Ui::t('API requests denied'), $sum !== null ? $n($sum['api_denied']['cur']) : '—', Ui::e(Ui::t('reported by guards')) . ' · ' . Ui::e($rangeLabels[$rangeKey]), $sum !== null ? $trend($sum['api_denied'], true) : '', $sum !== null && $sum['api_denied']['cur'] > 0, 'danger') ?>
</section>

<?php if ($data !== null): ?>
<div class="layout-main">
<div class="card chart-card">
<div class="card-h"><h2><?= Ui::e(Ui::t('Tokens issued vs denied')) ?></h2><span class="muted small"><?= Ui::e($rangeLabels[$rangeKey]) ?></span></div>
<?= Charts::daily($data['series'], $rtl, 'chart-daily') ?>
</div>
<div class="card" id="unauth">
<div class="card-h"><h2><?= Ui::e(Ui::t('Unauthorized attempts')) ?></h2><a class="small" href="<?= Ui::e(Ui::url('/failures?from=' . $since)) ?>"><?= Ui::e(Ui::t('All failures')) ?></a></div>
<ul class="unauth">
<?php foreach ($data['unauthorized'] as $u): ?>
<li<?= $u['n'] === 0 ? ' class="zero"' : '' ?>><a href="<?= Ui::e(Ui::url('/' . $u['page'] . '?' . http_build_query($u['query']))) ?>"><?= Ui::e($unauthLabels[$u['key']] ?? $u['key']) ?></a><span class="n"><?= $n($u['n']) ?></span></li>
<?php endforeach; ?>
</ul>
</div>
</div>
<?php endif; ?>

<h2 class="section-h"><?= Ui::e(Ui::t('System health')) ?></h2>
<section class="kpis kpis-sm" aria-label="<?= Ui::e(Ui::t('System health')) ?>">
<?= $kpi(Ui::url('/clients'), 'clients', Ui::t('Clients'), $n($enabled), Ui::e(Ui::t('active')) . ' · ' . $n($disabled) . ' ' . Ui::e(Ui::t('disabled'))) ?>
<?= $kpi(Ui::url('/tokens?status=revoked'), 'close', Ui::t('Revocations'), $n($revokedClients), Ui::e(Ui::t('clients revoked')) . ' · ' . ($c !== null ? $n($c['revoked_tokens_live']) : '—') . ' ' . Ui::e(Ui::t('single tokens still listed')), '', false, 'neutral') ?>
<?php
if ($activeKey === null) {
    $keyHtml = $kpi(Ui::url('/keys'), 'keys', Ui::t('Active signing key'), '—', Ui::e(Ui::t('No active key recorded.')), '', true, 'warn');
} else {
    $due = $keyAge >= $rotationDays;
    $keyHtml = $kpi(Ui::url('/keys'), 'keys', Ui::t('Active signing key'), Ui::e(Ui::t('{n} days', ['n' => (int) $keyAge])),
        '<span dir="ltr"><code>' . Ui::e($activeKey['kid']) . '</code></span>',
        $due ? '<span class="ks wtxt">⚠ ' . Ui::e(Ui::t('Rotation due (every {n} days).', ['n' => $rotationDays])) . '</span>' : '', $due, $due ? 'warn' : 'ok');
}
echo $keyHtml;
?>
<?= $kpi(Ui::url($isAdmin ? '/admins' : '/audit'), 'admins', Ui::t('Admin users'), $n(count($admins)), $n($adminCount) . ' ' . Ui::e(Ui::t('admins')) . ' · ' . $n($viewerCount) . ' ' . Ui::e(Ui::t('viewers')) . ($disabledAdmins > 0 ? ' · ' . $n($disabledAdmins) . ' ' . Ui::e(Ui::t('disabled')) : ''), '', false, 'neutral') ?>
<?= $catalog->isEmpty()
    ? $kpi(Ui::url('/scopes'), 'scopes', Ui::t('Scope catalog'), '—', Ui::e(Ui::t('Not imported yet.')), '', true, 'warn')
    : $kpi(Ui::url('/scopes'), 'scopes', Ui::t('Scope catalog'), $n($catalog->endpointCount()), Ui::e(Ui::t('endpoints in {m} modules', ['m' => count($catalog->modules())])) . ($catalog->importedAt() ? ' · <span dir="ltr">' . Ui::e(gmdate('Y-m-d', (int) $catalog->importedAt())) . '</span>' : ''), '', false, 'neutral') ?>
</section>

<?php if ($data !== null): ?>
<h2 class="section-h"><?= Ui::e(Ui::t('Analysis')) ?> <span class="muted"><?= Ui::e($rangeLabels[$rangeKey]) ?></span></h2>
<div class="grid2">
<div class="card">
<div class="card-h"><h2><?= Ui::e(Ui::t('Top clients by tokens')) ?></h2></div>
<?= Charts::ranked(array_map(static function ($r) use ($since) { return $r + ['href' => Ui::url('/tokens?client=' . rawurlencode($r['label']) . '&from=' . $since)]; }, $data['topClients']), $rtl, 'issued', Ui::t('Client'), Ui::t('No tokens issued in this period.')) ?>
</div>
<div class="card">
<div class="card-h"><h2><?= Ui::e(Ui::t('Top denial reasons')) ?></h2></div>
<?= Charts::ranked(array_map(static function ($r) use ($since) { return $r + ['href' => Ui::url('/failures?event=token_denied&reason=' . rawurlencode($r['label']) . '&from=' . $since)]; }, $data['topReasons']), $rtl, 'denied', Ui::t('Reason'), Ui::t('No denied requests in this period.')) ?>
</div>
<div class="card">
<div class="card-h"><h2><?= Ui::e(Ui::t('Top offending IPs')) ?></h2></div>
<?= Charts::ranked(array_map(static function ($r) use ($since) { return $r + ['href' => Ui::url('/failures?ip=' . rawurlencode($r['label']) . '&from=' . $since)]; }, $data['offenders']['ips']), $rtl, 'denied', 'IP', Ui::t('No attempts without permission in this period.')) ?>
</div>
<div class="card">
<div class="card-h"><h2><?= Ui::e(Ui::t('Top offending clients')) ?></h2></div>
<?= Charts::ranked(array_map(static function ($r) use ($since) { return $r + ['href' => Ui::url('/failures?client=' . rawurlencode($r['label']) . '&from=' . $since)]; }, $data['offenders']['clients']), $rtl, 'denied', Ui::t('Client'), Ui::t('No attempts without permission in this period.')) ?>
<?php if ($data['offenders']['api_clients'] !== []): ?>
<h3 class="sub-h"><?= Ui::e(Ui::t('Clients most denied by the API guards')) ?></h3>
<?= Charts::ranked(array_map(static function ($r) use ($since) { return $r + ['href' => Ui::url('/denials?client=' . rawurlencode($r['label']) . '&from=' . $since)]; }, $data['offenders']['api_clients']), $rtl, 'denied', Ui::t('Client'), '') ?>
<?php endif; ?>
</div>
</div>

<h2 class="section-h"><?= Ui::e(Ui::t('Recent activity')) ?></h2>
<div class="grid2">
<div class="card">
<div class="card-h"><h2><?= Ui::e(Ui::t('Latest failures')) ?></h2><a class="small" href="<?= Ui::e(Ui::url('/failures')) ?>"><?= Ui::e(Ui::t('All failures')) ?></a></div>
<?php if ($data['denials'] === []): ?><p class="empty-inline"><?= Ui::icon('check') ?><span><?= Ui::e(Ui::t('Nothing in this period.')) ?></span></p><?php else: ?>
<ul class="feed">
<?php foreach ($data['denials'] as $r): ?>
<li class="bad"><a href="<?= Ui::e(Ui::url($link($r))) ?>"><code><?= Ui::e($r['event']) ?></code> <span class="muted"><?= Ui::e($r['reason'] ?? '') ?></span></a>
<span class="meta"><span dir="ltr"><?= Ui::e(gmdate('m-d H:i', (int) $r['at'])) ?></span><?= $r['client_id'] !== null ? ' · <code>' . Ui::e($r['client_id']) . '</code>' : '' ?><?= $r['ip'] !== null ? ' · <span dir="ltr">' . Ui::e($r['ip']) . '</span>' : '' ?></span></li>
<?php endforeach; ?>
</ul>
<?php endif; ?>
</div>
<div class="card">
<div class="card-h"><h2><?= Ui::e(Ui::t('Latest admin actions')) ?></h2><a class="small" href="<?= Ui::e(Ui::url('/audit')) ?>"><?= Ui::e(Ui::t('Audit log')) ?></a></div>
<?php if ($data['actions'] === []): ?><p class="empty-inline"><?= Ui::icon('check') ?><span><?= Ui::e(Ui::t('Nothing in the last 30 days.')) ?></span></p><?php else: ?>
<ul class="feed">
<?php foreach ($data['actions'] as $r): ?>
<li><a href="<?= Ui::e(Ui::url($link($r))) ?>"><code><?= Ui::e($r['event']) ?></code><?= $r['client_id'] !== null ? ' <code>' . Ui::e($r['client_id']) . '</code>' : '' ?></a>
<span class="meta"><span dir="ltr"><?= Ui::e(gmdate('m-d H:i', (int) $r['at'])) ?></span> · <?= Ui::e($r['actor'] ?? '—') ?><?= $r['reason'] !== null ? ' · <span class="muted" dir="ltr">' . Ui::e(mb_substr((string) $r['reason'], 0, 60)) . '</span>' : '' ?></span></li>
<?php endforeach; ?>
</ul>
<?php endif; ?>
</div>
</div>
<?php endif; ?>
