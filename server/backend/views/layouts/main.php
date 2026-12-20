<?php
/**
 * @var yii\web\View $this
 * @var string $content
 */

use backend\components\Bootstrap;
use backend\components\Ui;

$ctl = $this->context;
$me = method_exists($ctl, 'me') ? $ctl->me() : null;
$role = method_exists($ctl, 'role') ? $ctl->role() : '';
$ar = Bootstrap::isArabic();
$active = $ctl->id;
$flashes = Yii::$app->getSession()->getAllFlashes(true);
$here = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
$base = Ui::url('');
$back = ($base !== '' && strpos($here, $base) === 0) ? substr($here, strlen($base)) : $here;
if (strpos($back, '/reveal/') === 0) {
    $back = '/';
}
/** A sidebar link; the active one keeps class="on" + aria-current="page" (tests and assistive tech rely on it). */
$nav = static function (string $key, string $label, string $href, string $icon) use ($active): string {
    return '<a' . ($active === $key ? ' class="on" aria-current="page"' : '') . ' href="' . Ui::e(Ui::url($href)) . '">'
        . Ui::icon($icon) . '<span>' . Ui::e($label) . '</span></a>';
};
$groups = [
    Ui::t('Overview') => [['dashboard', Ui::t('Dashboard'), '/', 'dashboard']],
    Ui::t('Access') => [
        ['clients', Ui::t('Clients'), '/clients', 'clients'],
        ['tokens', Ui::t('Tokens'), '/tokens', 'tokens'],
        ['keys', Ui::t('Signing keys'), '/keys', 'keys'],
    ],
    Ui::t('Security') => [
        ['failures', Ui::t('Failures'), '/failures', 'failures'],
        ['denials', Ui::t('Access denied (API)'), '/denials', 'denials'],
        ['audit', Ui::t('Audit log'), '/audit', 'audit'],
    ],
    Ui::t('Configuration') => array_merge(
        [['scopes', Ui::t('Scope catalog'), '/scopes', 'scopes']],
        $role === 'admin' ? [['admins', Ui::t('Admin users'), '/admins', 'admins']] : []
    ),
];
$brand = '<span class="brand-mark" aria-hidden="true">' . Ui::icon('shield') . '</span><span class="brand-txt"><b>AuthSign</b><small>' . Ui::e(Ui::t('Admin console')) . '</small></span>';
$lang = '<a class="lang" href="' . Ui::e(Ui::url('/lang/' . ($ar ? 'en' : 'ar') . '?r=' . rawurlencode($back))) . '" lang="' . ($ar ? 'en' : 'ar') . '">' . Ui::icon('globe') . '<span>' . ($ar ? 'English' : 'العربية') . '</span></a>';
$theme = '<button class="icon-btn" type="button" data-theme-toggle hidden'
    . ' data-l-system="' . Ui::e(Ui::t('Theme: system')) . '" data-l-light="' . Ui::e(Ui::t('Theme: light')) . '" data-l-dark="' . Ui::e(Ui::t('Theme: dark')) . '"'
    . ' aria-label="' . Ui::e(Ui::t('Theme: system')) . '" title="' . Ui::e(Ui::t('Theme: system')) . '">'
    . Ui::icon('monitor', 'ic t-system') . Ui::icon('sun', 'ic t-light') . Ui::icon('moon', 'ic t-dark') . '</button>';
