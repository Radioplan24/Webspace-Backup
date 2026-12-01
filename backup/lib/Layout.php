<?php
declare(strict_types=1);

/** Gemeinsame Grundlagen und Layout für Admin-Menü und Installation. */

/* ---------- Sitzung & Grundlagen ---------- */

$https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
session_name('rp24backup');
session_set_cookie_params(['lifetime' => 0, 'path' => '/', 'secure' => $https, 'httponly' => true, 'samesite' => 'Lax']);
session_start();
header('X-Frame-Options: DENY');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: same-origin');
header('Cache-Control: no-store');

if (empty($_SESSION['csrf'])) {
    $_SESSION['csrf'] = bin2hex(random_bytes(16));
}

$A = [
    'base' => (string)($_SERVER['SCRIPT_NAME'] ?? 'backup.php'),
    'csrf' => $_SESSION['csrf'],
    'https' => $https,
    // Design vor der Anmeldung: zuletzt gewähltes Design dieses Browsers
    'theme' => ($_COOKIE['rp24theme'] ?? '') === 'dark' ? 'dark' : 'light',
];

function a_theme_cookie(string $theme): void
{
    global $A;
    setcookie('rp24theme', $theme === 'dark' ? 'dark' : 'light', [
        'expires' => time() + 31536000, 'path' => '/', 'secure' => $A['https'], 'httponly' => true, 'samesite' => 'Lax',
    ]);
}

function a_url(array $q = []): string
{
    global $A;
    return $A['base'] . ($q ? '?' . http_build_query($q) : '');
}

function a_redirect(array $q = []): void
{
    header('Location: ' . a_url($q));
    exit;
}

function a_flash(string $type, string $msg): void
{
    $_SESSION['flash'][] = ['type' => $type, 'msg' => $msg];
}

