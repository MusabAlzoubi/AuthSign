<?php
/**
 * @var yii\web\View $this
 * @var AuthSign\Scope\Catalog\ScopeCatalog $catalog
 * @var array|null $report the last import's report (shown once)
 * @var int $maxBytes
 */

use backend\components\Ui;
use backend\controllers\ScopesController;

$this->title = Ui::t('Import scope catalog');
$reason = static function (string $r): string {
    if (strncmp($r, 'duplicate of ', 13) === 0) {
        return Ui::t('duplicate of {x}', ['x' => substr($r, 13)]);
    }
    $known = [
        'path item is not an object' => Ui::t('path item is not an object'),
        'operation is not an object' => Ui::t('operation is not an object'),
        'no valid scope for this route' => Ui::t('no valid scope for this route'),
        'no HTTP operations' => Ui::t('no HTTP operations'),
        'path does not start with "/"' => Ui::t('path does not start with "/"'),
        'path is too long' => Ui::t('path is too long'),
        'path has unexpected characters' => Ui::t('path has unexpected characters'),
        'path has a dot segment' => Ui::t('path has a dot segment'),
        'no module segment' => Ui::t('no module segment'),
        'module segment is not a valid scope module' => Ui::t('module segment is not a valid scope module'),
        'no tags' => Ui::t('no tags'),
        'no action after the module' => Ui::t('no action after the module'),
    ];

    return $known[$r] ?? $r;
};
?>
<h1><?= Ui::e(Ui::t('Import scope catalog')) ?></h1>
<p class="sub"><?= Ui::e(Ui::t('Upload the API\'s OpenAPI JSON (e.g. swagger.json). The import replaces the whole catalog. Clients\' scopes are not changed.')) ?></p>

<?php if ($report !== null): ?>
<div class="card card-body mb-3 sc-report" role="status">
<h2><?= Ui::e(Ui::t('Import report')) ?></h2>
<dl class="kv">
<dt><?= Ui::e(Ui::t('Source:')) ?></dt><dd><code dir="ltr"><?= Ui::e($report['source']) ?></code></dd>
<dt><?= Ui::e(Ui::t('Modules')) ?></dt><dd><?= (int) $report['modules'] ?></dd>
<dt><?= Ui::e(Ui::t('Endpoints')) ?></dt><dd><?= (int) $report['endpoints'] ?></dd>
<dt><?= Ui::e(Ui::t('Versions')) ?></dt><dd dir="ltr"><?php foreach ((array) $report['versions'] as $v => $n): ?><code><?= Ui::e($v === '' ? '—' : $v) ?></code> <?= (int) $n ?> &nbsp;<?php endforeach; ?></dd>
<dt><?= Ui::e(Ui::t('Skipped')) ?></dt><dd><?= (int) $report['skipped_count'] ?></dd>
<dt><?= Ui::e(Ui::t('Warnings')) ?></dt><dd><?= (int) $report['warning_count'] ?></dd>
<?php if ($report['added'] !== []): ?>
<dt><?= Ui::e(Ui::t('New modules')) ?></dt><dd dir="ltr"><?php foreach ($report['added'] as $k): ?><code><?= Ui::e($k) ?></code> <?php endforeach; ?></dd>
<?php endif; ?>
<?php if ($report['removed'] !== []): ?>
<dt><?= Ui::e(Ui::t('Removed modules')) ?></dt><dd dir="ltr"><?php foreach ($report['removed'] as $k): ?><code><?= Ui::e($k) ?></code> <?php endforeach; ?></dd>
<?php endif; ?>
</dl>
<?php if ($report['clients_outside'] !== []): ?>
<div class="alert alert-warning" role="alert"><?= Ui::e(Ui::t('These clients have scopes whose module is not in the new catalog (nothing was changed; review them):')) ?></div>
<ul class="plain">
<?php foreach ($report['clients_outside'] as $client => $scopes): ?>
<li><a href="<?= Ui::e(Ui::url('/clients/' . rawurlencode((string) $client))) ?>"><code><?= Ui::e($client) ?></code></a> — <span dir="ltr"><?php foreach ($scopes as $s): ?><code class="chip warn"><?= Ui::e($s) ?></code> <?php endforeach; ?></span></li>
<?php endforeach; ?>
</ul>
<?php endif; ?>
<?php if (!empty($report['suggestion_count'])): ?>
<p class="sc-warn"><?= Ui::e(Ui::t('{n} GET operation(s) look like writes and have no override.', ['n' => (int) $report['suggestion_count']])) ?> <a href="<?= Ui::e(Ui::url('/scopes/overrides')) ?>"><?= Ui::e(Ui::t('Review route overrides')) ?></a></p>
<?php endif; ?>
<?php foreach (['skipped' => Ui::t('Skipped paths (not imported)'), 'warnings' => Ui::t('Imported with warnings')] as $list => $title): if ($report[$list] === []) { continue; } ?>
<h3><?= Ui::e($title) ?><?php if ((int) $report[$list === 'skipped' ? 'skipped_count' : 'warning_count'] > count($report[$list])): ?> <span class="muted small">(<?= Ui::e(Ui::t('first {n} shown', ['n' => count($report[$list])])) ?>)</span><?php endif; ?></h3>
<div class="table-responsive">
<table class="table table-hover align-middle">
<thead><tr><th><?= Ui::e(Ui::t('Method')) ?></th><th><?= Ui::e(Ui::t('Path')) ?></th><th><?= Ui::e(Ui::t('Reason')) ?></th></tr></thead>
<tbody>
<?php foreach ($report[$list] as $row): ?>
<tr><td dir="ltr"><?= Ui::e($row['method'] === '' ? '—' : $row['method']) ?></td><td><code dir="ltr"><?= Ui::e($row['path']) ?></code></td><td><?= Ui::e($reason((string) $row['reason'])) ?></td></tr>
<?php endforeach; ?>
</tbody>
</table>
</div>
<?php endforeach; ?>
<p><a class="btn btn-primary btn-sm" href="<?= Ui::e(Ui::url('/scopes')) ?>"><?= Ui::e(Ui::t('Browse the catalog')) ?></a></p>
</div>
<?php endif; ?>

