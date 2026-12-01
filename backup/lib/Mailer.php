<?php
declare(strict_types=1);

/** E-Mail-Versand über PHP mail() oder SMTP (SSL/STARTTLS, AUTH LOGIN/PLAIN). */
final class Mailer
{
    private array $m;

    public function __construct(array $mailCfg)
    {
        $this->m = $mailCfg + Config::mailDefaults();
    }

    public static function validAddress(string $a): bool
    {
        return $a !== '' && strlen($a) <= 254 && filter_var($a, FILTER_VALIDATE_EMAIL) !== false
            && strpbrk($a, "\r\n,;<>\"") === false;
    }

    private static function encodeHeader(string $s): string
    {
        $s = str_replace(["\r", "\n"], ' ', $s);
        if (preg_match('/^[\x20-\x7E]*$/', $s)) {
            return $s;
        }
        return '=?UTF-8?B?' . base64_encode($s) . '?=';
    }

    private function fromAddress(): string
    {
        $from = trim((string)$this->m['from']);
        if (!self::validAddress($from)) {
            throw new RuntimeException('Absender-Adresse fehlt oder ist ungültig (Einstellungen → E-Mail-Versand)');
        }
        return $from;
    }

    /** Baut die komplette Nachricht. Rückgabe: [headers(array), body(string)] */
    private function build(string $to, string $subject, string $text, string $html): array
    {
        $from = $this->fromAddress();
        $name = trim((string)$this->m['from_name']);
        $boundary = 'rp24-' . bin2hex(random_bytes(12));
        $domain = substr(strrchr($from, '@'), 1);
        $headers = [
            'Date' => date('r'),
            'From' => ($name !== '' ? self::encodeHeader($name) . ' ' : '') . '<' . $from . '>',
            'To' => '<' . $to . '>',
            'Subject' => self::encodeHeader($subject),
            'Message-ID' => '<' . bin2hex(random_bytes(16)) . '@' . $domain . '>',
            'MIME-Version' => '1.0',
            'Content-Type' => 'multipart/alternative; boundary="' . $boundary . '"',
            'X-Mailer' => 'RP24-Webspace-Backup',
            'Auto-Submitted' => 'auto-generated',
        ];
        $nl = "\r\n";
        $norm = function (string $s) use ($nl): string {
            return str_replace("\n", $nl, str_replace(["\r\n", "\r"], "\n", $s));
        };
        $body = '--' . $boundary . $nl
            . 'Content-Type: text/plain; charset=UTF-8' . $nl
            . 'Content-Transfer-Encoding: quoted-printable' . $nl . $nl
            . $norm(quoted_printable_encode($norm($text))) . $nl
            . '--' . $boundary . $nl
            . 'Content-Type: text/html; charset=UTF-8' . $nl
            . 'Content-Transfer-Encoding: quoted-printable' . $nl . $nl
            . $norm(quoted_printable_encode($norm($html))) . $nl
            . '--' . $boundary . '--' . $nl;
        return [$headers, $body];
    }

    public function send(string $to, string $subject, string $text, string $html): void
    {
        if (!self::validAddress($to)) {
            throw new RuntimeException('Ungültige Empfänger-Adresse: ' . $to);
        }
        [$headers, $body] = $this->build($to, $subject, $text, $html);
        if ($this->m['transport'] === 'smtp') {
            $this->sendSmtp($to, $headers, $body);
        } else {
            $this->sendMail($to, $headers, $body);
        }
    }

    private function sendMail(string $to, array $headers, string $body): void
    {
        if (!function_exists('mail')) {
            throw new RuntimeException('PHP-Funktion mail() ist auf diesem Server abgeschaltet – bitte SMTP verwenden');
        }
        $subject = $headers['Subject'];
        unset($headers['To'], $headers['Subject']);
        $h = '';
        foreach ($headers as $k => $v) {
            $h .= $k . ': ' . $v . "\r\n";
        }
        $from = $this->fromAddress();
        $ok = @mail($to, $subject, $body, rtrim($h, "\r\n"), '-f' . $from);
        if (!$ok) {
            $ok = @mail($to, $subject, $body, rtrim($h, "\r\n"));
        }
        if (!$ok) {
            throw new RuntimeException('mail() hat den Versand abgelehnt – bitte SMTP verwenden');
        }
    }

    /* ---------- SMTP ---------- */

    private $sock = null;

