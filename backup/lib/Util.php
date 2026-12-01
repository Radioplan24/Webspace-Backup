<?php
declare(strict_types=1);

final class Util
{
    public static function mkdir(string $dir): void
    {
        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
            throw new RuntimeException('Ordner kann nicht angelegt werden: ' . $dir);
        }
    }

    public static function writeAtomic(string $file, string $data): void
    {
        $tmp = $file . '.tmp' . getmypid();
        if (file_put_contents($tmp, $data, LOCK_EX) === false) {
            throw new RuntimeException('Datei kann nicht geschrieben werden: ' . $file);
        }
        if (!@rename($tmp, $file)) {
            @unlink($tmp);
            throw new RuntimeException('Datei kann nicht ersetzt werden: ' . $file);
        }
    }

    public static function readJson(string $file): ?array
    {
        if (!is_file($file)) {
            return null;
        }
        $d = json_decode((string)file_get_contents($file), true);
        return is_array($d) ? $d : null;
    }

    public static function json($data): string
    {
        return json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    public static function bytes(float $b): string
    {
        $u = ['B', 'KB', 'MB', 'GB', 'TB'];
        $i = 0;
        while ($b >= 1024 && $i < count($u) - 1) {
            $b /= 1024;
            $i++;
        }
        return ($i === 0 ? (string)(int)$b : number_format($b, 1, ',', '.')) . ' ' . $u[$i];
    }

    public static function protectDir(string $dir): void
    {
        self::mkdir($dir);
        $ht = $dir . '/.htaccess';
        if (!is_file($ht)) {
            @file_put_contents($ht, "<IfModule mod_authz_core.c>\n    Require all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n    Order allow,deny\n    Deny from all\n</IfModule>\n");
        }
        if (!is_file($dir . '/index.html')) {
            @file_put_contents($dir . '/index.html', '');
        }
    }

    /** Löscht rekursiv; bricht ab, wenn $deadline erreicht. true = fertig. */
    public static function rmTree(string $path, float $deadline): bool
    {
        if (is_link($path) || is_file($path)) {
            @unlink($path);
            return true;
        }
        if (!is_dir($path)) {
            return true;
        }
        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        $n = 0;
        foreach ($it as $f) {
            /** @var SplFileInfo $f */
            $p = $f->getPathname();
            if ($f->isDir() && !$f->isLink()) {
                @rmdir($p);
            } else {
                @unlink($p);
            }
            if (++$n % 200 === 0 && microtime(true) >= $deadline) {
                return false;
            }
        }
        @rmdir($path);
        return !is_dir($path);
    }

    public static function h(?string $s): string
    {
        return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
    }
}
