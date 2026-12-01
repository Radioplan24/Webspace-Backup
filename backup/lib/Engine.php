<?php
declare(strict_types=1);

final class Engine
{
    private const SNAP_RE = '/^\d{4}-\d{2}-\d{2}_\d{6}$/';
    private const DUMP_MARKER = '-- RP24-BACKUP-DUMP-COMPLETE';

    private array $cfg;
    private array $job;
    private string $name;
    private string $base;
    private array $st = [];
    private float $deadline = INF;
    private $lockFh = null;
    private ?AgentClient $client = null;

    public function __construct(array $cfg, string $name)
    {
        if (!isset($cfg['jobs'][$name])) {
            throw new RuntimeException('Unbekannter Job: ' . $name);
        }
        $this->cfg = $cfg;
        $this->name = $name;
        $this->job = $cfg['jobs'][$name] + [
            'title' => $name,
            'interval_hours' => 24,
            'keep' => 7,
            'files' => true,
            'databases' => true,
            'exclude' => [],
            'verify_ssl' => true,
        ];
        $this->base = rtrim((string)$cfg['storage'], '/\\') . '/' . $name;
        Util::protectDir(rtrim((string)$cfg['storage'], '/\\'));
        Util::mkdir($this->base . '/snapshots');
        Util::mkdir($this->base . '/tmp');
        Util::mkdir($this->base . '/trash');
        $this->loadState();
    }

    /* ---------- Einstellungen ---------- */

    private function t(string $k): int
    {
        $d = [
            'batch_files' => 500,
            'batch_bytes' => 33554432,
            'big_file'    => 67108864,
            'chunk'       => 33554432,
            'db_rows'     => 5000,
            'timeout'     => 600,
            'retries'     => 5,
        ];
        return (int)($this->cfg['tuning'][$k] ?? $d[$k]);
    }

    private function client(): AgentClient
    {
        if ($this->client === null) {
            $this->client = new AgentClient($this->job, $this->t('timeout'));
        }
        return $this->client;
    }

    public function title(): string
    {
        return (string)$this->job['title'];
    }

    public function base(): string
    {
        return $this->base;
    }

    public function state(): array
    {
        return $this->st;
    }

    /* ---------- Zustand, Sperre, Log ---------- */

    private function loadState(): void
    {
        $this->st = Util::readJson($this->base . '/state.json') ?? [];
        $this->st += [
            'status' => 'idle',
            'last_start' => 0,
            'last_ok' => 0,
            'last_error' => '',
            'last_snapshot' => '',
            'retry_after' => 0,
            'fails' => 0,
        ];
    }

    private function saveState(): void
    {
        $this->st['updated'] = time();
        Util::writeAtomic($this->base . '/state.json', Util::json($this->st));
    }

    public function log(string $msg): void
    {
        $f = $this->base . '/log.txt';
        if (is_file($f) && filesize($f) > 1048576) {
            @rename($f, $f . '.1');
        }
        @file_put_contents($f, date('Y-m-d H:i:s') . '  ' . $msg . "\n", FILE_APPEND | LOCK_EX);
    }

    public function logTail(int $lines = 40): array
    {
        $f = $this->base . '/log.txt';
        if (!is_file($f)) {
            return [];
        }
        $all = file($f, FILE_IGNORE_NEW_LINES) ?: [];
        return array_slice($all, -$lines);
    }

    public function lock(): bool
    {
        $this->lockFh = fopen($this->base . '/lock', 'c');
        if ($this->lockFh === false || !flock($this->lockFh, LOCK_EX | LOCK_NB)) {
            $this->lockFh = null;
            return false;
        }
        return true;
    }

    public function unlock(): void
    {
        if ($this->lockFh) {
            flock($this->lockFh, LOCK_UN);
            fclose($this->lockFh);
            $this->lockFh = null;
        }
    }

    private function timeLeft(): bool
    {
        return microtime(true) < $this->deadline;
    }

    /* ---------- Snapshots ---------- */

    public function snapshots(): array
    {
        $out = [];
        foreach (scandir($this->base . '/snapshots') ?: [] as $e) {
            if (preg_match(self::SNAP_RE, $e) && is_dir($this->base . '/snapshots/' . $e)) {
                $out[] = $e;
            }
        }
        rsort($out, SORT_STRING);
        return $out;
    }

