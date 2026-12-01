<?php
declare(strict_types=1);

/** Benachrichtigungen per E-Mail: einzelne Backups und tägliche Übersicht. */
final class Notifier
{
    /* ---------- Protokoll des Mail-Versands ---------- */

    public static function log(array $cfg, string $msg): void
    {
        try {
            $f = Config::storageRoot($cfg) . '/mail-log.txt';
            if (is_file($f) && filesize($f) > 262144) {
                @rename($f, $f . '.1');
            }
            @file_put_contents($f, date('Y-m-d H:i:s') . '  ' . $msg . "\n", FILE_APPEND | LOCK_EX);
        } catch (Throwable $e) {
        }
    }

    public static function logTail(array $cfg, int $n = 15): array
    {
        $f = Config::storageRoot($cfg) . '/mail-log.txt';
        return is_file($f) ? array_reverse(array_slice(file($f, FILE_IGNORE_NEW_LINES) ?: [], -$n)) : [];
    }

    /* ---------- Empfänger ---------- */

    /** @return array<string,array> Benutzername => Datensatz */
    private static function recipients(array $cfg, string $job, bool $isError): array
    {
        $out = [];
        foreach ($cfg['users'] as $name => $u) {
            if (!$u['active'] || !Mailer::validAddress((string)$u['email'])) {
                continue;
            }
            $mode = (string)$u['notify'];
            if ($u['role'] === 'admin') {
                $want = $mode === 'each' || ($isError && in_array($mode, ['errors', 'daily'], true));
            } else {
                $want = in_array($job, (array)$u['jobs'], true)
                    && ($mode === 'each' || ($isError && $mode === 'errors'));
            }
            if ($want) {
                $out[(string)$name] = $u;
            }
        }
        return $out;
    }

    /**
     * Ereignis eines Backups melden.
     * $ev: type ok|error, snapshot, stats, duration, error
     * Rückgabe: Liste von Fehlermeldungen (leer = alles gut)
     */
    public static function backupEvent(array $cfg, string $job, array $ev): array
    {
        $isError = ($ev['type'] ?? '') === 'error';
        $rcpt = self::recipients($cfg, $job, $isError);
        if (!$rcpt) {
            return [];
        }
        $title = (string)$cfg['jobs'][$job]['title'];
        $mailer = new Mailer($cfg['mail']);
        $errors = [];
        foreach ($rcpt as $name => $u) {
            [$subject, $text, $html] = self::eventMail($cfg, $job, $title, $ev, $u, $name);
            try {
                $mailer->send((string)$u['email'], $subject, $text, $html);
                self::log($cfg, "Gesendet an {$u['email']}: $subject");
            } catch (Throwable $e) {
                $errors[] = $u['email'] . ': ' . $e->getMessage();
                self::log($cfg, "FEHLER an {$u['email']}: " . $e->getMessage());
            }
        }
        return $errors;
    }

