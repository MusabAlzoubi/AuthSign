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

use backend\components\LanguageSelector;
use backend\components\Charts;
use backend\components\Ui;
use common\components\Insights;

$this->title = Ui::t('Dashboard');
$rtl = LanguageSelector::isArabic();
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

// Chart data from what the page already has (no extra queries).
$statusSlices = [
    ['label' => Ui::t('active'), 'n' => count(array_filter($clients, static function ($c) { return $c['enabled'] && $c['revoked_before'] === null; })), 'cls' => 'd-ok', 'href' => Ui::url('/clients')],
    ['label' => Ui::t('revoked'), 'n' => count(array_filter($clients, static function ($c) { return $c['enabled'] && $c['revoked_before'] !== null; })), 'cls' => 'd-bad', 'href' => Ui::url('/clients')],
    ['label' => Ui::t('disabled'), 'n' => $disabled, 'cls' => 'd-idle', 'href' => Ui::url('/clients')],
];
$access = ['write' => 0, 'read' => 0, 'endpoint' => 0, 'none' => 0];
$coverage = [];
foreach ($clients as $cl) {
    $sc = (array) $cl['scopes'];
    $hasWrite = (bool) array_filter($sc, static function ($x) { return substr((string) $x, -6) === ':write'; });
    $hasModule = (bool) array_filter($sc, static function ($x) { return strpos((string) $x, '/') === false; });
    $access[$sc === [] ? 'none' : ($hasWrite ? 'write' : ($hasModule ? 'read' : 'endpoint'))]++;
    if (!$catalog->isEmpty()) {
        $coverage[] = ['label' => (string) $cl['id'], 'n' => $catalog->coverage(AuthSign\Scope\Scope::fromArray($sc))['endpoints'], 'href' => Ui::url('/clients/' . rawurlencode((string) $cl['id']) . '#reach')];
    }
}
usort($coverage, static function ($a, $b) { return $b['n'] <=> $a['n']; });
$accessSlices = [
    ['label' => Ui::t('Can change data (write)'), 'n' => $access['write'], 'cls' => 'd-warn'],
    ['label' => Ui::t('Read only (module scopes)'), 'n' => $access['read'], 'cls' => 'd-1'],
    ['label' => Ui::t('Single endpoints only'), 'n' => $access['endpoint'], 'cls' => 'd-2'],
    ['label' => Ui::t('No scopes'), 'n' => $access['none'], 'cls' => 'd-idle'],
];
$modules = [];
foreach ($catalog->modules() as $m) {
    $modules[] = ['label' => (string) $m['module'], 'n' => count($m['endpoints'])];
}
usort($modules, static function ($a, $b) { return $b['n'] <=> $a['n']; });
$modules = array_slice($modules, 0, 8);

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
?>
<div class="d-flex flex-wrap justify-content-between align-items-start gap-2">
<div><h1><?= Ui::e(Ui::t('Dashboard')) ?></h1><p class="sub"><?= Ui::e(Ui::t('Overview of clients, tokens and security events. Times are UTC.')) ?></p></div>
<?php if ($isAdmin): ?><a class="btn btn-primary" href="<?= Ui::e(Ui::url('/clients/new')) ?>">+ <?= Ui::e(Ui::t('New client')) ?></a><?php endif; ?>
</div>

<nav class="d-flex flex-wrap justify-content-between align-items-start gap-2" aria-label="<?= Ui::e(Ui::t('Time range')) ?>">
<div class="seg">
<?php foreach ($rangeLabels as $k => $label): ?><a href="<?= Ui::e(Ui::url($k === '7d' ? '/' : '/?range=' . $k)) ?>"<?= $k === $rangeKey ? ' aria-current="true"' : '' ?>><?= Ui::e($label) ?></a><?php endforeach; ?>
</div>
</nav>

<?php if ($data === null): ?>
<div class="card card-body mb-3 sc-warn"><?= Ui::e(Ui::t('Token and failure statistics need the database store and migration 007 (./yii migrate).')) ?></div>
<?php endif; ?>

