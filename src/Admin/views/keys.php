<?php
/** @var array $keys @var string $base */
$E = '\AuthSign\Admin\Http\View::e';
?>
<div class="row" style="justify-content:space-between">
<div><h1>Signing keys</h1><p class="sub">ES256 (P-256). Published in JWKS when <code>active</code> or <code>next</code>, and while <code>retired</code> for one max token lifetime.</p></div>
<form class="inline" method="post" action="<?= $E($base . '/keys/generate') ?>"><?= \AuthSign\Admin\Http\Csrf::field() ?><button class="btn" type="submit">+ Generate next key</button></form>
</div>
<p class="muted" style="font-size:13.5px">Rotation: generate → put the private PEM in the issuer's <code>AUTH_SIGNING_KEY</code>/<code>AUTH_SIGNING_KID</code> → <strong>Activate</strong> (the old active becomes <code>retired</code> but stays published so its tokens still verify until they expire) → delete it once its grace window has passed. The issuer's signing key (<code>AUTH_SIGNING_KID</code>) cannot be retired or deleted. Tick <em>compromised</em> to unpublish a key immediately.</p>

<?php if ($keys === []): ?>
<div class="card muted">No keys recorded yet. The issuer publishes its configured signing key until the first key is recorded here.</div>
<?php else: ?>
<table>
<thead><tr><th>kid</th><th>Status</th><th>Created</th><th>Actions</th></tr></thead>
<tbody>
<?php foreach ($keys as $k): $kid = (string) $k['kid']; $ku = $base . '/keys/' . rawurlencode($kid); ?>
<tr>
<td><code><?= $E($kid) ?></code></td>
<td>
<?php $st = (string) $k['status']; ?>
<span class="pill <?= $st === 'active' ? 'on' : ($st === 'retired' ? 'off' : '') ?>" <?= $st === 'next' ? 'style="background:var(--line);color:var(--ink)"' : '' ?>><?= $E($st) ?></span>
</td>
<td class="muted"><?= $k['created_at'] ? gmdate('Y-m-d H:i', (int) $k['created_at']) : '—' ?></td>
<td><div class="row">
<?php if ($st !== 'active'): ?><form class="inline" method="post" action="<?= $E($ku . '/activate') ?>"><?= \AuthSign\Admin\Http\Csrf::field() ?><button class="btn sm" type="submit">Activate</button></form><?php endif; ?>
<?php if ($st !== 'retired'): ?><form class="inline" method="post" action="<?= $E($ku . '/retire') ?>"><?= \AuthSign\Admin\Http\Csrf::field() ?><button class="btn ghost sm" type="submit">Retire</button></form><?php endif; ?>
<form class="inline" method="post" action="<?= $E($ku . '/delete') ?>" onsubmit="return confirm('Remove key <?= $E($kid) ?>? Tokens signed by it will stop verifying once it is gone from JWKS.')"><?= \AuthSign\Admin\Http\Csrf::field() ?><label class="muted" style="font-size:12px"><input type="checkbox" name="compromised" value="1"> compromised</label> <button class="btn ghost sm" type="submit">Delete</button></form>
</div></td>
</tr>
<?php endforeach; ?>
</tbody>
</table>
<?php endif; ?>