<div class="card card-body mb-3 medium">
<form method="post" action="<?= Ui::e(Ui::url('/scopes/import')) ?>" enctype="multipart/form-data" data-confirm="<?= Ui::e(Ui::t('Replace the whole scope catalog with this file?')) ?>">
<?= Ui::csrf() ?>
<label class="form-label" for="catalog-file"><?= Ui::e(Ui::t('OpenAPI JSON file')) ?></label>
<input id="catalog-file" type="file" name="<?= Ui::e(ScopesController::FIELD) ?>" accept=".json,application/json" required>
<small class="form-text"><?= Ui::e(Ui::t('OpenAPI 3.x or Swagger 2.0, JSON only, at most {n} KB. The module of each path is the segment after index.php (lowercased), as the API guard sees it.', ['n' => intdiv($maxBytes, 1024)])) ?></small>
<div class="actions"><button class="btn btn-primary" type="submit"><?= Ui::e(Ui::t('Import')) ?></button>
<a class="btn btn-outline-secondary" href="<?= Ui::e(Ui::url('/scopes')) ?>"><?= Ui::e(Ui::t('Cancel')) ?></a></div>
</form>
</div>
<?php if (!$catalog->isEmpty()): ?>
<p class="muted small"><?= Ui::e(Ui::t('Current catalog:')) ?> <code dir="ltr"><?= Ui::e($catalog->source()) ?></code>, <span dir="ltr"><?= Ui::e(gmdate('Y-m-d H:i', (int) $catalog->importedAt())) ?> UTC</span> — <?= Ui::e(Ui::t('{m} modules, {n} endpoints.', ['m' => count($catalog->modules()), 'n' => $catalog->endpointCount()])) ?></p>
<?php endif; ?>
<p class="muted small"><?= Ui::e(Ui::t('Operators can also import from the command line: ./yii scope-catalog/import <file>, or from AUTH_SCOPE_CATALOG_URL. The dashboard never fetches URLs.')) ?></p>