function a_json(array $d): void
{
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($d, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function h($s): string
{
    return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
}

function a_csrf_field(): string
{
    global $A;
    return '<input type="hidden" name="csrf" value="' . h($A['csrf']) . '">';
}

function a_cron_url(array $cfg): string
{
    global $A;
    $host = (string)($_SERVER['HTTP_HOST'] ?? 'deine-domain.de');
    $dir = rtrim(str_replace('\\', '/', dirname($A['base'])), '/');
    return ($A['https'] ? 'https' : 'http') . '://' . $host . $dir . '/backup.php?cron=' . rawurlencode((string)$cfg['cron_key']);
}

function a_ago(int $ts): string
{
    if ($ts <= 0) {
        return 'noch nie';
    }
    $d = time() - $ts;
    if ($d < 60) {
        return 'gerade eben';
    }
    if ($d < 3600) {
        return 'vor ' . floor($d / 60) . ' Min.';
    }
    if ($d < 86400) {
        return 'vor ' . floor($d / 3600) . ' Std.';
    }
    return date('d.m.Y H:i', $ts);
}

function a_hours(float $h): string
{
    if ($h >= 24 && fmod($h, 24) == 0.0) {
        $d = (int)($h / 24);
        return $d === 1 ? 'täglich' : "alle $d Tage";
    }
    return 'alle ' . rtrim(rtrim(number_format($h, 2, ',', ''), '0'), ',') . ' Std.';
}

function a_suggest_storage(): string
{
    $doc = rtrim(str_replace('\\', '/', (string)($_SERVER['DOCUMENT_ROOT'] ?? '')), '/');
    $parent = $doc !== '' ? dirname($doc) : '';
    if ($parent !== '' && $parent !== '/' && $parent !== '.' && is_dir($parent) && is_writable($parent)) {
        return $parent . '/webspace-backups';
    }
    return str_replace('\\', '/', dirname(__DIR__)) . '/storage';
}

function a_check_storage(string $path): string
{
    $path = rtrim(trim($path), '/\\');
    if ($path === '') {
        throw new RuntimeException('Bitte einen Speicherort angeben');
    }
    if (!preg_match('#^(/|[A-Za-z]:[\\\\/])#', $path)) {
        throw new RuntimeException('Bitte einen absoluten Pfad angeben (beginnt mit /)');
    }
    Util::protectDir($path);
    if (!is_writable($path)) {
        throw new RuntimeException('Speicherort ist nicht beschreibbar: ' . $path);
    }
    return $path;
}

/* =================================================================
   LAYOUT
   ================================================================= */

function a_layout_start(string $title, string $active, bool $nav = true): void
{
    global $A;
    $A['nav'] = $nav;
    ?><!DOCTYPE html>
<html lang="de" data-theme="<?= ($A['theme'] ?? 'light') === 'dark' ? 'dark' : 'light' ?>">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title><?= h($title) ?> – Webspace-Backup</title>
<style>
:root{color-scheme:light;--bg:#dfe5ee;--card:#f5f7fa;--text:#1a2232;--muted:#5d6779;--line:#cdd6e2;--soft:#e9eef5;--accent:#2f5aa8;--accent-dark:#244884;--accent-soft:#d9e3f3;--red:#b8423c;--heading:#1f3358;--ok:#2e7a46;--ok-soft:#dcece1;--warn:#9a6420;--warn-soft:#f1e6d4;--err:#a83832;--err-soft:#f3dedc;--danger-line:#e2bcb9;--side-from:#1f3358;--side-to:#2c4a7e;--side-text:#d3ddef;--side-active-bg:#f5f7fa;--side-active-text:#1f3358;--solo-from:#1f3358;--solo-to:#3a5a92;--shadow:rgba(20,35,60,.08)}
html[data-theme=dark]{color-scheme:dark;--bg:#121720;--card:#1a212c;--text:#dfe5ee;--muted:#919cb0;--line:#2a3342;--soft:#161c26;--accent:#5a82cc;--accent-dark:#4a6fb3;--accent-soft:#1f2c44;--red:#c9605a;--heading:#c9d6ec;--ok:#6cbf86;--ok-soft:#18291f;--warn:#d7a656;--warn-soft:#2b2416;--err:#e07a74;--err-soft:#331c1c;--danger-line:#5a2c2a;--side-from:#0e131b;--side-to:#16203a;--side-text:#b7c3d8;--side-active-bg:#2a3d63;--side-active-text:#fff;--solo-from:#0e131b;--solo-to:#1c2a48;--shadow:rgba(0,0,0,.35)}
*{box-sizing:border-box}
html,body{margin:0}
body{background:var(--bg);color:var(--text);font:15px/1.55 system-ui,-apple-system,"Segoe UI",Roboto,"Helvetica Neue",Arial,sans-serif}
a{color:var(--accent);text-decoration:none}
.shell{display:flex;min-height:100vh}
aside{width:240px;flex:0 0 240px;background:linear-gradient(180deg,var(--side-from) 0%,var(--side-to) 100%);color:var(--side-text);padding:0 14px 22px;display:flex;flex-direction:column;gap:4px;border-top:5px solid var(--red)}
aside .brand{font-weight:750;color:#fff;font-size:17.5px;padding:22px 12px 20px;display:flex;flex-direction:column;letter-spacing:.2px}
aside .brand::before{content:"";width:34px;height:6px;border-radius:3px;background:linear-gradient(90deg,var(--red) 0 50%,#fff 50% 100%);margin-bottom:12px}
aside .brand small{display:block;font-weight:400;font-size:12.5px;color:var(--side-text);opacity:.85;margin-top:2px}
aside a,aside button{display:flex;align-items:center;gap:10px;color:var(--side-text);padding:9px 12px;border-radius:8px;font:inherit;font-size:14.5px;background:none;border:0;width:100%;text-align:left;cursor:pointer}
aside a:hover,aside button:hover{background:rgba(255,255,255,.1);color:#fff}
aside a.active{background:var(--side-active-bg);color:var(--side-active-text);font-weight:600;box-shadow:inset 4px 0 0 var(--red)}
aside svg{width:18px;height:18px;flex:0 0 18px;stroke:currentColor;fill:none;stroke-width:1.8;stroke-linecap:round;stroke-linejoin:round}
aside .spacer{flex:1}
main{flex:1;min-width:0;padding:30px 34px 60px}
.wrap{max-width:1080px;margin:0 auto}
h1{font-size:25px;margin:0 0 6px;font-weight:720;color:var(--heading)}
.head h1::after{content:"";display:block;width:46px;height:4px;border-radius:2px;background:var(--red);margin-top:8px}
h2{color:var(--heading)}
h2{font-size:18px;margin:0 0 4px;font-weight:650}
h3{font-size:15px;margin:22px 0 8px;font-weight:650}
.head{display:flex;justify-content:space-between;align-items:flex-start;gap:16px;flex-wrap:wrap;margin-bottom:22px}
.muted{color:var(--muted)}
.small{font-size:13px}
.card{background:var(--card);border:1px solid var(--line);border-radius:12px;padding:22px 24px;margin-bottom:20px;box-shadow:0 1px 3px var(--shadow)}
.card.narrow{max-width:460px;margin:10vh auto}
body.solo{background:linear-gradient(160deg,var(--solo-from) 0%,var(--solo-to) 100%);min-height:100vh}
body.solo .card{border-top:5px solid var(--red);box-shadow:0 20px 50px rgba(0,0,0,.3)}
.grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(170px,1fr));gap:12px;margin:16px 0}
.kv{background:var(--soft);border-radius:9px;padding:10px 14px;border-left:3px solid var(--accent)}
.kv b{display:block;font-size:12px;color:var(--muted);font-weight:500}
.badge{display:inline-block;padding:2px 10px;border-radius:99px;font-size:12.5px;font-weight:600}
.badge.ok{background:var(--ok-soft);color:var(--ok)}.badge.warn{background:var(--warn-soft);color:var(--warn)}.badge.err{background:var(--err-soft);color:var(--err)}.badge.info{background:var(--accent-soft);color:var(--accent)}
.ok{color:var(--ok)}.warn{color:var(--warn)}.err{color:var(--err)}
.alert{padding:12px 16px;border-radius:9px;margin-bottom:16px;white-space:pre-line}
.alert.ok{background:var(--ok-soft);color:var(--ok)}.alert.err{background:var(--err-soft);color:var(--err)}.alert.warn{background:var(--warn-soft);color:var(--warn)}.alert.info{background:var(--accent-soft);color:var(--text)}
button,.btn{appearance:none;border:1px solid var(--line);background:var(--card);color:var(--text);padding:8px 15px;border-radius:8px;font:inherit;font-size:14px;cursor:pointer;display:inline-flex;align-items:center;gap:6px;line-height:1.3}
button:hover,.btn:hover{border-color:var(--muted)}
.primary{background:var(--accent)!important;border-color:var(--accent)!important;color:#fff!important;box-shadow:0 1px 3px var(--shadow)}
.primary:hover{background:var(--accent-dark)!important;border-color:var(--accent-dark)!important}
.danger{border-color:var(--danger-line)!important}
.danger:hover{background:var(--red)!important;border-color:var(--red)!important;color:#fff!important}
.danger{color:var(--err)!important}
button:disabled{opacity:.55;cursor:default}
.actions{display:flex;gap:8px;flex-wrap:wrap;align-items:center;margin-top:14px}
.actions form{margin:0}
label{display:block;margin:14px 0 0;font-weight:550;font-size:14px}
label small{font-weight:400;color:var(--muted);margin-left:4px}
input[type=text],input[type=password],input[type=number],input[type=url],input[type=email],select,textarea{display:block;width:100%;margin-top:6px;padding:9px 12px;border:1px solid var(--line);border-radius:8px;background:var(--card);color:var(--text);font:inherit;font-size:14.5px}
textarea{min-height:90px;resize:vertical}
input:focus,select:focus,textarea:focus{outline:2px solid var(--accent-soft);border-color:var(--accent)}
.check{display:flex;gap:9px;align-items:flex-start;font-weight:450}
.check input{margin-top:4px}
.row{display:grid;grid-template-columns:1fr 1fr;gap:0 16px}
.row3{display:grid;grid-template-columns:repeat(3,1fr);gap:0 16px}
.inline{display:flex;gap:8px;align-items:flex-end}
.inline input{flex:1}
.hint{font-size:13px;color:var(--muted);margin-top:5px}
table{width:100%;border-collapse:collapse;font-size:14px}
th,td{text-align:left;padding:10px 8px;border-bottom:1px solid var(--line);vertical-align:top}
th{color:var(--heading);font-weight:600;font-size:13px;background:var(--soft)}
td .btn,td button{padding:5px 10px;font-size:13px}
td .actions{margin-top:0;gap:6px}
.progress{margin-top:14px;padding:12px 14px;border-radius:9px;background:var(--soft);white-space:pre-line;display:none}
.bar{height:6px;background:var(--line);border-radius:3px;overflow:hidden;margin-top:8px}
.bar i{display:block;height:100%;background:linear-gradient(90deg,var(--accent),var(--red));width:0;transition:width .3s}
details{margin-top:12px}
summary{cursor:pointer;color:var(--muted);font-size:14px}
.log{margin-top:8px;font-size:13px;color:var(--muted);max-height:340px;overflow:auto;background:var(--soft);padding:10px 14px;border-radius:9px}
.log div{white-space:pre-wrap;word-break:break-word;padding:1px 0}
.copy{display:flex;gap:8px;align-items:center;background:var(--soft);border:1px solid var(--line);border-radius:8px;padding:8px 8px 8px 12px;margin-top:8px}
.copy span{flex:1;word-break:break-all;font-size:14px}
.steps{margin:6px 0 0;padding-left:20px}
.steps li{margin:6px 0}
.dbrow{border:1px solid var(--line);border-radius:10px;padding:4px 14px 14px;margin-top:12px;position:relative}
.dbrow .rm{position:absolute;top:10px;right:10px}
.jobs{display:grid;grid-template-columns:repeat(auto-fill,minmax(320px,1fr));gap:18px}
.jobs .card{margin:0;display:flex;flex-direction:column}
.jobs .card .actions{margin-top:auto;padding-top:14px}
.danger-zone{border-color:var(--danger-line);border-left:4px solid var(--red)}
.theme-switch{margin-top:6px}
.step{display:flex;gap:16px;padding:16px 0;border-top:1px solid var(--line)}
.step:first-of-type{border-top:0;padding-top:6px}
.step .num{flex:0 0 36px;height:36px;border-radius:50%;background:var(--accent);color:#fff;font-weight:700;display:flex;align-items:center;justify-content:center;font-size:16px}
.step.done .num{background:var(--ok)}
.stxt{flex:1;min-width:0}
.stxt p{margin:6px 0}
.stxt ul,.stxt ol{margin:6px 0;padding-left:20px}
.stxt li{margin:4px 0}
.shead{display:flex;gap:10px;align-items:center;flex-wrap:wrap}
.shead h3{margin:0;font-size:16px;color:var(--heading)}
.faq details{border-top:1px solid var(--line);padding:10px 0 0;margin-top:10px}
.faq details summary{color:var(--text);font-weight:550}
.faq details p{margin:8px 0 2px;color:var(--muted)}
.foot{margin-top:34px;padding-top:16px;border-top:1px solid var(--line);text-align:center;font-size:13px;color:var(--muted)}
.foot a{color:var(--accent);font-weight:600}
body.solo .foot{border-top:0;color:rgba(255,255,255,.75);margin-top:-6vh}
body.solo .foot a{color:#fff}
.seg{display:inline-flex;border:1px solid var(--line);border-radius:9px;overflow:hidden;margin-top:8px}
.seg label{margin:0;padding:8px 16px;cursor:pointer;font-weight:500;display:flex;gap:8px;align-items:center}
.seg label+label{border-left:1px solid var(--line)}
.seg input{margin:0}
@media (max-width:860px){
 .shell{flex-direction:column}
 aside{width:auto;flex:none;flex-direction:row;flex-wrap:wrap;padding:10px;gap:2px}
 aside .brand{width:100%;padding:4px 8px 8px}
 aside a,aside button{width:auto;padding:7px 10px;font-size:13.5px}
 aside .spacer{display:none}
 main{padding:20px 14px 50px}
 .row,.row3{grid-template-columns:1fr}
}
</style>
</head>
<body<?= $nav ? '' : ' class="solo"' ?>>
<?php if ($nav): ?>
<div class="shell">
<aside>
    <div class="brand">Webspace-Backup<small><?= h($A['user'] ?? '') ?><?= !empty($A['admin']) ? ' · Administrator' : '' ?></small></div>
    <a href="<?= h(a_url()) ?>" class="<?= $active === 'dashboard' ? 'active' : '' ?>"><svg viewBox="0 0 24 24"><rect x="3" y="3" width="7" height="9" rx="1.5"/><rect x="14" y="3" width="7" height="5" rx="1.5"/><rect x="14" y="12" width="7" height="9" rx="1.5"/><rect x="3" y="16" width="7" height="5" rx="1.5"/></svg>Übersicht</a>
    <?php if (!empty($A['admin'])): ?>
    <a href="<?= h(a_url(['p' => 'jobs'])) ?>" class="<?= $active === 'jobs' ? 'active' : '' ?>"><svg viewBox="0 0 24 24"><ellipse cx="12" cy="5.5" rx="8" ry="2.5"/><path d="M4 5.5v6c0 1.4 3.6 2.5 8 2.5s8-1.1 8-2.5v-6"/><path d="M4 11.5v7c0 1.4 3.6 2.5 8 2.5s8-1.1 8-2.5v-7"/></svg>Backup-Jobs</a>
    <a href="<?= h(a_url(['p' => 'edit'])) ?>" class="<?= $active === 'new' ? 'active' : '' ?>"><svg viewBox="0 0 24 24"><circle cx="12" cy="12" r="9"/><path d="M12 8v8M8 12h8"/></svg>Neuer Job</a>
    <a href="<?= h(a_url(['p' => 'agent'])) ?>" class="<?= $active === 'agent' ? 'active' : '' ?>"><svg viewBox="0 0 24 24"><path d="M12 3v12M7 10l5 5 5-5"/><path d="M4 17v2a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2v-2"/></svg>Agent erstellen</a>
    <a href="<?= h(a_url(['p' => 'settings'])) ?>" class="<?= $active === 'settings' ? 'active' : '' ?>"><svg viewBox="0 0 24 24"><circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.7 1.7 0 0 0 .3 1.8l.1.1a2 2 0 1 1-2.8 2.8l-.1-.1a1.7 1.7 0 0 0-1.8-.3 1.7 1.7 0 0 0-1 1.5V21a2 2 0 1 1-4 0v-.1a1.7 1.7 0 0 0-1.1-1.5 1.7 1.7 0 0 0-1.8.3l-.1.1a2 2 0 1 1-2.8-2.8l.1-.1a1.7 1.7 0 0 0 .3-1.8 1.7 1.7 0 0 0-1.5-1H3a2 2 0 1 1 0-4h.1a1.7 1.7 0 0 0 1.5-1.1 1.7 1.7 0 0 0-.3-1.8l-.1-.1a2 2 0 1 1 2.8-2.8l.1.1a1.7 1.7 0 0 0 1.8.3H9a1.7 1.7 0 0 0 1-1.5V3a2 2 0 1 1 4 0v.1a1.7 1.7 0 0 0 1 1.5 1.7 1.7 0 0 0 1.8-.3l.1-.1a2 2 0 1 1 2.8 2.8l-.1.1a1.7 1.7 0 0 0-.3 1.8V9a1.7 1.7 0 0 0 1.5 1H21a2 2 0 1 1 0 4h-.1a1.7 1.7 0 0 0-1.5 1z"/></svg>Einstellungen</a>
    <a href="<?= h(a_url(['p' => 'users'])) ?>" class="<?= $active === 'users' ? 'active' : '' ?>"><svg viewBox="0 0 24 24"><circle cx="9" cy="8" r="3.5"/><path d="M2.5 20c.6-3.4 3.3-5.5 6.5-5.5s5.9 2.1 6.5 5.5"/><circle cx="17.5" cy="9" r="2.5"/><path d="M17 14.5c2.4.2 4.1 1.9 4.5 4.5"/></svg>Benutzer</a>
    <?php endif; ?>
    <a href="<?= h(a_url(['p' => 'help'])) ?>" class="<?= $active === 'help' ? 'active' : '' ?>"><svg viewBox="0 0 24 24"><path d="M4 5.5A2.5 2.5 0 0 1 6.5 3H20v15H6.5A2.5 2.5 0 0 0 4 20.5z"/><path d="M4 20.5A2.5 2.5 0 0 0 6.5 23H20v-5"/><path d="M9 8h7M9 11.5h5"/></svg>Anleitung</a>
    <a href="<?= h(a_url(['p' => 'account'])) ?>" class="<?= $active === 'account' ? 'active' : '' ?>"><svg viewBox="0 0 24 24"><rect x="4" y="10" width="16" height="11" rx="2"/><path d="M8 10V7a4 4 0 0 1 8 0v3"/></svg>Mein Konto</a>
    <div class="spacer"></div>
    <form method="post" action="<?= h(a_url()) ?>" class="theme-switch js-theme"><input type="hidden" name="action" value="theme"><input type="hidden" name="theme" value="<?= ($A['theme'] ?? 'light') === 'dark' ? 'light' : 'dark' ?>"><input type="hidden" name="back" value="<?= h((string)($_SERVER['QUERY_STRING'] ?? '')) ?>"><?= a_csrf_field() ?>
        <button type="submit"><svg viewBox="0 0 24 24"><path d="M21 12.8A9 9 0 1 1 11.2 3a7 7 0 0 0 9.8 9.8z"/></svg><span><?= ($A['theme'] ?? 'light') === 'dark' ? 'Helles Design' : 'Dunkles Design' ?></span></button></form>
    <form method="post" action="<?= h(a_url()) ?>"><input type="hidden" name="action" value="logout"><?= a_csrf_field() ?><button type="submit"><svg viewBox="0 0 24 24"><path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4M16 17l5-5-5-5M21 12H9"/></svg>Abmelden</button></form>
</aside>
<main><div class="wrap">
<?php
        foreach ($_SESSION['flash'] ?? [] as $f) {
            echo '<div class="alert ' . h($f['type']) . '">' . h($f['msg']) . '</div>';
        }
        unset($_SESSION['flash']);
    else: ?>
<main><div class="wrap">
<?php endif;
}

function a_layout_end(): void
{
    global $A;
    ?>
<footer class="foot">&copy; <?= date('Y') ?> <a href="https://radioplan24.com" target="_blank" rel="noopener">RadioPlan24</a> · Webspace-Backup</footer>
</div></main>
<?php if (!empty($A['nav'])): ?></div><?php endif; ?>
<script>
(function () {
    var csrf = <?= json_encode($A['csrf']) ?>;
    var url = <?= json_encode(a_url()) ?>;
    function post(data) {
        var fd = new FormData();
        Object.keys(data).forEach(function (k) { fd.append(k, data[k]); });
        fd.append('csrf', csrf);
        return fetch(url, { method: 'POST', body: fd, credentials: 'same-origin' })
            .then(function (r) { return r.json(); })
            .catch(function () { return { state: 'neterror', message: 'Verbindung unterbrochen – neuer Versuch …' }; });
    }
    function sleep(ms) { return new Promise(function (r) { setTimeout(r, ms); }); }

    document.querySelectorAll('[data-job]').forEach(function (sec) {
        var job = sec.getAttribute('data-job');
        var box = sec.querySelector('.progress');
        var runBtn = sec.querySelector('.js-run');
        var testBtn = sec.querySelector('.js-test');
        if (!box) { return; }
        var txt = box.querySelector('.txt');
        var bar = box.querySelector('.bar i');
        function show(msg, cls) {
            box.style.display = 'block';
            txt.textContent = msg;
            txt.className = 'txt ' + (cls || '');
            var m = /\((\d+) %\)/.exec(msg);
            if (m) { bar.style.width = m[1] + '%'; }
        }
        if (runBtn) {
            runBtn.addEventListener('click', async function () {
                runBtn.disabled = true;
                var force = runBtn.getAttribute('data-force') === '1';
                var netErrors = 0;
                show('Starte …');
                while (true) {
                    var r = await post({ action: 'step', job: job, force: force ? '1' : '0' });
                    force = false;
                    if (r.state === 'continue') { netErrors = 0; show(r.message); continue; }
                    if (r.state === 'busy') { show('Läuft gerade in einem anderen Prozess (z. B. Cronjob) – warte …'); await sleep(5000); continue; }
                    if (r.state === 'neterror') { if (++netErrors > 5) { show('Verbindung zum Server verloren.', 'err'); break; } show(r.message); await sleep(5000); continue; }
                    if (r.state === 'done') { bar.style.width = '100%'; show(r.message, 'ok'); await sleep(1200); location.reload(); return; }
                    if (r.state === 'idle') { show(r.message); await sleep(800); location.reload(); return; }
                    show('Fehler: ' + r.message + '\nDer Lauf kann mit „Fortsetzen" wieder aufgenommen werden.', 'err');
                    runBtn.textContent = 'Fortsetzen';
                    runBtn.setAttribute('data-force', '0');
                    break;
                }
                runBtn.disabled = false;
            });
        }
        if (testBtn) {
            testBtn.addEventListener('click', async function () {
                testBtn.disabled = true;
                show('Teste Verbindung …');
                var r = await post({ action: 'test', job: job });
                show(r.message, r.state === 'ok' ? 'ok' : 'err');
                testBtn.disabled = false;
            });
        }
    });

    document.querySelectorAll('.js-gen').forEach(function (b) {
        b.addEventListener('click', function () {
            var a = new Uint8Array(24);
            crypto.getRandomValues(a);
            document.getElementById(b.getAttribute('data-target')).value = Array.from(a, function (x) { return ('0' + x.toString(16)).slice(-2); }).join('');
        });
    });
    document.querySelectorAll('.js-copy').forEach(function (b) {
        b.addEventListener('click', function () {
            var t = document.getElementById(b.getAttribute('data-target')).textContent;
            var done = function () { var o = b.textContent; b.textContent = 'Kopiert'; setTimeout(function () { b.textContent = o; }, 1500); };
            if (navigator.clipboard && window.isSecureContext) { navigator.clipboard.writeText(t).then(done); }
            else { var ta = document.createElement('textarea'); ta.value = t; document.body.appendChild(ta); ta.select(); try { document.execCommand('copy'); done(); } catch (e) {} ta.remove(); }
        });
    });
    var dbMode = document.querySelectorAll('input[name=db_mode]');
    function syncDb() { var l = document.getElementById('db_list_wrap'); if (!l) { return; } var v = document.querySelector('input[name=db_mode]:checked'); l.style.display = v && v.value === 'list' ? 'block' : 'none'; }
    dbMode.forEach(function (r) { r.addEventListener('change', syncDb); }); syncDb();
    document.querySelectorAll('.js-theme').forEach(function (f) {
        f.addEventListener('submit', function (e) {
            e.preventDefault();
            var inp = f.querySelector('input[name=theme]');
            var t = inp.value;
            document.documentElement.setAttribute('data-theme', t);
            inp.value = t === 'dark' ? 'light' : 'dark';
            f.querySelector('span').textContent = t === 'dark' ? 'Helles Design' : 'Dunkles Design';
            post({ action: 'theme', theme: t, ajax: '1' });
        });
    });
    var tr = document.querySelectorAll('input[name=transport]');
    function syncTr() { var w = document.getElementById('smtp_wrap'); if (!w) { return; } var v = document.querySelector('input[name=transport]:checked'); w.style.display = v && v.value === 'smtp' ? 'block' : 'none'; }
    tr.forEach(function (r) { r.addEventListener('change', syncTr); }); syncTr();
    var roles = document.querySelectorAll('input[name=role]');
    function syncRole() {
        var w = document.getElementById('user_jobs'); if (!w) { return; }
        var v = document.querySelector('input[name=role]:checked'); var adm = v && v.value === 'admin';
        w.style.display = adm ? 'none' : 'block';
        var sel = document.querySelector('select[name=notify]'); if (!sel) { return; }
        var o = sel.querySelector('option[data-admin]'); if (!o) { return; }
        o.hidden = !adm; o.disabled = !adm;
        if (!adm && sel.value === 'daily') { sel.value = 'each'; }
    }
    roles.forEach(function (r) { r.addEventListener('change', syncRole); }); syncRole();

    var addDb = document.getElementById('add-db');
    if (addDb) {
        var list = document.getElementById('db-rows');
        var tpl = document.getElementById('db-tpl').innerHTML;
        var n = list.querySelectorAll('.dbrow').length;
        addDb.addEventListener('click', function () {
            var div = document.createElement('div');
            div.innerHTML = tpl.replace(/__I__/g, String(n++));
            list.appendChild(div.firstElementChild);
        });
        list.addEventListener('click', function (e) {
            if (e.target.classList.contains('rm')) { e.target.closest('.dbrow').remove(); }
        });
    }
})();
</script>
</body>
</html>
<?php
}

