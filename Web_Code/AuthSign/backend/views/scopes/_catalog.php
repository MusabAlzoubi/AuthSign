<?php
/**
 * The catalog as a compact permission list (shared by the catalog page, the scope
 * picker and a client's "what it can reach" view). Every value from the catalog is
 * untrusted (it came from an uploaded document) and is escaped with Ui::e().
 * Without JavaScript every module is open and everything is readable; scope-picker.js
 * adds collapsing, search, filters and (mode "pick") the checkboxes' behaviour.
 *
 * @var yii\web\View $this
 * @var AuthSign\Scope\Catalog\ScopeCatalog $catalog
 * @var string $mode browse | pick | reach
 * @var AuthSign\Scope\Scope|null $granted scopes to highlight (pick: current selection; reach: the client's)
 * @var string $prefix unique id prefix for this block on the page
 */

use AuthSign\Scope\Catalog\ScopeCatalog;
use backend\components\Ui;

$granted = $granted ?? null;
$pick = $mode === 'pick';
$reach = $mode === 'reach';
$versions = $catalog->versions();
$methods = [];
foreach ($catalog->modules() as $m) {
    foreach (ScopeCatalog::methodCounts($m) as $method => $n) {
        $methods[(string) $method] = true;
    }
}
$hintId = $prefix . '-ephint';
?>
<div class="sc" data-sc="<?= Ui::e($mode) ?>" id="<?= Ui::e($prefix) ?>"
 data-t-count="<?= Ui::e(Ui::t('{n} endpoints in {m} modules match', ['n' => '%n', 'm' => '%m'])) ?>"
 data-t-of="<?= Ui::e(Ui::t('{x} of {y} endpoints granted', ['x' => '%x', 'y' => '%y'])) ?>">
<div class="sc-tools" hidden>
<div class="sc-search">
<label for="<?= Ui::e($prefix) ?>-q" class="sc-search-l"><?= Ui::e(Ui::t('Search permissions')) ?></label>
<input id="<?= Ui::e($prefix) ?>-q" class="form-control sc-q" type="search" autocomplete="off" spellcheck="false" placeholder="<?= Ui::e(Ui::t('Module, path, summary, route or method — press / to search')) ?>" aria-describedby="<?= Ui::e($prefix) ?>-count">
<p id="<?= Ui::e($prefix) ?>-count" class="sc-count small muted" role="status" aria-live="polite"></p>
</div>
<div class="sc-filters" role="group" aria-label="<?= Ui::e(Ui::t('Filter endpoints')) ?>">
<button type="button" class="sc-f" data-f="all" aria-pressed="true"><?= Ui::e(Ui::t('All')) ?></button>
<?php if ($pick): ?><button type="button" class="sc-f" data-f="sel" aria-pressed="false"><?= Ui::e(Ui::t('Selected only')) ?></button><?php endif; ?>
<button type="button" class="sc-f" data-f="read" aria-pressed="false"><?= Ui::e(Ui::t('Read (GET)')) ?></button>
<button type="button" class="sc-f" data-f="write" aria-pressed="false"><?= Ui::e(Ui::t('Write (non-GET)')) ?></button>
<button type="button" class="sc-f" data-f="unlinked" aria-pressed="false"><?= Ui::e(Ui::t('Not linked')) ?></button>
<?php if (count($methods) > 1): ?>
<span class="sc-sel"><select class="form-select sc-m" dir="ltr" aria-label="<?= Ui::e(Ui::t('HTTP method')) ?>">
<option value=""><?= Ui::e(Ui::t('Any method')) ?></option>
<?php foreach (array_keys($methods) as $method): ?><option value="<?= Ui::e($method) ?>"><?= Ui::e($method) ?></option><?php endforeach; ?>
</select></span>
<?php endif; ?>
<?php if (count($versions) > 1): ?>
<span class="sc-sel"><select class="form-select sc-v" dir="ltr" aria-label="<?= Ui::e(Ui::t('Version')) ?>">
<option value=""><?= Ui::e(Ui::t('All versions')) ?></option>
<?php foreach ($versions as $v): ?>
<option value="<?= Ui::e($v) ?>"><?= Ui::e($v) ?></option>
<?php endforeach; ?>
</select></span>
<?php endif; ?>
<span class="sc-btns">
<button type="button" class="btn btn-outline-secondary btn-sm sc-expand"><?= Ui::e(Ui::t('Expand all')) ?></button>
<button type="button" class="btn btn-outline-secondary btn-sm sc-collapse"><?= Ui::e(Ui::t('Collapse all')) ?></button>
</span>
</div>
</div>
<?php if ($pick): ?>
<p id="<?= Ui::e($hintId) ?>" class="sc-ephint small muted"><?= Ui::e(Ui::t('Tick an endpoint to grant only that endpoint (every HTTP method of its guard route). A module scope covers all its endpoints. Greyed-out endpoints have no linked guard route yet and can only be granted with their module scope.')) ?></p>
<?php endif; ?>
<p class="sc-none muted" hidden role="status"><?= Ui::e(Ui::t('Nothing matches the search.')) ?></p>
<div class="sc-mods">
<?php foreach ($catalog->modules() as $m):
    $key = (string) $m['module'];
    $rows = $m['endpoints'];
    if ($reach) {
        $rows = array_values(array_filter($rows, static function (array $e) use ($granted): bool {
            return $granted !== null && ScopeCatalog::reaches($granted, $e);
        }));
        if ($rows === []) {
            continue;
        }
    }
    $counts = ScopeCatalog::methodCounts(['endpoints' => $rows]);
    $bodyId = $prefix . '-b-' . $key;
    $hasRead = $granted !== null && $granted->grants($key . ':read');
    $hasWrite = $granted !== null && $granted->grants($key . ':write');
    $reached = 0;
    foreach ($rows as $e) {
        $reached += ($granted !== null && ScopeCatalog::reaches($granted, $e)) ? 1 : 0;
    }