<section class="kpis" aria-label="<?= Ui::e(Ui::t('Key figures')) ?>">
<a class="kpi" href="<?= Ui::e(Ui::url('/clients')) ?>">
<span class="kl"><?= Ui::e(Ui::t('Clients')) ?></span>
<span class="kv"><?= $n($enabled) ?></span>
<span class="ks"><?= Ui::e(Ui::t('active')) ?> · <?= $n($disabled) ?> <?= Ui::e(Ui::t('disabled')) ?></span>
</a>
<a class="kpi" href="<?= Ui::e(Ui::url('/tokens?from=' . $since)) ?>">
<span class="kl"><?= Ui::e(Ui::t('Tokens issued')) ?></span>
<span class="kv"><?= $sum !== null ? $n($sum['issued']['cur']) : '—' ?></span>
<span class="ks"><?= Ui::e($rangeLabels[$rangeKey]) ?></span>
<?= $sum !== null ? $trend($sum['issued'], false) : '' ?>
</a>
<a class="kpi<?= $sum !== null && $sum['denied']['cur'] > 0 ? ' warn' : '' ?>" href="<?= Ui::e(Ui::url('/failures?event=token_denied&from=' . $since)) ?>">
<span class="kl"><?= Ui::e(Ui::t('Denied token requests')) ?></span>
<span class="kv"><?= $sum !== null ? $n($sum['denied']['cur']) : '—' ?></span>
<span class="ks"><?= Ui::e($rangeLabels[$rangeKey]) ?></span>
<?= $sum !== null ? $trend($sum['denied'], true) : '' ?>
</a>
<a class="kpi<?= $sum !== null && $sum['unauthorized']['cur'] > 0 ? ' warn' : '' ?>" href="#unauth">
<span class="kl"><?= Ui::e(Ui::t('Unauthorized attempts')) ?></span>
<span class="kv"><?= $sum !== null ? $n($sum['unauthorized']['cur']) : '—' ?></span>
<span class="ks"><?= Ui::e(Ui::t('issuer and dashboard')) ?> · <?= Ui::e($rangeLabels[$rangeKey]) ?></span>
<?= $sum !== null ? $trend($sum['unauthorized'], true) : '' ?>
</a>
<a class="kpi<?= $sum !== null && $sum['api_denied']['cur'] > 0 ? ' warn' : '' ?>" href="<?= Ui::e(Ui::url('/denials?from=' . $since)) ?>">
<span class="kl"><?= Ui::e(Ui::t('API requests denied')) ?></span>
<span class="kv"><?= $sum !== null ? $n($sum['api_denied']['cur']) : '—' ?></span>
<span class="ks"><?= Ui::e(Ui::t('reported by guards')) ?> · <?= Ui::e($rangeLabels[$rangeKey]) ?></span>
<?= $sum !== null ? $trend($sum['api_denied'], true) : '' ?>
</a>
<a class="kpi" href="<?= Ui::e(Ui::url('/tokens?status=revoked')) ?>">
<span class="kl"><?= Ui::e(Ui::t('Revocations')) ?></span>
<span class="kv"><?= $n($revokedClients) ?></span>
<span class="ks"><?= Ui::e(Ui::t('clients revoked')) ?> · <?= $c !== null ? $n($c['revoked_tokens_live']) : '—' ?> <?= Ui::e(Ui::t('single tokens still listed')) ?></span>
</a>
<a class="kpi<?= $activeKey === null || ($keyAge !== null && $keyAge >= $rotationDays) ? ' warn' : '' ?>" href="<?= Ui::e(Ui::url('/keys')) ?>">
<span class="kl"><?= Ui::e(Ui::t('Active signing key')) ?></span>
<?php if ($activeKey === null): ?>
<span class="kv">—</span><span class="ks"><?= Ui::e(Ui::t('No active key recorded.')) ?></span>
<?php else: ?>
<span class="kv"><?= Ui::e(Ui::t('{n} days', ['n' => (int) $keyAge])) ?></span>
<span class="ks" dir="ltr"><code><?= Ui::e($activeKey['kid']) ?></code></span>
<?php if ($keyAge >= $rotationDays): ?><span class="ks wtxt">⚠ <?= Ui::e(Ui::t('Rotation due (every {n} days).', ['n' => $rotationDays])) ?></span><?php endif; ?>
<?php endif; ?>
</a>
<a class="kpi" href="<?= Ui::e(Ui::url($isAdmin ? '/admins' : '/audit')) ?>">
<span class="kl"><?= Ui::e(Ui::t('Admin users')) ?></span>
<span class="kv"><?= $n(count($admins)) ?></span>
<span class="ks"><?= $n($adminCount) ?> <?= Ui::e(Ui::t('admins')) ?> · <?= $n($viewerCount) ?> <?= Ui::e(Ui::t('viewers')) ?><?= $disabledAdmins > 0 ? ' · ' . $n($disabledAdmins) . ' ' . Ui::e(Ui::t('disabled')) : '' ?></span>
</a>
<a class="kpi<?= $catalog->isEmpty() ? ' warn' : '' ?>" href="<?= Ui::e(Ui::url('/scopes')) ?>">
<span class="kl"><?= Ui::e(Ui::t('Scope catalog')) ?></span>
<?php if ($catalog->isEmpty()): ?>
<span class="kv">—</span><span class="ks"><?= Ui::e(Ui::t('Not imported yet.')) ?></span>
<?php else: ?>
<span class="kv"><?= $n($catalog->endpointCount()) ?></span>
<span class="ks"><?= Ui::e(Ui::t('endpoints in {m} modules', ['m' => count($catalog->modules())])) ?><?= $catalog->importedAt() ? ' · <span dir="ltr">' . Ui::e(gmdate('Y-m-d', (int) $catalog->importedAt())) . '</span>' : '' ?></span>
<?php endif; ?>
</a>
</section>