    public function snapshotDir(string $snap): string
    {
        if (!preg_match(self::SNAP_RE, $snap) || !is_dir($this->base . '/snapshots/' . $snap)) {
            throw new RuntimeException('Snapshot nicht gefunden');
        }
        return $this->base . '/snapshots/' . $snap;
    }

    public function manifest(string $snap): array
    {
        return Util::readJson($this->base . '/snapshots/' . $snap . '/manifest.json') ?? [];
    }

    public function deleteSnapshot(string $snap): void
    {
        $dir = $this->snapshotDir($snap);
        $this->toTrash($dir, $snap);
        $this->log("Snapshot $snap gelöscht");
    }

    private function toTrash(string $dir, string $label): void
    {
        $dest = $this->base . '/trash/' . $label . '-' . bin2hex(random_bytes(4));
        if (!@rename($dir, $dest)) {
            throw new RuntimeException('Kann nicht in den Papierkorb verschieben: ' . $dir);
        }
    }

    private function cleanupTrash(): bool
    {
        foreach (scandir($this->base . '/trash') ?: [] as $e) {
            if ($e === '.' || $e === '..') {
                continue;
            }
            if (!Util::rmTree($this->base . '/trash/' . $e, $this->deadline)) {
                return false;
            }
        }
        return true;
    }

    /* ---------- Ablauf ---------- */

    public function isDue(): bool
    {
        if ($this->st['status'] === 'running') {
            return true;
        }
        if (time() < (int)$this->st['retry_after']) {
            return false;
        }
        return time() - (int)$this->st['last_start'] >= (int)((float)$this->job['interval_hours'] * 3600);
    }

    public function testConnection(): array
    {
        $info = $this->client()->json(['action' => 'info']);
        foreach ($info['databases'] ?? [] as $db) {
            $t = $this->client()->json(['action' => 'dbtables', 'db' => $db]);
            $info['db_check'][$db] = count($t['tables']) . ' Tabellen, ' . count($t['views']) . ' Views (Server ' . $t['server'] . ')';
        }
        return $info;
    }

    /**
     * Arbeitet maximal $budget Sekunden (INF = bis fertig).
     * Rückgabe: ['state' => 'done'|'continue'|'idle'|'error'|'busy', 'message' => string]
     */
    public function run(float $budget, bool $force = false): array
    {
        if (trim((string)$this->job['agent_url']) === '') {
            return ['state' => 'idle', 'message' => 'Agent-URL fehlt – bitte im Job eintragen'];
        }
        if (!$this->lock()) {
            return ['state' => 'busy', 'message' => 'Läuft bereits in einem anderen Prozess'];
        }
        try {
            $this->deadline = is_infinite($budget) ? INF : microtime(true) + $budget;
            $this->loadState();

            if ($this->st['status'] !== 'running') {
                if (!$force && !$this->isDue()) {
                    $this->cleanupTrash();
                    return ['state' => 'idle', 'message' => 'Nicht fällig'];
                }
                try {
                    $this->start();
                } catch (Throwable $e) {
                    $this->log('FEHLER beim Start: ' . $e->getMessage());
                    return ['state' => 'error', 'message' => $e->getMessage()];
                }
            }

            do {
                try {
                    switch ($this->st['phase']) {
                        case 'list':
                            $this->phaseList();
                            break;
                        case 'files':
                            if (!$this->phaseFiles()) {
                                break 2;
                            }
                            break;
                        case 'db':
                            if (!$this->phaseDb()) {
                                break 2;
                            }
                            break;
                        case 'finalize':
                            $this->phaseFinalize();
                            if ($this->timeLeft()) {
                                $this->cleanupTrash();
                            }
                            return ['state' => 'done', 'message' => 'Backup ' . $this->st['last_snapshot'] . ' fertig'];
                        default:
                            throw new RuntimeException('Unbekannte Phase');
                    }
                } catch (Throwable $e) {
                    return $this->handleError($e);
                }
            } while ($this->timeLeft());
            $this->saveState();
            return ['state' => 'continue', 'message' => $this->progressText()];
        } finally {
            $this->unlock();
        }
    }

    private function handleError(Throwable $e): array
    {
        // auf den zuletzt gespeicherten, konsistenten Stand zurückgehen
        $this->loadState();
        $this->st['fails'] = (int)$this->st['fails'] + 1;
        $this->st['last_error'] = $e->getMessage();
        $this->log('FEHLER (' . $this->st['fails'] . '/' . $this->t('retries') . '): ' . $e->getMessage());
        if ($this->st['fails'] >= $this->t('retries')) {
            $this->abort('Abgebrochen nach ' . $this->st['fails'] . ' Fehlversuchen: ' . $e->getMessage());
        } else {
            $this->saveState();
        }
        return ['state' => 'error', 'message' => $e->getMessage()];
    }

