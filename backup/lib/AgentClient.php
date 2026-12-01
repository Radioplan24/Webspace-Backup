<?php
declare(strict_types=1);

final class AgentClient
{
    private string $url;
    private string $token;
    private bool $verifySsl;
    private int $timeout;

    public function __construct(array $job, int $timeout)
    {
        $this->url = (string)$job['agent_url'];
        $this->token = (string)$job['token'];
        $this->verifySsl = (bool)($job['verify_ssl'] ?? true);
        $this->timeout = $timeout;
    }

    /**
     * POST an den Agent.
     * $sink: null = Antwort als String, resource = Antwort in Datei-Handle schreiben.
     * Rückgabe: ['body' => ?string, 'headers' => array]
     */
    public function post(array $fields, $sink = null): array
    {
        $fields['token'] = $this->token;
        $headers = [];
        $ch = curl_init($this->url);
        $opts = [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => http_build_query($fields, '', '&'),
            CURLOPT_CONNECTTIMEOUT => 20,
            CURLOPT_TIMEOUT        => $this->timeout,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_ENCODING       => '',
            CURLOPT_SSL_VERIFYPEER => $this->verifySsl,
            CURLOPT_SSL_VERIFYHOST => $this->verifySsl ? 2 : 0,
            CURLOPT_USERAGENT      => 'RP24-Webspace-Backup/1.0',
            CURLOPT_HTTPHEADER     => ['Expect:'],
            CURLOPT_HEADERFUNCTION => function ($ch, string $line) use (&$headers): int {
                $p = strpos($line, ':');
                if ($p !== false) {
                    $headers[strtolower(trim(substr($line, 0, $p)))] = trim(substr($line, $p + 1));
                }
                return strlen($line);
            },
        ];
        $errBody = '';
        if ($sink !== null) {
            $opts[CURLOPT_WRITEFUNCTION] = function ($ch, string $data) use ($sink, &$errBody): int {
                $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
                if ($code !== 200) {
                    if (strlen($errBody) < 65536) {
                        $errBody .= $data;
                    }
                    return strlen($data);
                }
                $w = fwrite($sink, $data);
                return $w === false ? 0 : $w;
            };
        } else {
            $opts[CURLOPT_RETURNTRANSFER] = true;
        }
        curl_setopt_array($ch, $opts);
        $body = curl_exec($ch);
        $errno = curl_errno($ch);
        $error = curl_error($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        if (PHP_VERSION_ID < 80000) {
            curl_close($ch); // ab PHP 8 automatisch, ab 8.5 veraltet
        }

        if ($errno !== 0) {
            throw new RuntimeException('Verbindung zum Agent fehlgeschlagen: ' . $error);
        }
        if ($code !== 200) {
            $raw = $sink !== null ? $errBody : (string)$body;
            $msg = '';
            $j = json_decode($raw, true);
            if (is_array($j) && isset($j['error'])) {
                $msg = (string)$j['error'];
            } elseif ($code >= 300 && $code < 400) {
                $msg = 'Weiterleitung auf ' . ($headers['location'] ?? '?') . ' – bitte die exakte Agent-URL (meist https://) eintragen';
            } else {
                $msg = trim(substr(strip_tags($raw), 0, 300));
            }
            throw new RuntimeException("Agent antwortet mit HTTP $code" . ($msg !== '' ? ": $msg" : ''));
        }
        return ['body' => $sink !== null ? null : (string)$body, 'headers' => $headers];
    }

    public function json(array $fields): array
    {
        $r = $this->post($fields);
        $j = json_decode((string)$r['body'], true);
        if (!is_array($j) || empty($j['ok'])) {
            throw new RuntimeException('Ungültige Antwort vom Agent' . (is_array($j) && isset($j['error']) ? ': ' . $j['error'] : ''));
        }
        return $j;
    }
}
