<?php
declare(strict_types=1);

/** Laden, Speichern und Prüfen der Konfiguration (config.php). */
final class Config
{
    public const JOB_RE = '/^[a-z0-9][a-z0-9_-]{0,39}$/';
    public const DB_RE = '/^[A-Za-z0-9_.-]{1,64}$/';
    public const USER_RE = '/^[a-z0-9][a-z0-9._@-]{2,39}$/';
    private const DUMMY_HASH = '$2y$10$tZ8M0ZVskA5uXk29/dxE0uW1RZxjQNZj2loiuTDRXL9351zf7pYny';
    private const MAX_FAILS = 10;
    private const FAIL_WINDOW = 900;

    public static function file(): string
    {
        return dirname(__DIR__) . '/config.php';
    }

    public static function defaults(): array
    {
        return [
            'ui_password' => '',
            'ui_password_hash' => '',
            'cron_key' => '',
            'storage' => dirname(__DIR__) . '/storage',
            'time_budget' => 45,
            'jobs' => [],
            'users' => [],
            'tuning' => [],
            'mail' => [],
        ];
    }

    public static function mailDefaults(): array
    {
        return [
            'from' => '',
            'from_name' => 'Webspace-Backup',
            'transport' => 'mail',
            'smtp_host' => '',
            'smtp_port' => 587,
            'smtp_secure' => 'tls',
            'smtp_user' => '',
            'smtp_pass' => '',
            'smtp_verify' => true,
            'digest_hour' => 7,
            'base_url' => '',
        ];
    }

    /** Erlaubte Benachrichtigungsarten je Rolle */
    public static function notifyModes(string $role): array
    {
        $m = ['each' => 'bei jedem Backup', 'errors' => 'nur bei Fehlern', 'off' => 'keine E-Mails'];
        return $role === 'admin' ? ['daily' => 'tägliche Übersicht aller Jobs + sofort bei Fehlern'] + $m : $m;
    }

    public static function userDefaults(): array
    {
        return [
            'name' => '',
            'role' => 'user',
            'hash' => '',
            'jobs' => [],
            'active' => true,
            'theme' => 'light',
            'email' => '',
            'notify' => '',
        ];
    }

    public static function tuningDefaults(): array
    {
        return [
            'batch_files' => 500,
            'batch_bytes' => 33554432,
            'big_file'    => 67108864,
            'chunk'       => 33554432,
            'db_rows'     => 5000,
            'timeout'     => 600,
            'retries'     => 5,
        ];
    }

    public static function jobDefaults(): array
    {
        return [
            'title' => '',
            'agent_url' => '',
            'token' => '',
            'interval_hours' => 24,
            'keep' => 14,
            'files' => true,
            'databases' => true,
            'exclude' => [],
            'verify_ssl' => true,
        ];
    }

    public static function load(): ?array
    {
        $f = self::file();
        if (!is_file($f)) {
            return null;
        }
        $cfg = require $f;
        if (!is_array($cfg)) {
            return null;
        }
        $cfg += self::defaults();
        $cfg['jobs'] = is_array($cfg['jobs']) ? $cfg['jobs'] : [];
        $cfg['tuning'] = (is_array($cfg['tuning']) ? $cfg['tuning'] : []) + self::tuningDefaults();
        foreach ($cfg['jobs'] as $k => $j) {
            $cfg['jobs'][$k] = (is_array($j) ? $j : []) + self::jobDefaults();
        }
        $cfg['users'] = is_array($cfg['users']) ? $cfg['users'] : [];
        $cfg['mail'] = (is_array($cfg['mail']) ? $cfg['mail'] : []) + self::mailDefaults();

        // Übernahme des früheren Einzel-Passworts als Benutzer "admin"
        if (!$cfg['users']) {
            $hash = (string)$cfg['ui_password_hash'];
            $plain = (string)$cfg['ui_password'];
            if ($hash === '' && $plain !== '' && $plain !== 'BITTE-AENDERN') {
                $hash = password_hash($plain, PASSWORD_DEFAULT);
            }
            if ($hash !== '') {
                $cfg['users']['admin'] = ['name' => 'Administrator', 'role' => 'admin', 'hash' => $hash] + self::userDefaults();
                $cfg['ui_password_hash'] = '';
                $cfg['ui_password'] = '';
                try {
                    self::save($cfg);
                } catch (Throwable $e) {
                    // läuft auch ohne Speichern weiter
                }
            }
        }
        foreach ($cfg['users'] as $k => $u) {
            $u = (is_array($u) ? $u : []) + self::userDefaults();
            $u['jobs'] = array_values(array_filter((array)$u['jobs'], function ($j) use ($cfg) {
                return isset($cfg['jobs'][$j]);
            }));
            $u['role'] = $u['role'] === 'admin' ? 'admin' : 'user';
            $u['active'] = (bool)$u['active'];
            $u['theme'] = $u['theme'] === 'dark' ? 'dark' : 'light';
            $u['email'] = trim((string)$u['email']);
            $modes = self::notifyModes($u['role']);
            if (!isset($modes[$u['notify']])) {
                $u['notify'] = $u['role'] === 'admin' ? 'daily' : 'each';
            }
            $cfg['users'][$k] = $u;
        }
        return $cfg;
    }

