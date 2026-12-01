<?php
declare(strict_types=1);

/**
 * Admin-Menü des Webspace-Backups.
 * Wird von backup.php eingebunden; $cfg ist dort bereits geladen (oder null).
 */

require_once __DIR__ . '/Layout.php';

if ($cfg === null || !Config::hasAdmin($cfg)) {
    header('Location: ' . rtrim(str_replace('\\', '/', dirname($A['base'])), '/') . '/install.php');
    exit;
}

/* ---------- Angemeldeter Benutzer ---------- */
$me = null;
$sessUser = (string)($_SESSION['user'] ?? '');
if ($sessUser !== '' && isset($cfg['users'][$sessUser]) && $cfg['users'][$sessUser]['active']
    && hash_equals(Config::sessionMark($cfg, $sessUser), (string)($_SESSION['umark'] ?? ''))) {
    $me = $sessUser;
} elseif ($sessUser !== '') {
    unset($_SESSION['user'], $_SESSION['umark']);
}
$loggedIn = $me !== null;
$isAdmin = Config::isAdmin($cfg, $me);
$myJobs = Config::userJobs($cfg, $me);
$A['user'] = $me;
$A['admin'] = $isAdmin;
$A['userLabel'] = $me !== null ? ($cfg['users'][$me]['name'] !== '' ? $cfg['users'][$me]['name'] : $me) : '';
$A['jobs'] = $myJobs;
if ($isAdmin && trim((string)$cfg['mail']['base_url']) === '' && !empty($_SERVER['HTTP_HOST'])) {
    $cfg['mail']['base_url'] = ($A['https'] ? 'https' : 'http') . '://' . $_SERVER['HTTP_HOST'] . rtrim(str_replace('\\', '/', dirname($A['base'])), '/') . '/';
    try {
        Config::save($cfg);
    } catch (Throwable $e) {
    }
}
if ($me !== null) {
    $A['theme'] = $cfg['users'][$me]['theme'];
    if (($_COOKIE['rp24theme'] ?? '') !== $A['theme']) {
        a_theme_cookie($A['theme']);
    }
}
$clientIp = (string)($_SERVER['REMOTE_ADDR'] ?? '');

const ADMIN_ACTIONS = ['cancel', 'delete_snap', 'job_save', 'job_delete', 'agent', 'settings_cron', 'settings_general', 'settings_mail', 'mail_test', 'digest_test', 'user_save', 'user_delete'];
const ADMIN_PAGES = ['jobs', 'edit', 'agent', 'settings', 'users', 'user'];

/* =================================================================
   POST-AKTIONEN
   ================================================================= */

