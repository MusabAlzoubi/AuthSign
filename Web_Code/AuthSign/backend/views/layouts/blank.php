<?php
/**
 * Pages without the menu: sign-in and errors. Same stylesheets and wordmark as
 * main.php, no logos.
 *
 * @var yii\web\View $this
 * @var string $content
 */

use backend\assets\BootstrapAsset;
use backend\components\LanguageSelector;
use backend\components\Ui;
use backend\widgets\Alert;

$ar = LanguageSelector::isArabic();
// The error page never touches the session (it may be the thing that failed).
$flashes = $this->context->id === 'site' ? [] : Yii::$app->getSession()->getAllFlashes(true);
$here = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
$base = Ui::url('');
$back = ($base !== '' && strpos($here, $base) === 0) ? substr($here, strlen($base)) : $here;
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
</head>
<body>
<nav class="navbar navbar-dark navbar-as shadow-sm" aria-label="AuthSign">
<div class="container-xl">
<a class="navbar-brand as-brand" href="<?= Ui::e(Ui::url('/')) ?>"><span class="as-brand-mark" aria-hidden="true">A</span><span>AuthSign <small><?= Ui::e(Ui::t('admin')) ?></small></span></a>
<span class="d-inline-flex align-items-center gap-1"><button class="btn btn-sm as-theme" type="button" data-theme-toggle hidden data-l-system="<?= Ui::e(Ui::t('Theme: system')) ?>" data-l-light="<?= Ui::e(Ui::t('Theme: light')) ?>" data-l-dark="<?= Ui::e(Ui::t('Theme: dark')) ?>" aria-label="<?= Ui::e(Ui::t('Theme: system')) ?>" title="<?= Ui::e(Ui::t('Theme: system')) ?>"><?= Ui::icon('monitor', 'ic t-system') ?><?= Ui::icon('sun', 'ic t-light') ?><?= Ui::icon('moon', 'ic t-dark') ?></button>
<a class="nav-link text-white" href="<?= Ui::e(Ui::url('/lang/' . ($ar ? 'en' : 'ar') . '?r=' . rawurlencode($back === '' ? '/' : $back))) ?>" lang="<?= $ar ? 'en' : 'ar' ?>"><span class="msi" aria-hidden="true">&#xe894;</span> <?= $ar ? 'English' : 'العربية' ?></a></span>
</div>
</nav>
<main id="main" class="as-main container-xl">
<?= Alert::render($flashes) ?>
<?= $content ?>
</main>
<footer class="as-footer"><div class="container-xl"><span>AuthSign · <?= Ui::e(Ui::t('internal administration')) ?></span></div></footer>
</body>
</html>
