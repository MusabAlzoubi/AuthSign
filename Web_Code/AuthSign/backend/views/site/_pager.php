<?php
/**
 * Shared pager (Bootstrap pagination): page links (first, last, two around the
 * current one), previous/next and the page size (25/50/100). Plain links, so filters
 * stay in the URL and it works without script.
 *
 * @var int $page
 * @var int $total   rows counted (at most Insights::COUNT_CAP)
 * @var bool $capped the real total is larger than $total
 * @var int $per
 * @var callable(array):string $q URL of this page with some query values changed
 */

use backend\components\Ui;
use common\components\Insights;

$capped = $capped ?? false;
$pages = max(1, (int) ceil($total / $per));
$page = min($page, $pages);
$show = [];
foreach ([1, $page - 2, $page - 1, $page, $page + 1, $page + 2, $pages] as $p) {
    if ($p >= 1 && $p <= $pages) {
        $show[$p] = true;
    }
}
ksort($show);
?>
<nav class="pager" aria-label="<?= Ui::e(Ui::t('Pages')) ?>">
<?php if ($pages > 1): ?>
<ul class="pagination pagination-sm mb-0">
<li class="page-item<?= $page > 1 ? '' : ' disabled' ?>"><?php if ($page > 1): ?><a class="page-link" rel="prev" href="<?= Ui::e($q(['page' => $page - 1])) ?>"><?= Ui::e(Ui::t('Previous')) ?></a><?php else: ?><span class="page-link"><?= Ui::e(Ui::t('Previous')) ?></span><?php endif; ?></li>
<?php $last = 0; foreach (array_keys($show) as $p): ?>
<?php if ($p > $last + 1): ?><li class="page-item disabled" aria-hidden="true"><span class="page-link">…</span></li><?php endif; ?>
<?php if ($p === $page): ?><li class="page-item active"><span class="page-link" aria-current="page"><?= number_format($p) ?></span></li><?php else: ?><li class="page-item"><a class="page-link" href="<?= Ui::e($q(['page' => $p])) ?>" aria-label="<?= Ui::e(Ui::t('Page {p}', ['p' => $p])) ?>"><?= number_format($p) ?></a></li><?php endif; ?>
<?php $last = $p; endforeach; ?>
<li class="page-item<?= $page < $pages ? '' : ' disabled' ?>"><?php if ($page < $pages): ?><a class="page-link" rel="next" href="<?= Ui::e($q(['page' => $page + 1])) ?>"><?= Ui::e(Ui::t('Next')) ?></a><?php else: ?><span class="page-link"><?= Ui::e(Ui::t('Next')) ?></span><?php endif; ?></li>
</ul>
<?php endif; ?>
<span class="muted small"><?= Ui::e(Ui::t('Page {p} of {n}', ['p' => $page, 'n' => number_format($pages) . ($capped ? '+' : '')])) ?></span>
<span class="sizes small"><?= Ui::e(Ui::t('Per page')) ?>:
<span class="pagination pagination-sm mb-0">
<?php foreach (Insights::PAGE_SIZES as $n): ?>
<?php if ($n === $per): ?><span class="page-item active"><span class="page-link" aria-current="true"><?= $n ?></span></span><?php else: ?><span class="page-item"><a class="page-link" href="<?= Ui::e($q(['per' => $n === 50 ? null : $n, 'page' => null])) ?>"><?= $n ?></a></span><?php endif; ?>
<?php endforeach; ?>
</span>
</span>
<?php if ($capped): ?><p class="muted small full"><?= Ui::e(Ui::t('Only the first {n} rows can be paged through. Narrow the filters or the dates to see older rows.', ['n' => number_format(Insights::COUNT_CAP)])) ?></p><?php endif; ?>
</nav>