$page = (string)($_GET['p'] ?? 'dashboard');
$formError = '';
$formData = null;
$loginError = '';

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $action = (string)($_POST['action'] ?? '');
    $ajax = in_array($action, ['step', 'test'], true) || !empty($_POST['ajax']);

    if (!hash_equals($A['csrf'], (string)($_POST['csrf'] ?? ''))) {
        if ($ajax) {
            a_json(['state' => 'error', 'message' => 'Sitzung abgelaufen – bitte Seite neu laden']);
        }
        a_flash('err', 'Sitzung abgelaufen, bitte erneut versuchen');
        a_redirect();
    }

    if ($action === 'login') {
        if (Config::loginBlocked($cfg, $clientIp)) {
            $loginError = 'Zu viele Fehlversuche. Bitte in 15 Minuten erneut versuchen.';
        } else {
            $u = Config::authenticate($cfg, (string)($_POST['username'] ?? ''), (string)($_POST['password'] ?? ''));
            if ($u !== null) {
                session_regenerate_id(true);
                $_SESSION['user'] = $u;
                $_SESSION['umark'] = Config::sessionMark($cfg, $u);
                Config::loginOk($cfg, $clientIp, $u);
                a_redirect();
            }
            Config::loginFailed($cfg, $clientIp);
            sleep(2);
            $loginError = 'Benutzername oder Passwort falsch';
        }
    } elseif ($action === 'logout') {
        $_SESSION = [];
        session_destroy();
        a_redirect();
    } elseif (!$loggedIn) {
        if ($ajax) {
            a_json(['state' => 'error', 'message' => 'Nicht angemeldet – bitte Seite neu laden']);
        }
        a_redirect();
    } elseif (!$isAdmin && in_array($action, ADMIN_ACTIONS, true)) {
        a_flash('err', 'Dafür fehlt dir die Berechtigung');
        a_redirect();
    } else {
        try {
            switch ($action) {

                case 'step':
                case 'test':
                    $job = (string)($_POST['job'] ?? '');
                    if (!in_array($job, $myJobs, true)) {
                        throw new RuntimeException('Kein Zugriff auf diesen Job');
                    }
                    session_write_close();
                    @set_time_limit(0);
                    ignore_user_abort(true);
                    $engine = new Engine($cfg, $job);
                    if ($action === 'step') {
                        a_json($engine->run(max(10, (int)$cfg['time_budget']), ($_POST['force'] ?? '0') === '1'));
                    }
                    $info = $engine->testConnection();
                    $txt = 'Verbindung OK – Agent ' . $info['version'] . ', PHP ' . $info['php'] . ', Startordner ' . $info['root'];
                    if (empty($info['https'])) {
                        $txt .= "\nAchtung: Agent wird ohne HTTPS angesprochen";
                    }
                    foreach ($info['db_check'] ?? [] as $db => $t) {
                        $txt .= "\nDatenbank $db: $t";
                    }
                    if (empty($info['databases'])) {
                        $txt .= "\nIm Agent sind keine Datenbanken eingetragen";
                    }
                    a_json(['state' => 'ok', 'message' => $txt]);
                    break;

                case 'cancel':
                    $job = (string)($_POST['job'] ?? '');
                    (new Engine($cfg, $job))->cancel();
                    a_flash('ok', 'Backup abgebrochen');
                    a_redirect(['p' => 'job', 'job' => $job]);
                    break;

                case 'delete_snap':
                    $job = (string)($_POST['job'] ?? '');
                    if (!isset($cfg['jobs'][$job])) {
                        throw new RuntimeException('Unbekannter Job');
                    }
                    (new Engine($cfg, $job))->deleteSnapshot((string)($_POST['snap'] ?? ''));
                    a_flash('ok', 'Snapshot gelöscht');
                    a_redirect(['p' => 'job', 'job' => $job]);
                    break;

                case 'job_save':
                    $orig = (string)($_POST['orig'] ?? '');
                    $formData = $_POST;
                    $key = $orig !== '' ? $orig : strtolower(trim((string)($_POST['key'] ?? '')));
                    if ($orig !== '' && !isset($cfg['jobs'][$orig])) {
                        throw new RuntimeException('Job existiert nicht mehr');
                    }
                    if ($orig === '') {
                        if (!preg_match(Config::JOB_RE, $key)) {
                            throw new RuntimeException('Kurzname: nur Kleinbuchstaben, Ziffern, - und _ (max. 40 Zeichen), beginnend mit Buchstabe oder Ziffer');
                        }
                        if (isset($cfg['jobs'][$key])) {
                            throw new RuntimeException('Ein Job mit diesem Kurznamen existiert bereits');
                        }
                    }
                    $title = trim((string)($_POST['title'] ?? ''));
                    if ($title === '') {
                        throw new RuntimeException('Bitte einen Namen angeben');
                    }
                    $url = trim((string)($_POST['agent_url'] ?? ''));
                    if ($url !== '' && (!filter_var($url, FILTER_VALIDATE_URL) || !preg_match('#^https?://#i', $url))) {
                        throw new RuntimeException('Die Agent-URL muss mit http:// oder https:// beginnen');
                    }
                    $token = trim((string)($_POST['token'] ?? ''));
                    if (strlen($token) < 32 || preg_match('/\s/', $token)) {
                        throw new RuntimeException('Das Token muss mindestens 32 Zeichen ohne Leerzeichen haben');
                    }
                    $interval = (float)str_replace(',', '.', (string)($_POST['interval_hours'] ?? '24'));
                    if ($interval < 0.25 || $interval > 8760) {
                        throw new RuntimeException('Intervall: zwischen 0,25 und 8760 Stunden');
                    }
                    $keep = (int)($_POST['keep'] ?? 14);
                    if ($keep < 1 || $keep > 1000) {
                        throw new RuntimeException('Aufbewahrung: zwischen 1 und 1000 Snapshots');
                    }
                    $mode = (string)($_POST['db_mode'] ?? 'all');
                    if ($mode === 'none') {
                        $dbs = false;
                    } elseif ($mode === 'list') {
                        $dbs = array_values(array_unique(array_filter(array_map('trim', preg_split('/[\s,;]+/', (string)($_POST['db_list'] ?? '')) ?: []), 'strlen')));
                        if (!$dbs) {
                            throw new RuntimeException('Bitte mindestens eine Datenbank-Bezeichnung angeben oder „alle" wählen');
                        }
                        foreach ($dbs as $d) {
                            if (!preg_match(Config::DB_RE, $d)) {
                                throw new RuntimeException("Ungültige Datenbank-Bezeichnung: $d");
                            }
                        }
                    } else {
                        $dbs = true;
                    }
                    $files = !empty($_POST['files']);
                    if (!$files && $dbs === false) {
                        throw new RuntimeException('Es muss mindestens Dateien oder Datenbanken gesichert werden');
                    }
                    $exclude = array_values(array_filter(array_map('trim', preg_split('/\R/', (string)($_POST['exclude'] ?? '')) ?: []), 'strlen'));

                    $isNew = $orig === '';
                    $cfg['jobs'][$key] = [
                        'title' => $title,
                        'agent_url' => $url,
                        'token' => $token,
                        'interval_hours' => fmod($interval, 1.0) == 0.0 ? (int)$interval : $interval,
                        'keep' => $keep,
                        'files' => $files,
                        'databases' => $dbs,
                        'exclude' => $exclude,
                        'verify_ssl' => !empty($_POST['verify_ssl']),
                    ];
                    if (!empty($_POST['users_present'])) {
                        $allowed = array_map('strval', (array)($_POST['job_users'] ?? []));
                        foreach ($cfg['users'] as $un => $ur) {
                            if ($ur['role'] === 'admin') {
                                continue;
                            }
                            $list = array_values(array_diff((array)$ur['jobs'], [$key]));
                            if (in_array((string)$un, $allowed, true)) {
                                $list[] = $key;
                            }
                            $cfg['users'][$un]['jobs'] = $list;
                        }
                    }
                    Config::save($cfg);
                    if ($isNew) {
                        a_flash('ok', 'Job angelegt. Jetzt den Agent erstellen und auf den Quell-Webspace hochladen.');
                        a_redirect(['p' => 'agent', 'job' => $key]);
                    }
                    a_flash('ok', 'Job gespeichert');
                    a_redirect(['p' => 'job', 'job' => $key]);
                    break;

                case 'job_delete':
                    $job = (string)($_POST['job'] ?? '');
                    if (!isset($cfg['jobs'][$job])) {
                        throw new RuntimeException('Unbekannter Job');
                    }
                    $engine = new Engine($cfg, $job);
                    if (!$engine->lock()) {
                        throw new RuntimeException('Der Job arbeitet gerade – bitte kurz warten');
                    }
                    $running = $engine->state()['status'] === 'running';
                    $engine->unlock();
                    if ($running) {
                        throw new RuntimeException('Bitte das laufende Backup zuerst abbrechen');
                    }
                    unset($cfg['jobs'][$job]);
                    foreach ($cfg['users'] as $un => $ur) {
                        $cfg['users'][$un]['jobs'] = array_values(array_diff((array)$ur['jobs'], [$job]));
                    }
                    Config::save($cfg);
                    if (!empty($_POST['delete_data'])) {
                        Config::deleteJobData($cfg, $job);
                        a_flash('ok', 'Job und alle Backups gelöscht');
                    } else {
                        a_flash('ok', 'Job gelöscht. Die Backups liegen weiterhin unter ' . Config::storageRoot($cfg) . '/' . $job);
                    }
                    a_redirect(['p' => 'jobs']);
                    break;

                case 'agent':
                    $job = (string)($_POST['job'] ?? '');
                    if (!isset($cfg['jobs'][$job])) {
                        throw new RuntimeException('Bitte einen Job wählen');
                    }
                    $formData = $_POST;
                    $fname = trim((string)($_POST['filename'] ?? 'backup-agent.php'));
                    if (!preg_match('/^[A-Za-z0-9_.-]{1,80}\.php$/', $fname)) {
                        throw new RuntimeException('Dateiname: nur Buchstaben, Ziffern, - _ . und Endung .php');
                    }
                    $root = trim((string)($_POST['root'] ?? ''));
                    $ips = array_values(array_filter(array_map('trim', preg_split('/[\s,;]+/', (string)($_POST['ips'] ?? '')) ?: []), 'strlen'));
                    foreach ($ips as $ip) {
                        if (!filter_var($ip, FILTER_VALIDATE_IP)) {
                            throw new RuntimeException("Ungültige IP-Adresse: $ip");
                        }
                    }
                    $dbs = [];
                    $rows = (array)($_POST['db'] ?? []);
                    foreach ($rows as $r) {
                        $r = (array)$r;
                        $label = trim((string)($r['label'] ?? ''));
                        $name = trim((string)($r['name'] ?? ''));
                        $user = trim((string)($r['user'] ?? ''));
                        if ($label === '' && $name === '' && $user === '') {
                            continue;
                        }
                        if (!preg_match(Config::DB_RE, $label)) {
                            throw new RuntimeException('Datenbank-Bezeichnung: nur Buchstaben, Ziffern, - _ . (wird zum Dateinamen des Dumps)');
                        }
                        if (isset($dbs[$label])) {
                            throw new RuntimeException("Bezeichnung doppelt: $label");
                        }
                        if ($name === '' || $user === '') {
                            throw new RuntimeException("Datenbank $label: Datenbankname und Benutzer angeben");
                        }
                        $port = (int)($r['port'] ?? 3306);
                        $dbs[$label] = [
                            'host' => trim((string)($r['host'] ?? '')) !== '' ? trim((string)$r['host']) : 'localhost',
                            'port' => $port > 0 && $port < 65536 ? $port : 3306,
                            'user' => $user,
                            'pass' => (string)($r['pass'] ?? ''),
                            'name' => $name,
                        ];
                    }
                    $code = Config::buildAgent((string)$cfg['jobs'][$job]['token'], $root, $ips, $dbs);
                    header('Content-Type: application/x-httpd-php-source');
                    header('Content-Disposition: attachment; filename="' . $fname . '"');
                    header('Content-Length: ' . strlen($code));
                    echo $code;
                    exit;

                case 'theme':
                    $theme = ($_POST['theme'] ?? '') === 'dark' ? 'dark' : 'light';
                    if ($cfg['users'][$me]['theme'] !== $theme) {
                        $cfg['users'][$me]['theme'] = $theme;
                        Config::save($cfg);
                    }
                    a_theme_cookie($theme);
                    if ($ajax) {
                        a_json(['state' => 'ok']);
                    }
                    parse_str((string)($_POST['back'] ?? ''), $back);
                    a_redirect(array_intersect_key(array_map('strval', array_filter($back, 'is_string')), array_flip(['p', 'job', 'u'])));
                    break;

                case 'account_mail':
                    $email = trim((string)($_POST['email'] ?? ''));
                    if ($email !== '' && !Mailer::validAddress($email)) {
                        throw new RuntimeException('Bitte eine gültige E-Mail-Adresse angeben');
                    }
                    $mode = (string)($_POST['notify'] ?? '');
                    if (!isset(Config::notifyModes($cfg['users'][$me]['role'])[$mode])) {
                        throw new RuntimeException('Ungültige Auswahl für Benachrichtigungen');
                    }
                    $cfg['users'][$me]['email'] = $email;
                    $cfg['users'][$me]['notify'] = $mode;
                    Config::save($cfg);
                    a_flash('ok', 'Benachrichtigungen gespeichert' . ($email === '' && $mode !== 'off' ? ' – ohne E-Mail-Adresse werden keine E-Mails verschickt' : ''));
                    a_redirect(['p' => 'account']);
                    break;

                case 'settings_mail':
                    $m = $cfg['mail'];
                    $m['from'] = trim((string)($_POST['from'] ?? ''));
                    if ($m['from'] !== '' && !Mailer::validAddress($m['from'])) {
                        throw new RuntimeException('Absender-Adresse ist ungültig');
                    }
                    $m['from_name'] = trim(str_replace(["\r", "\n"], ' ', (string)($_POST['from_name'] ?? '')));
                    $m['transport'] = ($_POST['transport'] ?? '') === 'smtp' ? 'smtp' : 'mail';
                    $m['smtp_host'] = trim((string)($_POST['smtp_host'] ?? ''));
                    $m['smtp_port'] = (int)($_POST['smtp_port'] ?? 587);
                    $m['smtp_secure'] = in_array($_POST['smtp_secure'] ?? '', ['tls', 'ssl', 'none'], true) ? (string)$_POST['smtp_secure'] : 'tls';
                    $m['smtp_user'] = trim((string)($_POST['smtp_user'] ?? ''));
                    if ((string)($_POST['smtp_pass'] ?? '') !== '') {
                        $m['smtp_pass'] = (string)$_POST['smtp_pass'];
                    }
                    if (!empty($_POST['smtp_pass_clear'])) {
                        $m['smtp_pass'] = '';
                    }
                    $m['smtp_verify'] = !empty($_POST['smtp_verify']);
                    $m['digest_hour'] = max(0, min(23, (int)($_POST['digest_hour'] ?? 7)));
                    $m['base_url'] = trim((string)($_POST['base_url'] ?? ''));
                    if ($m['base_url'] !== '' && !preg_match('#^https?://[^\s]+$#i', $m['base_url'])) {
                        throw new RuntimeException('Die Adresse des Admin-Menüs muss mit http:// oder https:// beginnen');
                    }
                    if ($m['transport'] === 'smtp' && ($m['smtp_host'] === '' || $m['smtp_port'] < 1 || $m['smtp_port'] > 65535)) {
                        throw new RuntimeException('Für SMTP bitte Server und Port angeben');
                    }
                    $cfg['mail'] = $m;
                    Config::save($cfg);
                    a_flash('ok', 'E-Mail-Einstellungen gespeichert');
                    a_redirect(['p' => 'settings']);
                    break;

                case 'mail_test':
                case 'digest_test':
                    $to = (string)$cfg['users'][$me]['email'];
                    if (!Mailer::validAddress($to)) {
                        throw new RuntimeException('Bitte zuerst unter „Mein Konto“ deine E-Mail-Adresse eintragen');
                    }
                    if ($action === 'mail_test') {
                        Notifier::test($cfg, $to);
                        a_flash('ok', "Test-E-Mail an $to gesendet");
                    } else {
                        $errs = Notifier::maybeDigest($cfg, true, $me);
                        if ($errs) {
                            throw new RuntimeException(implode("\n", $errs));
                        }
                        a_flash('ok', "Übersicht an $to gesendet");
                    }
                    a_redirect(['p' => 'settings']);
                    break;

                case 'account_password':
                    if (Config::authenticate($cfg, $me, (string)($_POST['current'] ?? '')) === null) {
                        sleep(1);
                        throw new RuntimeException('Das aktuelle Passwort ist falsch');
                    }
                    $pw = (string)($_POST['password'] ?? '');
                    if (strlen($pw) < 8) {
                        throw new RuntimeException('Das neue Passwort muss mindestens 8 Zeichen haben');
                    }
                    if ($pw !== (string)($_POST['password2'] ?? '')) {
                        throw new RuntimeException('Die neuen Passwörter stimmen nicht überein');
                    }
                    $cfg['users'][$me]['hash'] = password_hash($pw, PASSWORD_DEFAULT);
                    Config::save($cfg);
                    session_regenerate_id(true);
                    $_SESSION['umark'] = Config::sessionMark($cfg, $me);
                    a_flash('ok', 'Passwort geändert');
                    a_redirect(['p' => 'account']);
                    break;

                case 'user_save':
                    $formData = $_POST;
                    $orig = (string)($_POST['orig'] ?? '');
                    $uname = $orig !== '' ? $orig : strtolower(trim((string)($_POST['username'] ?? '')));
                    if ($orig !== '' && !isset($cfg['users'][$orig])) {
                        throw new RuntimeException('Benutzer existiert nicht mehr');
                    }
                    if ($orig === '') {
                        if (!preg_match(Config::USER_RE, $uname)) {
                            throw new RuntimeException('Benutzername: 3–40 Zeichen, Kleinbuchstaben, Ziffern und . _ @ -');
                        }
                        if (isset($cfg['users'][$uname])) {
                            throw new RuntimeException('Diesen Benutzernamen gibt es schon');
                        }
                    }
                    $role = ($_POST['role'] ?? 'user') === 'admin' ? 'admin' : 'user';
                    $active = !empty($_POST['active']);
                    if ($uname === $me && ($role !== 'admin' || !$active)) {
                        throw new RuntimeException('Du kannst dir selbst die Admin-Rechte nicht entziehen oder dich sperren');
                    }
                    if ($orig !== '' && $cfg['users'][$orig]['role'] === 'admin' && ($role !== 'admin' || !$active)
                        && Config::adminCount($cfg, $orig) === 0) {
                        throw new RuntimeException('Es muss mindestens ein aktiver Administrator bleiben');
                    }
                    $pw = (string)($_POST['password'] ?? '');
                    if ($orig === '' || $pw !== '') {
                        if (strlen($pw) < 8) {
                            throw new RuntimeException('Das Passwort muss mindestens 8 Zeichen haben');
                        }
                        if ($pw !== (string)($_POST['password2'] ?? '')) {
                            throw new RuntimeException('Die Passwörter stimmen nicht überein');
                        }
                    }
                    $jobs = array_values(array_intersect(Config::jobNames($cfg), array_map('strval', (array)($_POST['jobs'] ?? []))));
                    $email = trim((string)($_POST['email'] ?? ''));
                    if ($email !== '' && !Mailer::validAddress($email)) {
                        throw new RuntimeException('Bitte eine gültige E-Mail-Adresse angeben');
                    }
                    $notify = (string)($_POST['notify'] ?? '');
                    if (!isset(Config::notifyModes($role)[$notify])) {
                        $notify = $role === 'admin' ? 'daily' : 'each';
                    }
                    $rec = $orig !== '' ? $cfg['users'][$orig] : Config::userDefaults();
                    $rec['name'] = trim((string)preg_replace('/^(.{0,80}).*$/us', '$1', trim((string)($_POST['name'] ?? ''))));
                    $rec['role'] = $role;
                    $rec['active'] = $active;
                    $rec['jobs'] = $role === 'admin' ? [] : $jobs;
                    $rec['email'] = $email;
                    $rec['notify'] = $notify;
                    if ($pw !== '') {
                        $rec['hash'] = password_hash($pw, PASSWORD_DEFAULT);
                    }
                    $cfg['users'][$uname] = $rec;
                    Config::save($cfg);
                    if ($uname === $me) {
                        $_SESSION['umark'] = Config::sessionMark($cfg, $me);
                    }
                    a_flash('ok', $orig === '' ? "Benutzer $uname angelegt" : "Benutzer $uname gespeichert");
                    a_redirect(['p' => 'users']);
                    break;

                case 'user_delete':
                    $uname = (string)($_POST['user'] ?? '');
                    if (!isset($cfg['users'][$uname])) {
                        throw new RuntimeException('Unbekannter Benutzer');
                    }
                    if ($uname === $me) {
                        throw new RuntimeException('Du kannst dich nicht selbst löschen');
                    }
                    if ($cfg['users'][$uname]['role'] === 'admin' && Config::adminCount($cfg, $uname) === 0) {
                        throw new RuntimeException('Es muss mindestens ein aktiver Administrator bleiben');
                    }
                    unset($cfg['users'][$uname]);
                    Config::save($cfg);
                    a_flash('ok', "Benutzer $uname gelöscht");
                    a_redirect(['p' => 'users']);
                    break;

                case 'settings_cron':
                    $cfg['cron_key'] = Config::randomKey(20);
                    Config::save($cfg);
                    a_flash('ok', 'Neuer Cron-Schlüssel erzeugt – bitte die Cronjob-URL beim Hoster anpassen');
                    a_redirect(['p' => 'settings']);
                    break;

                case 'settings_general':
                    $storage = a_check_storage((string)($_POST['storage'] ?? ''));
                    $budget = (int)($_POST['time_budget'] ?? 45);
                    if ($budget < 10 || $budget > 3600) {
                        throw new RuntimeException('Zeit pro Aufruf: zwischen 10 und 3600 Sekunden');
                    }
                    $mb = 1048576;
                    $t = [
                        'batch_files' => (int)($_POST['batch_files'] ?? 500),
                        'batch_bytes' => (int)round((float)str_replace(',', '.', (string)($_POST['batch_mb'] ?? 32)) * $mb),
                        'big_file'    => (int)round((float)str_replace(',', '.', (string)($_POST['big_mb'] ?? 64)) * $mb),
                        'chunk'       => (int)round((float)str_replace(',', '.', (string)($_POST['chunk_mb'] ?? 32)) * $mb),
                        'db_rows'     => (int)($_POST['db_rows'] ?? 5000),
                        'timeout'     => (int)($_POST['timeout'] ?? 600),
                        'retries'     => (int)($_POST['retries'] ?? 5),
                    ];
                    if ($t['batch_files'] < 1 || $t['batch_bytes'] < $mb || $t['big_file'] < $mb || $t['chunk'] < $mb
                        || $t['db_rows'] < 100 || $t['timeout'] < 30 || $t['retries'] < 1) {
                        throw new RuntimeException('Feineinstellungen: Werte zu klein (mind. 1 Datei, 1 MB, 100 Zeilen, 30 s Timeout, 1 Versuch)');
                    }
                    $moved = $storage !== Config::storageRoot($cfg);
                    $cfg['storage'] = $storage;
                    $cfg['time_budget'] = $budget;
                    $cfg['tuning'] = $t;
                    Config::save($cfg);
                    a_flash('ok', 'Einstellungen gespeichert' . ($moved ? '. Vorhandene Backups am alten Speicherort werden nicht verschoben.' : ''));
                    a_redirect(['p' => 'settings']);
                    break;

                default:
                    throw new RuntimeException('Unbekannte Aktion');
            }
        } catch (Throwable $e) {
            if ($ajax) {
                a_json(['state' => 'error', 'message' => $e->getMessage()]);
            }
            if ($formData !== null) {
                // Formular mit Eingaben und Fehlermeldung erneut anzeigen
                $formError = $e->getMessage();
                $page = $action === 'agent' ? 'agent' : ($action === 'user_save' ? 'user' : 'edit');
                if ($action === 'user_save' && ($formData['orig'] ?? '') !== '') {
                    $_GET['u'] = $formData['orig'];
                }
                if ($action === 'job_save' && ($formData['orig'] ?? '') !== '') {
                    $_GET['job'] = $formData['orig'];
                }
                if ($action === 'agent') {
                    $_GET['job'] = $formData['job'] ?? '';
                }
            } else {
                a_flash('err', $e->getMessage());
                $back = ['p' => (string)($_GET['p'] ?? 'dashboard')];
                if (isset($_POST['job']) && isset($cfg['jobs'][(string)$_POST['job']])) {
                    $back['job'] = (string)$_POST['job'];
                }
                a_redirect($back);
            }
        }
    }
}

