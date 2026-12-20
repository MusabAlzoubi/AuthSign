<?php
/**
 * Signed-in pages: a grouped sidebar (collapsible on wide screens with script, an
 * off-canvas drawer on small screens that works without script), a top bar with
 * breadcrumbs, theme, language and the account menu, then flashes, content, footer.
 * No logos: the AuthSign wordmark only. No inline style or script (CSP).
 *
 * @var yii\web\View $this
 * @var string $content
 */

use backend\assets\BootstrapAsset;
use backend\components\LanguageSelector;
use backend\components\Ui;
use backend\widgets\Alert;

$ctl = $this->context;
$me = method_exists($ctl, 'me') ? $ctl->me() : null;
$role = method_exists($ctl, 'role') ? $ctl->role() : '';
$ar = LanguageSelector::isArabic();
$active = $ctl->id;
$action = $ctl->action !== null ? $ctl->action->id : 'index';
$flashes = Yii::$app->getSession()->getAllFlashes(true);
$here = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
$base = Ui::url('');
$back = ($base !== '' && strpos($here, $base) === 0) ? substr($here, strlen($base)) : $here;
if (strpos($back, '/reveal/') === 0) {
    $back = '/';
}

/** Navigation: group label => [controller id, label, path, icon]. */
$groups = [
    Ui::t('Overview') => [['dashboard', Ui::t('Dashboard'), '/', 'dashboard']],
    Ui::t('Access') => [
        ['clients', Ui::t('Clients'), '/clients', 'clients'],
        ['tokens', Ui::t('Tokens'), '/tokens', 'tokens'],
    ],
    Ui::t('Security') => [
        ['failures', Ui::t('Failures'), '/failures', 'failures'],
        ['denials', Ui::t('Access denied (API)'), '/denials', 'denials'],
        ['audit', Ui::t('Audit log'), '/audit', 'audit'],
    ],
    Ui::t('Configuration') => array_values(array_filter([
        ['scopes', Ui::t('Scope catalog'), '/scopes', 'scopes'],
        ['keys', Ui::t('Signing keys'), '/keys', 'keys'],
        $role === 'admin' ? ['admins', Ui::t('Admin users'), '/admins', 'admins'] : null,
    ])),
];

/** Breadcrumbs: group › section (linked when deeper) › this page. */
$crumbs = [];
foreach ($groups as $groupLabel => $items) {
    foreach ($items as [$key, $label, $href]) {
        if ($key !== $active) {
            continue;
        }
        if ($key !== 'dashboard') {
            $crumbs[] = [$groupLabel, null];
        }
        $title = (string) ($this->title ?? $label);
        if ($action !== 'index' && $title !== $label) {
            $crumbs[] = [$label, $href];
            $crumbs[] = [$title, null];
        } else {
            $crumbs[] = [$label, null];
        }
    }
}

$initial = $me !== null ? mb_strtoupper(mb_substr((string) $me, 0, 1)) : '';
$langHref = Ui::url('/lang/' . ($ar ? 'en' : 'ar') . '?r=' . rawurlencode($back));
$themeButton = '<button class="as-iconbtn as-theme" type="button" data-theme-toggle hidden data-l-system="' . Ui::e(Ui::t('Theme: system')) . '" data-l-light="' . Ui::e(Ui::t('Theme: light')) . '" data-l-dark="' . Ui::e(Ui::t('Theme: dark')) . '" aria-label="' . Ui::e(Ui::t('Theme: system')) . '" title="' . Ui::e(Ui::t('Theme: system')) . '">'
    . Ui::icon('monitor', 'ic t-system') . Ui::icon('sun', 'ic t-light') . Ui::icon('moon', 'ic t-dark') . '</button>';
