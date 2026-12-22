<?php
/** Bounded-memory gzip/tar export. Authorization and completion metadata belong to the caller. */
declare(strict_types=1);

function at_site_export_safe_name(string $name, bool $directory = false): string
{
    if ($directory) $name = rtrim($name, '/');
    if ($name === '' || strlen($name) > 4096 || $name[0] === '/' || str_contains($name, '\\')
        || preg_match('~[\x00-\x1f\x7f]~', $name) || preg_match('//u', $name) !== 1) throw new RuntimeException('Недопустимый путь файла экспорта.');
    foreach (explode('/', $name) as $part) if ($part === '' || $part === '.' || $part === '..' || str_contains($part, ':')) throw new RuntimeException('Недопустимый компонент пути экспорта.');
    return $name;
}

/** No source symlink or special file may be followed, including parent components. */
function at_site_export_source_stat(string $path): array
{
    if ($path === '' || $path[0] !== '/' || str_contains($path, '\\') || preg_match('~[\x00-\x1f\x7f]~', $path)) throw new RuntimeException('Экспорт требует внутренний абсолютный путь файла.');
    foreach (explode('/', substr($path, 1)) as $part) if ($part === '' || $part === '.' || $part === '..') throw new RuntimeException('Некорректный внутренний путь файла экспорта.');
    clearstatcache(true, $path);
    // Resolving a canonical path rejects links in any component without probing
    // ancestors outside this site's open_basedir jail (such as /var/www).
    if (@realpath($path) !== $path) throw new RuntimeException('Путь файла экспорта не является каноническим или недоступен.');
    $stat = @lstat($path);
    if (!is_array($stat) || @is_link($path) || ($stat['mode'] & 0170000) !== 0100000 || $stat['size'] < 0) throw new RuntimeException('Файл экспорта отсутствует или не является обычным файлом.');
    return $stat;
}

function at_site_export_same_source(array $before, array $after): bool
{
    foreach (['dev','ino','size','mtime','ctime'] as $key) if ($before[$key] !== $after[$key]) return false;
    return true;
}

/** @return array{path:string,bytes:int,sha256:string} */
function at_site_export_file_snapshot(string $path): array
{
    $before = at_site_export_source_stat($path);
    $hash = @hash_file('sha256', $path);
    $after = at_site_export_source_stat($path);
    if (!is_string($hash) || !at_site_export_same_source($before, $after)) throw new RuntimeException('Файл изменился во время проверки экспорта. Повторите экспорт.');
    return ['path'=>$path, 'bytes'=>(int)$before['size'], 'sha256'=>$hash];
}

/** This predicate never dereferences ignored roots (including .git links). */
function at_site_export_excluded(string $relative): bool
{
    $top = explode('/', $relative, 2)[0];
    if ($top === '.git') return true;
    if ($top === 'var') return $relative !== 'var' && $relative !== 'var/lead-files' && !str_starts_with($relative, 'var/lead-files/');
    return false;
}

/**
 * The root is fixed by the authenticated caller, never read from a request field.
 * Own-site credentials/configuration remain archive bytes, never execute here.
 * @return array{root:string,files:array,directories:array,private_lead_files:array,skipped:array}
 */
function at_site_export_inventory(string $root): array
{
    if ($root === '' || is_link($root)) throw new RuntimeException('Некорректный корень сайта для экспорта.');
    $real = realpath($root);
    if ($real === false || $real === '/' || !is_dir($real)) throw new RuntimeException('Каталог сайта для экспорта не найден.');
    $root = rtrim($real, '/');
    $files = []; $directories = []; $skipped = ['roots'=>0, 'files'=>0, 'directories'=>0, 'links'=>0];
    $walk = static function (string $directory, string $prefix) use (&$walk, &$files, &$directories, &$skipped): void {
        try { $entries = new FilesystemIterator($directory, FilesystemIterator::SKIP_DOTS); }
        catch (UnexpectedValueException $error) { throw new RuntimeException('Не удалось прочитать все каталоги сайта для экспорта.', 0, $error); }
        foreach ($entries as $entry) {
            $relative = $prefix . $entry->getFilename();
            at_site_export_safe_name($relative);
            if (at_site_export_excluded($relative)) {
                $skipped['roots']++;
                $skipped[$entry->isLink() ? 'links' : ($entry->isDir() ? 'directories' : 'files')]++;
                continue;
            }
            if ($entry->isLink()) throw new RuntimeException('В рабочем дереве сайта найдена ссылка. Экспорт остановлен.');
            if ($entry->isDir()) {
                $directories[$relative] = true;
                $walk($entry->getPathname(), $relative . '/');
            } elseif ($entry->isFile()) {
                if ($relative === 'var' || $relative === 'var/lead-files') throw new RuntimeException('Каталог приватных вложений подменён файлом.');
                $files[$relative] = at_site_export_file_snapshot($entry->getPathname());
            } else {
                throw new RuntimeException('В рабочем дереве сайта найден специальный файл. Экспорт остановлен.');
            }
        }
    };
    $walk($root, '');
    $privateExists = isset($directories['var/lead-files']);
    $privateCount = 0;
    foreach ($files as $relative=>$file) if (str_starts_with($relative, 'var/lead-files/')) $privateCount++;
    // Explicit empty directories make the zero-attachment case unambiguous in the archive.
    $directories['var'] = true; $directories['var/lead-files'] = true;
    ksort($files);
    $dirs = array_keys($directories);
    usort($dirs, static fn(string $a, string $b): int => (substr_count($a, '/') <=> substr_count($b, '/')) ?: strcmp($a, $b));
    return ['root'=>$root, 'files'=>$files, 'directories'=>$dirs,
        'private_lead_files'=>['complete'=>true, 'exists'=>$privateExists, 'count'=>$privateCount], 'skipped'=>$skipped];
}

