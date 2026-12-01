<?php
/**
 * RP24 Webspace-Backup – Installation
 * Einmal im Browser aufrufen: https://deine-domain.de/backup/install.php
 */

declare(strict_types=1);

@ini_set('display_errors', '0');
error_reporting(E_ALL);

/* ---------- Mindestanforderung vor allem anderen ---------- */
if (PHP_VERSION_ID < 70400) {
    http_response_code(500);
    exit('PHP 7.4 oder neuer wird benötigt (vorhanden: ' . PHP_VERSION . '). Bitte die PHP-Version im Kundenmenü des Hosters umstellen.');
}

require __DIR__ . '/lib/Util.php';
require __DIR__ . '/lib/Config.php';

$cfg = Config::load();
$installed = $cfg !== null && Config::hasAdmin($cfg);

require __DIR__ . '/lib/Layout.php';

$adminUrl = rtrim(str_replace('\\', '/', dirname($A['base'])), '/') . '/index.php';

/* ---------- Systemprüfung ---------- */
$checks = [];
$add = function (string $label, bool $ok, string $detail, bool $required = true) use (&$checks): void {
    $checks[] = ['label' => $label, 'ok' => $ok, 'detail' => $detail, 'required' => $required];
};
$add('PHP-Version', PHP_VERSION_ID >= 70400, PHP_VERSION . ' (mind. 7.4)');
$add('cURL', function_exists('curl_init'), function_exists('curl_init') ? 'vorhanden' : 'fehlt – für die Verbindung zum Agent nötig');
$add('zlib', function_exists('deflate_init') && function_exists('gzopen'), function_exists('deflate_init') ? 'vorhanden' : 'fehlt – für Komprimierung nötig');
$add('JSON', function_exists('json_encode'), function_exists('json_encode') ? 'vorhanden' : 'fehlt');
$add('Sitzungen', function_exists('session_start'), 'für die Anmeldung');
$dirWritable = is_writable(__DIR__);
$add('Ordner beschreibbar', $dirWritable, $dirWritable ? __DIR__ : __DIR__ . ' ist nicht beschreibbar – config.php kann nicht angelegt werden (Rechte auf 755 setzen)');
$add('Hardlinks', function_exists('link'), function_exists('link') ? 'verfügbar – Snapshots sparen Speicherplatz' : 'nicht verfügbar – Dateien werden kopiert', false);
$add('HTTPS', $A['https'], $A['https'] ? 'Verbindung verschlüsselt' : 'Admin-Menü besser über https:// aufrufen', false);
$allOk = true;
foreach ($checks as $c) {
    if ($c['required'] && !$c['ok']) {
        $allOk = false;
    }
}

/* ---------- Installation ausführen ---------- */
$error = '';
$storageVal = $cfg['storage'] ?? a_suggest_storage();
$A['nav'] = false;
$deleteSelf = true;

if (!$installed && $allOk && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && ($_POST['action'] ?? '') === 'install') {
    $storageVal = (string)($_POST['storage'] ?? '');
    $deleteSelf = !empty($_POST['delete_self']);
    try {
        if (!hash_equals($A['csrf'], (string)($_POST['csrf'] ?? ''))) {
            throw new RuntimeException('Sitzung abgelaufen, bitte erneut absenden');
        }
        $uname = strtolower(trim((string)($_POST['username'] ?? '')));
        if (!preg_match(Config::USER_RE, $uname)) {
            throw new RuntimeException('Benutzername: 3–40 Zeichen, Kleinbuchstaben, Ziffern und . _ @ -');
        }
        $pw = (string)($_POST['password'] ?? '');
        if (strlen($pw) < 8) {
            throw new RuntimeException('Das Passwort muss mindestens 8 Zeichen haben');
        }
        if ($pw !== (string)($_POST['password2'] ?? '')) {
            throw new RuntimeException('Die Passwörter stimmen nicht überein');
        }
        $new = $cfg ?? Config::defaults();
        $new['storage'] = a_check_storage($storageVal);
        $new['ui_password_hash'] = '';
        $new['ui_password'] = '';
        $new['users'] = (array)($new['users'] ?? []);
        $new['users'][$uname] = ['name' => 'Administrator', 'role' => 'admin', 'hash' => password_hash($pw, PASSWORD_DEFAULT), 'jobs' => [], 'active' => true];
        if (strlen((string)$new['cron_key']) < 16 || strpos((string)$new['cron_key'], 'BITTE-') === 0) {
            $new['cron_key'] = Config::randomKey(20);
        }
        $new['tuning'] = (array)($new['tuning'] ?? []) + Config::tuningDefaults();
        Config::save($new);
        $check = Config::load();
        if ($check === null || !Config::hasAdmin($check)) {
            throw new RuntimeException('config.php wurde geschrieben, lässt sich aber nicht lesen');
        }

        session_regenerate_id(true);
        $_SESSION['user'] = $uname;
        $_SESSION['umark'] = Config::sessionMark($check, $uname);
        $removed = $deleteSelf && @unlink(__FILE__);
        a_flash('ok', 'Installation abgeschlossen.' . ($removed ? ' Die install.php wurde gelöscht.' : ($deleteSelf ? ' Bitte die install.php per FTP löschen.' : '')) . ' Lege jetzt deinen ersten Backup-Job an.');
        header('Location: ' . $adminUrl . ($new['jobs'] ? '' : '?p=edit'));
        exit;
    } catch (Throwable $e) {
        $error = $e->getMessage();
    }
}

