<?php
/** @var string $content @var string $base @var string $title @var ?string $user @var array $flash @var ?array $once @var string $active */
$title = $title ?? 'Admin';
$user = $user ?? null;
$flash = $flash ?? [];
$once = $once ?? null;
$active = $active ?? '';
$nav = static function (string $key, string $label, string $href) use ($active, $base): string {
    $cls = $active === $key ? ' class="on"' : '';
    return '<a' . $cls . ' href="' . \AuthSign\Admin\Http\View::e($base . $href) . '">' . \AuthSign\Admin\Http\View::e($label) . '</a>';
};
?><!doctype html>
<html lang="en" dir="ltr">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex,nofollow">
<title><?= \AuthSign\Admin\Http\View::e($title) ?> · AuthSign admin</title>
<style>
:root{color-scheme:light dark;--bg:#f4f3f0;--panel:#fff;--ink:#17150f;--mute:#6b665d;--line:#d9d4ca;--acc:#1f6f4a;--danger:#c0341d;--code:#f0ede7}
@media(prefers-color-scheme:dark){:root{--bg:#141310;--panel:#201d18;--ink:#eceae4;--mute:#a39d93;--line:#39342c;--acc:#52c98a;--danger:#ff6a4d;--code:#1b1915}}
*{box-sizing:border-box}
body{margin:0;background:var(--bg);color:var(--ink);font:15.5px/1.6 system-ui,"Segoe UI",sans-serif}
a{color:var(--acc)}
header{background:var(--ink);color:var(--bg)}
header .in{max-width:980px;margin:0 auto;padding:12px 18px;display:flex;gap:18px;align-items:center;flex-wrap:wrap}
header b{font-size:16px}
header nav{display:flex;gap:4px;flex-wrap:wrap}
header nav a{color:var(--bg);text-decoration:none;padding:6px 11px;border-radius:6px;font-size:14px;opacity:.85}
header nav a.on,header nav a:hover{background:rgba(255,255,255,.16);opacity:1}
header .sp{margin-inline-start:auto;font-size:13.5px;opacity:.85;display:flex;gap:10px;align-items:center}
header form{margin:0}
header .lg{background:none;border:1px solid currentColor;color:inherit;border-radius:6px;padding:5px 10px;cursor:pointer;font:inherit;font-size:13px}
main{max-width:980px;margin:0 auto;padding:22px 18px 70px}
h1{font-size:25px;margin:0 0 4px}
h2{font-size:18px;margin:26px 0 8px}
.sub{color:var(--mute);margin:0 0 18px}
.card{background:var(--panel);border:1px solid var(--line);border-radius:10px;padding:16px 18px;margin:14px 0}
table{width:100%;border-collapse:collapse;background:var(--panel);border:1px solid var(--line);border-radius:10px;overflow:hidden}
th,td{padding:10px 12px;text-align:start;border-bottom:1px solid var(--line);font-size:14px;vertical-align:top}
th{background:var(--code);font-size:12.5px;text-transform:uppercase;letter-spacing:.03em;color:var(--mute)}
tr:last-child td{border-bottom:0}
code,.mono{font-family:ui-monospace,Menlo,monospace;font-size:.9em;background:var(--code);padding:1px 5px;border-radius:4px;word-break:break-all}
label{display:block;font-weight:600;font-size:13.5px;margin:12px 0 4px}
input[type=text],input[type=password],input[type=number],textarea,select{width:100%;padding:9px 11px;border:1px solid var(--line);border-radius:7px;background:var(--bg);color:var(--ink);font:inherit}
textarea{min-height:76px;resize:vertical;font-family:ui-monospace,Menlo,monospace;font-size:13.5px}
small.hint{color:var(--mute);font-size:12.5px;display:block;margin-top:3px}
.btn{display:inline-block;border:0;border-radius:7px;background:var(--acc);color:#fff;padding:9px 15px;font:inherit;font-weight:600;cursor:pointer;text-decoration:none}
.btn.ghost{background:transparent;color:var(--ink);border:1px solid var(--line)}
.btn.danger{background:var(--danger)}
.btn.sm{padding:5px 10px;font-size:13px}
.row{display:flex;gap:8px;flex-wrap:wrap;align-items:center}
.pill{display:inline-block;padding:2px 9px;border-radius:999px;font-size:12px;font-weight:700}
.pill.on{background:var(--acc);color:#fff}.pill.off{background:var(--line);color:var(--mute)}
.pill.rev{background:var(--danger);color:#fff}
.flash{padding:11px 14px;border-radius:9px;margin:12px 0;font-weight:600}
.flash.ok{background:color-mix(in srgb,var(--acc) 18%,transparent);border:1px solid var(--acc)}
.flash.err{background:color-mix(in srgb,var(--danger) 16%,transparent);border:1px solid var(--danger)}
.once{background:color-mix(in srgb,var(--acc) 14%,transparent);border:1px dashed var(--acc);border-radius:10px;padding:14px 16px;margin:14px 0}
.once .v{display:block;margin-top:6px;font-size:15px;background:var(--panel);padding:10px 12px;border-radius:7px;border:1px solid var(--line)}
.danger-zone{border-color:var(--danger)}
.muted{color:var(--mute)}
form.inline{display:inline;margin:0}
</style>
</head>
<body>
<header><div class="in">
<b>AuthSign</b>
<?php if ($user !== null): ?>
<nav>
<?= $nav('clients', 'Clients', '/') ?>
<?= $nav('keys', 'Signing keys', '/keys') ?>
<?= $nav('audit', 'Audit log', '/audit') ?>
</nav>
<span class="sp">
<span><?= \AuthSign\Admin\Http\View::e($user) ?></span>
<form method="post" action="<?= \AuthSign\Admin\Http\View::e($base . '/logout') ?>"><?= \AuthSign\Admin\Http\Csrf::field() ?><button class="lg">Sign out</button></form>
</span>
<?php endif; ?>
</div></header>
<main>
<?php foreach ($flash as $f): ?>
<div class="flash <?= $f['type'] === 'err' ? 'err' : 'ok' ?>"><?= \AuthSign\Admin\Http\View::e($f['msg']) ?></div>
<?php endforeach; ?>
<?php if ($once !== null): ?>
<div class="once"><strong><?= \AuthSign\Admin\Http\View::e($once['label']) ?></strong> — <?= \AuthSign\Admin\Http\View::e($once['note']) ?><code class="v"><?= \AuthSign\Admin\Http\View::e($once['value']) ?></code></div>
<?php endif; ?>
<?= $content ?>
</main>
</body>
</html>
