<?php
/** @var int $page @var int $total @var int $per @var callable $href */

use backend\components\Ui;

$pages = max(1, (int) ceil($total / $per));
if ($pages <= 1) {
    return;
}
?>
<nav class="pager" aria-label="<?= Ui::e(Ui::t('Pages')) ?>">
<?php if ($page > 1): ?><a class="btn ghost sm" rel="prev" href="<?= Ui::e($href($page - 1)) ?>"><?= Ui::e(Ui::t('Previous')) ?></a><?php endif; ?>
<span class="muted small"><?= Ui::e(Ui::t('Page {p} of {n}', ['p' => $page, 'n' => $pages])) ?></span>
<?php if ($page < $pages): ?><a class="btn ghost sm" rel="next" href="<?= Ui::e($href($page + 1)) ?>"><?= Ui::e(Ui::t('Next')) ?></a><?php endif; ?>
</nav>
