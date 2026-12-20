<?php
/** @var yii\web\View $this @var string $content */

use backend\components\Bootstrap;
use backend\components\Ui;

$ar = Bootstrap::isArabic();
?><!doctype html>
<html lang="<?= $ar ? 'ar' : 'en' ?>" dir="<?= $ar ? 'rtl' : 'ltr' ?>">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex,nofollow">
<meta name="color-scheme" content="light dark">
<title><?= Ui::e($this->title ?? 'AuthSign') ?></title>
<script src="<?= Ui::e(Ui::url('/js/theme.js')) ?>"></script>
<link rel="stylesheet" href="<?= Ui::e(Ui::url('/css/admin.css')) ?>">
</head>
<body class="auth">
<main id="main" class="auth-main">
<div class="brand auth-brand"><span class="brand-mark" aria-hidden="true"><?= Ui::icon('shield') ?></span><span class="brand-txt"><b>AuthSign</b><small><?= Ui::e(Ui::t('Admin console')) ?></small></span></div>
<?= $content ?>
</main>
</body>
</html>
