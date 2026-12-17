<?php
/** @var array $rows @var string $base */
$E = '\AuthSign\Admin\Http\View::e';
?>
<h1>Audit log</h1>
<p class="sub">Most recent <?= count($rows) ?> administrative events. No secrets, tokens or headers are ever recorded.</p>
<?php if ($rows === []): ?>
<div class="card muted">Nothing logged yet.</div>
<?php else: ?>
<table>
<thead><tr><th>When (UTC)</th><th>Event</th><th>Actor</th><th>Client</th><th>Detail</th></tr></thead>
<tbody>
<?php foreach ($rows as $r): ?>
<tr>
<td class="muted"><?= $r['at'] ? gmdate('Y-m-d H:i:s', (int) $r['at']) : '—' ?></td>
<td><code><?= $E($r['event']) ?></code></td>
<td><?= $E($r['actor'] ?? '—') ?></td>
<td><?= $r['client_id'] !== null ? '<code>' . $E($r['client_id']) . '</code>' : '<span class="muted">—</span>' ?></td>
<td class="muted"><?= $E($r['reason'] ?? '') ?></td>
</tr>
<?php endforeach; ?>
</tbody>
</table>
<?php endif; ?>
