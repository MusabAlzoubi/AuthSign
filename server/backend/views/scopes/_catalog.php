<?php
/**
 * The catalog as Swagger-style module cards (shared by the catalog page, the scope
 * picker and a client's "what it can reach" view). Every value from the catalog is
 * untrusted (it came from an uploaded document) and is escaped with Ui::e().
 * Without JavaScript every card is open and everything is readable; scope-picker.js
 * adds collapsing, search, the version filter and (mode "pick") the toggles.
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
?>
<div class="sc" data-sc="<?= Ui::e($mode) ?>" id="<?= Ui::e($prefix) ?>">
<div class="sc-tools" hidden>
<div class="sc-field sc-grow">
<label for="<?= Ui::e($prefix) ?>-q"><?= Ui::e(Ui::t('Search modules and endpoints')) ?></label>
<input id="<?= Ui::e($prefix) ?>-q" class="sc-q" type="search" autocomplete="off" placeholder="<?= Ui::e(Ui::t('Module, path or summary')) ?>">
</div>
<?php if (count($versions) > 1): ?>
<div class="sc-field">
<label for="<?= Ui::e($prefix) ?>-v"><?= Ui::e(Ui::t('Version')) ?></label>
<select id="<?= Ui::e($prefix) ?>-v" class="sc-v" dir="ltr">
<option value=""><?= Ui::e(Ui::t('All versions')) ?></option>
<?php foreach ($versions as $v): ?>
<option value="<?= Ui::e($v) ?>"><?= Ui::e($v) ?></option>
<?php endforeach; ?>
</select>
</div>
<?php endif; ?>
<div class="sc-field sc-btns">
<button type="button" class="btn ghost sm sc-expand"><?= Ui::e(Ui::t('Expand all')) ?></button>
<button type="button" class="btn ghost sm sc-collapse"><?= Ui::e(Ui::t('Collapse all')) ?></button>
</div>
</div>
<p class="sc-none muted" hidden role="status"><?= Ui::e(Ui::t('Nothing matches the search.')) ?></p>
<div class="sc-mods">
<?php foreach ($catalog->modules() as $m):
    $key = (string) $m['module'];
    $rows = $m['endpoints'];
    if ($reach) {
        $rows = array_values(array_filter($rows, static function (array $e) use ($granted): bool {
            return $granted !== null && $granted->grants((string) $e['scope']);
        }));
        if ($rows === []) {
            continue;
        }
    }
    $counts = ScopeCatalog::methodCounts(['endpoints' => $rows]);
    $bodyId = $prefix . '-b-' . $key;
    $hasRead = $granted !== null && $granted->grants($key . ':read');
    $hasWrite = $granted !== null && $granted->grants($key . ':write');
?>
<section class="sc-mod" data-module="<?= Ui::e($key) ?>" data-name="<?= Ui::e(mb_strtolower($key . ' ' . $m['name'])) ?>">
<div class="sc-head">
<h3 class="sc-h"><button type="button" class="sc-tg" aria-expanded="true" aria-controls="<?= Ui::e($bodyId) ?>"><span class="sc-chev" aria-hidden="true"></span><span class="sc-name"><?= Ui::e($m['name']) ?></span><?php if (mb_strtolower((string) $m['name']) !== $key): ?> <code class="sc-key" dir="ltr"><?= Ui::e($key) ?></code><?php endif; ?></button></h3>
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
    $on = $granted !== null && $granted->grants((string) $e['scope']);
?>
<li class="op m-<?= Ui::e($method) ?><?= $on ? ' on' : '' ?><?= $e['deprecated'] ? ' dep' : '' ?><?= !empty($e['suspect']) ? ' sus' : '' ?>" dir="ltr" data-scope="<?= Ui::e($e['scope']) ?>" data-v="<?= Ui::e($e['version']) ?>"><span class="mb"><?= Ui::e($e['method']) ?></span><code class="p"<?= !empty($e['route']) ? ' title="' . Ui::e(Ui::t('Guard route: {route}', ['route' => $e['route']])) . '"' : '' ?>><?= str_replace('/', '/<wbr>', Ui::e($e['path'])) ?></code><span class="s" dir="auto"<?= (string) $e['description'] !== '' ? ' title="' . Ui::e($e['description']) . '"' : '' ?>><?= Ui::e($e['summary']) ?></span><?php if (!empty($e['override'])): ?><span class="bdg ovr" title="<?= Ui::e(Ui::t('Route override: the guard requires {scope} instead of {base}', ['scope' => $e['override'], 'base' => $e['base_scope'] ?? ''])) ?>"><?= Ui::e(Ui::t('override')) ?></span><?php endif; ?><?php if (!empty($e['suspect'])): ?><span class="bdg sus" title="<?= Ui::e(Ui::t('This GET looks like it changes data, but a :read scope is enough. Review it under Route overrides.')) ?>">⚠ <?= Ui::e(Ui::t('GET may write')) ?></span><?php endif; ?><code class="need" title="<?= Ui::e(Ui::t('Scope this endpoint needs')) ?>"><?= Ui::e($e['scope']) ?></code></li>
<?php endforeach; ?>
</ul>
</section>
<?php endforeach; ?>
</div>
</div>
