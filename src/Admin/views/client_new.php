<?php /** @var string $base @var array $old */ $E = '\AuthSign\Admin\Http\View::e'; $old = $old ?? []; ?>
<h1>New client</h1>
<p class="sub">A secret is generated and shown once after you create the client.</p>
<div class="card" style="max-width:620px">
<form method="post" action="<?= $E($base . '/clients') ?>">
<?= \AuthSign\Admin\Http\Csrf::field() ?>
<label for="id">Client id</label>
<input id="id" type="text" name="id" value="<?= $E($old['id'] ?? '') ?>" placeholder="my-hakeem-web" required>
<small class="hint">Lowercase: a letter then letters, digits, dot, dash or underscore (2–100).</small>
<label for="name">Name</label>
<input id="name" type="text" name="name" value="<?= $E($old['name'] ?? '') ?>" placeholder="My Hakeem Web" required>
<label for="owner">Owner <span class="muted">(optional)</span></label>
<input id="owner" type="text" name="owner" value="<?= $E($old['owner'] ?? '') ?>" placeholder="Web team">
<label for="scopes">Allowed scopes</label>
<textarea id="scopes" name="scopes" placeholder="hakeemi:read hakeemi:write certificate:read"><?= $E($old['scopes'] ?? '') ?></textarea>
<small class="hint">Space- or newline-separated, each <code>module:read</code>, <code>module:write</code>, or an endpoint route <code>module/controller/action</code> (that one action only).</small>
<label for="ttl">Token TTL (seconds)</label>
<input id="ttl" type="number" name="token_ttl" value="<?= $E($old['token_ttl'] ?? '600') ?>" min="60" max="86400" required>
<div style="margin-top:18px" class="row">
<button class="btn" type="submit">Create client</button>
<a class="btn ghost" href="<?= $E($base . '/') ?>">Cancel</a>
</div>
</form>
</div>
