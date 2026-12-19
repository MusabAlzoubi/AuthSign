<?php
/** @var array $c */

use backend\components\Ui;

if (!$c['enabled']): ?><span class="pill off"><?= Ui::e(Ui::t('disabled')) ?></span>
<?php elseif ($c['revoked_before'] !== null): ?><span class="pill rev"><?= Ui::e(Ui::t('revoked')) ?></span>
<?php else: ?><span class="pill on"><?= Ui::e(Ui::t('active')) ?></span><?php endif;