?>
<section class="sc-mod" data-module="<?= Ui::e($key) ?>" data-name="<?= Ui::e(mb_strtolower($key . ' ' . $m['name'])) ?>">
<div class="sc-head">
<?php if ($pick): ?>
<input type="checkbox" class="sc-all" data-module="<?= Ui::e($key) ?>"<?= $reached === count($rows) && $rows !== [] ? ' checked' : '' ?> aria-label="<?= Ui::e(Ui::t('Whole module {module} (grants {scope})', ['module' => $m['name'], 'scope' => $key . ':write'])) ?>" title="<?= Ui::e(Ui::t('Whole module {module} (grants {scope})', ['module' => $m['name'], 'scope' => $key . ':write'])) ?>">
<?php endif; ?>
<h3 class="sc-h"><button type="button" class="sc-tg" aria-expanded="true" aria-controls="<?= Ui::e($bodyId) ?>"><span class="sc-chev" aria-hidden="true"></span><span class="sc-name"><?= Ui::e($m['name']) ?></span><?php if (mb_strtolower((string) $m['name']) !== $key): ?> <code class="sc-key" dir="ltr"><?= Ui::e($key) ?></code><?php endif; ?></button></h3>
<?php if ($pick || $reach): ?>
<span class="sc-of small"><?= Ui::e(Ui::t('{x} of {y} endpoints granted', ['x' => $reached, 'y' => count($m['endpoints'])])) ?></span>
<?php endif; ?>
<span class="sc-counts" dir="ltr">
<?php foreach ($counts as $method => $n): ?><span class="cnt m-<?= Ui::e(strtolower((string) $method)) ?>" title="<?= Ui::e(Ui::t('{n} × {method}', ['n' => $n, 'method' => $method])) ?>"><?= Ui::e($method) ?> <?= (int) $n ?></span><?php endforeach; ?>
</span>
<?php if ($pick): ?>
<span class="sc-sw">
<label class="sc-chk sc-r"><input type="checkbox" data-scope="<?= Ui::e($key . ':read') ?>"<?= $hasRead ? ' checked' : '' ?><?= $hasWrite ? ' disabled' : '' ?>> <?= Ui::e(Ui::t('Read')) ?> <span class="sc-implied"<?= $hasWrite ? '' : ' hidden' ?>><?= Ui::e(Ui::t('(implied by write)')) ?></span></label>
<label class="sc-chk sc-w"><input type="checkbox" data-scope="<?= Ui::e($key . ':write') ?>"<?= $hasWrite ? ' checked' : '' ?>> <?= Ui::e(Ui::t('Write')) ?></label>
</span>
<?php endif; ?>
</div>
<?php if ((string) $m['description'] !== ''): ?>
<p class="sc-desc"><?= Ui::e($m['description']) ?></p>
<?php endif; ?>
<ul class="sc-body" id="<?= Ui::e($bodyId) ?>">
<?php foreach ($rows as $e):
    $method = strtolower((string) $e['method']);
    $ep = ScopeCatalog::endpointScope($e);
    $on = $granted !== null && ScopeCatalog::reaches($granted, $e);
    $byModule = $granted !== null && $granted->grants((string) $e['scope']);
    $byEndpoint = $ep !== null && $granted !== null && in_array($ep, $granted->toArray(), true);
    $label = Ui::t('Only this endpoint: {method} {path}', ['method' => $e['method'], 'path' => $e['path']]);
    $by = ($granted !== null && in_array((string) $e['scope'], $granted->toArray(), true)) ? (string) $e['scope'] : substr((string) $e['scope'], 0, (int) strrpos((string) $e['scope'], ':')) . ':write';
