<?php
/** @var array $c */

use backend\components\Ui;

if (!$c['enabled']): ?><span class="badge rounded-pill text-bg-secondary"><?= Ui::e(Ui::t('disabled')) ?></span>
<?php elseif ($c['revoked_before'] !== null): ?><span class="badge rounded-pill text-bg-danger"><?= Ui::e(Ui::t('revoked')) ?></span>
<?php else: ?><span class="badge rounded-pill text-bg-success"><?= Ui::e(Ui::t('active')) ?></span><?php endif;
