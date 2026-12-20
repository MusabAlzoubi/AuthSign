<?php
/**
 * Pages without the menu: sign-in and errors. Same stylesheets, wordmark and top tools
 * as main.php, no logos.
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
<body class="as-blank">
<header class="as-blank-top">
<a class="as-brand" href="<?= Ui::e(Ui::url('/')) ?>"><span class="as-brand-mark" aria-hidden="true">A</span><span class="as-brand-t">AuthSign <small><?= Ui::e(Ui::t('admin')) ?></small></span></a>
<div class="as-top-tools">
<button class="as-iconbtn as-theme" type="button" data-theme-toggle hidden data-l-system="<?= Ui::e(Ui::t('Theme: system')) ?>" data-l-light="<?= Ui::e(Ui::t('Theme: light')) ?>" data-l-dark="<?= Ui::e(Ui::t('Theme: dark')) ?>" aria-label="<?= Ui::e(Ui::t('Theme: system')) ?>" title="<?= Ui::e(Ui::t('Theme: system')) ?>"><?= Ui::icon('monitor', 'ic t-system') ?><?= Ui::icon('sun', 'ic t-light') ?><?= Ui::icon('moon', 'ic t-dark') ?></button>
<a class="as-iconbtn as-lang" href="<?= Ui::e(Ui::url('/lang/' . ($ar ? 'en' : 'ar') . '?r=' . rawurlencode($back === '' ? '/' : $back))) ?>" lang="<?= $ar ? 'en' : 'ar' ?>" title="<?= $ar ? 'English' : 'العربية' ?>"><?= Ui::icon('globe') ?><span class="as-lang-t"><?= $ar ? 'EN' : 'ع' ?></span><span class="visually-hidden"><?= $ar ? 'English' : 'العربية' ?></span></a>
</div>
</header>
<main id="main" class="as-blank-main">
<?= Alert::render($flashes) ?>
<?= $content ?>
</main>
<footer class="as-footer as-blank-foot"><span>AuthSign · <?= Ui::e(Ui::t('internal administration')) ?></span></footer>
</body>
</html>