    private static function eventMail(array $cfg, string $job, string $title, array $ev, array $u, string $uname): array
    {
        $isError = ($ev['type'] ?? '') === 'error';
        $st = (array)($ev['stats'] ?? []);
        $date = date('d.m.Y H:i');
        $greet = 'Hallo ' . ($u['name'] !== '' ? $u['name'] : $uname) . ',';
        $link = self::link($cfg, ['p' => 'job', 'job' => $job]);

        if ($isError) {
            $subject = "Backup fehlgeschlagen: $title";
            $intro = "das Backup „{$title}“ konnte nicht erstellt werden.";
            $rows = [
                ['Zeitpunkt', $date],
                ['Fehler', (string)($ev['error'] ?? 'unbekannt')],
                ['Nächster Versuch', 'automatisch in etwa einer Stunde'],
            ];
        } else {
            $warn = count((array)($st['warnings'] ?? []));
            $subject = "Backup erstellt: $title" . ($warn ? " ($warn Hinweise)" : '');
            $intro = "das Backup „{$title}“ wurde erfolgreich erstellt.";
            $dbs = [];
            foreach ((array)($st['databases'] ?? []) as $db => $size) {
                $dbs[] = $db . ' (' . Util::bytes((float)$size) . ')';
            }
            $rows = [
                ['Zeitpunkt', $date],
                ['Dauer', gmdate('H:i:s', max(0, (int)($ev['duration'] ?? 0)))],
                ['Dateien', number_format((int)($st['files'] ?? 0), 0, ',', '.') . ' (' . Util::bytes((float)($st['bytes_total'] ?? 0)) . ')'],
                ['Neu übertragen', number_format((int)($st['downloaded'] ?? 0), 0, ',', '.') . ' Dateien (' . Util::bytes((float)($st['bytes_downloaded'] ?? 0)) . ')'],
                ['Datenbanken', $dbs ? implode(', ', $dbs) : '–'],
                ['Hinweise', $warn ? (string)$warn : 'keine'],
            ];
        }

        $text = $greet . "\n\n" . $intro . "\n\n";
        foreach ($rows as $r) {
            $label = $r[0] . ':';
            $text .= $label . str_repeat(' ', max(1, 18 - (int)preg_match_all('/./u', $label))) . $r[1] . "\n";
        }
        if ($link !== '') {
            $text .= "\nZum Backup: $link\n";
        }
        $text .= "\n-- \nWebspace-Backup · © " . date('Y') . " RadioPlan24 – https://radioplan24.com\nDiese E-Mail wurde automatisch erstellt. Benachrichtigungen kannst du unter „Mein Konto“ einstellen.\n";

        $table = '';
        foreach ($rows as $i => $r) {
            $bg = $i % 2 ? '#ffffff' : '#f1f4f9';
            $table .= '<tr><td style="padding:9px 14px;background:' . $bg . ';color:#5d6779;width:160px;vertical-align:top">' . self::e($r[0])
                . '</td><td style="padding:9px 14px;background:' . $bg . ';color:#1a2232">' . nl2br(self::e($r[1])) . '</td></tr>';
        }
        $badge = $isError
            ? '<span style="display:inline-block;padding:3px 12px;border-radius:99px;background:#f3dedc;color:#a83832;font-weight:bold;font-size:13px">Fehler</span>'
            : '<span style="display:inline-block;padding:3px 12px;border-radius:99px;background:#dcece1;color:#2e7a46;font-weight:bold;font-size:13px">Erfolgreich</span>';
        $body = '<p style="margin:0 0 6px">' . self::e($greet) . '</p><p style="margin:0 0 18px">' . self::e($intro) . '</p>'
            . '<div style="margin:0 0 14px">' . $badge . '</div>'
            . '<table cellpadding="0" cellspacing="0" style="width:100%;border-collapse:collapse;font-size:14px;border:1px solid #dbe2ec">' . $table . '</table>'
            . ($link !== '' ? self::button($link, 'Backup ansehen') : '');
        return [$subject, $text, self::wrap($subject, $body)];
    }

    /* ---------- Tägliche Übersicht ---------- */

    public static function maybeDigest(array $cfg, bool $force = false, ?string $onlyUser = null): array
    {
        $stateFile = Config::storageRoot($cfg) . '/.notify.json';
        $state = Util::readJson($stateFile) ?? [];
        $today = date('Y-m-d');
        if (!$force && (((int)date('G')) < (int)$cfg['mail']['digest_hour'] || ($state['digest_date'] ?? '') === $today)) {
            return [];
        }
        $rcpt = [];
        foreach ($cfg['users'] as $name => $u) {
            if ($onlyUser !== null && $name !== $onlyUser) {
                continue;
            }
            if ($u['active'] && $u['role'] === 'admin' && ($force || $u['notify'] === 'daily') && Mailer::validAddress((string)$u['email'])) {
                $rcpt[(string)$name] = $u;
            }
        }
        if (!$force) {
            $state['digest_date'] = $today;
            @file_put_contents($stateFile, json_encode($state));
        }
        if (!$rcpt) {
            return [];
        }
        [$subject, $text, $html] = self::digestMail($cfg);
        $mailer = new Mailer($cfg['mail']);
        $errors = [];
        foreach ($rcpt as $name => $u) {
            try {
                $mailer->send((string)$u['email'], $subject, $text, $html);
                self::log($cfg, "Übersicht gesendet an {$u['email']}");
            } catch (Throwable $e) {
                $errors[] = $u['email'] . ': ' . $e->getMessage();
                self::log($cfg, "FEHLER Übersicht an {$u['email']}: " . $e->getMessage());
            }
        }
        return $errors;
    }

