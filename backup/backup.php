<?php
/**
 * RP24 Webspace-Backup
 * Zieht inkrementelle Komplett-Backups (Dateien + Datenbanken)
 * von einem entfernten Webspace über den backup-agent.php.
 *
 * Aufruf:
 *   Admin-Menü:     https://deine-domain.de/backup/
 *   Cronjob (URL):  https://deine-domain.de/backup/backup.php?cron=SCHLUESSEL
 *   Kommandozeile:  php backup.php run [--force] [job]
 *                   php backup.php status
 *                   php backup.php test [job]
 */

declare(strict_types=1);

require __DIR__ . '/lib/Util.php';
require __DIR__ . '/lib/AgentClient.php';
require __DIR__ . '/lib/TarStream.php';
require __DIR__ . '/lib/Engine.php';
require __DIR__ . '/lib/Config.php';
require __DIR__ . '/lib/Mailer.php';
require __DIR__ . '/lib/Notifier.php';

@ini_set('display_errors', '0');
error_reporting(E_ALL);

$isCli = PHP_SAPI === 'cli';

foreach (['curl' => 'curl_init', 'zlib' => 'deflate_init', 'json' => 'json_encode'] as $ext => $fn) {
    if (!function_exists($fn)) {
        $msg = "PHP-Erweiterung '$ext' fehlt.";
        if ($isCli) {
            fwrite(STDERR, $msg . "\n");
            exit(1);
        }
        http_response_code(500);
        exit($msg);
    }
}

$cfg = Config::load();

/* =================================================================
   KOMMANDOZEILE
   ================================================================= */
if ($isCli) {
    if ($cfg === null) {
        fwrite(STDERR, "Noch nicht eingerichtet – bitte zuerst das Admin-Menü im Browser öffnen.\n");
        exit(1);
    }
    @set_time_limit(0);
    $args = array_slice($argv, 1);
    $cmd = $args[0] ?? 'run';
    $force = in_array('--force', $args, true);
    $rest = array_values(array_filter(array_slice($args, 1), function ($a) {
        return $a !== '--force';
    }));
    $jobs = $rest ? $rest : Config::jobNames($cfg);
    $exit = 0;

    if ($cmd === 'run') {
        Config::cleanupDeleted($cfg, INF);
    }
    register_shutdown_function(function () use ($cfg, $cmd) {
        if ($cmd === 'run') {
            try {
                foreach (Notifier::maybeDigest($cfg) as $err) {
                    fwrite(STDERR, "Übersicht nicht gesendet: $err\n");
                }
            } catch (Throwable $ex) {
                fwrite(STDERR, 'Übersicht nicht gesendet: ' . $ex->getMessage() . "\n");
            }
        }
    });
    foreach ($jobs as $name) {
        try {
            $e = new Engine($cfg, $name);
        } catch (Throwable $ex) {
            fwrite(STDERR, "[$name] " . $ex->getMessage() . "\n");
            $exit = 1;
            continue;
        }
        if ($cmd === 'status') {
            $s = $e->state();
            echo "[$name] " . $e->title() . "\n";
            echo '  Status:         ' . ($s['status'] === 'running' ? 'läuft – ' . $e->progressText() : 'bereit') . "\n";
            echo '  Letztes Backup: ' . ($s['last_ok'] ? date('d.m.Y H:i', (int)$s['last_ok']) . ' (' . $s['last_snapshot'] . ')' : '–') . "\n";
            echo '  Snapshots:      ' . count($e->snapshots()) . "\n";
            if ($s['last_error'] !== '') {
                echo '  Letzter Fehler: ' . $s['last_error'] . "\n";
            }
        } elseif ($cmd === 'test') {
            try {
                $info = $e->testConnection();
                echo "[$name] Verbindung OK – Agent " . $info['version'] . ', PHP ' . $info['php'] . ', Start: ' . $info['root'] . "\n";
                foreach ($info['db_check'] ?? [] as $db => $txt) {
                    echo "  DB $db: $txt\n";
                }
            } catch (Throwable $ex) {
                echo "[$name] FEHLER: " . $ex->getMessage() . "\n";
                $exit = 1;
            }
        } elseif ($cmd === 'run') {
            do {
                $r = $e->run(INF, $force);
                echo "[$name] " . $r['message'] . "\n";
                if ($r['state'] === 'error') {
                    $exit = 1;
                }
            } while ($r['state'] === 'continue');
        } else {
            fwrite(STDERR, "Unbekannter Befehl. Möglich: run [--force] [job], status, test [job]\n");
            exit(1);
        }
    }
    exit($exit);
}

/* =================================================================
   CRONJOB PER URL
   ================================================================= */
if (isset($_GET['cron'])) {
    header('Content-Type: text/plain; charset=utf-8');
    header('Cache-Control: no-store');
    $key = (string)($cfg['cron_key'] ?? '');
    if ($cfg === null || strlen($key) < 16 || strpos($key, 'BITTE-') === 0 || !hash_equals($key, (string)$_GET['cron'])) {
        http_response_code(403);
        exit('Zugriff verweigert');
    }
    @set_time_limit(0);
    ignore_user_abort(true);
    Config::markCron($cfg);
    $deadline = microtime(true) + max(10, (int)$cfg['time_budget']);
    $names = Config::cronOrder($cfg);
    if (!$names) {
        echo "Keine Jobs eingerichtet\n";
    }
    foreach ($names as $name) {
        $left = $deadline - microtime(true);
        if ($left <= 1) {
            echo "[$name] verschoben (Zeitbudget aufgebraucht)\n";
            continue;
        }
        try {
            $r = (new Engine($cfg, $name))->run($left);
            echo "[$name] {$r['state']}: {$r['message']}\n";
        } catch (Throwable $ex) {
            echo "[$name] Fehler: " . $ex->getMessage() . "\n";
        }
    }
    try {
        foreach (Notifier::maybeDigest($cfg) as $err) {
            echo "Übersicht nicht gesendet: $err\n";
        }
    } catch (Throwable $ex) {
        echo 'Übersicht nicht gesendet: ' . $ex->getMessage() . "\n";
    }
    if (microtime(true) < $deadline) {
        Config::cleanupDeleted($cfg, $deadline);
    }
    exit;
}

/* =================================================================
   ADMIN-MENÜ
   ================================================================= */
require __DIR__ . '/lib/Admin.php';