    public static function save(array $cfg): void
    {
        unset($cfg['_runtime']);
        $php = "<?php\n"
            . "// RP24 Webspace-Backup – Konfiguration\n"
            . "// Wird vom Admin-Menü geschrieben. Änderungen am besten dort vornehmen.\n"
            . 'return ' . var_export($cfg, true) . ";\n";
        $f = self::file();
        Util::writeAtomic($f, $php);
        @chmod($f, 0640);
        if (function_exists('opcache_invalidate')) {
            @opcache_invalidate($f, true);
        }
    }

    public static function jobNames(array $cfg): array
    {
        return array_map('strval', array_keys((array)$cfg['jobs']));
    }

    /** Prüft Benutzername + Passwort. Rückgabe: Benutzername oder null. */
    public static function authenticate(array $cfg, string $user, string $pw): ?string
    {
        $u = strtolower(trim($user));
        $rec = $cfg['users'][$u] ?? null;
        $hash = is_array($rec) && $rec['hash'] !== '' ? (string)$rec['hash'] : self::DUMMY_HASH;
        $ok = password_verify($pw, $hash);
        if (!$ok || !is_array($rec) || !$rec['active'] || $rec['hash'] === '') {
            return null;
        }
        return $u;
    }

    /** Kurzer Fingerabdruck des Passwort-Hashes: ändert sich das Passwort, enden alte Sitzungen. */
    public static function sessionMark(array $cfg, string $user): string
    {
        return substr(hash('sha256', (string)($cfg['users'][$user]['hash'] ?? '')), 0, 20);
    }

    public static function hasAdmin(array $cfg): bool
    {
        return self::adminCount($cfg) > 0;
    }

    public static function adminCount(array $cfg, ?string $except = null): int
    {
        $n = 0;
        foreach ($cfg['users'] as $k => $u) {
            if ($k !== $except && $u['role'] === 'admin' && $u['active'] && $u['hash'] !== '') {
                $n++;
            }
        }
        return $n;
    }

    public static function isAdmin(array $cfg, ?string $user): bool
    {
        return $user !== null && ($cfg['users'][$user]['role'] ?? '') === 'admin';
    }

    /** Jobs, die ein Benutzer sehen und ausführen darf. */
    public static function userJobs(array $cfg, ?string $user): array
    {
        if ($user === null || !isset($cfg['users'][$user])) {
            return [];
        }
        if (self::isAdmin($cfg, $user)) {
            return self::jobNames($cfg);
        }
        return array_values(array_intersect(self::jobNames($cfg), (array)$cfg['users'][$user]['jobs']));
    }

    /* ---------- Laufzeitdaten der Anmeldung (Fehlversuche, letzte Anmeldung) ---------- */

    private static function authUpdate(array $cfg, callable $fn)
    {
        $root = self::storageRoot($cfg);
        Util::protectDir($root);
        $fh = fopen($root . '/.auth.json', 'c+');
        if ($fh === false) {
            return $fn([]);
        }
        flock($fh, LOCK_EX);
        $data = json_decode((string)stream_get_contents($fh), true);
        $data = is_array($data) ? $data : [];
        $res = $fn($data);
        // alte Fehlversuche aufräumen
        foreach ((array)($data['fails'] ?? []) as $ip => $list) {
            $list = array_values(array_filter((array)$list, function ($t) {
                return (int)$t > time() - self::FAIL_WINDOW;
            }));
            if ($list) {
                $data['fails'][$ip] = $list;
            } else {
                unset($data['fails'][$ip]);
            }
        }
        ftruncate($fh, 0);
        rewind($fh);
        fwrite($fh, json_encode($data));
        fflush($fh);
        flock($fh, LOCK_UN);
        fclose($fh);
        return $res;
    }

    public static function loginBlocked(array $cfg, string $ip): bool
    {
        try {
            return (bool)self::authUpdate($cfg, function (array &$d) use ($ip) {
                $recent = array_filter((array)($d['fails'][$ip] ?? []), function ($t) {
                    return (int)$t > time() - self::FAIL_WINDOW;
                });
                return count($recent) >= self::MAX_FAILS;
            });
        } catch (Throwable $e) {
            return false;
        }
    }