?>
<li class="op m-<?= Ui::e($method) ?><?= $on ? ' on' : '' ?><?= $e['deprecated'] ? ' dep' : '' ?><?= !empty($e['suspect']) ? ' sus' : '' ?><?= $ep === null ? ' nolink' : '' ?>" dir="ltr" data-scope="<?= Ui::e($e['scope']) ?>" data-v="<?= Ui::e($e['version']) ?>" data-m="<?= Ui::e($e['method']) ?>"<?= $ep !== null ? ' data-ep="' . Ui::e($ep) . '"' : '' ?>>
<?php if ($pick): ?>
<?php if ($ep !== null): ?>
<label class="sc-epc"<?= $byModule ? ' title="' . Ui::e(Ui::t('Covered by {scope}', ['scope' => $by])) . '"' : '' ?>><input type="checkbox" class="sc-epi" data-ep="<?= Ui::e($ep) ?>"<?= ($byModule || $byEndpoint) ? ' checked' : '' ?><?= $byModule ? ' disabled' : '' ?> aria-label="<?= Ui::e($label) ?>" data-label="<?= Ui::e($label) ?>" aria-describedby="<?= Ui::e($hintId) ?>"></label>
<?php else: ?>
<label class="sc-epc off" title="<?= Ui::e(Ui::t('No linked guard route: grant it with its module scope')) ?>"><input type="checkbox" disabled aria-label="<?= Ui::e($label . ' — ' . Ui::t('No linked guard route: grant it with its module scope')) ?>"></label>
<?php endif; ?>
<?php endif; ?>
<span class="mb"><?= Ui::e($e['method']) ?></span><span class="op-txt"><span class="op-l1"><code class="p"<?= !empty($e['route']) ? ' title="' . Ui::e(Ui::t('Guard route: {route}', ['route' => $e['route']])) . '"' : '' ?>><?= str_replace('/', '/<wbr>', Ui::e($e['path'])) ?></code><?php if (($e['source'] ?? '') === 'rules'): ?><span class="bdg rules" title="<?= Ui::e(Ui::t('From the API URL rules (main.php); not documented in Swagger')) ?>"><?= Ui::e(Ui::t('not in Swagger')) ?></span><?php endif; ?><?php if (!empty($e['override'])): ?><span class="bdg ovr" title="<?= Ui::e(Ui::t('Route override: the guard requires {scope} instead of {base}', ['scope' => $e['override'], 'base' => $e['base_scope'] ?? ''])) ?>"><?= Ui::e(Ui::t('override')) ?></span><?php endif; ?><?php if (!empty($e['suspect'])): ?><span class="bdg sus" title="<?= Ui::e(Ui::t('This GET looks like it changes data, but a :read scope is enough. Review it under Route overrides.')) ?>">⚠ <?= Ui::e(Ui::t('GET may write')) ?></span><?php endif; ?><?php if ($reach && $byEndpoint && !$byModule): ?><span class="bdg ep"><?= Ui::e(Ui::t('endpoint scope')) ?></span><?php endif; ?></span><span class="op-l2"><span class="s" dir="auto"<?= (string) $e['description'] !== '' ? ' title="' . Ui::e($e['description']) . '"' : '' ?>><?= Ui::e($e['summary']) ?></span><?php if ($ep !== null): ?><code class="rk" title="<?= Ui::e(Ui::t('Guard route')) ?>"><?= Ui::e($ep) ?></code><?php else: ?><span class="rk none"><?= Ui::e(Ui::t('no guard route')) ?></span><?php endif; ?></span></span><code class="need" title="<?= Ui::e(Ui::t('Scope this endpoint needs')) ?>"><?= Ui::e($e['scope']) ?></code></li>
<?php endforeach; ?>
</ul>
</section>
<?php endforeach; ?>
</div>
</div>