    private function notify(array $ev): void
    {
        if (!class_exists('Notifier', false)) {
            return;
        }
        try {
            foreach (Notifier::backupEvent($this->cfg, $this->name, $ev) as $err) {
                $this->log('E-Mail nicht gesendet: ' . $err);
            }
        } catch (Throwable $e) {
            $this->log('E-Mail nicht gesendet: ' . $e->getMessage());
        }
    }

    private function abort(string $reason, bool $notify = true): void
    {
        $partial = $this->partialDir();
        if (is_dir($partial)) {
            try {
                $this->toTrash($partial, 'abbruch');
            } catch (Throwable $e) {
                // bleibt liegen und wird beim nächsten Start aufgeräumt
            }
        }
        $this->log($reason);
        $keep = array_intersect_key($this->st, array_flip(['last_start', 'last_ok', 'last_snapshot', 'last_stats']));
        $this->st = $keep + [
            'status' => 'idle',
            'last_error' => $reason,
            'retry_after' => time() + 3600,
            'fails' => 0,
        ];
        $this->saveState();
        if ($notify) {
            $this->notify(['type' => 'error', 'error' => $reason]);
        }
    }

    public function cancel(): void
    {
        if (!$this->lock()) {
            throw new RuntimeException('Job läuft gerade, bitte kurz warten');
        }
        try {
            $this->loadState();
            if ($this->st['status'] === 'running') {
                $this->abort('Vom Benutzer abgebrochen', false);
                $this->st['retry_after'] = 0;
                $this->saveState();
            }
        } finally {
            $this->unlock();
        }
    }

    private function partialDir(): string
    {
        return $this->base . '/snapshots/' . ($this->st['snap'] ?? 'x') . '.partial';
    }

    private function start(): void
    {
        // Verwaiste Teil-Snapshots wegräumen
        foreach (scandir($this->base . '/snapshots') ?: [] as $e) {
            if (substr($e, -8) === '.partial') {
                $this->toTrash($this->base . '/snapshots/' . $e, 'verwaist');
            }
        }
        $snap = date('Y-m-d_His');
        while (is_dir($this->base . '/snapshots/' . $snap)) {
            sleep(1);
            $snap = date('Y-m-d_His');
        }
        $prev = $this->snapshots()[0] ?? null;
        $this->st = array_intersect_key($this->st, array_flip(['last_ok', 'last_snapshot', 'last_stats'])) + [
            'status' => 'running',
            'snap' => $snap,
            'prev' => $prev,
            'phase' => 'list',
            'started' => time(),
            'last_start' => time(),
            'last_error' => '',
            'retry_after' => 0,
            'fails' => 0,
            'pos' => 0,
            'total' => 0,
            'processed' => 0,
            'big' => null,
            'nolink' => false,
            'db' => null,
            'stats' => [
                'files' => 0, 'dirs' => 0, 'linked' => 0, 'copied' => 0,
                'downloaded' => 0, 'bytes_downloaded' => 0, 'bytes_total' => 0,
                'skipped' => [], 'databases' => [], 'warnings' => [],
            ],
        ];
        Util::mkdir($this->partialDir() . '/files');
        Util::mkdir($this->partialDir() . '/db');
        $this->saveState();
        $this->log("Backup $snap gestartet" . ($prev ? " (Vergleich mit $prev)" : ' (erstes Vollbackup)'));
    }

    private function warn(string $msg): void
    {
        if (count($this->st['stats']['warnings']) < 500) {
            $this->st['stats']['warnings'][] = $msg;
        }
    }

