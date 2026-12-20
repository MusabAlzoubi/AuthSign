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
 */

use backend\components\Bootstrap;
use backend\components\Charts;
use backend\components\Ui;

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
    if (strpos($e, 'admin_') === 0 && $e !== 'admin_login_failed' && $e !== 'admin_login_rate_limited') {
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
    if (in_array($e, ['token_denied', 'introspect_denied', 'rate_limited', 'admin_login_failed', 'admin_login_rate_limited'], true)) {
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
<div class="row between">
<div><h1><?= Ui::e(Ui::t('Dashboard')) ?></h1><p class="sub"><?= Ui::e(Ui::t('Overview of clients, tokens and security events. Times are UTC.')) ?></p></div>
<?php if ($isAdmin): ?><a class="btn" href="<?= Ui::e(Ui::url('/clients/new')) ?>">+ <?= Ui::e(Ui::t('New client')) ?></a><?php endif; ?>
</div>

<?php if ($data === null): ?>
<div class="card sc-warn"><?= Ui::e(Ui::t('Token and failure statistics need the database store and migration 007 (./yii migrate).')) ?></div>
<?php endif; ?>

<section class="kpis" aria-label="<?= Ui::e(Ui::t('Key figures')) ?>">
<a class="kpi" href="<?= Ui::e(Ui::url('/clients')) ?>">
<span class="kl"><?= Ui::e(Ui::t('Clients')) ?></span>
<span class="kv"><?= $n($enabled) ?></span>
<span class="ks"><?= Ui::e(Ui::t('active')) ?> · <?= $n($disabled) ?> <?= Ui::e(Ui::t('disabled')) ?></span>
</a>
<a class="kpi" href="<?= Ui::e(Ui::url('/tokens')) ?>">
<span class="kl"><?= Ui::e(Ui::t('Tokens issued')) ?></span>
<span class="kv"><?= $c !== null ? $n($c['issued_24h']) : '—' ?></span>
<span class="ks"><?= Ui::e(Ui::t('last 24 h')) ?> · <?= $c !== null ? $n($c['issued_7d']) : '—' ?> <?= Ui::e(Ui::t('in 7 days')) ?></span>
</a>
<a class="kpi<?= $c !== null && $c['denied_24h'] > 0 ? ' warn' : '' ?>" href="<?= Ui::e(Ui::url('/failures')) ?>">
<span class="kl"><?= Ui::e(Ui::t('Denied token requests')) ?></span>
<span class="kv"><?= $c !== null ? $n($c['denied_24h']) : '—' ?></span>
<span class="ks"><?= Ui::e(Ui::t('last 24 h')) ?> · <?= $c !== null ? $n($c['denied_7d']) : '—' ?> <?= Ui::e(Ui::t('in 7 days')) ?></span>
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
<div class="card">
<h2><?= Ui::e(Ui::t('Tokens issued vs denied, last 14 days')) ?></h2>
<?= Charts::daily($data['daily'], $rtl, 'chart-daily') ?>
</div>

<div class="grid2">
<div class="card">
<h2><?= Ui::e(Ui::t('Top clients by tokens (7 days)')) ?></h2>
<?= Charts::ranked(array_map(static function ($r) { return $r + ['href' => Ui::url('/tokens?client=' . rawurlencode($r['label']))]; }, $data['topClients']), $rtl, 'issued', Ui::t('Client'), Ui::t('No tokens issued in this period.')) ?>
</div>
<div class="card">
<h2><?= Ui::e(Ui::t('Top denial reasons (7 days)')) ?></h2>
<?= Charts::ranked(array_map(static function ($r) { return $r + ['href' => Ui::url('/failures?event=token_denied&reason=' . rawurlencode($r['label']) . '&from=' . gmdate('Y-m-d', time() - 6 * 86400))]; }, $data['topReasons']), $rtl, 'denied', Ui::t('Reason'), Ui::t('No denied requests in this period.')) ?>
</div>
</div>

<div class="grid2">
<div class="card">
<div class="row between"><h2><?= Ui::e(Ui::t('Latest failures')) ?></h2><a class="small" href="<?= Ui::e(Ui::url('/failures')) ?>"><?= Ui::e(Ui::t('All failures')) ?></a></div>
<?php if ($data['denials'] === []): ?><p class="muted small"><?= Ui::e(Ui::t('Nothing in the last 7 days.')) ?></p><?php else: ?>
<ul class="feed">
<?php foreach ($data['denials'] as $r): ?>
<li><a href="<?= Ui::e(Ui::url($link($r))) ?>"><code><?= Ui::e($r['event']) ?></code> <span class="muted"><?= Ui::e($r['reason'] ?? '') ?></span></a>
<span class="meta"><span dir="ltr"><?= Ui::e(gmdate('m-d H:i', (int) $r['at'])) ?></span><?= $r['client_id'] !== null ? ' · <code>' . Ui::e($r['client_id']) . '</code>' : '' ?><?= $r['ip'] !== null ? ' · <span dir="ltr">' . Ui::e($r['ip']) . '</span>' : '' ?></span></li>
<?php endforeach; ?>
</ul>
<?php endif; ?>
</div>
<div class="card">
<div class="row between"><h2><?= Ui::e(Ui::t('Latest admin actions')) ?></h2><a class="small" href="<?= Ui::e(Ui::url('/audit')) ?>"><?= Ui::e(Ui::t('Audit log')) ?></a></div>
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