/* =================================================================
   DOWNLOADS
   ================================================================= */

if ($loggedIn && isset($_GET['download'], $_GET['job'], $_GET['snap'])) {
    $job = (string)$_GET['job'];
    try {
        if (!in_array($job, $myJobs, true)) {
            throw new RuntimeException('Kein Zugriff auf diesen Job');
        }
        $engine = new Engine($cfg, $job);
        $snap = (string)$_GET['snap'];
        $dir = $engine->snapshotDir($snap);
        $what = (string)$_GET['download'];
        if ($what !== 'all' && !preg_match('/^db:([A-Za-z0-9_.-]+)$/', $what, $m)) {
            throw new RuntimeException('Unbekannter Download');
        }
        if ($what !== 'all' && !is_file($dir . '/db/' . $m[1] . '.sql.gz')) {
            throw new RuntimeException('Dump nicht gefunden');
        }
        session_write_close();
        @set_time_limit(0);
        while (ob_get_level() > 0) {
            @ob_end_clean();
        }
        if ($what === 'all') {
            header('Content-Type: application/gzip');
            header('Content-Disposition: attachment; filename="' . $job . '_' . $snap . '.tar.gz"');
            header('X-Accel-Buffering: no');
            $tar = new TarStream(fopen('php://output', 'wb'));
            $tar->addTree($job . '_' . $snap, $dir);
            $tar->finish();
            exit;
        }
        $f = $dir . '/db/' . $m[1] . '.sql.gz';
        header('Content-Type: application/gzip');
        header('Content-Disposition: attachment; filename="' . $job . '_' . $snap . '_' . $m[1] . '.sql.gz"');
        header('Content-Length: ' . filesize($f));
        readfile($f);
        exit;
    } catch (Throwable $e) {
        a_flash('err', $e->getMessage());
        a_redirect(['p' => 'job', 'job' => $job]);
    }
}

/* =================================================================
   ANMELDUNG
   ================================================================= */

if (!$loggedIn) {
    a_layout_start('Anmelden', '', false);
    ?>
    <form class="card narrow" method="post" action="<?= h(a_url()) ?>">
        <h1>Webspace-Backup</h1>
        <p class="muted">Bitte anmelden.</p>
        <?php if ($loginError): ?><div class="alert err"><?= h($loginError) ?></div><?php endif; ?>
        <label>Benutzername<input type="text" name="username" value="<?= h((string)($_POST['username'] ?? '')) ?>" autocomplete="username" autocapitalize="none" autofocus required></label>
        <label>Passwort<input type="password" name="password" autocomplete="current-password" required></label>
        <input type="hidden" name="action" value="login"><?= a_csrf_field() ?>
        <div class="actions"><button class="primary" type="submit">Anmelden</button></div>
    </form>
    <?php
    a_layout_end();
    exit;
}

/* =================================================================
   SEITEN
   ================================================================= */

/** Kopfzeilen-Infos eines Jobs */
function a_job_info(array $cfg, string $name, Engine $e): array
{
    $j = $cfg['jobs'][$name];
    $s = $e->state();
    $running = $s['status'] === 'running';
    $configured = trim((string)$j['agent_url']) !== '';
    if (!$configured) {
        $badge = ['warn', 'Einrichtung offen'];
    } elseif ($running) {
        $badge = ['info', 'Läuft'];
    } elseif ($s['last_error'] !== '') {
        $badge = ['err', 'Fehler'];
    } elseif (!$s['last_ok']) {
        $badge = ['warn', 'Noch kein Backup'];
    } else {
        $badge = ['ok', 'OK'];
    }
    $next = max((int)$s['last_start'] + (int)((float)$j['interval_hours'] * 3600), (int)$s['retry_after']);
    return [
        'state' => $s,
        'running' => $running,
        'configured' => $configured,
        'badge' => $badge,
        'next' => !$configured ? '–' : ($running ? 'läuft gerade' : ($next <= time() ? 'beim nächsten Cronjob' : date('d.m.Y H:i', $next))),
        'pct' => ($running && ($s['phase'] ?? '') === 'files' && ($s['total'] ?? 0) > 0) ? min(100, (int)floor($s['processed'] * 100 / $s['total'])) : 0,
    ];
}

function a_progress_box(array $info, Engine $e): string
{
    return '<div class="progress"' . ($info['running'] ? ' style="display:block"' : '') . '><span class="txt">'
        . ($info['running'] ? h($e->progressText()) : '') . '</span><div class="bar"><i style="width:' . (int)$info['pct'] . '%"></i></div></div>';
}

function a_page_dashboard(array $cfg): void
{
    global $A;
    a_layout_start('Übersicht', 'dashboard');
    $names = $A['jobs'];
    $admin = $A['admin'];
    $lastCron = Config::lastCron($cfg);
    ?>
    <div class="head"><div><h1>Übersicht</h1><div class="muted"><?= $admin ? 'Status aller Backup-Jobs' : 'Deine Backups' ?></div></div>
        <?php if ($admin): ?><a class="btn primary" href="<?= h(a_url(['p' => 'edit'])) ?>">+ Neuer Job</a><?php endif; ?></div>

    <?php if (!$admin): ?>
    <?php elseif (!$lastCron): ?>
    <div class="alert warn">Der Cronjob hat sich noch nicht gemeldet. Ohne Cronjob laufen Backups nur, wenn du sie hier startest.
        <a href="<?= h(a_url(['p' => 'settings'])) ?>#cron">Cronjob einrichten</a></div>
    <?php elseif (time() - $lastCron > 7200): ?>
    <div class="alert warn">Der Cronjob hat sich seit <?= h(date('d.m.Y H:i', $lastCron)) ?> nicht mehr gemeldet. <a href="<?= h(a_url(['p' => 'settings'])) ?>#cron">Cronjob prüfen</a></div>
    <?php endif; ?>

    <?php if (!$names && !$admin): ?>
    <div class="card"><h2>Noch kein Backup freigegeben</h2><p class="muted">Dir wurde noch kein Backup zugewiesen. Bitte wende dich an den Administrator.</p></div>
    <?php elseif (!$names): ?>
    <div class="card">
        <h2>Noch kein Backup-Job</h2>
        <p class="muted">So geht's:</p>
        <ol class="steps">
            <li>Job anlegen (Name und Token)</li>
            <li>Agent erstellen, herunterladen und auf den Webspace hochladen, der gesichert werden soll</li>
            <li>Die Adresse des Agents im Job eintragen und die Verbindung testen</li>
        </ol>
        <div class="actions"><a class="btn primary" href="<?= h(a_url(['p' => 'edit'])) ?>">Ersten Job anlegen</a></div>
    </div>
    <?php endif; ?>

    <div class="jobs">
    <?php foreach ($names as $name):
        try {
            $e = new Engine($cfg, $name);
        } catch (Throwable $ex) {
            echo '<div class="card"><h2>' . h($cfg['jobs'][$name]['title']) . '</h2><div class="alert err">' . h($ex->getMessage()) . '</div></div>';
            continue;
        }
        $i = a_job_info($cfg, $name, $e);
        $s = $i['state'];
    ?>
        <div class="card" data-job="<?= h($name) ?>">
            <div class="head" style="margin-bottom:4px"><h2><?= h($cfg['jobs'][$name]['title']) ?></h2><span class="badge <?= $i['badge'][0] ?>"><?= h($i['badge'][1]) ?></span></div>
            <?php if ($admin): ?><div class="muted small" style="word-break:break-all"><?= h($cfg['jobs'][$name]['agent_url'] ?: 'Agent-URL noch nicht eingetragen') ?></div><?php endif; ?>
            <div class="grid" style="grid-template-columns:1fr 1fr">
                <div class="kv"><b>Letztes Backup</b><?= $s['last_ok'] ? h(a_ago((int)$s['last_ok'])) : '–' ?></div>
                <div class="kv"><b>Nächstes</b><?= h($i['next']) ?></div>
                <div class="kv"><b>Snapshots</b><?= count($e->snapshots()) ?> / <?= (int)$cfg['jobs'][$name]['keep'] ?></div>
                <div class="kv"><b>Rhythmus</b><?= h(a_hours((float)$cfg['jobs'][$name]['interval_hours'])) ?></div>
            </div>
            <?php if ($s['last_error'] !== ''): ?><div class="alert err small"><?= h($s['last_error']) ?></div><?php endif; ?>
            <?= a_progress_box($i, $e) ?>
            <div class="actions">
                <?php if ($i['configured']): ?>
                <button class="primary js-run" data-force="<?= $i['running'] ? '0' : '1' ?>"><?= $i['running'] ? 'Fortsetzen' : 'Jetzt sichern' ?></button>
                <?php elseif ($admin): ?>
                <a class="btn primary" href="<?= h(a_url(['p' => 'agent', 'job' => $name])) ?>">Einrichtung abschließen</a>
                <?php else: ?>
                <span class="muted small">Noch nicht eingerichtet</span>
                <?php endif; ?>
                <a class="btn" href="<?= h(a_url(['p' => 'job', 'job' => $name])) ?>">Details</a>
            </div>
        </div>
    <?php endforeach; ?>
    </div>
    <?php
    a_layout_end();
}

