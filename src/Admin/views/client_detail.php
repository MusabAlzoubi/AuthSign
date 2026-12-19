<?php
/** @var array $client @var string $base */
$E = '\AuthSign\Admin\Http\View::e';
$id = (string) $client['id'];
$u = $base . '/clients/' . rawurlencode($id);
$scopes = implode(' ', $client['scopes']);
?>
<div class="row" style="justify-content:space-between">
<div><h1><code><?= $E($id) ?></code></h1><p class="sub"><?= $E($client['name']) ?><?= $client['owner'] ? ' · ' . $E($client['owner']) : '' ?></p></div>
<div>
<?php if (!$client['enabled']): ?><span class="pill off">disabled</span>
<?php elseif ($client['revoked_before'] !== null): ?><span class="pill rev">revoked</span>
<?php else: ?><span class="pill on">active</span><?php endif; ?>
</div>
</div>

<div class="card">
<h2 style="margin-top:0">Settings</h2>
<form method="post" action="<?= $E($u) ?>">
<?= \AuthSign\Admin\Http\Csrf::field() ?>
<label for="name">Name</label>
<input id="name" type="text" name="name" value="<?= $E($client['name']) ?>" required>
<label for="owner">Owner</label>
<input id="owner" type="text" name="owner" value="<?= $E($client['owner'] ?? '') ?>">
<label for="scopes">Allowed scopes</label>
<textarea id="scopes" name="scopes"><?= $E($scopes) ?></textarea>
<label for="ttl">Token TTL (seconds)</label>
<input id="ttl" type="number" name="token_ttl" value="<?= (int) $client['token_ttl'] ?>" min="60" max="86400" required>
<div style="margin-top:16px"><button class="btn" type="submit">Save changes</button></div>
</form>
</div>

<div class="card">
<div class="row" style="justify-content:space-between">
<h2 style="margin:0">Secrets</h2>
<form class="inline" method="post" action="<?= $E($u . '/rotate-secret') ?>"><?= \AuthSign\Admin\Http\Csrf::field() ?><button class="btn sm" type="submit">Rotate (add new)</button></form>
</div>
<p class="muted" style="font-size:13.5px">Only the SHA-256 is stored. Rotating gives older secrets an expiry (24 h by default) so callers can switch over.</p>
<?php $secrets = $client['secrets'] ?? []; if ($secrets === []): ?>
<p class="muted">No active secrets — rotate to add one.</p>
<?php else: ?>
<table>
<thead><tr><th>Id</th><th>Label</th><th>Created</th><th></th></tr></thead>
<tbody>
<?php foreach ($secrets as $s): ?>
<tr>
<td><code><?= $E($s['id']) ?></code></td>
<td><?= $E($s['label'] ?? '—') ?></td>
<td class="muted"><?= $s['created_at'] ? gmdate('Y-m-d H:i', (int) $s['created_at']) : '—' ?></td>
<td><form class="inline" method="post" action="<?= $E($u . '/secrets/' . rawurlencode((string) $s['id']) . '/delete') ?>" onsubmit="return confirm('Delete this secret? Any client still using it will stop working.')"><?= \AuthSign\Admin\Http\Csrf::field() ?><button class="btn ghost sm" type="submit">Delete</button></form></td>
</tr>
<?php endforeach; ?>
</tbody>
</table>
<?php endif; ?>
</div>

<div class="card">
<h2 style="margin-top:0">Access</h2>
<div class="row">
<?php if ($client['enabled']): ?>
<form class="inline" method="post" action="<?= $E($u . '/disable') ?>"><?= \AuthSign\Admin\Http\Csrf::field() ?><button class="btn ghost" type="submit">Disable client</button></form>
<?php else: ?>
<form class="inline" method="post" action="<?= $E($u . '/enable') ?>"><?= \AuthSign\Admin\Http\Csrf::field() ?><button class="btn" type="submit">Enable client</button></form>
<?php endif; ?>
<form class="inline" method="post" action="<?= $E($u . '/revoke') ?>" onsubmit="return confirm('Revoke all tokens issued so far? Takes effect within the guard poll interval (~60s).')"><?= \AuthSign\Admin\Http\Csrf::field() ?><button class="btn danger" type="submit">Revoke all tokens</button></form>
<?php if ($client['revoked_before'] !== null): ?>
<form class="inline" method="post" action="<?= $E($u . '/clear-revocation') ?>"><?= \AuthSign\Admin\Http\Csrf::field() ?><button class="btn ghost" type="submit">Clear revocation</button></form>
<span class="muted" style="font-size:13px">revoked before <?= gmdate('Y-m-d H:i', (int) $client['revoked_before']) ?> UTC</span>
<?php endif; ?>
</div>
</div>

<div class="card danger-zone">
<h2 style="margin-top:0">Delete</h2>
<p class="muted">Removes the client and all its secrets permanently.</p>
<form method="post" action="<?= $E($u . '/delete') ?>" onsubmit="return confirm('Delete client <?= $E($id) ?> and all its secrets? This cannot be undone.')"><?= \AuthSign\Admin\Http\Csrf::field() ?><button class="btn danger" type="submit">Delete client</button></form>
</div>

<p><a href="<?= $E($base . '/') ?>">← Back to clients</a></p>
