<?php
/**
 * @var yii\web\View $this
 * @var string $content
 */

use backend\components\LanguageSelector;
use backend\components\Ui;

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
$nav = static function (string $key, string $label, string $href) use ($active): string {
    return '<a' . ($active === $key ? ' class="on" aria-current="page"' : '') . ' href="' . Ui::e(Ui::url($href)) . '">' . Ui::e($label) . '</a>';
};
?><!doctype html>
<html lang="<?= $ar ? 'ar' : 'en' ?>" dir="<?= $ar ? 'rtl' : 'ltr' ?>">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex,nofollow">
<title><?= Ui::e($this->title ?? 'AuthSign') ?> · <?= Ui::e(Ui::t('AuthSign admin')) ?></title>
<link rel="stylesheet" href="<?= Ui::e(Ui::url('/css/admin.css')) ?>">
<script src="<?= Ui::e(Ui::url('/js/admin.js')) ?>" defer></script>
<script src="<?= Ui::e(Ui::url('/js/scope-picker.js')) ?>" defer></script>
</head>
<body>
<header><div class="in">
<b>AuthSign</b>
<?php if ($me !== null): ?>
<nav>
<?= $nav('dashboard', Ui::t('Dashboard'), '/') ?>
<?= $nav('clients', Ui::t('Clients'), '/clients') ?>
<?= $nav('tokens', Ui::t('Tokens'), '/tokens') ?>
<?= $nav('failures', Ui::t('Failures'), '/failures') ?>
<?= $nav('denials', Ui::t('Access denied (API)'), '/denials') ?>
<?= $nav('scopes', Ui::t('Scope catalog'), '/scopes') ?>
<?= $nav('keys', Ui::t('Signing keys'), '/keys') ?>
<?= $nav('audit', Ui::t('Audit log'), '/audit') ?>
<?php if ($role === 'admin'): ?><?= $nav('admins', Ui::t('Admin users'), '/admins') ?><?php endif; ?>
</nav>
<?php endif; ?>
<span class="sp">
<a class="lang" href="<?= Ui::e(Ui::url('/lang/' . ($ar ? 'en' : 'ar') . '?r=' . rawurlencode($back))) ?>"><?= $ar ? 'English' : 'العربية' ?></a>
<?php if ($me !== null): ?>
<span><?= Ui::e($me) ?> <span class="role"><?= Ui::e(Ui::t($role === 'admin' ? 'admin' : 'viewer')) ?></span></span>
<form method="post" action="<?= Ui::e(Ui::url('/logout')) ?>"><?= Ui::csrf() ?><button class="lg" type="submit"><?= Ui::e(Ui::t('Sign out')) ?></button></form>
<?php endif; ?>
</span>
</div></header>
<main>
<?php foreach ($flashes as $type => $list): foreach ((array) $list as $msg): if (!in_array($type, ['ok', 'err'], true)) { continue; } ?>
<div class="flash <?= $type === 'err' ? 'err' : 'ok' ?>" role="<?= $type === 'err' ? 'alert' : 'status' ?>"><?= Ui::e($msg) ?></div>
<?php endforeach; endforeach; ?>
<?= $content ?>
</main>
</body>
</html>