function a_page_job(array $cfg, string $name): void
{
    global $A;
    $admin = $A['admin'];
    $e = new Engine($cfg, $name);
    $j = $cfg['jobs'][$name];
    $i = a_job_info($cfg, $name, $e);
    $s = $i['state'];
    $snaps = $e->snapshots();
    a_layout_start($j['title'], $admin ? 'jobs' : 'dashboard');
    ?>
    <div class="head">
        <div><h1><?= h($j['title']) ?> <span class="badge <?= $i['badge'][0] ?>" style="vertical-align:middle"><?= h($i['badge'][1]) ?></span></h1>
            <?php if ($admin): ?><div class="muted small" style="word-break:break-all"><?= h($j['agent_url'] ?: 'Agent-URL noch nicht eingetragen') ?></div><?php endif; ?></div>
        <?php if ($admin): ?>
        <div class="actions" style="margin:0">
            <a class="btn" href="<?= h(a_url(['p' => 'edit', 'job' => $name])) ?>">Bearbeiten</a>
            <a class="btn" href="<?= h(a_url(['p' => 'agent', 'job' => $name])) ?>">Agent erstellen</a>
        </div>
        <?php endif; ?>
    </div>

    <div class="card" data-job="<?= h($name) ?>">
        <div class="grid">
            <div class="kv"><b>Letztes Backup</b><?= $s['last_ok'] ? date('d.m.Y H:i', (int)$s['last_ok']) : '–' ?></div>
            <div class="kv"><b>Nächstes Backup</b><?= h($i['next']) ?></div>
            <div class="kv"><b>Rhythmus</b><?= h(a_hours((float)$j['interval_hours'])) ?></div>
            <div class="kv"><b>Snapshots</b><?= count($snaps) ?> von <?= (int)$j['keep'] ?></div>
            <div class="kv"><b>Umfang</b><?= $j['files'] ? 'Dateien' : '' ?><?= $j['files'] && $j['databases'] !== false ? ' + ' : '' ?><?= $j['databases'] === false ? '' : (is_array($j['databases']) ? 'DB: ' . h(implode(', ', $j['databases'])) : 'alle Datenbanken') ?></div>
        </div>
        <?php if ($s['last_error'] !== ''): ?><div class="alert err"><?= h($s['last_error']) ?></div><?php endif; ?>
        <?php if (!$i['configured']): ?><div class="alert warn"><?= $admin ? 'Bitte zuerst den Agent hochladen und die Agent-URL im Job eintragen.' : 'Dieses Backup ist noch nicht fertig eingerichtet.' ?></div><?php endif; ?>
        <div class="actions">
            <?php if ($i['configured']): ?>
            <button class="primary js-run" data-force="<?= $i['running'] ? '0' : '1' ?>"><?= $i['running'] ? 'Fortsetzen' : 'Jetzt sichern' ?></button>
            <button class="js-test">Verbindung testen</button>
            <?php endif; ?>
            <?php if ($i['running'] && $admin): ?>
            <form method="post" action="<?= h(a_url(['p' => 'job', 'job' => $name])) ?>" onsubmit="return confirm('Laufendes Backup abbrechen?')">
                <input type="hidden" name="action" value="cancel"><input type="hidden" name="job" value="<?= h($name) ?>"><?= a_csrf_field() ?>
                <button class="danger" type="submit">Abbrechen</button>
            </form>
            <?php endif; ?>
        </div>
        <?= a_progress_box($i, $e) ?>
    </div>

    <div class="card">
        <h2>Snapshots</h2>
        <?php if (!$snaps): ?>
        <p class="muted">Noch keine Snapshots vorhanden.</p>
        <?php else: ?>
        <table>
            <thead><tr><th>Datum</th><th>Dateien</th><th>Neu geladen</th><th>Datenbanken</th><th>Hinweise</th><th></th></tr></thead>
            <tbody>
            <?php foreach ($snaps as $snap):
                $st = $e->manifest($snap)['stats'] ?? [];
                $ts = DateTime::createFromFormat('Y-m-d_His', $snap);
                $w = $st['warnings'] ?? [];
            ?>
            <tr>
                <td><?= $ts ? $ts->format('d.m.Y H:i') : h($snap) ?></td>
                <td><?= number_format((int)($st['files'] ?? 0), 0, ',', '.') ?><br><span class="muted small"><?= Util::bytes((float)($st['bytes_total'] ?? 0)) ?></span></td>
                <td><?= number_format((int)($st['downloaded'] ?? 0), 0, ',', '.') ?><br><span class="muted small"><?= Util::bytes((float)($st['bytes_downloaded'] ?? 0)) ?></span></td>
                <td><div class="actions">
                    <?php foreach (($st['databases'] ?? []) as $db => $size): ?>
                    <a class="btn" href="<?= h(a_url(['download' => 'db:' . $db, 'job' => $name, 'snap' => $snap])) ?>"><?= h((string)$db) ?> · <?= Util::bytes((float)$size) ?></a>
                    <?php endforeach; ?>
                    <?php if (empty($st['databases'])): ?><span class="muted">–</span><?php endif; ?>
                </div></td>
                <td><?php if ($w): ?><details style="margin:0"><summary class="warn"><?= count($w) ?></summary><div class="log"><?php foreach (array_slice($w, 0, 200) as $line): ?><div><?= h((string)$line) ?></div><?php endforeach; ?></div></details><?php else: ?><span class="ok">keine</span><?php endif; ?></td>
                <td><div class="actions">
                    <a class="btn" href="<?= h(a_url(['download' => 'all', 'job' => $name, 'snap' => $snap])) ?>">Download .tar.gz</a>
                    <?php if ($admin): ?><form method="post" action="<?= h(a_url(['p' => 'job', 'job' => $name])) ?>" onsubmit="return confirm('Snapshot endgültig löschen?')">
                        <input type="hidden" name="action" value="delete_snap"><input type="hidden" name="job" value="<?= h($name) ?>"><input type="hidden" name="snap" value="<?= h($snap) ?>"><?= a_csrf_field() ?>
                        <button class="danger" type="submit">Löschen</button>
                    </form><?php endif; ?>
                </div></td>
            </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <?php endif; ?>
        <?php if ($admin): ?><p class="muted small" style="margin-top:14px">Speicherort: <?= h($e->base()) ?>/snapshots</p><?php endif; ?>
    </div>

    <div class="card">
        <h2>Protokoll</h2>
        <?php $log = array_reverse($e->logTail(80)); ?>
        <?php if (!$log): ?><p class="muted">Noch keine Einträge.</p><?php else: ?>
        <div class="log"><?php foreach ($log as $line): ?><div><?= h($line) ?></div><?php endforeach; ?></div>
        <?php endif; ?>
    </div>
    <?php
    a_layout_end();
}

function a_page_jobs(array $cfg): void
{
    a_layout_start('Backup-Jobs', 'jobs');
    $names = Config::jobNames($cfg);
    ?>
    <div class="head"><div><h1>Backup-Jobs</h1><div class="muted">Jeder Job sichert einen Webspace</div></div>
        <a class="btn primary" href="<?= h(a_url(['p' => 'edit'])) ?>">+ Neuer Job</a></div>
    <div class="card">
        <?php if (!$names): ?>
        <p class="muted">Noch keine Jobs angelegt.</p>
        <?php else: ?>
        <table>
            <thead><tr><th>Name</th><th>Agent-URL</th><th>Rhythmus</th><th>Aufbewahrung</th><th>Status</th><th></th></tr></thead>
            <tbody>
            <?php foreach ($names as $name):
                $j = $cfg['jobs'][$name];
                try {
                    $e = new Engine($cfg, $name);
                    $i = a_job_info($cfg, $name, $e);
                    $badge = $i['badge'];
                } catch (Throwable $ex) {
                    $badge = ['err', 'Fehler'];
                }
            ?>
            <tr>
                <td><a href="<?= h(a_url(['p' => 'job', 'job' => $name])) ?>"><b><?= h($j['title']) ?></b></a><br><span class="muted small"><?= h($name) ?></span></td>
                <td style="word-break:break-all"><?= h($j['agent_url'] ?: '–') ?></td>
                <td><?= h(a_hours((float)$j['interval_hours'])) ?></td>
                <td><?= (int)$j['keep'] ?> Snapshots</td>
                <td><span class="badge <?= $badge[0] ?>"><?= h($badge[1]) ?></span></td>
                <td><div class="actions">
                    <a class="btn" href="<?= h(a_url(['p' => 'edit', 'job' => $name])) ?>">Bearbeiten</a>
                    <a class="btn" href="<?= h(a_url(['p' => 'agent', 'job' => $name])) ?>">Agent</a>
                </div></td>
            </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <?php endif; ?>
    </div>
    <?php
    a_layout_end();
}