    public function progressText(): string
    {
        $s = $this->st;
        if (($s['status'] ?? '') !== 'running') {
            return 'Bereit';
        }
        switch ($s['phase']) {
            case 'list':
                return 'Lese Dateiliste vom Quell-Webspace …';
            case 'files':
                $pct = $s['total'] > 0 ? min(100, (int)floor($s['processed'] * 100 / $s['total'])) : 0;
                $t = "Dateien: {$s['processed']} / {$s['total']} ($pct %), geladen: " . Util::bytes((float)$s['stats']['bytes_downloaded']);
                if (!empty($s['big'])) {
                    $t .= ' – große Datei ' . $s['big']['p'] . ' (' . Util::bytes((float)$s['big']['offset']) . ' / ' . Util::bytes((float)$s['big']['size']) . ')';
                }
                return $t;
            case 'db':
                $d = $s['db'] ?? null;
                if (!$d || empty($d['keys'])) {
                    return 'Datenbanken werden vorbereitet …';
                }
                $k = $d['keys'][$d['i']] ?? '';
                $tables = $d['tables'] ?? [];
                $tbl = $tables[$d['ti'] ?? 0] ?? '';
                return 'Datenbank ' . $k . ' (' . ($d['i'] + 1) . '/' . count($d['keys']) . ')'
                    . ($tbl !== '' && $d['sub'] === 'tables' ? ', Tabelle ' . $tbl . ' (' . (($d['ti'] ?? 0) + 1) . '/' . count($tables) . ')' : '');
            case 'finalize':
                return 'Schließe ab …';
        }
        return '';
    }

    /* ---------- Phase 1: Dateiliste ---------- */

    private function phaseList(): void
    {
        if (empty($this->job['files'])) {
            $this->st['phase'] = 'db';
            $this->saveState();
            return;
        }
        $file = $this->base . '/tmp/list.ndjson';
        $fh = fopen($file, 'wb');
        if ($fh === false) {
            throw new RuntimeException('Temp-Datei nicht beschreibbar');
        }
        try {
            $this->client()->post(['action' => 'list', 'exclude' => json_encode(array_values((array)$this->job['exclude']))], $fh);
        } finally {
            fclose($fh);
        }
        // Vollständigkeit prüfen (letzte Zeile)
        $last = '';
        $in = fopen($file, 'rb');
        $size = filesize($file);
        fseek($in, max(0, $size - 4096));
        while (($l = fgets($in)) !== false) {
            if (trim($l) !== '') {
                $last = $l;
            }
        }
        fclose($in);
        $end = json_decode(trim($last), true);
        if (!is_array($end) || ($end['t'] ?? '') !== 'end') {
            throw new RuntimeException('Dateiliste unvollständig empfangen');
        }
        $this->st['total'] = (int)$end['count'];
        $this->st['pos'] = 0;
        $this->st['processed'] = 0;
        $this->st['phase'] = 'files';
        $this->st['fails'] = 0;
        $this->saveState();
        $this->log('Dateiliste: ' . $this->st['total'] . ' Einträge');
    }

    /* ---------- Phase 2: Dateien ---------- */

