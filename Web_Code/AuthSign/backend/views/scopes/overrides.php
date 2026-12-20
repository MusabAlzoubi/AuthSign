<?php
/**
 * Route overrides: GET routes that change data (OBS-SP-01) and other routes whose verb
 * rule is wrong. Keys are the guard's Yii routes, not URL paths.
 *
 * @var yii\web\View $this
 * @var AuthSign\Scope\Catalog\ScopeCatalog $catalog
 * @var array $suggestions
 * @var array $overrides route => row
 * @var array $export route => scope
 * @var int $routesKnown
 */

use AuthSign\Scope\ScopeOverrides;
use backend\components\Ui;

$this->title = Ui::t('Route overrides');
$canWrite = $this->context->canWrite();
$accept = Ui::url('/scopes/overrides/accept');
?>
<div class="d-flex flex-wrap justify-content-between align-items-start gap-2">
<div>
<h1><?= Ui::e(Ui::t('Route overrides')) ?></h1>
<p class="sub"><?= Ui::e(Ui::t('Some API routes change data on GET (e.g. removeItem), so the verb rule would let a :read client call them. An override makes the guard require another scope for that route.')) ?></p>
</div>
<a class="btn btn-outline-secondary" href="<?= Ui::e(Ui::url('/scopes')) ?>"><?= Ui::e(Ui::t('Scope catalog')) ?></a>
</div>

<div class="card card-body mb-3">
<p class="small"><?= Ui::e(Ui::t('Keys are the routes the API guard sees (Yii module/controller/action, lowercased), not URL paths: the URL rule GET Orders/removeItem runs the route orders/item/remove-item.')) ?></p>
<?php if ($routesKnown === 0): ?>
<p class="sc-warn small"><?= Ui::e(Ui::t('The URL-rule route map has not been imported, so catalog URLs cannot be linked to guard routes yet. Run: ./yii scope-catalog/routes /path/to/api')) ?></p>
<?php else: ?>
<p class="muted small"><?= Ui::e(Ui::t('{n} URL rules known.', ['n' => $routesKnown])) ?></p>
<?php endif; ?>
</div>

<div class="card card-body mb-3">
<h2><?= Ui::e(Ui::t('Suggested: GET operations that look like writes')) ?> <span class="badge rounded-pill <?= $suggestions === [] ? 'text-bg-success' : 'text-bg-danger' ?>"><?= count($suggestions) ?></span></h2>
<p class="muted small"><?= Ui::e(Ui::t('Found by action name (delete, save, cancel, send …). Nothing is applied until an admin accepts it. "Reviewed" keeps the verb rule and hides the warning.')) ?></p>
<?php if ($suggestions === []): ?>
<p class="muted"><?= Ui::e(Ui::t('No open suggestions.')) ?></p>
<?php else: ?>
<?php if ($canWrite): ?>
<form method="post" action="<?= Ui::e($accept) ?>" id="sug-bulk">
<?= Ui::csrf() ?>
</form>
<?php endif; ?>
<div class="table-responsive">
<table class="table table-hover align-middle ovr">
<thead><tr><?php if ($canWrite): ?><th><span class="vh"><?= Ui::e(Ui::t('Select')) ?></span></th><?php endif; ?><th><?= Ui::e(Ui::t('Guard route')) ?></th><th><?= Ui::e(Ui::t('Endpoints')) ?></th><th><?= Ui::e(Ui::t('Now')) ?></th><th><?= Ui::e(Ui::t('Suggested')) ?></th><?php if ($canWrite): ?><th></th><?php endif; ?></tr></thead>
<tbody>
<?php foreach ($suggestions as $i => $s): $id = 'sug-' . $i; ?>
<tr>
<?php if ($canWrite): ?>
<td><?php if ($s['route'] !== null): ?><input type="checkbox" form="sug-bulk" name="routes[]" value="<?= Ui::e($s['route']) ?>" id="<?= Ui::e($id) ?>" aria-label="<?= Ui::e(Ui::t('Select {route}', ['route' => $s['route']])) ?>"><?php endif; ?></td>
<?php endif; ?>
<td dir="ltr"><?php if ($s['route'] !== null): ?><code><?= Ui::e($s['route']) ?></code><?php else: ?><span class="sc-warn small"><?= Ui::e(Ui::t('route unknown')) ?></span><?php endif; ?></td>
<td dir="ltr"><?php foreach ($s['paths'] as $p): ?><div class="op-mini"><span class="cnt m-<?= Ui::e(strtolower($s['method'])) ?>"><?= Ui::e($s['method']) ?></span> <code><?= str_replace('/', '/<wbr>', Ui::e($p)) ?></code></div><?php endforeach; ?></td>
<td dir="ltr"><code><?= Ui::e($s['base_scope']) ?></code></td>
<td dir="ltr"><code class="chip warn"><?= Ui::e($s['suggested']) ?></code></td>
<?php if ($canWrite): ?>
<td class="nowrap"><?php if ($s['route'] !== null): ?>
<button class="btn btn-primary btn-sm" type="submit" form="<?= Ui::e($id) ?>-w"><?= Ui::e(Ui::t('Require write')) ?></button>
<button class="btn btn-outline-secondary btn-sm" type="submit" form="<?= Ui::e($id) ?>-r"><?= Ui::e(Ui::t('Reviewed')) ?></button>
<?php endif; ?></td>
<?php endif; ?>
</tr>
<?php endforeach; ?>
</tbody>
</table>
</div>
<?php if ($canWrite): ?>
<div class="d-flex flex-wrap align-items-center gap-2 actions">
<button class="btn btn-primary" type="submit" form="sug-bulk" name="as" value="write"><?= Ui::e(Ui::t('Require write for the selected')) ?></button>
<button class="btn btn-outline-secondary" type="submit" form="sug-bulk" name="as" value="reviewed"><?= Ui::e(Ui::t('Mark the selected as reviewed')) ?></button>
</div>
<?php foreach ($suggestions as $i => $s): if ($s['route'] === null) { continue; } foreach (['w' => 'write', 'r' => 'reviewed'] as $k => $as): ?>
<form method="post" action="<?= Ui::e($accept) ?>" id="sug-<?= $i ?>-<?= $k ?>" hidden><?= Ui::csrf() ?><input type="hidden" name="routes[]" value="<?= Ui::e($s['route']) ?>"><input type="hidden" name="as" value="<?= $as ?>"></form>
<?php endforeach; endforeach; ?>
<?php endif; ?>
<?php endif; ?>
</div>

