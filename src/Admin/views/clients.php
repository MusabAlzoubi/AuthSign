<?php
/** @var array $clients @var string $base */
$E = '\AuthSign\Admin\Http\View::e';
?>
<div class="row" style="justify-content:space-between">
<div><h1>Clients</h1><p class="sub"><?= count($clients) ?> registered application<?= count($clients) === 1 ? '' : 's' ?></p></div>
<a class="btn" href="<?= $E($base . '/clients/new') ?>">+ New client</a>
</div>

<?php if ($clients === []): ?>
<div class="card muted">No clients yet. Create one to issue it a secret.</div>
<?php else: ?>
<table>
<thead><tr><th>Client</th><th>Scopes</th><th>TTL</th><th>Secrets</th><th>Status</th></tr></thead>
<tbody>
<?php foreach ($clients as $c): ?>
<tr>
<td><a href="<?= $E($base . '/clients/' . rawurlencode($c['id'])) ?>"><code><?= $E($c['id']) ?></code></a><br><span class="muted"><?= $E($c['name']) ?></span></td>
<td><?php foreach ($c['scopes'] as $s): ?><code><?= $E($s) ?></code> <?php endforeach; ?></td>
<td><?= (int) $c['token_ttl'] ?>s</td>
<td><?= (int) $c['secret_count'] ?></td>
<td>
<?php if (!$c['enabled']): ?><span class="pill off">disabled</span>
<?php elseif ($c['revoked_before'] !== null): ?><span class="pill rev">revoked</span>
<?php else: ?><span class="pill on">active</span><?php endif; ?>
</td>
</tr>
<?php endforeach; ?>
</tbody>
</table>
<?php endif; ?>