    private function sendSmtp(string $to, array $headers, string $body): void
    {
        $host = trim((string)$this->m['smtp_host']);
        $port = (int)$this->m['smtp_port'];
        $secure = (string)$this->m['smtp_secure'];
        if ($host === '' || $port <= 0) {
            throw new RuntimeException('SMTP-Server oder Port fehlt');
        }
        $ctx = stream_context_create(['ssl' => [
            'verify_peer' => (bool)$this->m['smtp_verify'],
            'verify_peer_name' => (bool)$this->m['smtp_verify'],
            'allow_self_signed' => !$this->m['smtp_verify'],
            'peer_name' => $host,
        ]]);
        $remote = ($secure === 'ssl' ? 'ssl://' : 'tcp://') . $host . ':' . $port;
        $errno = 0;
        $errstr = '';
        $this->sock = @stream_socket_client($remote, $errno, $errstr, 20, STREAM_CLIENT_CONNECT, $ctx);
        if (!$this->sock) {
            if (trim($errstr) === '') {
                $errstr = $secure === 'ssl'
                    ? 'SSL-Verbindung fehlgeschlagen – Zertifikat ungültig oder falscher Port'
                    : 'Server nicht erreichbar';
            }
            throw new RuntimeException("SMTP-Verbindung zu $host:$port fehlgeschlagen: $errstr");
        }
        stream_set_timeout($this->sock, 20);
        try {
            $this->expect([220]);
            $ehlo = $this->ehloName();
            $caps = $this->cmd('EHLO ' . $ehlo, [250]);
            if ($secure === 'tls') {
                if (stripos($caps, 'STARTTLS') === false) {
                    throw new RuntimeException('Der SMTP-Server bietet kein STARTTLS an');
                }
                $this->cmd('STARTTLS', [220]);
                $method = STREAM_CRYPTO_METHOD_TLS_CLIENT;
                if (defined('STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT')) {
                    $method |= STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT;
                }
                if (defined('STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT')) {
                    $method |= STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT;
                }
                if (@stream_socket_enable_crypto($this->sock, true, $method) !== true) {
                    throw new RuntimeException('Verschlüsselung (STARTTLS) fehlgeschlagen – Zertifikat ungültig?');
                }
                $caps = $this->cmd('EHLO ' . $ehlo, [250]);
            }
            $user = (string)$this->m['smtp_user'];
            if ($user !== '') {
                $pass = (string)$this->m['smtp_pass'];
                if (preg_match('/AUTH[ =][^\r\n]*\bLOGIN\b/i', $caps)) {
                    $this->cmd('AUTH LOGIN', [334]);
                    $this->cmd(base64_encode($user), [334], true);
                    $this->cmd(base64_encode($pass), [235], true, 'SMTP-Anmeldung fehlgeschlagen – Benutzer oder Passwort falsch');
                } else {
                    $this->cmd('AUTH PLAIN ' . base64_encode("\0" . $user . "\0" . $pass), [235], true, 'SMTP-Anmeldung fehlgeschlagen – Benutzer oder Passwort falsch');
                }
            }
            $this->cmd('MAIL FROM:<' . $this->fromAddress() . '>', [250]);
            $this->cmd('RCPT TO:<' . $to . '>', [250, 251]);
            $this->cmd('DATA', [354]);
            $data = '';
            foreach ($headers as $k => $v) {
                $data .= $k . ': ' . $v . "\r\n";
            }
            $data .= "\r\n" . $body;
            // Punkt am Zeilenanfang verdoppeln
            $data = preg_replace('/^\./m', '..', $data);
            $this->write($data . "\r\n.\r\n");
            $this->expect([250]);
            try {
                $this->cmd('QUIT', [221]);
            } catch (Throwable $e) {
                // egal, Mail ist angenommen
            }
        } finally {
            if ($this->sock) {
                fclose($this->sock);
                $this->sock = null;
            }
        }
    }

    private function ehloName(): string
    {
        $h = (string)($_SERVER['SERVER_NAME'] ?? '');
        if ($h === '' || !preg_match('/^[A-Za-z0-9.-]+$/', $h)) {
            $h = (string)(gethostname() ?: 'localhost');
        }
        return preg_match('/^[A-Za-z0-9.-]+$/', $h) ? $h : 'localhost';
    }

    private function write(string $s): void
    {
        $len = strlen($s);
        $done = 0;
        while ($done < $len) {
            $w = @fwrite($this->sock, substr($s, $done, 65536));
            if ($w === false || $w === 0) {
                throw new RuntimeException('SMTP-Verbindung unterbrochen');
            }
            $done += $w;
        }
    }

    private function read(): array
    {
        $all = '';
        $code = 0;
        while (true) {
            $line = fgets($this->sock, 4096);
            if ($line === false) {
                $meta = stream_get_meta_data($this->sock);
                throw new RuntimeException(!empty($meta['timed_out']) ? 'SMTP-Server antwortet nicht' : 'SMTP-Verbindung unterbrochen');
            }
            $all .= $line;
            $code = (int)substr($line, 0, 3);
            if (strlen($line) < 4 || $line[3] !== '-') {
                break;
            }
        }
        return [$code, $all];
    }

    private function expect(array $codes, string $failMsg = ''): string
    {
        try {
            [$code, $text] = $this->read();
        } catch (RuntimeException $e) {
            throw new RuntimeException($failMsg !== '' ? $failMsg . ' (' . $e->getMessage() . ')' : $e->getMessage());
        }
        if (!in_array($code, $codes, true)) {
            throw new RuntimeException($failMsg !== '' ? $failMsg : 'SMTP-Fehler: ' . trim($text));
        }
        return $text;
    }

    private function cmd(string $c, array $codes, bool $secret = false, string $failMsg = ''): string
    {
        $this->write($c . "\r\n");
        return $this->expect($codes, $failMsg);
    }
}
