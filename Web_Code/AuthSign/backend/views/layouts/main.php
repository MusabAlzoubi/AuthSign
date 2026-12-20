<?php
/**
 * Signed-in pages: top navbar (sections with an active state, a mobile menu that
 * works without JavaScript), flashes, content, footer. No logos: the AuthSign
 * wordmark only.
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
$flashes = Yii::$app->getSession()->getAllFlashes(true);
$here = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
$base = Ui::url('');
$back = ($base !== '' && strpos($here, $base) === 0) ? substr($here, strlen($base)) : $here;
if (strpos($back, '/reveal/') === 0) {
    $back = '/';
}
$icon = static function (string $codepoint): string {
    return '<span class="msi" aria-hidden="true">&#x' . $codepoint . ';</span>';
};
/** [controller id, label, path, icon code point] */
$item = static function (string $key, string $label, string $href, string $cp, bool $inMenu = false) use ($active, $icon): string {
    $on = $active === $key;

    return '<a class="' . ($inMenu ? 'dropdown-item' : 'nav-link') . ($on ? ' active' : '') . '"' . ($on ? ' aria-current="page"' : '')
        . ' href="' . Ui::e(Ui::url($href)) . '">' . $icon($cp) . '<span>' . Ui::e($label) . '</span></a>';
};
/** A section: a details/summary menu (no Bootstrap JS). @param array<int,array{0:string,1:string,2:string,3:string}> $items */
$section = static function (string $label, string $cp, array $items) use ($active, $item, $icon): string {
    $on = in_array($active, array_column($items, 0), true);
    $html = '<li class="nav-item"><details class="as-dd"><summary class="nav-link' . ($on ? ' active' : '') . '">' . $icon($cp) . '<span>' . Ui::e($label) . '</span></summary><ul class="dropdown-menu shadow">';
    foreach ($items as [$key, $text, $href, $code]) {
        $html .= '<li>' . $item($key, $text, $href, $code, true) . '</li>';
    }

    return $html . '</ul></details></li>';
};
$settings = [['scopes', Ui::t('Scope catalog'), '/scopes', 'e574'], ['keys', Ui::t('Signing keys'), '/keys', 'e0da']];
if ($role === 'admin') {
    $settings[] = ['admins', Ui::t('Admin users'), '/admins', 'f02e'];
}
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
<body>
<a class="visually-hidden-focusable btn btn-light m-2 position-absolute" href="#main"><?= Ui::e(Ui::t('Skip to content')) ?></a>
<nav class="navbar navbar-expand-lg navbar-dark navbar-as shadow-sm" aria-label="<?= Ui::e(Ui::t('Main menu')) ?>">
<div class="container-xl">
<a class="navbar-brand as-brand" href="<?= Ui::e(Ui::url('/')) ?>"><span class="as-brand-mark" aria-hidden="true">A</span><span>AuthSign <small><?= Ui::e(Ui::t('admin')) ?></small></span></a>
<?php if ($me !== null): ?>
<input type="checkbox" id="as-nav-toggle" class="as-nav-toggle" aria-controls="as-nav">
<label for="as-nav-toggle" class="navbar-toggler" title="<?= Ui::e(Ui::t('Menu')) ?>"><span class="navbar-toggler-icon"></span><span class="visually-hidden"><?= Ui::e(Ui::t('Menu')) ?></span></label>
<label for="as-nav-toggle" class="as-scrim" aria-hidden="true"></label>
<div class="collapse navbar-collapse" id="as-nav">
<ul class="navbar-nav me-auto mb-2 mb-lg-0">
<li class="nav-item"><?= $item('dashboard', Ui::t('Dashboard'), '/', 'e871') ?></li>
<li class="nav-item"><?= $item('clients', Ui::t('Clients'), '/clients', 'e5c3') ?></li>
<li class="nav-item"><?= $item('tokens', Ui::t('Tokens'), '/tokens', 'ea25') ?></li>
<?= $section(Ui::t('Security'), 'f012', [
    ['failures', Ui::t('Failures'), '/failures', 'f012'],
    ['denials', Ui::t('Access denied (API)'), '/denials', 'e14b'],
    ['audit', Ui::t('Audit log'), '/audit', 'e889'],
]) ?>
<?= $section(Ui::t('Configuration'), 'e574', $settings) ?>
</ul>
<div class="as-user">
<button class="btn btn-sm as-theme" type="button" data-theme-toggle hidden data-l-system="<?= Ui::e(Ui::t('Theme: system')) ?>" data-l-light="<?= Ui::e(Ui::t('Theme: light')) ?>" data-l-dark="<?= Ui::e(Ui::t('Theme: dark')) ?>" aria-label="<?= Ui::e(Ui::t('Theme: system')) ?>" title="<?= Ui::e(Ui::t('Theme: system')) ?>"><?= Ui::icon('monitor', 'ic t-system') ?><?= Ui::icon('sun', 'ic t-light') ?><?= Ui::icon('moon', 'ic t-dark') ?></button>
<a class="nav-link text-white" href="<?= Ui::e(Ui::url('/lang/' . ($ar ? 'en' : 'ar') . '?r=' . rawurlencode($back))) ?>" lang="<?= $ar ? 'en' : 'ar' ?>"><?= $icon('e894') ?> <?= $ar ? 'English' : 'العربية' ?></a>
<span class="d-inline-flex align-items-center gap-1"><?= $icon('e7fd') ?><?= Ui::e($me) ?> <span class="role"><?= Ui::e(Ui::t($role === 'admin' ? 'admin' : 'viewer')) ?></span></span>
<form method="post" action="<?= Ui::e(Ui::url('/logout')) ?>"><?= Ui::csrf() ?><button class="btn btn-sm btn-outline-light" type="submit"><?= $icon('e9ba') ?> <?= Ui::e(Ui::t('Sign out')) ?></button></form>
</div>
</div>
<?php else: ?>
<span class="ms-auto d-inline-flex align-items-center gap-1"><button class="btn btn-sm as-theme" type="button" data-theme-toggle hidden data-l-system="<?= Ui::e(Ui::t('Theme: system')) ?>" data-l-light="<?= Ui::e(Ui::t('Theme: light')) ?>" data-l-dark="<?= Ui::e(Ui::t('Theme: dark')) ?>" aria-label="<?= Ui::e(Ui::t('Theme: system')) ?>" title="<?= Ui::e(Ui::t('Theme: system')) ?>"><?= Ui::icon('monitor', 'ic t-system') ?><?= Ui::icon('sun', 'ic t-light') ?><?= Ui::icon('moon', 'ic t-dark') ?></button>
<a class="nav-link text-white" href="<?= Ui::e(Ui::url('/lang/' . ($ar ? 'en' : 'ar') . '?r=' . rawurlencode($back))) ?>" lang="<?= $ar ? 'en' : 'ar' ?>"><?= $icon('e894') ?> <?= $ar ? 'English' : 'العربية' ?></a></span>
<?php endif; ?>
</div>
</nav>
<main id="main" class="as-main container-xl">
<?= Alert::render($flashes) ?>
<?= $content ?>
</main>
<footer class="as-footer"><div class="container-xl d-flex flex-wrap justify-content-between gap-2"><span>AuthSign · <?= Ui::e(Ui::t('internal administration')) ?></span><span dir="ltr"><?= Ui::e(Ui::t('Times are UTC')) ?></span></div></footer>
</body>
</html>
