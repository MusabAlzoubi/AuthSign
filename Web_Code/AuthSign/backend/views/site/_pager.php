<?php
/**
 * Shared pager: page links (first, last, two around the current one), previous/next
 * and the page size (25/50/100). Plain links, so filters stay in the URL and it works
 * without script.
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
<?php if ($page > 1): ?><a class="btn ghost sm" rel="prev" href="<?= Ui::e($q(['page' => $page - 1])) ?>"><?= Ui::e(Ui::t('Previous')) ?></a><?php endif; ?>
<ul class="pages">
<?php $last = 0; foreach (array_keys($show) as $p): ?>
<?php if ($p > $last + 1): ?><li class="gap" aria-hidden="true">…</li><?php endif; ?>
<li><?php if ($p === $page): ?><span class="cur" aria-current="page"><?= number_format($p) ?></span><?php else: ?><a href="<?= Ui::e($q(['page' => $p])) ?>" aria-label="<?= Ui::e(Ui::t('Page {p}', ['p' => $p])) ?>"><?= number_format($p) ?></a><?php endif; ?></li>
<?php $last = $p; endforeach; ?>
</ul>
<?php if ($page < $pages): ?><a class="btn ghost sm" rel="next" href="<?= Ui::e($q(['page' => $page + 1])) ?>"><?= Ui::e(Ui::t('Next')) ?></a><?php endif; ?>
<?php endif; ?>
<span class="muted small"><?= Ui::e(Ui::t('Page {p} of {n}', ['p' => $page, 'n' => number_format($pages) . ($capped ? '+' : '')])) ?></span>
<span class="sizes small"><?= Ui::e(Ui::t('Per page')) ?>:
<?php foreach (Insights::PAGE_SIZES as $n): ?>
<?php if ($n === $per): ?><span class="cur" aria-current="true"><?= $n ?></span><?php else: ?><a href="<?= Ui::e($q(['per' => $n === 50 ? null : $n, 'page' => null])) ?>"><?= $n ?></a><?php endif; ?>
<?php endforeach; ?>
</span>
<?php if ($capped): ?><p class="muted small full"><?= Ui::e(Ui::t('Only the first {n} rows can be paged through. Narrow the filters or the dates to see older rows.', ['n' => number_format(Insights::COUNT_CAP)])) ?></p><?php endif; ?>
</nav>