function a_page_edit(array $cfg, string $name, string $error, ?array $form): void
{
    $isNew = $name === '' || !isset($cfg['jobs'][$name]);
    $j = $isNew ? Config::jobDefaults() : $cfg['jobs'][$name];
    if ($isNew && $j['token'] === '') {
        $j['token'] = Config::randomKey(24);
    }
    // Werte: Formular-Eingaben haben Vorrang (nach Fehler)
    $v = [
        'key' => $form['key'] ?? '',
        'title' => $form['title'] ?? $j['title'],
        'agent_url' => $form['agent_url'] ?? $j['agent_url'],
        'token' => $form['token'] ?? $j['token'],
        'interval_hours' => $form['interval_hours'] ?? $j['interval_hours'],
        'keep' => $form['keep'] ?? $j['keep'],
        'files' => $form !== null ? !empty($form['files']) : (bool)$j['files'],
        'db_mode' => $form['db_mode'] ?? ($j['databases'] === false ? 'none' : (is_array($j['databases']) ? 'list' : 'all')),
        'db_list' => $form['db_list'] ?? (is_array($j['databases']) ? implode(', ', $j['databases']) : ''),
        'exclude' => $form['exclude'] ?? implode("\n", (array)$j['exclude']),
        'verify_ssl' => $form !== null ? !empty($form['verify_ssl']) : (bool)$j['verify_ssl'],
    ];
    a_layout_start($isNew ? 'Neuer Job' : 'Job bearbeiten', $isNew ? 'new' : 'jobs');
    ?>
    <div class="head"><div><h1><?= $isNew ? 'Neuer Backup-Job' : 'Job bearbeiten' ?></h1>
        <div class="muted"><?= $isNew ? 'Ein Job sichert einen entfernten Webspace' : h($j['title']) ?></div></div></div>
    <?php if ($error): ?><div class="alert err"><?= h($error) ?></div><?php endif; ?>

    <form class="card" method="post" action="<?= h(a_url(['p' => 'edit'] + ($isNew ? [] : ['job' => $name]))) ?>">
        <input type="hidden" name="action" value="job_save"><input type="hidden" name="orig" value="<?= $isNew ? '' : h($name) ?>"><?= a_csrf_field() ?>
        <h2>Allgemein</h2>
        <div class="row">
            <label>Name<input type="text" name="title" value="<?= h($v['title']) ?>" placeholder="z. B. Radio Cuxhaven Webspace" required></label>
            <?php if ($isNew): ?>
            <label>Kurzname <small>Ordnername, nicht änderbar</small><input type="text" name="key" value="<?= h($v['key']) ?>" placeholder="z. B. radio-cux" pattern="[a-z0-9][a-z0-9_\-]{0,39}" required></label>
            <?php else: ?>
            <label>Kurzname<input type="text" value="<?= h($name) ?>" disabled></label>
            <?php endif; ?>
        </div>

        <h3>Verbindung zum Agent</h3>
        <label>Agent-URL <small>Adresse der hochgeladenen Agent-Datei – kann nach dem Hochladen eingetragen werden</small>
            <input type="url" name="agent_url" value="<?= h($v['agent_url']) ?>" placeholder="https://www.quelle.de/backup-agent.php"></label>
        <label>Token <small>gemeinsames Geheimnis mit dem Agent</small></label>
        <div class="inline"><input type="text" id="token" name="token" value="<?= h($v['token']) ?>" required minlength="32"><button type="button" class="js-gen" data-target="token">Neu erzeugen</button></div>
        <div class="hint">Wird das Token geändert, muss der Agent neu erstellt und hochgeladen werden.</div>
        <label class="check"><input type="checkbox" name="verify_ssl" value="1" <?= $v['verify_ssl'] ? 'checked' : '' ?>> SSL-Zertifikat des Quell-Webspace prüfen (empfohlen)</label>

        <h3>Zeitplan</h3>
        <div class="row">
            <label>Rhythmus in Stunden <small>24 = täglich, 168 = wöchentlich</small><input type="number" name="interval_hours" value="<?= h($v['interval_hours']) ?>" min="0.25" max="8760" step="0.25" required></label>
            <label>Aufbewahren <small>Anzahl Snapshots</small><input type="number" name="keep" value="<?= h($v['keep']) ?>" min="1" max="1000" required></label>
        </div>

        <h3>Umfang</h3>
        <label class="check"><input type="checkbox" name="files" value="1" <?= $v['files'] ? 'checked' : '' ?>> Dateien sichern</label>
        <label>Ausschlüsse <small>ein Muster pro Zeile, relativ zum Startordner – ohne „/" gilt es für jeden Datei-/Ordnernamen</small>
            <textarea name="exclude" placeholder="cache&#10;wp-content/cache&#10;*.log"><?= h($v['exclude']) ?></textarea></label>
        <label>Datenbanken</label>
        <label class="check"><input type="radio" name="db_mode" value="all" <?= $v['db_mode'] === 'all' ? 'checked' : '' ?>> alle im Agent eingetragenen</label>
        <label class="check"><input type="radio" name="db_mode" value="list" <?= $v['db_mode'] === 'list' ? 'checked' : '' ?>> nur bestimmte</label>
        <label class="check"><input type="radio" name="db_mode" value="none" <?= $v['db_mode'] === 'none' ? 'checked' : '' ?>> keine</label>
        <div id="db_list_wrap"><label>Bezeichnungen <small>wie im Agent, durch Komma getrennt</small><input type="text" name="db_list" value="<?= h($v['db_list']) ?>" placeholder="hauptseite, shop"></label></div>

        <h3>Zugriff</h3>
        <?php
        $plainUsers = array_filter($cfg['users'], function ($u) { return $u['role'] !== 'admin'; });
        $checkedUsers = $form !== null ? array_map('strval', (array)($form['job_users'] ?? [])) : array_keys(array_filter($plainUsers, function ($u) use ($name) { return in_array($name, (array)$u['jobs'], true); }));
        ?>
        <input type="hidden" name="users_present" value="1">
        <?php if (!$plainUsers): ?>
        <p class="muted small">Noch keine Benutzer angelegt. Administratoren sehen alle Jobs. <a href="<?= h(a_url(['p' => 'user'])) ?>">Benutzer anlegen</a></p>
        <?php else: ?>
        <p class="muted small">Diese Benutzer dürfen den Job sehen, sichern und herunterladen:</p>
        <?php foreach ($plainUsers as $un => $u): ?>
        <label class="check"><input type="checkbox" name="job_users[]" value="<?= h((string)$un) ?>" <?= in_array((string)$un, $checkedUsers, true) ? 'checked' : '' ?>> <?= h($u['name'] !== '' ? $u['name'] . ' (' . $un . ')' : (string)$un) ?><?= $u['active'] ? '' : ' – gesperrt' ?></label>
        <?php endforeach; ?>
        <?php endif; ?>

        <div class="actions" style="margin-top:22px">
            <button class="primary" type="submit"><?= $isNew ? 'Job anlegen' : 'Speichern' ?></button>
            <a class="btn" href="<?= h($isNew ? a_url() : a_url(['p' => 'job', 'job' => $name])) ?>">Abbrechen</a>
        </div>
    </form>

    <?php if (!$isNew): ?>
    <form class="card danger-zone" method="post" action="<?= h(a_url(['p' => 'edit', 'job' => $name])) ?>" onsubmit="return confirm('Job wirklich löschen?')">
        <h2 class="err">Job löschen</h2>
        <p class="muted">Der Job wird aus dem Admin-Menü entfernt und nicht mehr ausgeführt.</p>
        <label class="check"><input type="checkbox" name="delete_data" value="1"> Auch alle gespeicherten Backups dieses Jobs löschen</label>
        <input type="hidden" name="action" value="job_delete"><input type="hidden" name="job" value="<?= h($name) ?>"><?= a_csrf_field() ?>
        <div class="actions"><button class="danger" type="submit">Job löschen</button></div>
    </form>
    <?php endif; ?>
    <?php
    a_layout_end();
}

function a_page_agent(array $cfg, string $name, string $error, ?array $form): void
{
    a_layout_start('Agent erstellen', 'agent');
    $names = Config::jobNames($cfg);
    ?>
    <div class="head"><div><h1>Agent erstellen</h1><div class="muted">Fertig eingerichtete Datei für den Webspace, der gesichert werden soll</div></div></div>
    <?php if ($error): ?><div class="alert err"><?= h($error) ?></div><?php endif; ?>

    <?php if (!$names): ?>
    <div class="card"><p>Bitte zuerst einen Job anlegen.</p><div class="actions"><a class="btn primary" href="<?= h(a_url(['p' => 'edit'])) ?>">Neuer Job</a></div></div>
    <?php
        a_layout_end();
        return;
    endif;

    if (!isset($cfg['jobs'][$name])) {
        $name = $names[0];
    }
    $j = $cfg['jobs'][$name];
    $rows = $form['db'] ?? null;
    if (!is_array($rows) || !$rows) {
        $rows = [];
        $labels = is_array($j['databases']) ? $j['databases'] : ($j['databases'] === false ? [] : ['hauptseite']);
        foreach ($labels as $l) {
            $rows[] = ['label' => $l, 'host' => 'localhost', 'port' => '3306', 'user' => '', 'pass' => '', 'name' => ''];
        }
    }
    $dbRow = function (string $i, array $r): string {
        $f = function (string $k, string $label, string $type = 'text', string $ph = '') use ($i, $r): string {
            return '<label>' . $label . '<input type="' . $type . '" name="db[' . $i . '][' . $k . ']" value="' . h($r[$k] ?? '') . '" placeholder="' . h($ph) . '" autocomplete="off"></label>';
        };
        return '<div class="dbrow"><button type="button" class="rm">Entfernen</button>'
            . '<div class="row3">' . $f('label', 'Bezeichnung', 'text', 'hauptseite') . $f('host', 'Host', 'text', 'localhost') . $f('port', 'Port', 'number', '3306') . '</div>'
            . '<div class="row3">' . $f('name', 'Datenbankname', 'text', 'd0123456') . $f('user', 'Benutzer', 'text', 'd0123456') . $f('pass', 'Passwort', 'password') . '</div></div>';
    };
    ?>
    <form class="card" method="get" action="<?= h(a_url()) ?>">
        <input type="hidden" name="p" value="agent">
        <label>Für welchen Job?
            <select name="job" onchange="this.form.submit()">
                <?php foreach ($names as $n): ?><option value="<?= h($n) ?>" <?= $n === $name ? 'selected' : '' ?>><?= h($cfg['jobs'][$n]['title']) ?></option><?php endforeach; ?>
            </select></label>
    </form>

    <form class="card" method="post" action="<?= h(a_url(['p' => 'agent', 'job' => $name])) ?>" autocomplete="off">
        <input type="hidden" name="action" value="agent"><input type="hidden" name="job" value="<?= h($name) ?>"><?= a_csrf_field() ?>
        <h2>Einstellungen des Agents</h2>
        <p class="muted small">Das Token des Jobs wird automatisch eingetragen. Die Zugangsdaten unten landen nur in der Datei, die du herunterlädst – hier werden sie nicht gespeichert.</p>
        <div class="row">
            <label>Dateiname <small>ein unauffälliger Name ist sinnvoll</small><input type="text" name="filename" value="<?= h($form['filename'] ?? 'bk-' . substr(hash('sha256', (string)$j['token']), 0, 8) . '.php') ?>" required></label>
            <label>Startordner <small>leer = Ordner, in dem die Datei liegt</small><input type="text" name="root" value="<?= h($form['root'] ?? '') ?>" placeholder="/www/htdocs/w0123456"></label>
        </div>
        <label>Erlaubte IP-Adressen <small>optional, z. B. die IP dieses Servers: <?= h((string)($_SERVER['SERVER_ADDR'] ?? '')) ?></small><input type="text" name="ips" value="<?= h($form['ips'] ?? '') ?>" placeholder="leer = jede IP mit gültigem Token"></label>

        <h3>Datenbanken des Quell-Webspace</h3>
        <?php if ($j['databases'] === false): ?><p class="muted small">In diesem Job sind Datenbanken abgeschaltet.</p><?php endif; ?>
        <div id="db-rows">
            <?php $k = 0; foreach ($rows as $r): echo $dbRow((string)$k++, (array)$r); endforeach; ?>
        </div>
        <template id="db-tpl"><?= $dbRow('__I__', ['host' => 'localhost', 'port' => '3306']) ?></template>
        <div class="actions"><button type="button" id="add-db">+ Datenbank hinzufügen</button></div>

        <div class="actions" style="margin-top:22px"><button class="primary" type="submit">Agent herunterladen</button></div>
    </form>

    <div class="card">
        <h2>Danach</h2>
        <ol class="steps">
            <li>Die heruntergeladene Datei per FTP auf den Webspace hochladen, der gesichert werden soll (z. B. ins Hauptverzeichnis der Domain).</li>
            <li>Die Adresse der Datei im Job eintragen, z. B. <i>https://www.quelle.de/<?= h($form['filename'] ?? 'bk-' . substr(hash('sha256', (string)$j['token']), 0, 8) . '.php') ?></i>: <a href="<?= h(a_url(['p' => 'edit', 'job' => $name])) ?>">Job bearbeiten</a></li>
            <li>In den <a href="<?= h(a_url(['p' => 'job', 'job' => $name])) ?>">Job-Details</a> auf <b>Verbindung testen</b> und dann <b>Jetzt sichern</b> klicken.</li>
        </ol>
    </div>
    <?php
    a_layout_end();
}