    private function phaseFiles(): bool
    {
        $snapFiles = $this->partialDir() . '/files';
        $prevFiles = $this->st['prev'] ? $this->base . '/snapshots/' . $this->st['prev'] . '/files' : null;
        $fh = fopen($this->base . '/tmp/list.ndjson', 'rb');
        if ($fh === false) {
            throw new RuntimeException('Dateiliste fehlt – Backup wird neu gestartet');
        }
        try {
            fseek($fh, (int)$this->st['pos']);
            $batch = [];
            $batchBytes = 0;
            $counted = 0;
            $steps = 0;

            while (true) {
                if ($steps++ > 0 && !$this->timeLeft()) {
                    $this->flushBatch($batch, $snapFiles);
                    $this->st['pos'] = ftell($fh);
                    $this->st['processed'] += $counted;
                    $this->saveState();
                    return false;
                }
                $lineStart = ftell($fh);
                $line = fgets($fh);
                if ($line === false) {
                    break;
                }
                $e = json_decode($line, true);
                if (!is_array($e) || !isset($e['t'])) {
                    continue;
                }
                if ($e['t'] === 'end') {
                    break;
                }
                if ($e['t'] === 'x') {
                    $this->warn($e['p'] . ': ' . ($e['e'] ?? 'übersprungen'));
                    continue;
                }
                $rel = (string)$e['p'];
                if (!$this->safeRel($rel)) {
                    $this->warn("Ungültiger Pfad übersprungen: $rel");
                    continue;
                }
                $target = $snapFiles . '/' . $rel;

                if ($e['t'] === 'd') {
                    Util::mkdir($target);
                    $this->st['stats']['dirs']++;
                    $counted++;
                    continue;
                }
                if ($e['t'] !== 'f') {
                    continue;
                }
                $size = (int)$e['s'];
                $mtime = (int)$e['m'];
                $counted++;
                $this->st['stats']['files']++;
                $this->st['stats']['bytes_total'] += $size;

                // bereits vorhanden (Fortsetzung nach Unterbrechung)
                clearstatcache(false, $target);
                if (is_file($target) && filesize($target) === $size && filemtime($target) === $mtime) {
                    continue;
                }

                // unverändert gegenüber vorherigem Snapshot -> Hardlink
                if ($prevFiles !== null) {
                    $pf = $prevFiles . '/' . $rel;
                    clearstatcache(false, $pf);
                    if (is_file($pf) && !is_link($pf) && filesize($pf) === $size && filemtime($pf) === $mtime) {
                        Util::mkdir(dirname($target));
                        if (file_exists($target)) {
                            @unlink($target);
                        }
                        if (!$this->st['nolink'] && @link($pf, $target)) {
                            $this->st['stats']['linked']++;
                            continue;
                        }
                        $this->st['nolink'] = true;
                        $tmp = $this->base . '/tmp/copy.part';
                        if (@copy($pf, $tmp) && @rename($tmp, $target)) {
                            @touch($target, $mtime);
                            $this->st['stats']['copied']++;
                            continue;
                        }
                        @unlink($tmp);
                        // sonst neu laden
                    }
                }

                if ($size >= $this->t('big_file')) {
                    $this->flushBatch($batch, $snapFiles);
                    $batchBytes = 0;
                    $this->st['pos'] = $lineStart;
                    $this->st['processed'] += $counted - 1;
                    $counted = 1;
                    $this->saveState();
                    if (!$this->downloadBig($rel, $target)) {
                        // Zeit abgelaufen: Zeile beim nächsten Lauf erneut lesen
                        $this->st['stats']['files']--;
                        $this->st['stats']['bytes_total'] -= $size;
                        $this->saveState();
                        return false;
                    }
                    continue;
                }

                $batch[] = $rel;
                $batchBytes += $size;
                if (count($batch) >= $this->t('batch_files') || $batchBytes >= $this->t('batch_bytes')) {
                    $this->flushBatch($batch, $snapFiles);
                    $batchBytes = 0;
                    $this->st['pos'] = ftell($fh);
                    $this->st['processed'] += $counted;
                    $counted = 0;
                    $this->st['fails'] = 0;
                    $this->saveState();
                }
            }
            $this->flushBatch($batch, $snapFiles);
            $this->st['processed'] += $counted;
        } finally {
            fclose($fh);
        }
        $this->st['pos'] = 0;
        $this->st['phase'] = 'db';
        $this->st['fails'] = 0;
        $this->saveState();
        $s = $this->st['stats'];
        $this->log("Dateien fertig: {$s['files']} Dateien, {$s['downloaded']} geladen (" . Util::bytes((float)$s['bytes_downloaded']) . "), {$s['linked']} verlinkt, {$s['copied']} kopiert");
        return true;
    }

    private function safeRel(string $rel): bool
    {
        if ($rel === '' || strpos($rel, "\0") !== false || $rel[0] === '/' || strpos($rel, '\\') !== false) {
            return false;
        }
        foreach (explode('/', $rel) as $p) {
            if ($p === '' || $p === '.' || $p === '..') {
                return false;
            }
        }
        return true;
    }

