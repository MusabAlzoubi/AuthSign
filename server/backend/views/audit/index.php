<?php
/** @var yii\web\View $this @var array $rows */

use backend\components\Ui;

$this->title = Ui::t('Audit log');
?>
<h1><?= Ui::e(Ui::t('Audit log')) ?></h1>
<p class="sub"><?= Ui::e(Ui::t('Most recent {n} administrative events. No secrets, tokens or headers are ever recorded.', ['n' => count($rows)])) ?></p>
<?php if ($rows === []): ?>
<div class="card muted"><?= Ui::e(Ui::t('Nothing logged yet.')) ?></div>
<?php else: ?>
<table>
<thead><tr><th><?= Ui::e(Ui::t('When (UTC)')) ?></th><th><?= Ui::e(Ui::t('Event')) ?></th><th><?= Ui::e(Ui::t('Actor')) ?></th><th><?= Ui::e(Ui::t('Client')) ?></th><th><?= Ui::e(Ui::t('Detail')) ?></th></tr></thead>
<tbody>
<?php foreach ($rows as $r): ?>
<tr>
<td class="muted" dir="ltr"><?= $r['at'] ? gmdate('Y-m-d H:i:s', (int) $r['at']) : '—' ?></td>
<td><code><?= Ui::e($r['event']) ?></code></td>
<td><?= Ui::e($r['actor'] ?? '—') ?></td>
<td><?= $r['client_id'] !== null ? '<code>' . Ui::e($r['client_id']) . '</code>' : '<span class="muted">—</span>' ?></td>
<td class="muted" dir="ltr"><?= Ui::e($r['reason'] ?? '') ?></td>
</tr>
<?php endforeach; ?>
</tbody>
</table>
<?php endif; ?>