function a_page_settings(array $cfg): void
{
    $t = $cfg['tuning'];
    $mb = function ($b): string {
        return rtrim(rtrim(number_format((float)$b / 1048576, 2, '.', ''), '0'), '.');
    };
    $lastCron = Config::lastCron($cfg);
    a_layout_start('Einstellungen', 'settings');
    ?>
    <div class="head"><div><h1>Einstellungen</h1></div></div>

    <div class="card" id="cron">
        <h2>Cronjob</h2>
        <p class="muted">Damit Backups automatisch laufen, diese Adresse alle 5 Minuten aufrufen lassen (all-inkl: KAS → Tools → Cronjobs).</p>
        <div class="copy"><span id="cronurl"><?= h(a_cron_url($cfg)) ?></span><button type="button" class="js-copy" data-target="cronurl">Kopieren</button></div>
        <p class="small" style="margin-top:12px">Letzter Aufruf: <b class="<?= $lastCron && time() - $lastCron < 7200 ? 'ok' : 'warn' ?>"><?= h(a_ago($lastCron)) ?></b></p>
        <p class="muted small">Auf einem eigenen Server alternativ: <i>*/10 * * * * php <?= h(str_replace('\\', '/', dirname(__DIR__))) ?>/backup.php run</i></p>
        <form method="post" action="<?= h(a_url(['p' => 'settings'])) ?>" onsubmit="return confirm('Neuen Schlüssel erzeugen? Die alte Cron-URL funktioniert danach nicht mehr.')">
            <input type="hidden" name="action" value="settings_cron"><?= a_csrf_field() ?>
            <div class="actions"><button type="submit">Neuen Cron-Schlüssel erzeugen</button></div>
        </form>
    </div>

    <form class="card" method="post" action="<?= h(a_url(['p' => 'settings'])) ?>">
        <input type="hidden" name="action" value="settings_general"><?= a_csrf_field() ?>
        <h2>Speicher & Laufzeit</h2>
        <label>Speicherort der Backups <small>absoluter Pfad</small><input type="text" name="storage" value="<?= h($cfg['storage']) ?>" required></label>
        <div class="hint">Vorschlag außerhalb des Web-Verzeichnisses: <?= h(a_suggest_storage()) ?></div>
        <label>Arbeitszeit pro Aufruf <small>Sekunden, für Cronjob und „Jetzt sichern"</small><input type="number" name="time_budget" value="<?= (int)$cfg['time_budget'] ?>" min="10" max="3600" required></label>
        <details>
            <summary>Feineinstellungen</summary>
            <div class="row3">
                <label>Dateien pro Paket<input type="number" name="batch_files" value="<?= (int)$t['batch_files'] ?>" min="1"></label>
                <label>Max. MB pro Paket<input type="number" name="batch_mb" value="<?= h($mb($t['batch_bytes'])) ?>" min="1" step="any"></label>
                <label>Große Datei ab MB<input type="number" name="big_mb" value="<?= h($mb($t['big_file'])) ?>" min="1" step="any"></label>
                <label>Stückgröße MB<input type="number" name="chunk_mb" value="<?= h($mb($t['chunk'])) ?>" min="1" step="any"></label>
                <label>DB-Zeilen pro Abruf<input type="number" name="db_rows" value="<?= (int)$t['db_rows'] ?>" min="100"></label>
                <label>HTTP-Timeout (s)<input type="number" name="timeout" value="<?= (int)$t['timeout'] ?>" min="30"></label>
                <label>Fehlversuche bis Abbruch<input type="number" name="retries" value="<?= (int)$t['retries'] ?>" min="1"></label>
            </div>
        </details>
        <div class="actions"><button class="primary" type="submit">Speichern</button></div>
    </form>

    <?php $m = $cfg['mail']; $myMail = (string)($cfg['users'][$GLOBALS['A']['user']]['email'] ?? ''); ?>
    <form class="card" method="post" action="<?= h(a_url(['p' => 'settings'])) ?>" id="mail" autocomplete="off">
        <input type="hidden" name="action" value="settings_mail"><?= a_csrf_field() ?>
        <h2>E-Mail-Versand</h2>
        <p class="muted small">Für Benachrichtigungen nach jedem Backup und die tägliche Übersicht. Wer welche E-Mails bekommt, stellt jeder Benutzer unter „Mein Konto“ ein (du auch unter „Benutzer“).</p>
        <div class="row">
            <label>Absender-Adresse <small>z. B. backup@deine-domain.de</small><input type="email" name="from" value="<?= h($m['from']) ?>"></label>
            <label>Absender-Name<input type="text" name="from_name" value="<?= h($m['from_name']) ?>"></label>
        </div>
        <label>Versandart</label>
        <label class="check"><input type="radio" name="transport" value="mail" <?= $m['transport'] !== 'smtp' ? 'checked' : '' ?>> PHP mail() – einfach, funktioniert bei all-inkl ohne weitere Angaben</label>
        <label class="check"><input type="radio" name="transport" value="smtp" <?= $m['transport'] === 'smtp' ? 'checked' : '' ?>> SMTP – über ein Postfach, kommt zuverlässiger an</label>
        <div id="smtp_wrap">
            <div class="row3">
                <label>SMTP-Server<input type="text" name="smtp_host" value="<?= h($m['smtp_host']) ?>" placeholder="w0123456.kasserver.com"></label>
                <label>Port<input type="number" name="smtp_port" value="<?= (int)$m['smtp_port'] ?>" min="1" max="65535"></label>
                <label>Verschlüsselung
                    <select name="smtp_secure">
                        <option value="tls" <?= $m['smtp_secure'] === 'tls' ? 'selected' : '' ?>>STARTTLS (Port 587)</option>
                        <option value="ssl" <?= $m['smtp_secure'] === 'ssl' ? 'selected' : '' ?>>SSL (Port 465)</option>
                        <option value="none" <?= $m['smtp_secure'] === 'none' ? 'selected' : '' ?>>keine</option>
                    </select></label>
            </div>
            <div class="row">
                <label>Benutzername <small>meist die E-Mail-Adresse</small><input type="text" name="smtp_user" value="<?= h($m['smtp_user']) ?>" autocomplete="off"></label>
                <label>Passwort <small><?= $m['smtp_pass'] !== '' ? 'gespeichert – leer lassen = unverändert' : 'noch nicht gesetzt' ?></small><input type="password" name="smtp_pass" autocomplete="new-password"></label>
            </div>
            <?php if ($m['smtp_pass'] !== ''): ?><label class="check"><input type="checkbox" name="smtp_pass_clear" value="1"> gespeichertes Passwort entfernen</label><?php endif; ?>
            <label class="check"><input type="checkbox" name="smtp_verify" value="1" <?= $m['smtp_verify'] ? 'checked' : '' ?>> SSL-Zertifikat des Mailservers prüfen (empfohlen)</label>
        </div>
        <div class="row">
            <label>Tägliche Übersicht um <small>Uhr, wird beim ersten Cronjob ab dieser Stunde verschickt</small>
                <select name="digest_hour"><?php for ($hh = 0; $hh < 24; $hh++): ?><option value="<?= $hh ?>" <?= (int)$m['digest_hour'] === $hh ? 'selected' : '' ?>><?= sprintf('%02d:00', $hh) ?></option><?php endfor; ?></select></label>
            <label>Adresse des Admin-Menüs <small>für Links in den E-Mails</small><input type="url" name="base_url" value="<?= h($m['base_url']) ?>"></label>
        </div>
        <div class="actions"><button class="primary" type="submit">Speichern</button></div>
    </form>

    <div class="card">
        <h2>Versand testen</h2>
        <?php if (!Mailer::validAddress($myMail)): ?>
        <div class="alert warn">Trage zuerst unter <a href="<?= h(a_url(['p' => 'account'])) ?>">Mein Konto</a> deine E-Mail-Adresse ein.</div>
        <?php else: ?>
        <p class="muted small">Geht an <?= h($myMail) ?>. Vorher speichern, damit die aktuellen Einstellungen verwendet werden.</p>
        <div class="actions">
            <form method="post" action="<?= h(a_url(['p' => 'settings'])) ?>"><input type="hidden" name="action" value="mail_test"><?= a_csrf_field() ?><button type="submit">Test-E-Mail senden</button></form>
            <form method="post" action="<?= h(a_url(['p' => 'settings'])) ?>"><input type="hidden" name="action" value="digest_test"><?= a_csrf_field() ?><button type="submit">Tägliche Übersicht jetzt senden</button></form>
        </div>
        <?php endif; ?>
        <?php $ml = Notifier::logTail($cfg); if ($ml): ?>
        <details><summary>Versandprotokoll</summary><div class="log"><?php foreach ($ml as $line): ?><div><?= h($line) ?></div><?php endforeach; ?></div></details>
        <?php endif; ?>
    </div>

    <div class="card">
        <h2>System</h2>
        <div class="grid">
            <div class="kv"><b>PHP</b><?= h(PHP_VERSION) ?></div>
            <div class="kv"><b>Hardlinks</b><?= function_exists('link') ? 'verfügbar' : 'nicht verfügbar' ?></div>
            <div class="kv"><b>Freier Speicher</b><?php $free = @disk_free_space((string)$cfg['storage']); echo $free !== false ? Util::bytes((float)$free) : 'unbekannt'; ?></div>
            <div class="kv"><b>Konfiguration</b><?= h(basename(Config::file())) ?></div>
        </div>
    </div>
    <?php
    a_layout_end();
}

function a_page_users(array $cfg): void
{
    global $A;
    $logins = Config::lastLogins($cfg);
    a_layout_start('Benutzer', 'users');
    ?>
    <div class="head"><div><h1>Benutzer</h1><div class="muted">Administratoren sehen alles. Benutzer sehen nur die ihnen zugewiesenen Backups.</div></div>
        <a class="btn primary" href="<?= h(a_url(['p' => 'user'])) ?>">+ Neuer Benutzer</a></div>
    <div class="card">
        <table>
            <thead><tr><th>Benutzer</th><th>Rolle</th><th>Backups</th><th>E-Mail</th><th>Letzte Anmeldung</th><th></th></tr></thead>
            <tbody>
            <?php foreach ($cfg['users'] as $un => $u): $un = (string)$un; ?>
            <tr>
                <td><b><?= h($u['name'] !== '' ? $u['name'] : $un) ?></b><br><span class="muted small"><?= h($un) ?><?= $un === $A['user'] ? ' · du' : '' ?></span></td>
                <td><?php if (!$u['active']): ?><span class="badge err">Gesperrt</span><?php elseif ($u['role'] === 'admin'): ?><span class="badge info">Administrator</span><?php else: ?><span class="badge ok">Benutzer</span><?php endif; ?></td>
                <td><?php if ($u['role'] === 'admin'): ?><span class="muted">alle</span><?php elseif (!$u['jobs']): ?><span class="warn">keine</span><?php else: ?>
                    <?= h(implode(', ', array_map(function ($j) use ($cfg) { return $cfg['jobs'][$j]['title']; }, $u['jobs']))) ?><?php endif; ?></td>
                <td><?php if ($u['email'] === ''): ?><span class="muted">–</span><?php else: ?><?= h($u['email']) ?><br><span class="muted small"><?= h(Config::notifyModes($u['role'])[$u['notify']] ?? '') ?></span><?php endif; ?></td>
                <td class="muted"><?= h(a_ago((int)($logins[$un] ?? 0))) ?></td>
                <td><div class="actions"><a class="btn" href="<?= h(a_url(['p' => 'user', 'u' => $un])) ?>">Bearbeiten</a></div></td>
            </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php
    a_layout_end();
}