final class AtSiteExportArchive
{
    private Closure $output;
    private mixed $gzip;
    private bool $failed = false;
    private bool $finished = false;
    private array $entries = [];
    private array $parents = [];
    private int $paxSequence = 0;
    private int $timestamp;

    public function __construct(callable $output, int $compressionLevel = 1)
    {
        if ($compressionLevel !== 0 && $compressionLevel !== 1) throw new RuntimeException('Поддерживается уровень сжатия экспорта 0 или 1.');
        if (!function_exists('deflate_init')) throw new RuntimeException('Для экспорта требуется расширение zlib.');
        $this->output = Closure::fromCallable($output);
        $this->gzip = deflate_init(ZLIB_ENCODING_GZIP, ['level'=>$compressionLevel]);
        if ($this->gzip === false) throw new RuntimeException('Не удалось начать gzip-экспорт.');
        $this->timestamp = time();
    }

    /** @return array{bytes:int,sha256:string} */
    public function addString(string $name, string $bytes): array
    {
        return $this->operation(function () use ($name, $bytes): array {
            $name = $this->claim($name, false);
            $size = strlen($bytes);
            $this->entryHeader($name, $size, '0', $this->timestamp);
            $this->compress($bytes); $this->padding($size);
            return ['bytes'=>$size, 'sha256'=>hash('sha256', $bytes)];
        });
    }

    public function addDirectory(string $name): void
    {
        $this->operation(function () use ($name): void {
            $name = $this->claim($name, true);
            $this->entryHeader($name . '/', 0, '5', $this->timestamp);
        });
    }

    /** @return array{bytes:int,sha256:string} */
    public function addFile(string $name, string $path, int $expectedSize, ?string $expectedSha256 = null): array
    {
        return $this->operation(function () use ($name, $path, $expectedSize, $expectedSha256): array {
            if ($expectedSize < 0 || ($expectedSha256 !== null && !preg_match('~^[0-9a-f]{64}$~D', $expectedSha256))) throw new RuntimeException('Некорректные ожидаемые параметры файла экспорта.');
            $before = at_site_export_source_stat($path);
            if ($before['size'] !== $expectedSize) throw new RuntimeException('Размер файла изменился до экспорта. Повторите экспорт.');
            $beforeHash = $expectedSha256 ?? @hash_file('sha256', $path);
            if (!is_string($beforeHash)) throw new RuntimeException('Не удалось проверить файл экспорта.');
            $source = @fopen($path, 'rb');
            if ($source === false) throw new RuntimeException('Не удалось открыть файл экспорта.');
            try {
                $opened = fstat($source);
                if (!is_array($opened) || !at_site_export_same_source($before, $opened) || !at_site_export_same_source($before, at_site_export_source_stat($path))) throw new RuntimeException('Файл подменён до начала экспорта.');
                $name = $this->claim($name, false);
                $this->entryHeader($name, $expectedSize, '0', max(0, (int)$before['mtime']));
                $hash = hash_init('sha256'); $bytes = 0;
                while (!feof($source)) {
                    $chunk = fread($source, 65536);
                    if ($chunk === false || ($chunk === '' && !feof($source))) throw new RuntimeException('Не удалось дочитать файл экспорта.');
                    if ($chunk === '') continue;
                    $bytes += strlen($chunk);
                    if ($bytes > $expectedSize) throw new RuntimeException('Файл вырос во время экспорта.');
                    hash_update($hash, $chunk); $this->compress($chunk);
                }
                $actualHash = hash_final($hash);
                $openedAfter = fstat($source); $pathAfter = at_site_export_source_stat($path);
                $afterHash = @hash_file('sha256', $path);
                if ($bytes !== $expectedSize || !is_array($openedAfter) || !at_site_export_same_source($before, $openedAfter)
                    || !at_site_export_same_source($before, $pathAfter) || !is_string($afterHash)
                    || !hash_equals($beforeHash, $actualHash) || !hash_equals($beforeHash, $afterHash)) throw new RuntimeException('Содержимое файла изменилось во время экспорта. Повторите экспорт.');
                $this->padding($bytes);
                return ['bytes'=>$bytes, 'sha256'=>$actualHash];
            } finally { fclose($source); }
        });
    }

