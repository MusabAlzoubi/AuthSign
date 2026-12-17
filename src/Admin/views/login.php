<?php /** @var string $base */ $E = '\AuthSign\Admin\Http\View::e'; ?>
<h1>Sign in</h1>
<p class="sub">AuthSign administration</p>
<div class="card" style="max-width:420px">
<form method="post" action="<?= $E($base . '/login') ?>">
<?= \AuthSign\Admin\Http\Csrf::field() ?>
<label for="u">Username</label>
<input id="u" type="text" name="username" autocomplete="username" autofocus required>
<label for="p">Password</label>
<input id="p" type="password" name="password" autocomplete="current-password" required>
<div style="margin-top:16px"><button class="btn" type="submit">Sign in</button></div>
</form>
</div>