function a_page_user(array $cfg, string $uname, string $error, ?array $form): void
{
    global $A;
    $isNew = $uname === '' || !isset($cfg['users'][$uname]);
    $u = $isNew ? Config::userDefaults() : $cfg['users'][$uname];
    $v = [
        'username' => $form['username'] ?? '',
        'name' => $form['name'] ?? $u['name'],
        'role' => $form['role'] ?? $u['role'],
        'active' => $form !== null ? !empty($form['active']) : $u['active'],
        'jobs' => $form !== null ? array_map('strval', (array)($form['jobs'] ?? [])) : $u['jobs'],
        'email' => $form['email'] ?? $u['email'],
        'notify' => $form['notify'] ?? ($u['notify'] !== '' ? $u['notify'] : ($u['role'] === 'admin' ? 'daily' : 'each')),
    ];
    $self = !$isNew && $uname === $A['user'];
    a_layout_start($isNew ? 'Neuer Benutzer' : 'Benutzer bearbeiten', 'users');
    ?>
    <div class="head"><div><h1><?= $isNew ? 'Neuer Benutzer' : 'Benutzer bearbeiten' ?></h1><?php if (!$isNew): ?><div class="muted"><?= h($uname) ?></div><?php endif; ?></div></div>
    <?php if ($error): ?><div class="alert err"><?= h($error) ?></div><?php endif; ?>

    <form class="card" method="post" action="<?= h(a_url(['p' => 'user'] + ($isNew ? [] : ['u' => $uname]))) ?>" autocomplete="off">
        <input type="hidden" name="action" value="user_save"><input type="hidden" name="orig" value="<?= $isNew ? '' : h($uname) ?>"><?= a_csrf_field() ?>
        <div class="row">
            <?php if ($isNew): ?>
            <label>Benutzername <small>für die Anmeldung, nicht änderbar</small><input type="text" name="username" value="<?= h($v['username']) ?>" pattern="[a-z0-9][a-z0-9._@\-]{2,39}" autocapitalize="none" required></label>
            <?php else: ?>
            <label>Benutzername<input type="text" value="<?= h($uname) ?>" disabled></label>
            <?php endif; ?>
            <label>Anzeigename <small>optional</small><input type="text" name="name" value="<?= h($v['name']) ?>" maxlength="80" placeholder="z. B. Radio Cuxhaven"></label>
        </div>
        <div class="row">
            <label><?= $isNew ? 'Passwort' : 'Neues Passwort' ?> <small><?= $isNew ? 'mind. 8 Zeichen' : 'leer lassen = unverändert' ?></small><input type="password" name="password" minlength="8" autocomplete="new-password" <?= $isNew ? 'required' : '' ?>></label>
            <label>Passwort wiederholen<input type="password" name="password2" minlength="8" autocomplete="new-password" <?= $isNew ? 'required' : '' ?>></label>
        </div>

        <div class="row">
            <label>E-Mail-Adresse <small>für Benachrichtigungen</small><input type="email" name="email" value="<?= h($v['email']) ?>" placeholder="name@beispiel.de"></label>
            <label>Benachrichtigung
                <select name="notify">
                    <?php foreach (Config::notifyModes('admin') as $k => $l): ?><option value="<?= h($k) ?>" <?= $v['notify'] === $k ? 'selected' : '' ?> <?= $k === 'daily' ? 'data-admin="1"' : '' ?>><?= h($l) ?></option><?php endforeach; ?>
                </select></label>
        </div>

        <h3>Rolle</h3>
        <label class="check"><input type="radio" name="role" value="user" <?= $v['role'] !== 'admin' ? 'checked' : '' ?> <?= $self ? 'disabled' : '' ?>> Benutzer – sieht nur die zugewiesenen Backups, darf sichern und herunterladen</label>
        <label class="check"><input type="radio" name="role" value="admin" <?= $v['role'] === 'admin' ? 'checked' : '' ?> <?= $self ? 'disabled' : '' ?>> Administrator – voller Zugriff auf alle Jobs, Agenten, Benutzer und Einstellungen</label>
        <?php if ($self): ?><input type="hidden" name="role" value="admin"><?php endif; ?>
        <label class="check"><input type="checkbox" name="active" value="1" <?= $v['active'] ? 'checked' : '' ?> <?= $self ? 'disabled' : '' ?>> Zugang aktiv</label>
        <?php if ($self): ?><input type="hidden" name="active" value="1"><?php endif; ?>

        <div id="user_jobs">
            <h3>Zugewiesene Backups</h3>
            <?php if (!$cfg['jobs']): ?>
            <p class="muted small">Noch keine Jobs vorhanden.</p>
            <?php else: foreach ($cfg['jobs'] as $jn => $j): $jn = (string)$jn; ?>
            <label class="check"><input type="checkbox" name="jobs[]" value="<?= h($jn) ?>" <?= in_array($jn, (array)$v['jobs'], true) ? 'checked' : '' ?>> <?= h($j['title']) ?> <span class="muted small">(<?= h($jn) ?>)</span></label>
            <?php endforeach; endif; ?>
        </div>

        <div class="actions" style="margin-top:22px">
            <button class="primary" type="submit"><?= $isNew ? 'Benutzer anlegen' : 'Speichern' ?></button>
            <a class="btn" href="<?= h(a_url(['p' => 'users'])) ?>">Abbrechen</a>
        </div>
    </form>

    <?php if (!$isNew && !$self): ?>
    <form class="card danger-zone" method="post" action="<?= h(a_url(['p' => 'user', 'u' => $uname])) ?>" onsubmit="return confirm('Benutzer wirklich löschen?')">
        <h2 class="err">Benutzer löschen</h2>
        <p class="muted">Der Zugang wird entfernt. Backups bleiben erhalten.</p>
        <input type="hidden" name="action" value="user_delete"><input type="hidden" name="user" value="<?= h($uname) ?>"><?= a_csrf_field() ?>
        <div class="actions"><button class="danger" type="submit">Benutzer löschen</button></div>
    </form>
    <?php endif; ?>
    <?php
    a_layout_end();
}

/** Kleiner Baustein für einen Anleitungsschritt */
function a_step(int $n, string $title, string $body, ?bool $done = null): string
{
    $state = $done === null ? '' : ($done ? '<span class="badge ok">erledigt</span>' : '<span class="badge warn">offen</span>');
    return '<div class="step' . ($done ? ' done' : '') . '"><div class="num">' . ($done ? '✓' : $n) . '</div><div class="stxt"><div class="shead"><h3>' . h($title) . '</h3>' . $state . '</div>' . $body . '</div></div>';
}

function a_page_help(array $cfg): void
{
    global $A;
    $admin = $A['admin'];
    $me = $A['user'];
    $jobs = Config::jobNames($cfg);
    a_layout_start('Anleitung', 'help');

    if (!$admin) {
        $myMail = (string)$cfg['users'][$me]['email'];
        ?>
        <div class="head"><div><h1>Anleitung</h1><div class="muted">So nutzt du deine Backups</div></div></div>

        <div class="card">
            <h2>Was ist das hier?</h2>
            <p>Hier liegen die <b>Sicherungskopien deiner Webseite</b>. Gesichert werden alle Dateien (Bilder, Programme, Einstellungen) und die Datenbank (z. B. Beiträge, Benutzer, Bestellungen).</p>
            <p>Das passiert <b>automatisch</b> in regelmäßigen Abständen. Du musst dafür nichts tun. Jede Sicherung heißt <b>Snapshot</b> und ist ein kompletter Stand deiner Webseite zu diesem Zeitpunkt.</p>
        </div>

        <div class="card">
            <h2>Schritt für Schritt</h2>
            <?= a_step(1, 'Deine E-Mail-Adresse eintragen', '<p>Geh links auf <a href="' . h(a_url(['p' => 'account'])) . '">Mein Konto</a> und trag deine E-Mail-Adresse ein. Wähle aus, ob du nach jedem Backup oder nur bei Problemen eine Nachricht bekommen willst. Auf <b>Speichern</b> klicken.</p>', Mailer::validAddress($myMail)) ?>
            <?= a_step(2, 'Deine Backups ansehen', '<p>Links auf <a href="' . h(a_url()) . '">Übersicht</a> klicken. Dort siehst du jedes Backup, das dir freigegeben wurde. Grünes <b>OK</b> heißt: alles in Ordnung. Rotes <b>Fehler</b> heißt: das letzte Backup hat nicht geklappt. Der Administrator wird dann automatisch informiert.</p>') ?>
            <?= a_step(3, 'Bei Bedarf sofort sichern', '<p>Du willst etwas an deiner Webseite ändern und vorher sicher sein? Auf <b>Jetzt sichern</b> klicken. <b>Seite offen lassen</b>, bis „fertig“ erscheint. Das erste Backup dauert länger, danach geht es schnell, weil nur Änderungen übertragen werden.</p>') ?>
            <?= a_step(4, 'Ein Backup herunterladen', '<p>Auf <b>Details</b> klicken. In der Liste <b>Snapshots</b> steht jedes Backup mit Datum.</p><ul><li><b>Download .tar.gz</b> = alle Dateien und die Datenbank in einem Paket</li><li>Der Knopf mit dem Datenbank-Namen (z. B. „hauptseite · 321 KB“) = nur die Datenbank</li></ul>') ?>
            <?= a_step(5, 'Das Paket öffnen', '<p>Eine <b>.tar.gz</b>-Datei ist ein gepacktes Archiv, wie eine ZIP-Datei.</p><ul><li><b>Windows 11:</b> Doppelklick, dann „Alle extrahieren“. Bei älterem Windows das kostenlose Programm <b>7-Zip</b> nehmen.</li><li><b>Mac:</b> Doppelklick.</li></ul><p>Darin findest du den Ordner <b>files</b> (deine Webseiten-Dateien) und den Ordner <b>db</b> (die Datenbank).</p>') ?>
            <?= a_step(6, 'Etwas zurückholen', '<p><b>Einzelne Datei:</b> die Datei aus dem Ordner <b>files</b> per FTP (z. B. mit FileZilla) wieder an dieselbe Stelle auf deinen Webspace hochladen.</p><p><b>Datenbank:</b> phpMyAdmin öffnen (bei all-inkl im KAS unter „Datenbanken“), links die Datenbank anklicken, oben auf <b>Importieren</b>, die Datei <b>.sql.gz</b> auswählen und auf <b>Importieren</b> klicken. Achtung: Dabei wird der aktuelle Stand der Datenbank <b>überschrieben</b>.</p><p>Wenn du unsicher bist: lieber den Administrator fragen.</p>') ?>
        </div>

        <div class="card faq">
            <h2>Häufige Fragen</h2>
            <details><summary>Kann ich ein Backup kaputt machen oder löschen?</summary><p>Nein. Du kannst Backups nur ansehen, erstellen und herunterladen. Löschen und Einstellungen ändern kann nur der Administrator.</p></details>
            <details><summary>Wie lange werden Backups aufbewahrt?</summary><p>Es wird immer eine feste Anzahl der neuesten Backups behalten. Ältere werden automatisch entfernt. Wie viele es sind, siehst du unter Details bei „Snapshots: X von Y“.</p></details>
            <details><summary>„Jetzt sichern“ sagt „Läuft gerade in einem anderen Prozess“</summary><p>Das automatische Backup läuft schon. Einfach warten, die Seite macht von selbst weiter.</p></details>
            <details><summary>Ich habe mein Passwort vergessen</summary><p>Bitte beim Administrator melden, er kann ein neues setzen. Dein eigenes Passwort ändern kannst du jederzeit unter „Mein Konto“.</p></details>
        </div>
        <?php
        a_layout_end();
        return;
    }

    /* ---------- Administrator ---------- */
    $hasJob = (bool)$jobs;
    $hasUrl = false;
    $hasSnap = false;
    foreach ($jobs as $j) {
        if (trim((string)$cfg['jobs'][$j]['agent_url']) !== '') {
            $hasUrl = true;
        }
        try {
            if ((new Engine($cfg, $j))->snapshots()) {
                $hasSnap = true;
            }
        } catch (Throwable $e) {
        }
    }
    $cronOk = Config::lastCron($cfg) > time() - 7200;
    $mailOk = Mailer::validAddress((string)$cfg['mail']['from']) && Mailer::validAddress((string)$cfg['users'][$me]['email']);
    $hasUsers = count(array_filter($cfg['users'], function ($u) { return $u['role'] !== 'admin'; })) > 0;
    $doneCount = (int)$hasJob + (int)$hasUrl + (int)$hasSnap + (int)$cronOk + (int)$mailOk;
    ?>
    <div class="head"><div><h1>Anleitung</h1><div class="muted">Einrichtung Schritt für Schritt – <?= $doneCount ?> von 5 Pflichtschritten erledigt</div></div></div>
    <div class="bar" style="height:8px;margin:-8px 0 22px"><i style="width:<?= $doneCount * 20 ?>%"></i></div>

    <div class="card">
        <h2>Was macht das Webspace-Backup?</h2>
        <p>Es macht <b>automatisch Sicherungskopien von anderen Webspaces</b>: alle Dateien und alle Datenbanken. Die Kopien liegen hier auf diesem Webspace und können jederzeit heruntergeladen werden.</p>
        <p>Dafür gibt es zwei Teile:</p>
        <ul>
            <li><b>Dieses Admin-Menü</b> (läuft hier): plant, holt und speichert die Backups.</li>
            <li><b>Den Agent</b>: eine kleine Datei, die du auf den Webspace legst, der gesichert werden soll. Sie gibt die Daten nur heraus, wenn das geheime Token stimmt.</li>
        </ul>
        <p>Jedes Backup ist ein <b>Snapshot</b>, also ein kompletter Stand. Ab dem zweiten Mal werden nur geänderte Dateien übertragen, unveränderte Dateien belegen keinen zusätzlichen Platz.</p>
    </div>

    <div class="card">
        <h2>Einen Webspace einrichten</h2>
        <?= a_step(1, 'Job anlegen', '<p>Links auf <a href="' . h(a_url(['p' => 'edit'])) . '">Neuer Job</a> klicken.</p><ul><li><b>Name:</b> wie du ihn sehen willst, z. B. „Radio Cuxhaven“</li><li><b>Kurzname:</b> nur Kleinbuchstaben, z. B. „radio-cux“</li><li>Das <b>Token</b> ist schon ausgefüllt, einfach so lassen.</li><li>Die <b>Agent-URL</b> bleibt erst einmal leer.</li></ul><p>Auf <b>Job anlegen</b> klicken. Du landest automatisch bei Schritt 2.</p>', $hasJob) ?>
        <?= a_step(2, 'Agent erstellen und herunterladen', '<p>Unter <a href="' . h(a_url(['p' => 'agent'])) . '">Agent erstellen</a> den Job auswählen.</p><ul><li><b>Startordner</b> leer lassen. Dann wird der Ordner gesichert, in den du die Datei später legst.</li><li>Bei <b>Datenbanken</b> die Zugangsdaten des anderen Webspace eintragen. Die stehen bei all-inkl im KAS unter „Datenbanken“, oder in der Konfiguration der Webseite (z. B. <i>wp-config.php</i> bei WordPress). Host ist meistens <b>localhost</b>.</li></ul><p>Auf <b>Agent herunterladen</b> klicken. Du bekommst eine Datei wie <b>bk-1a2b3c4d.php</b>.</p>') ?>
        <?= a_step(3, 'Agent hochladen', '<p>Die Datei per FTP (z. B. mit FileZilla) auf den Webspace laden, der <b>gesichert werden soll</b>:</p><ul><li>ganze Domain sichern → ins <b>Hauptverzeichnis</b> der Domain</li><li>nur einen Bereich sichern → in diesen Ordner</li></ul><p><b>Wichtig:</b> Die Datei nicht umbenennen und nicht in einen Unterordner wie „agent“ legen.</p>') ?>
        <?= a_step(4, 'Adresse des Agents eintragen', '<p>Unter <a href="' . h(a_url(['p' => 'jobs'])) . '">Backup-Jobs</a> beim Job auf <b>Bearbeiten</b> klicken. Bei <b>Agent-URL</b> die Adresse der hochgeladenen Datei eintragen, z. B. <i>https://www.deine-seite.de/bk-1a2b3c4d.php</i>. Speichern.</p>', $hasUrl) ?>
        <?= a_step(5, 'Verbindung testen und erstes Backup', '<p>In den Job-Details auf <b>Verbindung testen</b> klicken. Grün und „Verbindung OK“ heißt: alles richtig. Bei <b>Startordner</b> siehst du, welcher Ordner gesichert wird.</p><p>Dann auf <b>Jetzt sichern</b> klicken und die Seite offen lassen, bis „fertig“ erscheint.</p>', $hasSnap) ?>
    </div>

    <div class="card">
        <h2>Automatisch sichern</h2>
        <?= a_step(6, 'Cronjob einrichten', '<p>Ohne Cronjob gibt es nur Backups, wenn du auf „Jetzt sichern“ klickst. Damit es von selbst läuft:</p><ol><li>Unter <a href="' . h(a_url(['p' => 'settings'])) . '#cron">Einstellungen</a> die <b>Cronjob-URL</b> kopieren.</li><li>Im all-inkl-KAS: <b>Tools → Cronjobs → Neuen Cronjob anlegen</b>.</li><li>Die URL einfügen, Intervall <b>alle 5 Minuten</b>, speichern.</li></ol><p>Ein Cronjob reicht für alle Webspaces. Ob er läuft, siehst du in den Einstellungen bei „Letzter Aufruf“.</p>', $cronOk) ?>
        <?= a_step(7, 'E-Mails einrichten', '<ol><li>Unter <a href="' . h(a_url(['p' => 'settings'])) . '#mail">Einstellungen → E-Mail-Versand</a> eine <b>Absender-Adresse</b> eintragen, z. B. backup@deine-domain.de.</li><li>Versandart <b>PHP mail()</b> reicht meistens. Kommt nichts an: <b>SMTP</b> mit einem Postfach nehmen (all-inkl: Server <i>wXXXXXXX.kasserver.com</i>, Port 587, STARTTLS, Benutzer = Postfach-Adresse).</li><li>Unter <a href="' . h(a_url(['p' => 'account'])) . '">Mein Konto</a> deine eigene E-Mail-Adresse eintragen.</li><li>In den Einstellungen auf <b>Test-E-Mail senden</b> klicken.</li></ol>', $mailOk) ?>
    </div>

    <div class="card">
        <h2>Optional: Kunden oder Mitarbeiter einbinden</h2>
        <?= a_step(8, 'Benutzer anlegen', '<p>Unter <a href="' . h(a_url(['p' => 'users'])) . '">Benutzer</a> auf <b>Neuer Benutzer</b> klicken. Benutzername, Passwort und E-Mail eintragen. Bei <b>Zugewiesene Backups</b> nur die Jobs anhaken, die er sehen darf.</p><p>Ein <b>Benutzer</b> sieht nur seine Backups. Er kann sie sichern und herunterladen, aber nichts ändern oder löschen. Ein <b>Administrator</b> darf alles.</p>', $hasUsers ? true : null) ?>
    </div>

    <div class="card">
        <h2>Im Notfall: Wiederherstellen</h2>
        <ol class="steps">
            <li>In den Job-Details beim gewünschten Datum auf <b>Download .tar.gz</b> klicken.</li>
            <li>Paket öffnen: Windows 11 per Doppelklick, sonst mit <b>7-Zip</b>. Darin liegen <b>files</b> (alle Dateien) und <b>db</b> (Datenbanken als .sql.gz).</li>
            <li><b>Dateien:</b> per FTP zurück auf den Webspace laden.</li>
            <li><b>Datenbank:</b> phpMyAdmin öffnen → Datenbank links anklicken → <b>Importieren</b> → die .sql.gz-Datei wählen → <b>Importieren</b>. Der aktuelle Stand wird dabei überschrieben.</li>
        </ol>
        <p class="muted small">Tipp: Einzelne Datenbank-Dumps gibt es auch direkt als Knopf in der Snapshot-Liste. Das ist praktisch, wenn nur die Datenbank gebraucht wird.</p>
    </div>

    <div class="card faq">
        <h2>Fehlermeldungen und was sie bedeuten</h2>
        <details><summary>„Agent ist nicht konfiguriert (Token fehlt oder zu kurz)“</summary><p>Auf dem Webspace liegt noch die leere Vorlage. Den Agent über „Agent erstellen“ neu herunterladen, hochladen und die Agent-URL auf diese neue Datei ändern.</p></details>
        <details><summary>„Agent antwortet mit HTTP 403: Zugriff verweigert“</summary><p>Das Token im Job passt nicht zum Agent, z. B. weil das Token geändert oder der Agent eines anderen Jobs verwendet wurde. Agent für diesen Job neu erstellen und hochladen.</p></details>
        <details><summary>„Agent antwortet mit HTTP 404“ oder „Verbindung fehlgeschlagen“</summary><p>Die Agent-URL stimmt nicht. Den Dateinamen und den Ordner genau prüfen und die Adresse am besten mit https:// eintragen.</p></details>
        <details><summary>„Weiterleitung auf …“</summary><p>Die Seite leitet um, meist von http auf https oder auf www. Genau die Adresse eintragen, die in der Meldung steht.</p></details>
        <details><summary>Es wird nur ein kleiner Ordner gesichert</summary><p>Der Agent sichert den Ordner, in dem er liegt. Agent eine Ebene höher legen (z. B. ins Hauptverzeichnis) und die Agent-URL anpassen.</p></details>
        <details><summary>Datenbank: „Access denied“ oder „Unbekannte Datenbank“</summary><p>Die Datenbank-Zugangsdaten im Agent stimmen nicht. Agent mit den richtigen Daten neu erstellen und hochladen.</p></details>
        <details><summary>Backups laufen nicht automatisch</summary><p>Unter Einstellungen „Letzter Aufruf“ prüfen. Steht dort „noch nie“ oder eine alte Zeit, ist der Cronjob nicht eingerichtet oder die Cron-URL ist falsch.</p></details>
        <details><summary>Ich habe mein Passwort vergessen</summary><p>Die Datei <b>reset.php</b> aus dem Paket hochladen und aufrufen. Den Cron-Schlüssel eingeben (der Teil hinter <i>?cron=</i> in der Cronjob-URL) und ein neues Passwort setzen. Die Datei löscht sich danach selbst.</p></details>
        <details><summary>Darf ich Dateien direkt im Backup-Ordner auf dem Server bearbeiten?</summary><p>Nein. Snapshots teilen sich unveränderte Dateien, eine Änderung würde in mehreren Backups auftauchen. Zum Arbeiten immer den Download nehmen.</p></details>
    </div>
    <?php
    a_layout_end();
}