    private static function digestMail(array $cfg): array
    {
        $rows = [];
        $count = ['ok' => 0, 'err' => 0, 'run' => 0, 'late' => 0, 'new' => 0];
        $since = time() - 86400;
        foreach (Config::jobNames($cfg) as $name) {
            $j = $cfg['jobs'][$name];
            try {
                $e = new Engine($cfg, $name);
            } catch (Throwable $ex) {
                $rows[] = [$j['title'], 'err', 'Fehler', $ex->getMessage(), '–', '–', '–'];
                $count['err']++;
                continue;
            }
            $s = $e->state();
            $snaps = $e->snapshots();
            $recent = 0;
            foreach ($snaps as $sn) {
                $ts = DateTime::createFromFormat('Y-m-d_His', $sn);
                if ($ts && $ts->getTimestamp() >= $since) {
                    $recent++;
                }
            }
            $count['new'] += $recent;
            $interval = (float)$j['interval_hours'] * 3600;
            $late = trim((string)$j['agent_url']) !== '' && $s['status'] !== 'running'
                && ((int)$s['last_ok'] === 0 || time() - (int)$s['last_ok'] > $interval * 1.5 + 3600);
            if ($s['status'] === 'running') {
                $kind = ['run', 'Läuft'];
                $count['run']++;
            } elseif ($s['last_error'] !== '') {
                $kind = ['err', 'Fehler'];
                $count['err']++;
            } elseif ($late) {
                $kind = ['late', 'Überfällig'];
                $count['late']++;
            } else {
                $kind = ['ok', 'OK'];
                $count['ok']++;
            }
            $ls = (array)($s['last_stats'] ?? []);
            $rows[] = [
                $j['title'],
                $kind[0],
                $kind[1],
                $s['last_error'] !== '' ? $s['last_error'] : '',
                $s['last_ok'] ? date('d.m.Y H:i', (int)$s['last_ok']) : 'noch nie',
                count($snaps) . ' (' . $recent . ' neu)',
                $ls ? Util::bytes((float)($ls['bytes_total'] ?? 0)) . ', neu ' . Util::bytes((float)($ls['bytes_downloaded'] ?? 0)) : '–',
            ];
        }
        $date = date('d.m.Y');
        $problems = $count['err'] + $count['late'];
        $subject = "Backup-Übersicht $date: " . count($rows) . ' Jobs' . ($problems ? ", $problems mit Problemen" : ', alles OK');

        $text = "Backup-Übersicht vom $date\n\n"
            . "Jobs: " . count($rows) . " | OK: {$count['ok']} | Fehler: {$count['err']} | Überfällig: {$count['late']} | Laufend: {$count['run']}\n"
            . "Neue Backups in den letzten 24 Stunden: {$count['new']}\n\n";
        foreach ($rows as $r) {
            $text .= "- {$r[0]}: {$r[2]} | letztes Backup {$r[4]} | Snapshots {$r[5]} | {$r[6]}" . ($r[3] !== '' ? "\n    Fehler: {$r[3]}" : '') . "\n";
        }
        $link = self::link($cfg, []);
        if ($link !== '') {
            $text .= "\nAdmin-Menü: $link\n";
        }
        $text .= "\n-- \nWebspace-Backup · © " . date('Y') . " RadioPlan24 – https://radioplan24.com\n";

        $colors = ['ok' => ['#dcece1', '#2e7a46'], 'err' => ['#f3dedc', '#a83832'], 'late' => ['#f1e6d4', '#9a6420'], 'run' => ['#d9e3f3', '#2f5aa8']];
        $tiles = '';
        foreach ([['Jobs', count($rows), '#1f3358'], ['OK', $count['ok'], '#2e7a46'], ['Fehler', $count['err'], '#a83832'], ['Überfällig', $count['late'], '#9a6420'], ['Neu (24 h)', $count['new'], '#2f5aa8']] as $t) {
            $tiles .= '<td style="padding:4px"><div style="background:#f1f4f9;border-left:3px solid ' . $t[2] . ';padding:10px 12px;border-radius:6px">'
                . '<div style="font-size:12px;color:#5d6779">' . self::e($t[0]) . '</div><div style="font-size:20px;font-weight:bold;color:' . $t[2] . '">' . (int)$t[1] . '</div></div></td>';
        }
        $tr = '';
        foreach ($rows as $i => $r) {
            $c = $colors[$r[1]];
            $bg = $i % 2 ? '#ffffff' : '#f7f9fc';
            $tr .= '<tr style="background:' . $bg . '">'
                . '<td style="padding:9px 10px;border-bottom:1px solid #e3e8f0"><b>' . self::e($r[0]) . '</b>' . ($r[3] !== '' ? '<div style="color:#a83832;font-size:12px;margin-top:3px">' . self::e($r[3]) . '</div>' : '') . '</td>'
                . '<td style="padding:9px 10px;border-bottom:1px solid #e3e8f0"><span style="display:inline-block;padding:2px 10px;border-radius:99px;background:' . $c[0] . ';color:' . $c[1] . ';font-weight:bold;font-size:12px">' . self::e($r[2]) . '</span></td>'
                . '<td style="padding:9px 10px;border-bottom:1px solid #e3e8f0">' . self::e($r[4]) . '</td>'
                . '<td style="padding:9px 10px;border-bottom:1px solid #e3e8f0">' . self::e($r[5]) . '</td>'
                . '<td style="padding:9px 10px;border-bottom:1px solid #e3e8f0">' . self::e($r[6]) . '</td></tr>';
        }
        if ($tr === '') {
            $tr = '<tr><td colspan="5" style="padding:12px;color:#5d6779">Noch keine Jobs angelegt.</td></tr>';
        }
        $th = 'style="padding:9px 10px;text-align:left;background:#e6ecf4;color:#1f3358;font-size:12px"';
        $body = '<table cellpadding="0" cellspacing="0" style="width:100%;margin:0 0 18px"><tr>' . $tiles . '</tr></table>'
            . '<table cellpadding="0" cellspacing="0" style="width:100%;border-collapse:collapse;font-size:13.5px;border:1px solid #dbe2ec">'
            . "<tr><th $th>Job</th><th $th>Status</th><th $th>Letztes Backup</th><th $th>Snapshots</th><th $th>Größe</th></tr>" . $tr . '</table>'
            . ($link !== '' ? self::button($link, 'Zum Admin-Menü') : '');
        return [$subject, $text, self::wrap("Backup-Übersicht vom $date", $body)];
    }

