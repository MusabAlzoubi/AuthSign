<?php

Yii::setAlias('@common', dirname(__DIR__));
Yii::setAlias('@api', dirname(dirname(__DIR__)) . '/api');
Yii::setAlias('@backend', dirname(dirname(__DIR__)) . '/backend');
Yii::setAlias('@console', dirname(dirname(__DIR__)) . '/console');
// The framework-free AuthSign package (installed from ../ by a Composer path repository).
Yii::setAlias('@authsign', dirname(dirname(__DIR__)) . '/vendor/musab/authsign');
