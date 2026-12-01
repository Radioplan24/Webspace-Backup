<?php
declare(strict_types=1);

/** Schreibt ein tar.gz direkt in die Ausgabe (GNU-Format, lange Namen, große Dateien). */
final class TarStream
{
    private $out;
    private $ctx;

    public function __construct($out)
    {
        $this->out = $out;
        $this->ctx = deflate_init(ZLIB_ENCODING_GZIP, ['level' => 6]);
    }

    private function emit(string $s): void
    {
        $d = deflate_add($this->ctx, $s, ZLIB_NO_FLUSH);
        if ($d !== '') {
            fwrite($this->out, $d);
        }
    }

    private static function octal(int $v, int $len): string
    {
        return str_pad(decoct($v), $len - 1, '0', STR_PAD_LEFT) . "\0";
    }

    private static function sizeField(int $size): string
    {
        if ($size < 8589934592) {
            return self::octal($size, 12);
        }
        $bin = '';
        for ($i = 0; $i < 11; $i++) {
            $bin = chr($size & 0xFF) . $bin;
            $size >>= 8;
        }
        return "\x80" . $bin;
    }

    private function header(string $name, int $size, int $mtime, string $type, int $mode): void
    {
        if (strlen($name) > 100) {
            $this->header('././@LongLink', strlen($name) + 1, 0, 'L', 0644);
            $this->emit(self::pad($name . "\0"));
            $name = substr($name, 0, 100);
        }
        $h = str_pad($name, 100, "\0")
            . self::octal($mode & 07777, 8)
            . self::octal(0, 8)
            . self::octal(0, 8)
            . self::sizeField($size)
            . self::octal(max(0, $mtime), 12)
            . '        '
            . $type
            . str_repeat("\0", 100)
            . "ustar  \0"
            . str_pad('root', 32, "\0")
            . str_pad('root', 32, "\0")
            . str_repeat("\0", 8)
            . str_repeat("\0", 8)
            . str_repeat("\0", 155)
            . str_repeat("\0", 12);
        $sum = 0;
        for ($i = 0; $i < 512; $i++) {
            $sum += ord($h[$i]);
        }
        $h = substr($h, 0, 148) . str_pad(decoct($sum), 6, '0', STR_PAD_LEFT) . "\0 " . substr($h, 156);
        $this->emit($h);
    }

    private static function pad(string $data): string
    {
        $r = strlen($data) % 512;
        return $r === 0 ? $data : $data . str_repeat("\0", 512 - $r);
    }

    public function addDir(string $name, int $mtime): void
    {
        $this->header(rtrim($name, '/') . '/', 0, $mtime, '5', 0755);
    }

    public function addFile(string $name, string $path): void
    {
        $fh = @fopen($path, 'rb');
        if ($fh === false) {
            return;
        }
        $st = fstat($fh);
        $size = (int)$st['size'];
        $this->header($name, $size, (int)$st['mtime'], '0', 0644);
        $left = $size;
        while ($left > 0) {
            $buf = fread($fh, (int)min(1048576, $left));
            if ($buf === false || $buf === '') {
                break;
            }
            $this->emit($buf);
            $left -= strlen($buf);
        }
        fclose($fh);
        if ($left > 0) { // Datei wurde während des Lesens kürzer: auffüllen, damit das Archiv gültig bleibt
            while ($left > 0) {
                $n = (int)min(1048576, $left);
                $this->emit(str_repeat("\0", $n));
                $left -= $n;
            }
        }
        $r = $size % 512;
        if ($r !== 0) {
            $this->emit(str_repeat("\0", 512 - $r));
        }
    }

    public function addTree(string $prefix, string $dir): void
    {
        $this->addDir($prefix, (int)filemtime($dir));
        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::SELF_FIRST
        );
        $base = strlen($dir) + 1;
        foreach ($it as $f) {
            /** @var SplFileInfo $f */
            $rel = str_replace('\\', '/', substr($f->getPathname(), $base));
            $name = $prefix . '/' . $rel;
            if ($f->isLink()) {
                continue;
            }
            if ($f->isDir()) {
                $this->addDir($name, $f->getMTime());
            } elseif ($f->isFile()) {
                $this->addFile($name, $f->getPathname());
            }
        }
    }

    public function finish(): void
    {
        $this->emit(str_repeat("\0", 1024));
        fwrite($this->out, deflate_add($this->ctx, '', ZLIB_FINISH));
        fflush($this->out);
    }
}