?><!doctype html>
<html lang="<?= $ar ? 'ar' : 'en' ?>" dir="<?= $ar ? 'rtl' : 'ltr' ?>">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex,nofollow">
<meta name="color-scheme" content="light dark">
<title><?= Ui::e($this->title ?? 'AuthSign') ?> · <?= Ui::e(Ui::t('AuthSign admin')) ?></title>
<script src="<?= Ui::e(Ui::url('/js/theme.js')) ?>"></script>
<link rel="stylesheet" href="<?= Ui::e(Ui::url('/css/admin.css')) ?>">
<script src="<?= Ui::e(Ui::url('/js/admin.js')) ?>" defer></script>
<script src="<?= Ui::e(Ui::url('/js/scope-picker.js')) ?>" defer></script>
</head>
<?php if ($me === null): ?>
<body class="auth">
<div class="auth-top"><?= $lang ?><?= $theme ?></div>
<main id="main" class="auth-main">
<div class="brand auth-brand"><?= $brand ?></div>
<?php foreach ($flashes as $type => $list): foreach ((array) $list as $msg): if (!in_array($type, ['ok', 'err'], true)) { continue; } ?>
<div class="flash <?= $type === 'err' ? 'err' : 'ok' ?>" role="<?= $type === 'err' ? 'alert' : 'status' ?>"><?= Ui::icon($type === 'err' ? 'alert' : 'check') ?><span><?= Ui::e($msg) ?></span></div>
<?php endforeach; endforeach; ?>
<?= $content ?>
</main>
</body>
<?php else: ?>
<body class="app">
<a class="skip" href="#main"><?= Ui::e(Ui::t('Skip to content')) ?></a>
<aside class="side" id="side" aria-label="<?= Ui::e(Ui::t('Main navigation')) ?>">
<div class="side-head"><a class="brand" href="<?= Ui::e(Ui::url('/')) ?>"><?= $brand ?></a>
<button class="icon-btn side-close" type="button" data-nav-close hidden aria-label="<?= Ui::e(Ui::t('Close menu')) ?>"><?= Ui::icon('close') ?></button></div>
<nav class="side-nav">
<?php foreach ($groups as $title => $items): ?>
<p class="nav-h"><?= Ui::e($title) ?></p>
<?php foreach ($items as [$key, $label, $href, $icon]): ?><?= $nav($key, $label, $href, $icon) ?>
<?php endforeach; ?>
<?php endforeach; ?>
</nav>
<p class="side-foot"><?= Ui::icon('clock') ?><span><?= Ui::e(Ui::t('All times are UTC')) ?></span></p>
</aside>
<div class="scrim" data-nav-close hidden></div>
<div class="shell">
<header class="top">
<button class="icon-btn menu" type="button" data-nav-toggle aria-controls="side" aria-expanded="false" hidden aria-label="<?= Ui::e(Ui::t('Open menu')) ?>"><?= Ui::icon('menu') ?></button>
<span class="top-title"><?= Ui::e($this->title ?? '') ?></span>
<span class="sp">
<?= $lang ?>
<?= $theme ?>
<span class="user"><span class="avatar" aria-hidden="true"><?= Ui::e(mb_strtoupper(mb_substr((string) $me, 0, 1))) ?></span><span class="who"><span class="name"><?= Ui::e($me) ?></span> <span class="role"><?= Ui::e(Ui::t($role === 'admin' ? 'admin' : 'viewer')) ?></span></span></span>
<form method="post" action="<?= Ui::e(Ui::url('/logout')) ?>"><?= Ui::csrf() ?><button class="icon-btn lg" type="submit" title="<?= Ui::e(Ui::t('Sign out')) ?>"><?= Ui::icon('logout') ?><span><?= Ui::e(Ui::t('Sign out')) ?></span></button></form>
</span>
</header>
<main id="main" tabindex="-1">
<?php foreach ($flashes as $type => $list): foreach ((array) $list as $msg): if (!in_array($type, ['ok', 'err'], true)) { continue; } ?>
<div class="flash <?= $type === 'err' ? 'err' : 'ok' ?>" role="<?= $type === 'err' ? 'alert' : 'status' ?>"><?= Ui::icon($type === 'err' ? 'alert' : 'check') ?><span><?= Ui::e($msg) ?></span><button class="flash-x" type="button" data-dismiss hidden aria-label="<?= Ui::e(Ui::t('Dismiss')) ?>">×</button></div>
<?php endforeach; endforeach; ?>
<?= $content ?>
</main>
</div>
</body>
<?php endif; ?>
</html>
