<?php
/**
 * @var yii\web\View $this
 * @var array $clients
 * @var AuthSign\Scope\Catalog\ScopeCatalog $catalog
 */

use AuthSign\Scope\Scope;
use backend\components\Ui;

$this->title = Ui::t('Clients');
$canWrite = $this->context->canWrite();
$total = $catalog->isEmpty() ? 0 : $catalog->endpointCount();
?>
<div class="d-flex flex-wrap justify-content-between align-items-start gap-2">
<div><h1><?= Ui::e(Ui::t('Clients')) ?></h1><p class="sub"><?= Ui::e(Ui::t('Registered applications: {n}', ['n' => count($clients)])) ?></p></div>
<?php if ($canWrite): ?><a class="btn btn-primary" href="<?= Ui::e(Ui::url('/clients/new')) ?>">+ <?= Ui::e(Ui::t('New client')) ?></a><?php endif; ?>
</div>

<?php if ($clients === []): ?>
<div class="card card-body mb-3 text-body-secondary"><?= Ui::e(Ui::t('No clients yet. Create one to issue it a secret.')) ?></div>
<?php else: ?>
<div class="cl-tools">
<label class="visually-hidden" for="cl-q"><?= Ui::e(Ui::t('Filter clients')) ?></label>
<input class="form-control form-control-sm" type="search" id="cl-q" data-filter="#cl-grid" placeholder="<?= Ui::e(Ui::t('Filter by id, name or scope')) ?>" autocomplete="off">
<p class="muted small m-0" data-filter-empty hidden><?= Ui::e(Ui::t('No client matches this filter.')) ?></p>
</div>
<div class="cl-grid" id="cl-grid">
<?php foreach ($clients as $c):
    $scopes = array_values((array) $c['scopes']);
    $modules = array_values(array_filter($scopes, [Scope::class, 'isModule']));
    $endpoints = array_values(array_filter($scopes, [Scope::class, 'isEndpoint']));
    $writes = count(array_filter($modules, static function ($s) { return substr($s, -6) === ':write'; }));
    $reach = $total > 0 ? $catalog->coverage(Scope::fromArray($scopes)) : null;
    $pct = $reach !== null ? (int) round(100 * $reach['endpoints'] / $total) : null;
    $href = Ui::url('/clients/' . rawurlencode($c['id']));
    $shown = array_slice($scopes, 0, 4);
    $state = !$c['enabled'] ? 'off' : ($c['revoked_before'] !== null ? 'bad' : 'ok');
?>
<article class="card cl-card cl-<?= $state ?>" data-q="<?= Ui::e(strtolower($c['id'] . ' ' . $c['name'] . ' ' . implode(' ', $scopes))) ?>">
<header class="cl-head">
<span class="cl-ava" aria-hidden="true"><?= Ui::e(strtoupper(substr((string) $c['id'], 0, 1))) ?></span>
<div class="cl-id"><a href="<?= Ui::e($href) ?>"><code><?= Ui::e($c['id']) ?></code></a><span class="muted"><?= Ui::e($c['name']) ?></span></div>
<?= $this->render('_status', ['c' => $c]) ?>
</header>
<dl class="cl-stats">
<div><dt><?= Ui::e(Ui::t('Modules')) ?></dt><dd><?= count($modules) ?></dd></div>
<div><dt><?= Ui::e(Ui::t('Endpoints')) ?></dt><dd><?= count($endpoints) ?></dd></div>
<div><dt><?= Ui::e(Ui::t('TTL')) ?></dt><dd><?= (int) $c['token_ttl'] ?>s</dd></div>
<div><dt><?= Ui::e(Ui::t('Secrets')) ?></dt><dd><?= (int) $c['secret_count'] ?></dd></div>
</dl>
<div class="cl-scopes" dir="ltr">
<?php if ($scopes === []): ?><span class="muted small"><?= Ui::e(Ui::t('No scopes')) ?></span><?php endif; ?>
<?php foreach ($shown as $s): ?><code class="chip<?= substr($s, -6) === ':write' ? ' w' : '' ?>"><?= Ui::e($s) ?></code><?php endforeach; ?>
<?php if (count($scopes) > count($shown)): ?><span class="chip more">+<?= count($scopes) - count($shown) ?></span><?php endif; ?>
</div>
<?php if ($pct !== null): ?>
<div class="cl-cov">
<div class="cl-cov-t"><span><?= Ui::e(Ui::t('Catalog coverage')) ?></span><span dir="ltr"><b><?= (int) $reach['endpoints'] ?></b> / <?= (int) $total ?> · <?= $pct ?>%</span></div>
<svg class="cl-bar" viewBox="0 0 100 6" preserveAspectRatio="none" aria-hidden="true" focusable="false"><rect class="trk" width="100" height="6" rx="3"/><rect class="fil" x="<?= Ui::e((string) (\backend\components\LanguageSelector::isArabic() ? 100 - max(1, $pct) : 0)) ?>" width="<?= max(1, $pct) ?>" height="6" rx="3"/></svg>
</div>
<?php endif; ?>
<footer class="cl-foot">
<?php if ($writes > 0): ?><span class="cl-w"><?= Ui::icon('alert') ?><?= Ui::e(Ui::t('{n} write scopes', ['n' => $writes])) ?></span><?php else: ?><span class="muted small"><?= Ui::e(Ui::t('Read only')) ?></span><?php endif; ?>
<span class="cl-acts">
<a class="btn btn-sm btn-outline-secondary" href="<?= Ui::e($href) ?>"><?= Ui::e(Ui::t('Details')) ?></a>
<a class="btn btn-sm btn-primary" href="<?= Ui::e($href . '#reach') ?>"><?= Ui::e(Ui::t('Scopes')) ?></a>
</span>
</footer>
</article>
<?php endforeach; ?>
</div>
<?php endif; ?>