    private function flushBatch(array &$batch, string $snapFiles): void
    {
        if (!$batch) {
            return;
        }
        $want = array_flip($batch);
        $tmpFile = $this->base . '/tmp/pack.bin';
        $fh = fopen($tmpFile, 'wb');
        try {
            $this->client()->post(['action' => 'pack', 'paths' => json_encode($batch, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)], $fh);
        } finally {
            fclose($fh);
        }

        $in = fopen($tmpFile, 'rb');
        $partFile = $this->base . '/tmp/dl.part';
        $out = null;
        $rel = null;
        $complete = false;
        try {
            while (($line = fgets($in)) !== false) {
                if ($line === "Z\n") {
                    $complete = true;
                    break;
                }
                $tag = substr($line, 0, 2);
                $payload = substr($line, 2);
                if ($tag === 'F ') {
                    $info = json_decode($payload, true);
                    $rel = is_array($info) ? (string)$info['p'] : '';
                    if (!isset($want[$rel])) {
                        throw new RuntimeException('Unerwartete Datei in der Übertragung');
                    }
                    $out = fopen($partFile, 'wb');
                    if ($out === false) {
                        throw new RuntimeException('Temp-Datei nicht beschreibbar');
                    }
                } elseif ($tag === 'D ') {
                    $n = (int)$payload;
                    if ($out === null || $n <= 0) {
                        throw new RuntimeException('Übertragungsfehler (Datenblock)');
                    }
                    while ($n > 0) {
                        $buf = fread($in, min(1048576, $n));
                        if ($buf === false || $buf === '') {
                            throw new RuntimeException('Übertragung abgeschnitten');
                        }
                        if (fwrite($out, $buf) !== strlen($buf)) {
                            throw new RuntimeException('Schreibfehler – Speicherplatz voll?');
                        }
                        $n -= strlen($buf);
                    }
                } elseif ($tag === 'E ') {
                    $res = json_decode($payload, true);
                    if ($out === null || !is_array($res)) {
                        throw new RuntimeException('Übertragungsfehler (Dateiende)');
                    }
                    fclose($out);
                    $out = null;
                    if (!empty($res['ok'])) {
                        $target = $snapFiles . '/' . $rel;
                        Util::mkdir(dirname($target));
                        if (!@rename($partFile, $target)) {
                            throw new RuntimeException('Kann Datei nicht ablegen: ' . $rel);
                        }
                        @touch($target, (int)$res['m']);
                        $this->st['stats']['downloaded']++;
                        $this->st['stats']['bytes_downloaded'] += (int)$res['s'];
                    } else {
                        @unlink($partFile);
                        $this->warn($rel . ': ' . ($res['e'] ?? 'Fehler'));
                    }
                    unset($want[$rel]);
                    $rel = null;
                } else {
                    throw new RuntimeException('Übertragungsfehler (Protokoll)');
                }
            }
        } finally {
            if ($out) {
                fclose($out);
            }
            fclose($in);
            @unlink($tmpFile);
        }
        if (!$complete) {
            throw new RuntimeException('Datenpaket unvollständig empfangen');
        }
        $batch = [];
    }

    /** Lädt eine große Datei stückweise. false = Zeit abgelaufen (wird fortgesetzt). */
    private function downloadBig(string $rel, string $target): bool
    {
        $part = $this->base . '/tmp/big.part';
        if (empty($this->st['big']) || $this->st['big']['p'] !== $rel) {
            @unlink($part);
            $this->st['big'] = ['p' => $rel, 'size' => -1, 'offset' => 0, 'restarts' => 0, 'mtime' => 0];
        }
        $big = &$this->st['big'];
        clearstatcache(false, $part);
        $big['offset'] = is_file($part) ? (int)filesize($part) : 0;

        $chunks = 0;
        while (true) {
            if ($chunks++ > 0 && !$this->timeLeft()) {
                return false;
            }
            $fh = fopen($part, 'cb');
            ftruncate($fh, $big['offset']);
            fseek($fh, $big['offset']);
            try {
                $r = $this->client()->post(['action' => 'file', 'path' => $rel, 'offset' => $big['offset'], 'length' => $this->t('chunk')], $fh);
            } finally {
                fclose($fh);
            }
            $size = (int)($r['headers']['x-file-size'] ?? -1);
            $mtime = (int)($r['headers']['x-file-mtime'] ?? 0);
            if ($size < 0) {
                throw new RuntimeException('Agent liefert keine Dateigröße für ' . $rel);
            }
            if ($big['size'] !== -1 && ($size !== $big['size'] || $mtime !== $big['mtime'])) {
                // Datei wurde während der Übertragung geändert
                if (++$big['restarts'] > 3) {
                    $this->warn($rel . ': ändert sich ständig, übersprungen');
                    @unlink($part);
                    $big = null;
                    $this->st['big'] = null;
                    $this->saveState();
                    return true;
                }
                $big['offset'] = 0;
                $big['size'] = $size;
                $big['mtime'] = $mtime;
                @unlink($part);
                continue;
            }
            $big['size'] = $size;
            $big['mtime'] = $mtime;
            clearstatcache(false, $part);
            $have = (int)filesize($part);
            $expected = min($size, $big['offset'] + $this->t('chunk'));
            if ($have !== $expected) {
                $big['offset'] = min($have, $big['offset']);
                throw new RuntimeException('Teilstück unvollständig: ' . $rel);
            }
            $this->st['stats']['bytes_downloaded'] += $have - $big['offset'];
            $big['offset'] = $have;
            $this->st['fails'] = 0;
            if ($have >= $size) {
                Util::mkdir(dirname($target));
                if (!@rename($part, $target)) {
                    throw new RuntimeException('Kann Datei nicht ablegen: ' . $rel);
                }
                @touch($target, $mtime);
                $this->st['stats']['downloaded']++;
                $big = null;
                $this->st['big'] = null;
                $this->saveState();
                return true;
            }
            $this->saveState();
        }
    }