    public function finish(): void
    {
        $this->operation(function (): void {
            $this->compress(str_repeat("\0", 1024));
            $this->compress('', ZLIB_FINISH);
            $this->finished = true;
        });
    }

    private function operation(callable $operation): mixed
    {
        if ($this->failed || $this->finished) throw new RuntimeException('Поток экспорта уже закрыт или прерван.');
        try { return $operation(); }
        catch (Throwable $error) { $this->failed = true; throw $error; }
    }

    private function claim(string $name, bool $directory): string
    {
        $name = at_site_export_safe_name($name, $directory);
        if (isset($this->entries[$name]) || (!$directory && isset($this->parents[$name]))) throw new RuntimeException('Повторяющийся или конфликтующий путь файла экспорта.');
        $parts = explode('/', $name); array_pop($parts); $parent = '';
        foreach ($parts as $part) {
            $parent = $parent === '' ? $part : $parent . '/' . $part;
            if (isset($this->entries[$parent]) && !$this->entries[$parent]) throw new RuntimeException('Файл используется как каталог экспорта.');
            $this->parents[$parent] = true;
        }
        $this->entries[$name] = $directory;
        return $name;
    }

    private function entryHeader(string $path, int $size, string $type, int $mtime): void
    {
        $split = $this->ustarPath($path);
        $pax = '';
        if ($split === null || preg_match('~[^\x20-\x7e]~', $path)) $pax .= $this->paxRecord('path', $path);
        if ($size > 8589934591) $pax .= $this->paxRecord('size', (string)$size);
        if ($mtime > 8589934591) $pax .= $this->paxRecord('mtime', (string)$mtime);
        if ($pax !== '') {
            $sequence = ++$this->paxSequence;
            $this->header('PaxHeaders/' . $sequence, '', strlen($pax), 'x', $this->timestamp);
            $this->compress($pax); $this->padding(strlen($pax));
            if ($split === null || preg_match('~[^\x20-\x7e]~', $path)) $split = ['entry-' . $sequence . ($type === '5' ? '/' : ''), ''];
        }
        $this->header($split[0], $split[1], $size > 8589934591 ? 0 : $size, $type, $mtime > 8589934591 ? 0 : $mtime);
    }

    /** @return array{string,string}|null */
    private function ustarPath(string $path): ?array
    {
        if (strlen($path) <= 100) return [$path, ''];
        $slash = strrpos(substr($path, 0, 156), '/');
        if ($slash !== false && $slash <= 155 && strlen($path) - $slash - 1 <= 100) return [substr($path, $slash + 1), substr($path, 0, $slash)];
        return null;
    }

    private function paxRecord(string $key, string $value): string
    {
        $body = ' ' . $key . '=' . $value . "\n";
        $length = strlen($body) + 1;
        while ($length !== strlen((string)$length) + strlen($body)) $length = strlen((string)$length) + strlen($body);
        return $length . $body;
    }

    private function header(string $name, string $prefix, int $size, string $type, int $mtime): void
    {
        $octal = static function (int $number, int $width): string {
            $value = decoct($number);
            if ($number < 0 || strlen($value) > $width - 1) throw new RuntimeException('Число не помещается в заголовок tar.');
            return str_pad($value, $width - 1, '0', STR_PAD_LEFT) . "\0";
        };
        $header = str_pad($name, 100, "\0") . $octal($type === '5' ? 0700 : 0600, 8) . $octal(0, 8) . $octal(0, 8)
            . $octal($size, 12) . $octal($mtime, 12) . str_repeat(' ', 8) . $type . str_repeat("\0", 100)
            . "ustar\0" . '00' . str_repeat("\0", 64) . $octal(0, 8) . $octal(0, 8) . str_pad($prefix, 155, "\0") . str_repeat("\0", 12);
        if (strlen($header) !== 512) throw new RuntimeException('Некорректная длина заголовка tar.');
        $checksum = array_sum(unpack('C*', $header));
        $header = substr_replace($header, sprintf('%06o', $checksum) . "\0 ", 148, 8);
        $this->compress($header);
    }

    private function padding(int $size): void
    {
        $padding = (512 - $size % 512) % 512;
        if ($padding !== 0) $this->compress(str_repeat("\0", $padding));
    }

    private function compress(string $bytes, int $mode = ZLIB_NO_FLUSH): void
    {
        // Bound each compressor input even if a caller hands addString a larger SQL chunk.
        $offset = 0; $length = strlen($bytes);
        do {
            $chunk = substr($bytes, $offset, 65536); $offset += strlen($chunk);
            $lastMode = $offset === $length ? $mode : ZLIB_NO_FLUSH;
            $compressed = deflate_add($this->gzip, $chunk, $lastMode);
            if ($compressed === false) throw new RuntimeException('Не удалось продолжить gzip-экспорт.');
            if ($compressed !== '') ($this->output)($compressed);
        } while ($offset < $length);
    }
}