<div class="card card-body mb-3">
<h2><?= Ui::e(Ui::t('Overrides')) ?> <span class="badge rounded-pill text-bg-info"><?= count($overrides) ?></span></h2>
<?php if ($overrides === []): ?>
<p class="muted"><?= Ui::e(Ui::t('No overrides yet: every route needs the scope its HTTP verb implies.')) ?></p>
<?php else: ?>
<div class="table-responsive">
<table class="table table-hover align-middle">
<thead><tr><th><?= Ui::e(Ui::t('Guard route')) ?></th><th><?= Ui::e(Ui::t('Required scope')) ?></th><th><?= Ui::e(Ui::t('Reason')) ?></th><th><?= Ui::e(Ui::t('By')) ?></th><th><?= Ui::e(Ui::t('When (UTC)')) ?></th><?php if ($canWrite): ?><th></th><?php endif; ?></tr></thead>
<tbody>
<?php foreach ($overrides as $o): ?>
<tr>
<td dir="ltr"><code><?= Ui::e($o['route']) ?></code></td>
<td dir="ltr"><?php if ($o['scope'] !== null): ?><code class="chip ovr"><?= Ui::e($o['scope']) ?></code><?php else: ?><span class="muted small"><?= Ui::e(Ui::t('reviewed: verb rule kept')) ?></span><?php endif; ?></td>
<td><?= Ui::e($o['reason']) ?></td>
<td><?= Ui::e($o['created_by']) ?></td>
<td class="muted" dir="ltr"><?= Ui::e(gmdate('Y-m-d H:i', (int) $o['created_at'])) ?></td>
<?php if ($canWrite): ?>
<td><form class="inline" method="post" action="<?= Ui::e(Ui::url('/scopes/overrides/delete')) ?>" data-confirm="<?= Ui::e(Ui::t('Remove this override? The route goes back to the verb rule once the API config is updated.')) ?>"><?= Ui::csrf() ?><input type="hidden" name="route" value="<?= Ui::e($o['route']) ?>"><button class="btn btn-outline-secondary btn-sm" type="submit"><?= Ui::e(Ui::t('Remove')) ?></button></form></td>
<?php endif; ?>
</tr>
<?php endforeach; ?>
</tbody>
</table>
</div>
<?php endif; ?>
<?php if ($canWrite): ?>
<details class="sc-adv">
<summary><?= Ui::e(Ui::t('Add an override by hand')) ?></summary>
<form method="post" action="<?= Ui::e(Ui::url('/scopes/overrides')) ?>">
<?= Ui::csrf() ?>
<label class="form-label" for="ovr-route"><?= Ui::e(Ui::t('Guard route (module/controller/action)')) ?></label>
<input class="form-control" id="ovr-route" type="text" name="route" dir="ltr" required maxlength="<?= ScopeOverrides::MAX_ROUTE ?>" placeholder="orders/item/remove-item">
<label class="form-label" for="ovr-scope"><?= Ui::e(Ui::t('Required scope')) ?> <span class="muted">(<?= Ui::e(Ui::t('empty = reviewed, keep the verb rule')) ?>)</span></label>
<input class="form-control" id="ovr-scope" type="text" name="scope" dir="ltr" placeholder="orders:write">
<label class="form-label" for="ovr-reason"><?= Ui::e(Ui::t('Reason')) ?></label>
<input class="form-control" id="ovr-reason" type="text" name="reason" maxlength="190">
<div class="actions"><button class="btn btn-primary" type="submit"><?= Ui::e(Ui::t('Save override')) ?></button></div>
</form>
</details>
<?php endif; ?>
</div>

<div class="card card-body mb-3">
<h2><?= Ui::e(Ui::t('Export for the API guard')) ?></h2>
<p class="muted small"><?= Ui::e(Ui::t('The dashboard does not change the API. Put this map in the ClientTokenFilter config of the API: the PHP array as scopeOverrides, or the JSON file as scopeOverridesFile. Same output: ./yii scope-catalog/overrides --format=php|json')) ?></p>
<?php foreach (['php' => ScopeOverrides::toPhp($export), 'json' => ScopeOverrides::toJson($export)] as $fmt => $text): ?>
<div class="d-flex flex-wrap justify-content-between align-items-start gap-2"><label class="form-label" for="ovr-<?= $fmt ?>"><?= $fmt === 'php' ? 'PHP (scopeOverrides)' : 'JSON (scopeOverridesFile)' ?></label>
<button class="btn btn-outline-secondary btn-sm" type="button" data-copy="ovr-<?= $fmt ?>" data-copied="<?= Ui::e(Ui::t('Copied')) ?>" hidden><?= Ui::e(Ui::t('Copy config')) ?></button></div>
<textarea id="ovr-<?= $fmt ?>" class="form-control code" readonly dir="ltr" rows="<?= min(14, count($export) + 5) ?>"><?= Ui::e($text) ?></textarea>
<?php endforeach; ?>
</div>
