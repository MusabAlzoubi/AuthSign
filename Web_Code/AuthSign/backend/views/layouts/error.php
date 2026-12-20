<?php
/** @var yii\web\View $this @var string $content */

use backend\components\LanguageSelector;
use backend\components\Ui;

$ar = LanguageSelector::isArabic();
?><!doctype html>
<html lang="<?= $ar ? 'ar' : 'en' ?>" dir="<?= $ar ? 'rtl' : 'ltr' ?>">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex,nofollow">
<title><?= Ui::e($this->title ?? 'AuthSign') ?></title>
<link rel="stylesheet" href="<?= Ui::e(Ui::url('/css/admin.css')) ?>">
</head>
<body>
<header><div class="in"><b>AuthSign</b></div></header>
<main><?= $content ?></main>
</body>
</html>