?><!doctype html>
<html lang="<?= $ar ? 'ar' : 'en' ?>" dir="<?= $ar ? 'rtl' : 'ltr' ?>">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex,nofollow">
<meta name="color-scheme" content="light dark">
<link rel="icon" href="data:,">
<script src="<?= Ui::e(Ui::url('/js/theme.js')) ?>"></script>
<title><?= Ui::e($this->title ?? 'AuthSign') ?> · <?= Ui::e(Ui::t('AuthSign admin')) ?></title>
<link rel="stylesheet" href="<?= Ui::e(BootstrapAsset::cssUrl($ar)) ?>">
<link rel="stylesheet" href="<?= Ui::e(Ui::url('/css/fonts.css')) ?>">
<link rel="stylesheet" href="<?= Ui::e(Ui::url('/css/tokens.css')) ?>">
<link rel="stylesheet" href="<?= Ui::e(Ui::url('/css/admin.css')) ?>">
<script src="<?= Ui::e(Ui::url('/js/admin.js')) ?>" defer></script>
<script src="<?= Ui::e(Ui::url('/js/scope-picker.js')) ?>" defer></script>
</head>
<body class="as-app">
<a class="visually-hidden-focusable btn btn-light m-2 position-absolute as-skip" href="#main"><?= Ui::e(Ui::t('Skip to content')) ?></a>
<?php if ($me !== null): ?>
<input type="checkbox" id="as-nav-toggle" class="as-nav-toggle" aria-controls="as-side" aria-label="<?= Ui::e(Ui::t('Menu')) ?>">
<label for="as-nav-toggle" class="as-scrim" aria-hidden="true"></label>
<aside class="as-side" id="as-side" aria-label="<?= Ui::e(Ui::t('Main menu')) ?>">
<div class="as-side-head">
<a class="as-brand" href="<?= Ui::e(Ui::url('/')) ?>"><span class="as-brand-mark" aria-hidden="true">A</span><span class="as-brand-t">AuthSign <small><?= Ui::e(Ui::t('admin')) ?></small></span></a>
<label for="as-nav-toggle" class="as-iconbtn as-side-close" title="<?= Ui::e(Ui::t('Close menu')) ?>"><?= Ui::icon('close') ?><span class="visually-hidden"><?= Ui::e(Ui::t('Close menu')) ?></span></label>
</div>
<nav class="as-nav" aria-label="<?= Ui::e(Ui::t('Main menu')) ?>">
<?php foreach ($groups as $groupLabel => $items): ?>
<div class="as-nav-group">
<p class="as-nav-h"><?= Ui::e($groupLabel) ?></p>
<ul>
<?php foreach ($items as [$key, $label, $href, $icon]): $on = $active === $key; ?>
<li><a class="as-nav-link<?= $on ? ' active' : '' ?>"<?= $on ? ' aria-current="page"' : '' ?> href="<?= Ui::e(Ui::url($href)) ?>" title="<?= Ui::e($label) ?>"><?= Ui::icon($icon) ?><span class="as-nav-t"><?= Ui::e($label) ?></span></a></li>
<?php endforeach; ?>
</ul>
</div>
<?php endforeach; ?>
</nav>
<div class="as-side-foot"><span class="as-env" title="<?= Ui::e(Ui::t('Times are UTC')) ?>"><?= Ui::icon('clock') ?><span class="as-nav-t" dir="ltr">UTC</span></span></div>
</aside>
<?php endif; ?>
<div class="as-frame">
<header class="as-top">
<?php if ($me !== null): ?>
<label for="as-nav-toggle" class="as-iconbtn as-menu-btn" title="<?= Ui::e(Ui::t('Menu')) ?>"><?= Ui::icon('menu') ?><span class="visually-hidden"><?= Ui::e(Ui::t('Menu')) ?></span></label>
<button class="as-iconbtn as-collapse-btn" type="button" data-side-collapse hidden data-l-collapse="<?= Ui::e(Ui::t('Collapse menu')) ?>" data-l-expand="<?= Ui::e(Ui::t('Expand menu')) ?>" aria-label="<?= Ui::e(Ui::t('Collapse menu')) ?>" title="<?= Ui::e(Ui::t('Collapse menu')) ?>"><?= Ui::icon('sidebar') ?></button>
<nav class="as-crumbs" aria-label="<?= Ui::e(Ui::t('Breadcrumb')) ?>"><ol>
<?php foreach ($crumbs as $i => [$label, $href]): $last = $i === count($crumbs) - 1; ?>
<li<?= $last ? ' aria-current="page"' : '' ?>><?php if ($href !== null && !$last): ?><a href="<?= Ui::e(Ui::url($href)) ?>"><?= Ui::e($label) ?></a><?php else: ?><span><?= Ui::e($label) ?></span><?php endif; ?></li>
<?php endforeach; ?>
</ol></nav>
<?php else: ?>
<a class="as-brand as-brand-top" href="<?= Ui::e(Ui::url('/')) ?>"><span class="as-brand-mark" aria-hidden="true">A</span><span class="as-brand-t">AuthSign <small><?= Ui::e(Ui::t('admin')) ?></small></span></a>
<?php endif; ?>
<div class="as-top-tools">
<?= $themeButton ?>
<a class="as-iconbtn as-lang" href="<?= Ui::e($langHref) ?>" lang="<?= $ar ? 'en' : 'ar' ?>" title="<?= $ar ? 'English' : 'العربية' ?>"><?= Ui::icon('globe') ?><span class="as-lang-t"><?= $ar ? 'EN' : 'ع' ?></span><span class="visually-hidden"><?= $ar ? 'English' : 'العربية' ?></span></a>
<?php if ($me !== null): ?>
<details class="as-dd as-account">
<summary class="as-account-btn" title="<?= Ui::e(Ui::t('Account')) ?>"><span class="as-avatar" aria-hidden="true"><?= Ui::e($initial) ?></span><span class="as-account-name"><?= Ui::e($me) ?></span><?= Ui::icon('chevron-down', 'ic as-caret') ?></summary>
<div class="as-menu" role="group" aria-label="<?= Ui::e(Ui::t('Account')) ?>">
<div class="as-menu-head"><span class="as-avatar lg" aria-hidden="true"><?= Ui::e($initial) ?></span><span><span class="as-menu-name"><?= Ui::e($me) ?></span> <span class="role"><?= Ui::e(Ui::t($role === 'admin' ? 'admin' : 'viewer')) ?></span></span></div>
<form method="post" action="<?= Ui::e(Ui::url('/logout')) ?>"><?= Ui::csrf() ?><button class="as-menu-item" type="submit"><?= Ui::icon('logout') ?><span><?= Ui::e(Ui::t('Sign out')) ?></span></button></form>
</div>
</details>
<?php endif; ?>
</div>
</header>
<main id="main" class="as-main">
<?= Alert::render($flashes) ?>
<?= $content ?>
</main>
<footer class="as-footer"><span>AuthSign · <?= Ui::e(Ui::t('internal administration')) ?></span><span dir="ltr"><?= Ui::e(Ui::t('Times are UTC')) ?></span></footer>
</div>
</body>
</html>