function a_page_account(array $cfg): void
{
    global $A;
    $u = $cfg['users'][$A['user']];
    a_layout_start('Mein Konto', 'account');
    ?>
    <div class="head"><div><h1>Mein Konto</h1><div class="muted"><?= h($A['user']) ?> · <?= $u['role'] === 'admin' ? 'Administrator' : 'Benutzer' ?></div></div></div>
    <form class="card" method="post" action="<?= h(a_url(['p' => 'account'])) ?>">
        <input type="hidden" name="action" value="theme"><input type="hidden" name="back" value="p=account"><?= a_csrf_field() ?>
        <h2>Darstellung</h2>
        <p class="muted small">Wird für dein Konto gespeichert und gilt bei jeder Anmeldung.</p>
        <div class="seg">
            <label><input type="radio" name="theme" value="light" <?= $u['theme'] !== 'dark' ? 'checked' : '' ?> onchange="this.form.submit()"> Hell</label>
            <label><input type="radio" name="theme" value="dark" <?= $u['theme'] === 'dark' ? 'checked' : '' ?> onchange="this.form.submit()"> Dunkel</label>
        </div>
        <noscript><div class="actions"><button type="submit">Übernehmen</button></div></noscript>
    </form>
    <form class="card" method="post" action="<?= h(a_url(['p' => 'account'])) ?>">
        <input type="hidden" name="action" value="account_mail"><?= a_csrf_field() ?>
        <h2>E-Mail-Benachrichtigungen</h2>
        <p class="muted small"><?= $u['role'] === 'admin' ? 'Als Administrator bekommst du E-Mails zu allen Backup-Jobs.' : 'Du bekommst E-Mails zu den Backups, die dir zugewiesen sind.' ?></p>
        <div class="row">
            <label>E-Mail-Adresse<input type="email" name="email" value="<?= h($u['email']) ?>" placeholder="name@beispiel.de"></label>
            <label>Benachrichtigung
                <select name="notify">
                    <?php foreach (Config::notifyModes($u['role']) as $k => $l): ?><option value="<?= h($k) ?>" <?= $u['notify'] === $k ? 'selected' : '' ?>><?= h($l) ?></option><?php endforeach; ?>
                </select></label>
        </div>
        <div class="actions"><button class="primary" type="submit">Speichern</button></div>
    </form>
    <form class="card" method="post" action="<?= h(a_url(['p' => 'account'])) ?>" autocomplete="off">
        <input type="hidden" name="action" value="account_password"><?= a_csrf_field() ?>
        <h2>Passwort ändern</h2>
        <div class="row3">
            <label>Aktuelles Passwort<input type="password" name="current" autocomplete="current-password" required></label>
            <label>Neues Passwort<input type="password" name="password" minlength="8" autocomplete="new-password" required></label>
            <label>Wiederholen<input type="password" name="password2" minlength="8" autocomplete="new-password" required></label>
        </div>
        <div class="actions"><button class="primary" type="submit">Passwort ändern</button></div>
    </form>
    <?php
    a_layout_end();
}

/* ---------- Router ---------- */

ob_start();
$job = (string)($_GET['job'] ?? '');
if (!$isAdmin && in_array($page, ADMIN_PAGES, true)) {
    a_flash('err', 'Dafür fehlt dir die Berechtigung');
    a_redirect();
}
try {
    switch ($page) {
        case 'job':
            if (!in_array($job, $myJobs, true)) {
                a_flash('err', 'Job nicht gefunden');
                a_redirect();
            }
            a_page_job($cfg, $job);
            break;
        case 'users':
            a_page_users($cfg);
            break;
        case 'user':
            a_page_user($cfg, (string)($_GET['u'] ?? ''), $formError, $formData);
            break;
        case 'help':
            a_page_help($cfg);
            break;
        case 'account':
            a_page_account($cfg);
            break;
        case 'jobs':
            a_page_jobs($cfg);
            break;
        case 'edit':
            a_page_edit($cfg, $job, $formError, $formData);
            break;
        case 'agent':
            a_page_agent($cfg, $job, $formError, $formData);
            break;
        case 'settings':
            a_page_settings($cfg);
            break;
        default:
            a_page_dashboard($cfg);
    }
} catch (Throwable $e) {
    ob_clean();
    a_layout_start('Fehler', '');
    echo '<div class="alert err">' . h($e->getMessage()) . '</div>';
    a_layout_end();
}
ob_end_flush();
