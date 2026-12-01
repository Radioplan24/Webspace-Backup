<?php
/**
 * RP24 Webspace-Backup – Passwort zurücksetzen
 * Hochladen, im Browser aufrufen, danach löscht sich die Datei selbst.
 * Zur Sicherheit wird der Cron-Schlüssel abgefragt (steht in der Cronjob-URL hinter ?cron= und in der config.php).
 */

declare(strict_types=1);

@ini_set('display_errors', '0');
error_reporting(E_ALL);

require __DIR__ . '/lib/Util.php';
require __DIR__ . '/lib/Config.php';

$cfg = Config::load();
require __DIR__ . '/lib/Layout.php';

$adminUrl = rtrim(str_replace('\\', '/', dirname($A['base'])), '/') . '/index.php';
$error = '';
$uname = 'admin';

if ($cfg !== null && Config::loginBlocked($cfg, (string)($_SERVER['REMOTE_ADDR'] ?? ''))) {
    $error = 'Zu viele Fehlversuche. Bitte in 15 Minuten erneut versuchen.';
} elseif ($cfg !== null && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $uname = strtolower(trim((string)($_POST['username'] ?? '')));
    try {
        if (!hash_equals($A['csrf'], (string)($_POST['csrf'] ?? ''))) {
            throw new RuntimeException('Sitzung abgelaufen, bitte erneut absenden');
        }
        $key = (string)$cfg['cron_key'];
        if (strlen($key) < 16 || !hash_equals($key, trim((string)($_POST['cron_key'] ?? '')))) {
            Config::loginFailed($cfg, (string)($_SERVER['REMOTE_ADDR'] ?? ''));
            sleep(2);
            throw new RuntimeException('Der Cron-Schlüssel stimmt nicht');
        }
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
        $rec = $cfg['users'][$uname] ?? (['name' => 'Administrator'] + Config::userDefaults());
        $rec['role'] = 'admin';
        $rec['active'] = true;
        $rec['jobs'] = [];
        $rec['hash'] = password_hash($pw, PASSWORD_DEFAULT);
        $cfg['users'][$uname] = $rec;
        Config::save($cfg);

        $check = Config::load();
        session_regenerate_id(true);
        $_SESSION['user'] = $uname;
        $_SESSION['umark'] = Config::sessionMark($check ?? $cfg, $uname);
        $removed = @unlink(__FILE__);
        a_flash('ok', "Passwort für $uname gesetzt." . ($removed ? ' Die reset.php wurde gelöscht.' : ' Bitte die reset.php per FTP löschen.'));
        header('Location: ' . $adminUrl);
        exit;
    } catch (Throwable $e) {
        $error = $e->getMessage();
    }
}

a_layout_start('Passwort zurücksetzen', '', false);
?>
<div class="card" style="max-width:520px;margin:8vh auto">
    <h1>Passwort zurücksetzen</h1>
    <?php if ($cfg === null): ?>
        <div class="alert err">Es gibt noch keine Installation. Bitte zuerst die install.php aufrufen.</div>
    <?php else: ?>
        <p class="muted">Setzt das Passwort eines Administrators neu. Gibt es den Benutzernamen noch nicht, wird er als Administrator angelegt.</p>
        <?php if ($error): ?><div class="alert err"><?= h($error) ?></div><?php endif; ?>
        <form method="post" action="<?= h(a_url()) ?>" autocomplete="off">
            <label>Cron-Schlüssel <small>Teil hinter ?cron= in der Cronjob-URL</small><input type="text" name="cron_key" required autofocus></label>
            <label>Benutzername<input type="text" name="username" value="<?= h($uname) ?>" autocapitalize="none" required></label>
            <div class="row">
                <label>Neues Passwort<input type="password" name="password" minlength="8" autocomplete="new-password" required></label>
                <label>Wiederholen<input type="password" name="password2" minlength="8" autocomplete="new-password" required></label>
            </div>
            <?= a_csrf_field() ?>
            <div class="actions" style="margin-top:20px"><button class="primary" type="submit">Passwort setzen</button></div>
        </form>
    <?php endif; ?>
</div>
<?php
a_layout_end();
