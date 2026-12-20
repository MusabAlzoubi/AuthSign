<?php
/** @var array $t @var int $now */

use backend\components\Ui;

if ($t['revoked_at'] !== null): ?><span class="badge rounded-pill text-bg-danger"><?= Ui::e(Ui::t('revoked')) ?></span><?php
elseif ($t['expires_at'] < $now): ?><span class="badge rounded-pill text-bg-secondary"><?= Ui::e(Ui::t('expired')) ?></span><?php
else: ?><span class="badge rounded-pill text-bg-success"><?= Ui::e(Ui::t('active')) ?></span><?php endif;
