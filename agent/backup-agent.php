<?php
/**
 * RP24 Webspace-Backup – Agent
 * ---------------------------------------------------------------
 * Diese Datei kommt auf den Webspace, der GESICHERT werden soll.
 * Sie liefert Dateien und Datenbank-Dumps an das Backup-Script
 * (backup.php) aus. Ohne gültiges Token antwortet sie mit 403.
 *
 * Voraussetzungen: PHP 7.4+, Erweiterungen mysqli + zlib
 */

declare(strict_types=1);

/* ================= KONFIGURATION ================= */
$CONFIG = [
    // Mindestens 32 Zeichen, identisch mit 'token' im Job von backup.php
    'token' => 'HIER-EIN-LANGES-GEHEIMES-TOKEN-EINTRAGEN',

    // Startverzeichnis der Sicherung (Standard: Ordner dieser Datei)
    // all-inkl Beispiel für den ganzen Account: '/www/htdocs/w0123456'
    'root' => __DIR__,

    // Optional: nur diese IPs dürfen zugreifen (leer = alle mit Token)
    'allowed_ips' => [],

    // Datenbanken, die gesichert werden. Schlüssel = Dateiname des Dumps.
    'databases' => [
        // 'hauptseite' => [
        //     'host' => 'localhost',
        //     'port' => 3306,
        //     'user' => 'd0123456',
        //     'pass' => 'geheim',
        //     'name' => 'd0123456',
        // ],
    ],
];
/* ================================================= */

// Optionale externe Konfiguration (überschreibt die Werte oben)
if (is_file(__DIR__ . '/backup-agent.config.php')) {
    $ext = require __DIR__ . '/backup-agent.config.php';
    if (is_array($ext)) {
        $CONFIG = array_replace($CONFIG, $ext);
    }
}

const AGENT_VERSION = '1.0.0';
const DUMP_MARKER   = '-- RP24-BACKUP-DUMP-COMPLETE';

@ini_set('display_errors', '0');
@ini_set('zlib.output_compression', '0');
error_reporting(E_ALL);
@set_time_limit(0);
ignore_user_abort(false);