    /* ---------- Test-Mail ---------- */

    public static function test(array $cfg, string $to): void
    {
        $subject = 'Test-E-Mail vom Webspace-Backup';
        $text = "Der E-Mail-Versand funktioniert.\n\nVersandart: " . ($cfg['mail']['transport'] === 'smtp' ? 'SMTP ' . $cfg['mail']['smtp_host'] : 'PHP mail()') . "\n";
        $html = self::wrap($subject, '<p style="margin:0 0 10px">Der E-Mail-Versand funktioniert.</p><p style="margin:0;color:#5d6779">Versandart: '
            . self::e($cfg['mail']['transport'] === 'smtp' ? 'SMTP ' . $cfg['mail']['smtp_host'] : 'PHP mail()') . '</p>');
        (new Mailer($cfg['mail']))->send($to, $subject, $text, $html);
        self::log($cfg, "Test-E-Mail gesendet an $to");
    }

    /* ---------- Hilfen ---------- */

    private static function link(array $cfg, array $q): string
    {
        $base = trim((string)$cfg['mail']['base_url']);
        if ($base === '' || !preg_match('#^https?://#i', $base)) {
            return '';
        }
        return $base . ($q ? (strpos($base, '?') === false ? '?' : '&') . http_build_query($q) : '');
    }

    private static function e(string $s): string
    {
        return htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
    }

    private static function button(string $url, string $label): string
    {
        return '<p style="margin:22px 0 0"><a href="' . self::e($url) . '" style="display:inline-block;background:#2f5aa8;color:#ffffff;text-decoration:none;padding:10px 20px;border-radius:7px;font-weight:bold">' . self::e($label) . '</a></p>';
    }

    private static function wrap(string $title, string $inner): string
    {
        return '<!DOCTYPE html><html lang="de"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width"><title>' . self::e($title) . '</title></head>'
            . '<body style="margin:0;padding:0;background:#dfe5ee;font-family:Arial,Helvetica,sans-serif;color:#1a2232;font-size:15px;line-height:1.5">'
            . '<table cellpadding="0" cellspacing="0" style="width:100%;background:#dfe5ee"><tr><td style="padding:24px 12px">'
            . '<table cellpadding="0" cellspacing="0" style="width:100%;max-width:680px;margin:0 auto;background:#f5f7fa;border-radius:10px;overflow:hidden;border-top:5px solid #b8423c">'
            . '<tr><td style="background:#1f3358;padding:18px 26px;color:#ffffff;font-size:18px;font-weight:bold">Webspace-Backup</td></tr>'
            . '<tr><td style="padding:24px 26px"><h1 style="margin:0 0 16px;font-size:20px;color:#1f3358">' . self::e($title) . '</h1>' . $inner . '</td></tr>'
            . '<tr><td style="padding:14px 26px;background:#e9eef5;color:#5d6779;font-size:12px">Automatisch erstellt vom Webspace-Backup. Benachrichtigungen lassen sich unter „Mein Konto“ einstellen.'
            . '<br>&copy; ' . date('Y') . ' <a href="https://radioplan24.com" style="color:#2f5aa8;text-decoration:none;font-weight:bold">RadioPlan24</a></td></tr>'
            . '</table></td></tr></table></body></html>';
    }
}