    public static function loginFailed(array $cfg, string $ip): void
    {
        try {
            self::authUpdate($cfg, function (array &$d) use ($ip) {
                $d['fails'][$ip][] = time();
                return null;
            });
        } catch (Throwable $e) {
        }
    }

    public static function loginOk(array $cfg, string $ip, string $user): void
    {
        try {
            self::authUpdate($cfg, function (array &$d) use ($ip, $user) {
                unset($d['fails'][$ip]);
                $d['last_login'][$user] = time();
                return null;
            });
        } catch (Throwable $e) {
        }
    }

    public static function lastLogins(array $cfg): array
    {
        $f = self::storageRoot($cfg) . '/.auth.json';
        $d = is_file($f) ? json_decode((string)file_get_contents($f), true) : null;
        return is_array($d) ? (array)($d['last_login'] ?? []) : [];
    }

    /** Reihenfolge für den Cronjob: jeder Aufruf beginnt beim nächsten Job, damit keiner zu kurz kommt. */
    public static function cronOrder(array $cfg): array
    {
        $names = self::jobNames($cfg);
        $n = count($names);
        if ($n < 2) {
            return $names;
        }
        $f = self::storageRoot($cfg) . '/.cronpos';
        $pos = is_file($f) ? (int)file_get_contents($f) : 0;
        $pos = (($pos % $n) + $n) % $n;
        @file_put_contents($f, (string)(($pos + 1) % $n));
        return array_merge(array_slice($names, $pos), array_slice($names, 0, $pos));
    }

    public static function randomKey(int $bytes = 24): string
    {
        return bin2hex(random_bytes($bytes));
    }

    public static function storageRoot(array $cfg): string
    {
        return rtrim((string)$cfg['storage'], '/\\');
    }

    public static function markCron(array $cfg): void
    {
        try {
            Util::protectDir(self::storageRoot($cfg));
            @file_put_contents(self::storageRoot($cfg) . '/.lastcron', (string)time());
        } catch (Throwable $e) {
            // Anzeige ist optional
        }
    }

    public static function lastCron(array $cfg): int
    {
        $f = self::storageRoot($cfg) . '/.lastcron';
        return is_file($f) ? (int)file_get_contents($f) : 0;
    }

    /** Ordner gelöschter Jobs nach und nach entfernen. */
    public static function cleanupDeleted(array $cfg, float $deadline): void
    {
        $root = self::storageRoot($cfg);
        foreach (glob($root . '/_geloescht-*', GLOB_ONLYDIR) ?: [] as $dir) {
            if (!Util::rmTree($dir, $deadline)) {
                return;
            }
        }
    }

    /** Job-Ordner zum Löschen markieren und, soweit Zeit ist, sofort löschen. */
    public static function deleteJobData(array $cfg, string $job): void
    {
        $root = self::storageRoot($cfg);
        $dir = $root . '/' . $job;
        if (!is_dir($dir)) {
            return;
        }
        $dest = $root . '/_geloescht-' . $job . '-' . bin2hex(random_bytes(4));
        if (!@rename($dir, $dest)) {
            throw new RuntimeException('Backup-Ordner kann nicht entfernt werden: ' . $dir);
        }
        Util::rmTree($dest, microtime(true) + 15);
    }

    /** Erzeugt einen fertig konfigurierten Agent aus der Vorlage. */
    public static function buildAgent(string $token, string $root, array $ips, array $dbs): string
    {
        $tpl = file_get_contents(__DIR__ . '/agent-template.txt');
        if ($tpl === false) {
            throw new RuntimeException('Agent-Vorlage fehlt (lib/agent-template.txt)');
        }
        $start = '/* ================= KONFIGURATION ================= */';
        $end = '/* ================================================= */';
        $a = strpos($tpl, $start);
        $b = $a === false ? false : strpos($tpl, $end, $a + strlen($start));
        if ($a === false || $b === false) {
            throw new RuntimeException('Agent-Vorlage ist beschädigt');
        }
        $marker = '@@ROOT_' . bin2hex(random_bytes(8)) . '@@';
        $conf = [
            'token' => $token,
            'root' => $root === '' ? $marker : $root,
            'allowed_ips' => array_values($ips),
            'databases' => $dbs,
        ];
        $code = '$CONFIG = ' . var_export($conf, true) . ";\n";
        $code = str_replace(var_export($marker, true), '__DIR__', $code);
        $code = "\n// Erzeugt am " . date('d.m.Y H:i') . " im Admin-Menü des Webspace-Backups\n" . $code;
        return substr($tpl, 0, $a + strlen($start)) . $code . substr($tpl, $b);
    }
}