<?php if ($data !== null): ?>
<div class="card card-body mb-3">
<h2><?= Ui::e(Ui::t('Tokens issued vs denied')) ?> · <?= Ui::e($rangeLabels[$rangeKey]) ?></h2>
<?= Charts::daily($data['series'], $rtl, 'chart-daily') ?>
</div>

<div class="grid3">
<div class="card card-body mb-3">
<h2><?= Ui::e(Ui::t('Clients by status')) ?></h2>
<?= Charts::donut($statusSlices, number_format(count($clients)), Ui::t('clients'), Ui::t('Clients by status')) ?>
</div>
<div class="card card-body mb-3">
<h2><?= Ui::e(Ui::t('Access level')) ?></h2>
<?= Charts::donut($accessSlices, number_format($access['write']), Ui::t('can write'), Ui::t('Access level')) ?>
</div>
<div class="card card-body mb-3">
<h2><?= Ui::e(Ui::t('Unauthorized attempts by type')) ?></h2>
<?php
$unauthSlices = [];
$palette = ['d-1', 'd-2', 'd-3', 'd-4', 'd-5'];
$rows = array_values(array_filter($data['unauthorized'], static function ($u) { return $u['n'] > 0; }));
usort($rows, static function ($a, $b) { return $b['n'] <=> $a['n']; });
$other = 0;
foreach ($rows as $k => $u) {
    if ($k < 4) {
        $unauthSlices[] = ['label' => $unauthLabels[$u['key']] ?? $u['key'], 'n' => $u['n'], 'cls' => $palette[$k], 'href' => Ui::url('/' . $u['page'] . '?' . http_build_query($u['query']))];
    } else {
        $other += $u['n'];
    }
}
if ($other > 0) {
    $unauthSlices[] = ['label' => Ui::t('Other'), 'n' => $other, 'cls' => 'd-idle'];
}
?>
<?= Charts::donut($unauthSlices, $sum !== null ? number_format($sum['unauthorized']['cur']) : '0', Ui::t('attempts'), Ui::t('Unauthorized attempts by type'), Ui::t('No attempts without permission in this period.')) ?>
</div>
</div>

<div class="card card-body mb-3">
<h2><?= Ui::e(Ui::t('Denial rate')) ?> · <?= Ui::e($rangeLabels[$rangeKey]) ?></h2>
<?= Charts::rate($data['series'], $rtl, 'chart-rate') ?>
</div>

<?php if (!$catalog->isEmpty()): ?>
<div class="grid2">
<div class="card card-body mb-3">
<h2><?= Ui::e(Ui::t('Clients by catalog coverage')) ?></h2>
<?= Charts::ranked(array_slice($coverage, 0, 8), $rtl, 'issued', Ui::t('Client'), Ui::t('No clients yet. Create one to issue it a secret.')) ?>
</div>
<div class="card card-body mb-3">
<h2><?= Ui::e(Ui::t('Largest modules in the scope catalog')) ?></h2>
<?= Charts::ranked($modules, $rtl, 'mod', Ui::t('Module'), Ui::t('The scope catalog is empty.')) ?>
</div>
</div>
<?php endif; ?>

