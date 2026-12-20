<?php
/** @var array $t @var int $now */

use backend\components\Ui;

if ($t['revoked_at'] !== null): ?><span class="pill rev"><?= Ui::e(Ui::t('revoked')) ?></span><?php
elseif ($t['expires_at'] < $now): ?><span class="pill off"><?= Ui::e(Ui::t('expired')) ?></span><?php
else: ?><span class="pill on"><?= Ui::e(Ui::t('active')) ?></span><?php endif;