    /* ---------- Phase 3: Datenbanken ---------- */

    private function phaseDb(): bool
    {
        if ($this->job['databases'] === false || $this->job['databases'] === []) {
            $this->st['phase'] = 'finalize';
            return true;
        }
        if ($this->st['db'] === null) {
            $info = $this->client()->json(['action' => 'info']);
            $keys = array_values((array)($info['databases'] ?? []));
            if (is_array($this->job['databases'])) {
                $missing = array_diff($this->job['databases'], $keys);
                foreach ($missing as $mk) {
                    $this->warn("Datenbank '$mk' ist im Agent nicht eingetragen");
                }
                $keys = array_values(array_intersect($keys, $this->job['databases']));
            }
            foreach ($keys as $k) {
                if (!preg_match('/^[A-Za-z0-9_.-]+$/', (string)$k)) {
                    throw new RuntimeException("Ungültiger Datenbank-Schlüssel im Agent: $k (erlaubt: Buchstaben, Ziffern, _ . -)");
                }
            }
            $this->st['db'] = ['keys' => $keys, 'i' => 0, 'sub' => 'start', 'tables' => [], 'ti' => 0, 'key' => '', 'first' => true, 'size' => 0];
            $this->saveState();
        }
        $d = &$this->st['db'];
        $steps = 0;

        while ($d['i'] < count($d['keys'])) {
            if ($steps++ > 0 && !$this->timeLeft()) {
                $this->saveState();
                return false;
            }
            $key = $d['keys'][$d['i']];
            $part = $this->partialDir() . '/db/' . $key . '.sql.gz.part';

            switch ($d['sub']) {
                case 'start':
                    $t = $this->client()->json(['action' => 'dbtables', 'db' => $key]);
                    $d['tables'] = array_values((array)$t['tables']);
                    $d['ti'] = 0;
                    $d['key'] = '';
                    $d['first'] = true;
                    $d['size'] = 0;
                    $d['sub'] = 'head';
                    $this->log("Datenbank $key: " . count($d['tables']) . ' Tabellen');
                    break;

                case 'head':
                    $this->dbAppend($part, ['action' => 'dbdump', 'db' => $key, 'part' => 'head']);
                    $d['sub'] = 'tables';
                    break;

                case 'tables':
                    if ($d['ti'] >= count($d['tables'])) {
                        $d['sub'] = 'tail';
                        break;
                    }
                    $h = $this->dbAppend($part, [
                        'action' => 'dbdump', 'db' => $key, 'part' => 'table',
                        'table' => $d['tables'][$d['ti']],
                        'first' => $d['first'] ? '1' : '0',
                        'key' => $d['key'],
                        'rows' => $this->t('db_rows'),
                    ]);
                    if (($h['x-done'] ?? '1') === '1') {
                        $d['ti']++;
                        $d['first'] = true;
                        $d['key'] = '';
                    } else {
                        if (($h['x-last-key'] ?? '') === '') {
                            throw new RuntimeException('Agent liefert keinen Fortsetzungsschlüssel');
                        }
                        $d['first'] = false;
                        $d['key'] = $h['x-last-key'];
                    }
                    break;

                case 'tail':
                    $this->dbAppend($part, ['action' => 'dbdump', 'db' => $key, 'part' => 'tail']);
                    $this->verifyDump($part);
                    $final = substr($part, 0, -5);
                    if (!@rename($part, $final)) {
                        throw new RuntimeException('Dump kann nicht abgelegt werden');
                    }
                    $this->st['stats']['databases'][$key] = (int)filesize($final);
                    $this->log("Datenbank $key gesichert (" . Util::bytes((float)filesize($final)) . ')');
                    $d['i']++;
                    $d['sub'] = 'start';
                    break;
            }
            $this->st['fails'] = 0;
            $this->saveState();
        }
        $this->st['phase'] = 'finalize';
        $this->saveState();
        return true;
    }