<div class="grid2">
<div class="card card-body mb-3" id="unauth">
<div class="d-flex flex-wrap justify-content-between align-items-start gap-2"><h2><?= Ui::e(Ui::t('Unauthorized attempts')) ?></h2><a class="small" href="<?= Ui::e(Ui::url('/failures?from=' . $since)) ?>"><?= Ui::e(Ui::t('All failures')) ?></a></div>
<ul class="unauth">
<?php foreach ($data['unauthorized'] as $u): ?>
<li<?= $u['n'] === 0 ? ' class="zero"' : '' ?>><a href="<?= Ui::e(Ui::url('/' . $u['page'] . '?' . http_build_query($u['query']))) ?>"><?= Ui::e($unauthLabels[$u['key']] ?? $u['key']) ?></a><span class="n"><?= $n($u['n']) ?></span></li>
<?php endforeach; ?>
</ul>
</div>
<div class="card card-body mb-3">
<h2><?= Ui::e(Ui::t('Top offending IPs')) ?></h2>
<?= Charts::ranked(array_map(static function ($r) use ($since) { return $r + ['href' => Ui::url('/failures?ip=' . rawurlencode($r['label']) . '&from=' . $since)]; }, $data['offenders']['ips']), $rtl, 'denied', 'IP', Ui::t('No attempts without permission in this period.')) ?>
<h2><?= Ui::e(Ui::t('Top offending clients')) ?></h2>
<?= Charts::ranked(array_map(static function ($r) use ($since) { return $r + ['href' => Ui::url('/failures?client=' . rawurlencode($r['label']) . '&from=' . $since)]; }, $data['offenders']['clients']), $rtl, 'denied', Ui::t('Client'), Ui::t('No attempts without permission in this period.')) ?>
<?php if ($data['offenders']['api_clients'] !== []): ?>
<h2><?= Ui::e(Ui::t('Clients most denied by the API guards')) ?></h2>
<?= Charts::ranked(array_map(static function ($r) use ($since) { return $r + ['href' => Ui::url('/denials?client=' . rawurlencode($r['label']) . '&from=' . $since)]; }, $data['offenders']['api_clients']), $rtl, 'denied', Ui::t('Client'), '') ?>
<?php endif; ?>
</div>
</div>

<div class="grid2">
<div class="card card-body mb-3">
<h2><?= Ui::e(Ui::t('Top clients by tokens')) ?></h2>
<?= Charts::ranked(array_map(static function ($r) use ($since) { return $r + ['href' => Ui::url('/tokens?client=' . rawurlencode($r['label']) . '&from=' . $since)]; }, $data['topClients']), $rtl, 'issued', Ui::t('Client'), Ui::t('No tokens issued in this period.')) ?>
</div>
<div class="card card-body mb-3">
<h2><?= Ui::e(Ui::t('Top denial reasons')) ?></h2>
<?= Charts::ranked(array_map(static function ($r) use ($since) { return $r + ['href' => Ui::url('/failures?event=token_denied&reason=' . rawurlencode($r['label']) . '&from=' . $since)]; }, $data['topReasons']), $rtl, 'denied', Ui::t('Reason'), Ui::t('No denied requests in this period.')) ?>
</div>
</div>

<div class="grid2">
<div class="card card-body mb-3">
<div class="d-flex flex-wrap justify-content-between align-items-start gap-2"><h2><?= Ui::e(Ui::t('Latest failures')) ?></h2><a class="small" href="<?= Ui::e(Ui::url('/failures')) ?>"><?= Ui::e(Ui::t('All failures')) ?></a></div>
<?php if ($data['denials'] === []): ?><p class="muted small"><?= Ui::e(Ui::t('Nothing in this period.')) ?></p><?php else: ?>
<ul class="feed">
<?php foreach ($data['denials'] as $r): ?>
<li><a href="<?= Ui::e(Ui::url($link($r))) ?>"><code><?= Ui::e($r['event']) ?></code> <span class="muted"><?= Ui::e($r['reason'] ?? '') ?></span></a>
<span class="meta"><span dir="ltr"><?= Ui::e(gmdate('m-d H:i', (int) $r['at'])) ?></span><?= $r['client_id'] !== null ? ' · <code>' . Ui::e($r['client_id']) . '</code>' : '' ?><?= $r['ip'] !== null ? ' · <span dir="ltr">' . Ui::e($r['ip']) . '</span>' : '' ?></span></li>
<?php endforeach; ?>
</ul>
<?php endif; ?>
</div>
<div class="card card-body mb-3">
<div class="d-flex flex-wrap justify-content-between align-items-start gap-2"><h2><?= Ui::e(Ui::t('Latest admin actions')) ?></h2><a class="small" href="<?= Ui::e(Ui::url('/audit')) ?>"><?= Ui::e(Ui::t('Audit log')) ?></a></div>
<?php if ($data['actions'] === []): ?><p class="muted small"><?= Ui::e(Ui::t('Nothing in the last 30 days.')) ?></p><?php else: ?>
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