function agent_fail(int $code, string $msg): void
{
    while (ob_get_level() > 0) {
        @ob_end_clean();
    }
    if (!headers_sent()) {
        http_response_code($code);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
    }
    echo json_encode(['ok' => false, 'error' => $msg], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function agent_json(array $data): void
{
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode(['ok' => true] + $data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

set_exception_handler(function (Throwable $e): void {
    agent_fail(500, $e->getMessage());
});

/* ---------- Zugriffsschutz ---------- */
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    agent_fail(403, 'Zugriff verweigert');
}
$cfgToken = (string)($CONFIG['token'] ?? '');
if (strlen($cfgToken) < 32 || strpos($cfgToken, 'HIER-') === 0) {
    agent_fail(500, 'Agent ist nicht konfiguriert (Token fehlt oder zu kurz, mindestens 32 Zeichen).');
}
if (!hash_equals($cfgToken, (string)($_POST['token'] ?? ''))) {
    usleep(random_int(200000, 600000));
    agent_fail(403, 'Zugriff verweigert');
}
if (!empty($CONFIG['allowed_ips']) && !in_array($_SERVER['REMOTE_ADDR'] ?? '', (array)$CONFIG['allowed_ips'], true)) {
    agent_fail(403, 'IP nicht freigegeben: ' . ($_SERVER['REMOTE_ADDR'] ?? '?'));
}

$ROOT = realpath((string)$CONFIG['root']);
if ($ROOT === false || !is_dir($ROOT)) {
    agent_fail(500, 'Startverzeichnis existiert nicht: ' . $CONFIG['root']);
}
$ROOT = rtrim(str_replace('\\', '/', $ROOT), '/');
if ($ROOT === '') {
    $ROOT = '/';
}

/* ---------- Hilfsfunktionen ---------- */

/** Prüft einen relativen Pfad und liefert den absoluten Pfad. */
function agent_path(string $root, string $rel): string
{
    $rel = str_replace('\\', '/', $rel);
    if ($rel === '' || strpos($rel, "\0") !== false) {
        throw new RuntimeException('Ungültiger Pfad');
    }
    foreach (explode('/', $rel) as $part) {
        if ($part === '' || $part === '.' || $part === '..') {
            throw new RuntimeException('Ungültiger Pfad: ' . $rel);
        }
    }
    $full = ($root === '/' ? '' : $root) . '/' . $rel;
    $real = realpath($full);
    if ($real === false) {
        throw new RuntimeException('Datei nicht gefunden');
    }
    $real = str_replace('\\', '/', $real);
    if ($root !== '/' && strpos($real . '/', $root . '/') !== 0) {
        throw new RuntimeException('Pfad außerhalb des Startverzeichnisses');
    }
    return $full;
}

function agent_excluded(string $rel, array $patterns): bool
{
    $base = basename($rel);
    foreach ($patterns as $p) {
        $p = trim(str_replace('\\', '/', (string)$p), '/');
        if ($p === '') {
            continue;
        }
        if (fnmatch($p, $rel)) {
            return true;
        }
        if (strpos($p, '/') === false && fnmatch($p, $base)) {
            return true;
        }
    }
    return false;
}

/** Gepufferter Ausgabestrom, optional gzip-komprimiert. */
final class AgentOut
{
    private $fh;
    private $ctx = null;
    private string $buf = '';

    public function __construct($fh, bool $gzip)
    {
        $this->fh = $fh;
        if ($gzip) {
            $this->ctx = deflate_init(ZLIB_ENCODING_GZIP, ['level' => 6]);
        }
    }

    public function write(string $s): void
    {
        $this->buf .= $s;
        if (strlen($this->buf) >= 262144) {
            $this->flushBuf();
        }
    }

    private function flushBuf(): void
    {
        if ($this->buf === '') {
            return;
        }
        $data = $this->ctx ? deflate_add($this->ctx, $this->buf, ZLIB_NO_FLUSH) : $this->buf;
        $this->buf = '';
        if ($data !== '' && $data !== false) {
            if (fwrite($this->fh, $data) === false) {
                throw new RuntimeException('Schreibfehler bei der Ausgabe');
            }
        }
    }

    public function finish(): void
    {
        $this->flushBuf();
        if ($this->ctx) {
            fwrite($this->fh, deflate_add($this->ctx, '', ZLIB_FINISH));
            $this->ctx = null;
        }
        fflush($this->fh);
    }
}

function agent_stream_start(string $type, bool $allowGzip): AgentOut
{
    while (ob_get_level() > 0) {
        @ob_end_clean();
    }
    $gzip = $allowGzip && stripos((string)($_SERVER['HTTP_ACCEPT_ENCODING'] ?? ''), 'gzip') !== false;
    header('Content-Type: ' . $type);
    header('Cache-Control: no-store');
    header('X-Accel-Buffering: no');
    if ($gzip) {
        header('Content-Encoding: gzip');
    }
    return new AgentOut(fopen('php://output', 'wb'), $gzip);
}

/* ---------- Datenbank ---------- */

function db_cfg(array $config, string $key): array
{
    if (!isset($config['databases'][$key]) || !is_array($config['databases'][$key])) {
        throw new RuntimeException('Unbekannte Datenbank: ' . $key);
    }
    return $config['databases'][$key];
}

function db_connect(array $c): mysqli
{
    mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
    $m = mysqli_init();
    $m->options(MYSQLI_OPT_CONNECT_TIMEOUT, 15);
    $m->real_connect(
        (string)($c['host'] ?? 'localhost'),
        (string)($c['user'] ?? ''),
        (string)($c['pass'] ?? ''),
        (string)($c['name'] ?? ''),
        (int)($c['port'] ?? 3306),
        isset($c['socket']) ? (string)$c['socket'] : null
    );
    try {
        $m->set_charset('utf8mb4');
    } catch (Throwable $e) {
        $m->set_charset('utf8');
    }
    $m->query("SET SESSION time_zone = '+00:00'");
    $m->query("SET SESSION sql_mode = ''");
    return $m;
}

function q_ident(string $n): string
{
    return '`' . str_replace('`', '``', $n) . '`';
}

function db_objects(mysqli $m): array
{
    $tables = [];
    $views = [];
    $res = $m->query('SHOW FULL TABLES');
    while ($row = $res->fetch_row()) {
        if (strtoupper((string)$row[1]) === 'VIEW') {
            $views[] = (string)$row[0];
        } else {
            $tables[] = (string)$row[0];
        }
    }
    $res->free();
    return [$tables, $views];
}

function strip_definer(string $sql): string
{
    return (string)preg_replace('/\sDEFINER\s*=\s*(`[^`]*`|\'[^\']*\'|[^\s@]+)@(`[^`]*`|\'[^\']*\'|\S+)/i', '', $sql);
}

/** Spalteninfos: [insertCols[], pkCols[], numericCols(set), binaryPkCols(set)] */
function db_table_meta(mysqli $m, string $table): array
{
    $t = $m->real_escape_string($table);
    $res = $m->query("SELECT COLUMN_NAME, EXTRA, DATA_TYPE FROM information_schema.COLUMNS
                      WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '$t' ORDER BY ORDINAL_POSITION");
    $insert = [];
    $types = [];
    while ($r = $res->fetch_assoc()) {
        $name = (string)$r['COLUMN_NAME'];
        $types[$name] = strtolower((string)$r['DATA_TYPE']);
        if (!preg_match('/VIRTUAL|STORED|PERSISTENT/i', (string)$r['EXTRA'])) {
            $insert[] = $name;
        }
    }
    $res->free();

    $pk = [];
    $res = $m->query('SHOW KEYS FROM ' . q_ident($table) . " WHERE Key_name = 'PRIMARY'");
    $tmp = [];
    while ($r = $res->fetch_assoc()) {
        $tmp[(int)$r['Seq_in_index']] = (string)$r['Column_name'];
    }
    $res->free();
    ksort($tmp);
    $pk = array_values($tmp);

    return [$insert, $pk, $types];
}

function sql_value(mysqli $m, $v, object $field): string
{
    if ($v === null) {
        return 'NULL';
    }
    $t = (int)$field->type;
    static $numeric = [1, 2, 3, 4, 5, 8, 9, 0, 246, 13]; // TINY,SHORT,LONG,FLOAT,DOUBLE,LONGLONG,INT24,DECIMAL,NEWDECIMAL,YEAR
    if (in_array($t, $numeric, true)) {
        return is_numeric($v) ? (string)$v : "'" . $m->real_escape_string((string)$v) . "'";
    }
    if ($t === 16 || $t === 255) { // BIT, GEOMETRY
        return $v === '' ? "''" : '0x' . bin2hex((string)$v);
    }
    if ((int)$field->charsetnr === 63 && $t !== 245 && in_array($t, [15, 249, 250, 251, 252, 253, 254], true)) {
        return $v === '' ? "''" : '0x' . bin2hex((string)$v);
    }
    return "'" . $m->real_escape_string((string)$v) . "'";
}

function key_literal(mysqli $m, string $v, string $dataType): string
{
    if (in_array($dataType, ['tinyint', 'smallint', 'mediumint', 'int', 'integer', 'bigint', 'decimal', 'numeric', 'year', 'bit'], true)
        && preg_match('/^-?\d+(\.\d+)?$/', $v)) {
        return $v;
    }
    if (in_array($dataType, ['binary', 'varbinary', 'blob', 'tinyblob', 'mediumblob', 'longblob'], true)) {
        return $v === '' ? "''" : '0x' . bin2hex($v);
    }
    return "'" . $m->real_escape_string($v) . "'";
}

/**
 * Schreibt einen Teil eines Dumps (gzip-Member) in einen Temp-Stream
 * und sendet ihn mit Kopfzeilen (X-Done, X-Last-Key, X-Rows, X-Warn).
 */
function db_send_part(callable $writer): void
{
    $tmp = fopen('php://temp/maxmemory:8388608', 'w+b');
    $out = new AgentOut($tmp, true);
    $meta = ['done' => 1, 'lastKey' => '', 'rows' => 0, 'warn' => []];
    $writer($out, $meta);
    $out->finish();
    $size = ftell($tmp);
    rewind($tmp);

    while (ob_get_level() > 0) {
        @ob_end_clean();
    }
    header('Content-Type: application/octet-stream');
    header('Cache-Control: no-store');
    header('X-Accel-Buffering: no');
    header('Content-Length: ' . $size);
    header('X-Done: ' . (int)$meta['done']);
    header('X-Rows: ' . (int)$meta['rows']);
    header('X-Last-Key: ' . $meta['lastKey']);
    header('X-Warn: ' . base64_encode(json_encode($meta['warn'], JSON_UNESCAPED_UNICODE)));
    $o = fopen('php://output', 'wb');
    stream_copy_to_stream($tmp, $o);
    fclose($tmp);
    exit;
}

/* ================= AKTIONEN ================= */

$action = (string)($_POST['action'] ?? '');

switch ($action) {

    case 'info':
        agent_json([
            'version'   => AGENT_VERSION,
            'php'       => PHP_VERSION,
            'root'      => $ROOT,
            'https'     => (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['SERVER_PORT'] ?? '') === '443'),
            'mysqli'    => extension_loaded('mysqli'),
            'zlib'      => function_exists('deflate_init'),
            'databases' => array_keys((array)($CONFIG['databases'] ?? [])),
        ]);
        break;

    case 'list':
        $exclude = json_decode((string)($_POST['exclude'] ?? '[]'), true);
        if (!is_array($exclude)) {
            $exclude = [];
        }
        $out = agent_stream_start('application/x-ndjson', true);
        $count = 0;
        $stack = [''];
        while ($stack) {
            $relDir = array_pop($stack);
            $absDir = $relDir === '' ? $ROOT : ($ROOT === '/' ? '' : $ROOT) . '/' . $relDir;
            $dh = @opendir($absDir);
            if ($dh === false) {
                $out->write(json_encode(['t' => 'x', 'p' => $relDir, 'e' => 'Ordner nicht lesbar'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n");
                continue;
            }
            $entries = [];
            while (($e = readdir($dh)) !== false) {
                if ($e !== '.' && $e !== '..') {
                    $entries[] = $e;
                }
            }
            closedir($dh);
            sort($entries, SORT_STRING);
            $subdirs = [];
            foreach ($entries as $e) {
                $rel = $relDir === '' ? $e : $relDir . '/' . $e;
                $abs = $absDir . '/' . $e;
                if (agent_excluded($rel, $exclude)) {
                    continue;
                }
                if (is_link($abs)) {
                    $out->write(json_encode(['t' => 'x', 'p' => $rel, 'e' => 'Symlink übersprungen'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n");
                    continue;
                }
                if (is_dir($abs)) {
                    $out->write(json_encode(['t' => 'd', 'p' => $rel], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n");
                    $subdirs[] = $rel;
                    $count++;
                } elseif (is_file($abs)) {
                    $st = @stat($abs);
                    if ($st === false || !is_readable($abs)) {
                        $out->write(json_encode(['t' => 'x', 'p' => $rel, 'e' => 'Datei nicht lesbar'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n");
                        continue;
                    }
                    $out->write(json_encode(['t' => 'f', 'p' => $rel, 's' => (int)$st['size'], 'm' => (int)$st['mtime']], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n");
                    $count++;
                }
            }
            // umgekehrt auf den Stack, damit alphabetisch abgearbeitet wird
            for ($i = count($subdirs) - 1; $i >= 0; $i--) {
                $stack[] = $subdirs[$i];
            }
        }
        $out->write(json_encode(['t' => 'end', 'count' => $count]) . "\n");
        $out->finish();
        exit;

    case 'pack':
        $paths = json_decode((string)($_POST['paths'] ?? ''), true);
        if (!is_array($paths)) {
            agent_fail(400, 'Pfadliste fehlt');
        }
        $out = agent_stream_start('application/octet-stream', true);
        foreach ($paths as $rel) {
            $rel = (string)$rel;
            $out->write('F ' . json_encode(['p' => $rel], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n");
            try {
                $full = agent_path($ROOT, $rel);
                if (is_link($full) || !is_file($full)) {
                    throw new RuntimeException('Keine reguläre Datei mehr');
                }
                $fh = @fopen($full, 'rb');
                if ($fh === false) {
                    throw new RuntimeException('Datei nicht lesbar');
                }
                $total = 0;
                $err = null;
                while (!feof($fh)) {
                    $buf = fread($fh, 1048576);
                    if ($buf === false) {
                        $err = 'Lesefehler';
                        break;
                    }
                    if ($buf === '') {
                        if (!feof($fh)) {
                            $err = 'Lesefehler';
                        }
                        break;
                    }
                    $out->write('D ' . strlen($buf) . "\n");
                    $out->write($buf);
                    $total += strlen($buf);
                }
                $st = fstat($fh);
                fclose($fh);
                if ($err !== null) {
                    throw new RuntimeException($err);
                }
                $out->write('E ' . json_encode(['ok' => true, 's' => $total, 'm' => (int)$st['mtime']]) . "\n");
            } catch (Throwable $e) {
                $out->write('E ' . json_encode(['ok' => false, 'e' => $e->getMessage()], JSON_UNESCAPED_UNICODE) . "\n");
            }
        }
        $out->write("Z\n");
        $out->finish();
        exit;

    case 'file':
        $full = agent_path($ROOT, (string)($_POST['path'] ?? ''));
        if (is_link($full) || !is_file($full)) {
            agent_fail(404, 'Keine reguläre Datei');
        }
        $offset = max(0, (int)($_POST['offset'] ?? 0));
        $length = max(1, (int)($_POST['length'] ?? 33554432));
        $fh = @fopen($full, 'rb');
        if ($fh === false) {
            agent_fail(500, 'Datei nicht lesbar');
        }
        $st = fstat($fh);
        $size = (int)$st['size'];
        $send = max(0, min($length, $size - $offset));
        while (ob_get_level() > 0) {
            @ob_end_clean();
        }
        header('Content-Type: application/octet-stream');
        header('Cache-Control: no-store');
        header('X-File-Size: ' . $size);
        header('X-File-Mtime: ' . (int)$st['mtime']);
        header('Content-Length: ' . $send);
        if ($send > 0) {
            fseek($fh, $offset);
            $left = $send;
            while ($left > 0 && !feof($fh)) {
                $buf = fread($fh, min(1048576, $left));
                if ($buf === false || $buf === '') {
                    break;
                }
                echo $buf;
                $left -= strlen($buf);
            }
        }
        fclose($fh);
        exit;

    case 'dbtables':
        $m = db_connect(db_cfg($CONFIG, (string)($_POST['db'] ?? '')));
        [$tables, $views] = db_objects($m);
        agent_json(['tables' => $tables, 'views' => $views, 'server' => $m->server_info]);
        break;

    case 'dbdump':
        $dbKey = (string)($_POST['db'] ?? '');
        $dbc = db_cfg($CONFIG, $dbKey);
        $m = db_connect($dbc);
        $part = (string)($_POST['part'] ?? '');

        if ($part === 'head') {
            db_send_part(function (AgentOut $o, array &$meta) use ($m, $dbc): void {
                $o->write("-- RP24 Webspace-Backup – Datenbank-Dump\n");
                $o->write('-- Datenbank: ' . ($dbc['name'] ?? '') . "\n");
                $o->write('-- Server: ' . $m->server_info . "\n");
                $o->write('-- Erstellt: ' . gmdate('Y-m-d H:i:s') . " UTC\n\n");
                $o->write("/*!40101 SET NAMES utf8mb4 */;\n");
                $o->write("SET time_zone = '+00:00';\n");
                $o->write("SET FOREIGN_KEY_CHECKS = 0;\n");
                $o->write("SET UNIQUE_CHECKS = 0;\n");
                $o->write("SET SQL_MODE = 'NO_AUTO_VALUE_ON_ZERO';\n\n");
            });
        }

        if ($part === 'table') {
            $table = (string)($_POST['table'] ?? '');
            [$tables] = db_objects($m);
            if (!in_array($table, $tables, true)) {
                agent_fail(404, 'Tabelle nicht gefunden: ' . $table);
            }
            $first = ($_POST['first'] ?? '0') === '1';
            $rowsLimit = max(100, (int)($_POST['rows'] ?? 5000));
            $lastKeyRaw = (string)($_POST['key'] ?? '');

            db_send_part(function (AgentOut $o, array &$meta) use ($m, $table, $first, $rowsLimit, $lastKeyRaw): void {
                [$insertCols, $pk, $types] = db_table_meta($m, $table);
                $qt = q_ident($table);

                if ($first) {
                    $res = $m->query('SHOW CREATE TABLE ' . $qt);
                    $row = $res->fetch_row();
                    $res->free();
                    $o->write("\n-- --------------------------------------------\n-- Tabelle $qt\n");
                    $o->write("DROP TABLE IF EXISTS $qt;\n" . $row[1] . ";\n\n");
                }
                if (!$insertCols) {
                    $meta['done'] = 1;
                    return;
                }

                $selectCols = $insertCols;
                foreach ($pk as $c) {
                    if (!in_array($c, $selectCols, true)) {
                        $selectCols[] = $c;
                    }
                }
                $exprs = [];
                foreach ($selectCols as $c) {
                    // BIT als Zahl lesen, damit das Ergebnis unabhängig vom Treiber ist
                    $exprs[] = ($types[$c] ?? '') === 'bit' ? '(' . q_ident($c) . ' + 0) AS ' . q_ident($c) : q_ident($c);
                }
                $sql = 'SELECT ' . implode(',', $exprs) . ' FROM ' . $qt;
                $chunked = count($pk) > 0;
                if ($chunked) {
                    if ($lastKeyRaw !== '') {
                        $vals = json_decode((string)base64_decode($lastKeyRaw, true), true);
                        if (!is_array($vals) || count($vals) !== count($pk)) {
                            throw new RuntimeException('Ungültiger Fortsetzungsschlüssel');
                        }
                        $lits = [];
                        foreach ($pk as $i => $c) {
                            $lits[] = key_literal($m, (string)base64_decode((string)$vals[$i], true), $types[$c] ?? 'varchar');
                        }
                        if (count($pk) === 1) {
                            $sql .= ' WHERE ' . q_ident($pk[0]) . ' > ' . $lits[0];
                        } else {
                            $sql .= ' WHERE (' . implode(',', array_map('q_ident', $pk)) . ') > (' . implode(',', $lits) . ')';
                        }
                    }
                    $sql .= ' ORDER BY ' . implode(',', array_map('q_ident', $pk)) . ' LIMIT ' . $rowsLimit;
                }

                $res = $m->query($sql, MYSQLI_USE_RESULT);
                $fields = $res->fetch_fields();
                $nIns = count($insertCols);
                $pkIdx = [];
                foreach ($pk as $c) {
                    $pkIdx[] = array_search($c, $selectCols, true);
                }
                $head = 'INSERT INTO ' . $qt . ' (' . implode(',', array_map('q_ident', $insertCols)) . ") VALUES\n";
                $stmt = '';
                $rows = 0;
                $lastRow = null;
                while ($row = $res->fetch_row()) {
                    $vals = [];
                    for ($i = 0; $i < $nIns; $i++) {
                        $vals[] = sql_value($m, $row[$i], $fields[$i]);
                    }
                    $tuple = '(' . implode(',', $vals) . ')';
                    if ($stmt === '') {
                        $stmt = $head . $tuple;
                    } else {
                        $stmt .= ",\n" . $tuple;
                    }
                    if (strlen($stmt) >= 524288) {
                        $o->write($stmt . ";\n");
                        $stmt = '';
                    }
                    $rows++;
                    $lastRow = $row;
                }
                $res->free();
                if ($stmt !== '') {
                    $o->write($stmt . ";\n");
                }
                $meta['rows'] = $rows;
                if ($chunked && $rows >= $rowsLimit && $lastRow !== null) {
                    $k = [];
                    foreach ($pkIdx as $i) {
                        $k[] = base64_encode((string)$lastRow[$i]);
                    }
                    $meta['lastKey'] = base64_encode(json_encode($k));
                    $meta['done'] = 0;
                } else {
                    $meta['done'] = 1;
                }
            });
        }

        if ($part === 'tail') {
            db_send_part(function (AgentOut $o, array &$meta) use ($m, $dbc): void {
                $dbName = (string)($dbc['name'] ?? '');
                [, $views] = db_objects($m);

                // Views in Abhängigkeitsreihenfolge
                $defs = [];
                foreach ($views as $v) {
                    try {
                        $res = $m->query('SHOW CREATE VIEW ' . q_ident($v));
                        $row = $res->fetch_row();
                        $res->free();
                        $sql = strip_definer((string)$row[1]);
                        if ($dbName !== '') {
                            $sql = str_replace(q_ident($dbName) . '.', '', $sql);
                        }
                        $defs[$v] = $sql;
                    } catch (Throwable $e) {
                        $meta['warn'][] = "View $v: " . $e->getMessage();
                    }
                }
                $ordered = [];
                $left = $defs;
                while ($left) {
                    $picked = false;
                    foreach ($left as $name => $sql) {
                        $dep = false;
                        foreach ($left as $other => $_) {
                            if ($other !== $name && strpos($sql, q_ident($other)) !== false) {
                                $dep = true;
                                break;
                            }
                        }
                        if (!$dep) {
                            $ordered[$name] = $sql;
                            unset($left[$name]);
                            $picked = true;
                        }
                    }
                    if (!$picked) {
                        $ordered += $left;
                        break;
                    }
                }
                foreach ($ordered as $name => $sql) {
                    $qv = q_ident($name);
                    $o->write("\n-- View $qv\nDROP VIEW IF EXISTS $qv;\n$sql;\n");
                }

                // Trigger
                try {
                    $res = $m->query('SHOW TRIGGERS');
                    $trig = [];
                    while ($r = $res->fetch_assoc()) {
                        $trig[] = (string)$r['Trigger'];
                    }
                    $res->free();
                    foreach ($trig as $t) {
                        try {
                            $res = $m->query('SHOW CREATE TRIGGER ' . q_ident($t));
                            $r = $res->fetch_assoc();
                            $res->free();
                            $sql = strip_definer((string)($r['SQL Original Statement'] ?? ''));
                            if ($sql === '') {
                                throw new RuntimeException('Inhalt nicht lesbar (fehlende Rechte)');
                            }
                            $qt = q_ident($t);
                            $o->write("\n-- Trigger $qt\nDROP TRIGGER IF EXISTS $qt;\nDELIMITER ;;\n$sql;;\nDELIMITER ;\n");
                        } catch (Throwable $e) {
                            $meta['warn'][] = "Trigger $t: " . $e->getMessage();
                        }
                    }
                } catch (Throwable $e) {
                    $meta['warn'][] = 'Trigger: ' . $e->getMessage();
                }

                // Prozeduren und Funktionen
                foreach (['PROCEDURE', 'FUNCTION'] as $kind) {
                    try {
                        $res = $m->query("SHOW $kind STATUS WHERE Db = DATABASE()");
                        $names = [];
                        while ($r = $res->fetch_assoc()) {
                            $names[] = (string)$r['Name'];
                        }
                        $res->free();
                        foreach ($names as $n) {
                            try {
                                $res = $m->query("SHOW CREATE $kind " . q_ident($n));
                                $r = $res->fetch_assoc();
                                $res->free();
                                $col = $kind === 'PROCEDURE' ? 'Create Procedure' : 'Create Function';
                                $sql = strip_definer((string)($r[$col] ?? ''));
                                if ($sql === '') {
                                    throw new RuntimeException('Inhalt nicht lesbar (fehlende Rechte)');
                                }
                                $qn = q_ident($n);
                                $o->write("\n-- $kind $qn\nDROP $kind IF EXISTS $qn;\nDELIMITER ;;\n$sql;;\nDELIMITER ;\n");
                            } catch (Throwable $e) {
                                $meta['warn'][] = "$kind $n: " . $e->getMessage();
                            }
                        }
                    } catch (Throwable $e) {
                        $meta['warn'][] = "$kind: " . $e->getMessage();
                    }
                }

                $o->write("\nSET FOREIGN_KEY_CHECKS = 1;\nSET UNIQUE_CHECKS = 1;\n\n" . DUMP_MARKER . "\n");
            });
        }

        agent_fail(400, 'Unbekannter Dump-Teil');
        break;

    default:
        agent_fail(400, 'Unbekannte Aktion');
}