    private function dbAppend(string $part, array $fields): array
    {
        $d = &$this->st['db'];
        $fh = fopen($part, 'cb');
        if ($fh === false) {
            throw new RuntimeException('Dump-Datei nicht beschreibbar');
        }
        ftruncate($fh, (int)$d['size']);
        fseek($fh, (int)$d['size']);
        try {
            $r = $this->client()->post($fields, $fh);
        } catch (Throwable $e) {
            fclose($fh);
            $fh = fopen($part, 'cb');
            ftruncate($fh, (int)$d['size']);
            fclose($fh);
            throw $e;
        }
        fflush($fh);
        fclose($fh);
        clearstatcache(false, $part);
        $new = (int)filesize($part);
        $len = isset($r['headers']['content-length']) ? (int)$r['headers']['content-length'] : -1;
        if ($len >= 0 && $new - (int)$d['size'] !== $len && !isset($r['headers']['content-encoding'])) {
            $fh = fopen($part, 'cb');
            ftruncate($fh, (int)$d['size']);
            fclose($fh);
            throw new RuntimeException('Datenbankteil unvollständig empfangen');
        }
        $d['size'] = $new;
        $warn = json_decode((string)base64_decode((string)($r['headers']['x-warn'] ?? ''), true), true);
        if (is_array($warn)) {
            foreach ($warn as $w) {
                $this->warn('DB: ' . $w);
            }
        }
        return $r['headers'];
    }

    private function verifyDump(string $file): void
    {
        $gz = gzopen($file, 'rb');
        if ($gz === false) {
            throw new RuntimeException('Dump nicht lesbar');
        }
        $tail = '';
        while (!gzeof($gz)) {
            $buf = gzread($gz, 1048576);
            if ($buf === false) {
                gzclose($gz);
                throw new RuntimeException('Dump beschädigt (gzip)');
            }
            if ($buf === '') {
                break;
            }
            $tail = substr($tail . $buf, -256);
        }
        gzclose($gz);
        if (strpos($tail, self::DUMP_MARKER) === false) {
            $d = &$this->st['db'];
            $d['sub'] = 'start';
            $d['size'] = 0;
            @unlink($file);
            $this->saveState();
            throw new RuntimeException('Dump-Prüfung fehlgeschlagen, Datenbank wird erneut gesichert');
        }
    }

    /* ---------- Phase 4: Abschluss ---------- */

    private function phaseFinalize(): void
    {
        $snap = $this->st['snap'];
        $partial = $this->partialDir();
        $final = $this->base . '/snapshots/' . $snap;
        $stats = $this->st['stats'];
        $manifest = [
            'snapshot' => $snap,
            'job' => $this->name,
            'title' => $this->job['title'],
            'source' => $this->job['agent_url'],
            'started' => date('c', (int)$this->st['started']),
            'finished' => date('c'),
            'previous' => $this->st['prev'],
            'stats' => $stats,
        ];
        Util::writeAtomic($partial . '/manifest.json', Util::json($manifest));
        if (!@rename($partial, $final)) {
            throw new RuntimeException('Snapshot kann nicht abgeschlossen werden');
        }
        @unlink($this->base . '/tmp/list.ndjson');

        $dur = time() - (int)$this->st['started'];
        $this->log("Backup $snap fertig in " . gmdate('H:i:s', $dur) . ', ' . count($stats['warnings']) . ' Hinweise');

        // Aufbewahrung
        $keep = max(1, (int)$this->job['keep']);
        foreach (array_slice($this->snapshots(), $keep) as $old) {
            $this->toTrash($this->base . '/snapshots/' . $old, $old);
            $this->log("Alter Snapshot $old entfernt");
        }

        $this->st = [
            'status' => 'idle',
            'last_start' => $this->st['last_start'],
            'last_ok' => time(),
            'last_error' => '',
            'last_snapshot' => $snap,
            'last_stats' => [
                'files' => $stats['files'],
                'downloaded' => $stats['downloaded'],
                'bytes_downloaded' => $stats['bytes_downloaded'],
                'bytes_total' => $stats['bytes_total'],
                'databases' => count($stats['databases']),
                'warnings' => count($stats['warnings']),
            ],
            'retry_after' => 0,
            'fails' => 0,
        ];
        $this->saveState();
        $this->notify(['type' => 'ok', 'snapshot' => $snap, 'stats' => $stats, 'duration' => $dur]);
    }
}