/* ---------- Ausgabe ---------- */
a_layout_start('Installation', '', false);
?>
<div class="card" style="max-width:640px;margin:6vh auto">
    <h1>Webspace-Backup installieren</h1>

    <?php if ($installed): ?>
        <div class="alert ok">Das Webspace-Backup ist bereits installiert.</div>
        <p>Bitte die Datei <b>install.php</b> aus Sicherheitsgründen per FTP löschen.</p>
        <div class="actions"><a class="btn primary" href="<?= h($adminUrl) ?>">Zum Admin-Menü</a></div>
    <?php else: ?>
        <p class="muted">Prüfung der Voraussetzungen, dann Passwort und Speicherort festlegen.</p>

        <h3>Systemprüfung</h3>
        <table>
            <?php foreach ($checks as $c): ?>
            <tr>
                <td style="width:34%"><?= h($c['label']) ?></td>
                <td style="width:90px"><span class="badge <?= $c['ok'] ? 'ok' : ($c['required'] ? 'err' : 'warn') ?>"><?= $c['ok'] ? 'OK' : ($c['required'] ? 'Fehlt' : 'Hinweis') ?></span></td>
                <td class="muted small" style="word-break:break-all"><?= h($c['detail']) ?></td>
            </tr>
            <?php endforeach; ?>
        </table>

        <?php if (!$allOk): ?>
            <div class="alert err" style="margin-top:18px">Bitte die rot markierten Punkte beheben und die Seite neu laden.</div>
        <?php else: ?>
            <form method="post" action="<?= h(a_url()) ?>" autocomplete="off">
                <h3>Zugang & Speicherort</h3>
                <?php if ($error): ?><div class="alert err"><?= h($error) ?></div><?php endif; ?>
                <label>Benutzername des Administrators<input type="text" name="username" value="<?= h((string)($_POST['username'] ?? 'admin')) ?>" pattern="[a-z0-9][a-z0-9._@\-]{2,39}" autocapitalize="none" required></label>
                <div class="row">
                    <label>Admin-Passwort <small>mind. 8 Zeichen</small><input type="password" name="password" required minlength="8" autofocus></label>
                    <label>Passwort wiederholen<input type="password" name="password2" required minlength="8"></label>
                </div>
                <label>Speicherort der Backups <small>absoluter Pfad</small><input type="text" name="storage" value="<?= h($storageVal) ?>" required></label>
                <div class="hint">Am besten außerhalb des Web-Verzeichnisses. Der Ordner wird angelegt und zusätzlich per .htaccess gesperrt.</div>
                <label class="check"><input type="checkbox" name="delete_self" value="1" <?= $deleteSelf ? 'checked' : '' ?>> install.php nach der Installation automatisch löschen</label>
                <input type="hidden" name="action" value="install"><?= a_csrf_field() ?>
                <div class="actions" style="margin-top:20px"><button class="primary" type="submit">Jetzt installieren</button></div>
            </form>
        <?php endif; ?>
    <?php endif; ?>
</div>
<?php
a_layout_end();
