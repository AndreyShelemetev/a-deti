<?php
/** Copy validated runtime data into the two mounted persistent volumes, never public code. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/** @return array<string,string> relative path => actual regular file */
function snapshot_volume_files(string $root): array
{
    if (!is_dir($root) || is_link($root)) throw new RuntimeException('Каталог runtime отсутствует или подменён ссылкой.');
    $files = [];
    $walk = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST);
    foreach ($walk as $file) {
        if ($file->isLink() || (!$file->isDir() && !$file->isFile())) throw new RuntimeException('В runtime обнаружена ссылка или специальный файл.');
        if (!$file->isFile()) continue;
        $relative = substr($file->getPathname(), strlen($root) + 1);
        if ($relative === '' || str_contains($relative, '\\') || preg_match('~(?:^|/)\.\.(?:/|$)|[\x00-\x1f\x7f]~', $relative)) throw new RuntimeException('Некорректный путь runtime.');
        $files[$relative] = $file->getPathname();
    }
    ksort($files);
    return $files;
}

function snapshot_volume_hash(string $path): string
{
    $hash = @hash_file('sha256', $path);
    if (!is_string($hash) || strlen($hash) !== 64) throw new RuntimeException('Не удалось прочитать runtime для проверки контрольной суммы.');
    return $hash;
}

/** The baseline is generated from bundled media by Docker build, outside the mutable web tree. */
function snapshot_upload_baseline(string $path): array
{
    if (!is_file($path) || is_link($path) || fileowner($path) !== 0 || (fileperms($path) & 0022) !== 0) throw new RuntimeException('Не найден неизменяемый baseline uploads образа.');
    $baseline = json_decode((string)file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
    if (!is_array($baseline)) throw new RuntimeException('Некорректный baseline uploads образа.');
    foreach ($baseline as $relative=>$hash) {
        if (!is_string($relative) || $relative === '' || $relative[0] === '/' || str_contains($relative, '\\') || preg_match('~(?:^|/)\.\.(?:/|$)|[\x00-\x1f\x7f]~', $relative)
            || !is_string($hash) || !preg_match('~^[0-9a-f]{64}$~D', $hash)) throw new RuntimeException('Некорректная запись baseline uploads образа.');
    }
    return $baseline;
}

/** @return array{new:array,replace:array,identical:array,baseline_extras:array,roots:array} */
function snapshot_volume_plan(string $source, array $targets, array $baseline = []): array
{
    $plan = ['new'=>[], 'replace'=>[], 'identical'=>[], 'baseline_extras'=>[], 'roots'=>array_values($targets)];
    foreach ($targets as $name=>$targetRoot) {
        $sourceRoot = $source . '/' . $name;
        $inputs = snapshot_volume_files($sourceRoot);
        $existing = snapshot_volume_files($targetRoot);
        $currentHashes = []; $sourceHashes = [];
        foreach ($inputs as $relative=>$path) $sourceHashes[$relative] = snapshot_volume_hash($path);
        foreach ($existing as $relative=>$path) {
            $current = $currentHashes[$relative] = snapshot_volume_hash($path);
            $pristine = $name === 'uploads' && isset($baseline[$relative]) && hash_equals($baseline[$relative], $current);
            if (!isset($inputs[$relative])) {
                if ($pristine) { $plan['baseline_extras'][] = ['target'=>$path, 'hash'=>$current]; continue; }
                throw new RuntimeException('Том ' . $name . ' уже содержит другие данные. Ничего не перезаписано; используйте новый проект Compose.');
            }
            if (!hash_equals($sourceHashes[$relative], $current) && !$pristine) throw new RuntimeException('Том ' . $name . ' содержит изменённые владельцем файлы. Ничего не перезаписано.');
        }
        foreach ($inputs as $relative=>$path) {
            $target = $targetRoot . '/' . $relative;
            $parent = dirname($target);
            while (strlen($parent) >= strlen($targetRoot)) {
                if (is_link($parent) || (file_exists($parent) && !is_dir($parent))) throw new RuntimeException('Путь в томе подменён файлом или ссылкой.');
                if ($parent === $targetRoot) break;
                $parent = dirname($parent);
            }
            $item = ['source'=>$path, 'target'=>$target, 'root'=>$targetRoot, 'source_hash'=>$sourceHashes[$relative]];
            if (isset($existing[$relative])) {
                $item['current_hash'] = $currentHashes[$relative];
                if (hash_equals($item['source_hash'], $item['current_hash'])) $plan['identical'][] = $item;
                else $plan['replace'][] = $item;
            } else {
                if (file_exists($target) || is_link($target)) throw new RuntimeException('Путь назначения уже занят.');
                $plan['new'][] = $item;
            }
        }
    }
    return $plan;
}

function snapshot_volume_assert_file(string $path, string $hash): void
{
    clearstatcache(true, $path);
    if (is_link($path) || !is_file($path) || !hash_equals($hash, snapshot_volume_hash($path))) throw new RuntimeException('Runtime изменился после проверки. Копирование остановлено без перезаписи этого файла.');
}

function snapshot_volume_permissions(string $path, bool $directory): void
{
    if (!chown($path, 33) || !chgrp($path, 33) || !chmod($path, $directory ? 0750 : 0640)) throw new RuntimeException('Не удалось установить приватные права runtime.');
}

function snapshot_volume_copy(array $plan): void
{
    foreach ($plan['baseline_extras'] as $extra) snapshot_volume_assert_file($extra['target'], $extra['hash']);
    foreach ($plan['new'] as $item) {
        snapshot_volume_assert_file($item['source'], $item['source_hash']);
        if (!is_dir(dirname($item['target'])) && !mkdir(dirname($item['target']), 0700, true) && !is_dir(dirname($item['target']))) throw new RuntimeException('Не удалось создать каталог runtime.');
        $source = fopen($item['source'], 'rb');
        $target = fopen($item['target'], 'xb');
        if (!$source || !$target) throw new RuntimeException('Не удалось создать файл runtime без перезаписи.');
        try {
            $bytes = stream_copy_to_stream($source, $target);
            if ($bytes === false || $bytes !== filesize($item['source'])) throw new RuntimeException('Копирование runtime не завершено.');
        } finally { fclose($source); fclose($target); }
        snapshot_volume_assert_file($item['target'], $item['source_hash']);
    }
    foreach ($plan['replace'] as $item) {
        // Replacement is limited to untouched image-bundled uploads, never owner files or lead attachments.
        snapshot_volume_assert_file($item['source'], $item['source_hash']);
        snapshot_volume_assert_file($item['target'], $item['current_hash']);
        $temporary = tempnam(dirname($item['target']), '.snapshot-');
        if ($temporary === false) throw new RuntimeException('Не удалось подготовить атомарную замену media.');
        try {
            if (!copy($item['source'], $temporary)) throw new RuntimeException('Не удалось подготовить media из копии.');
            snapshot_volume_assert_file($temporary, $item['source_hash']);
            snapshot_volume_permissions($temporary, false);
            snapshot_volume_assert_file($item['target'], $item['current_hash']);
            if (!rename($temporary, $item['target'])) throw new RuntimeException('Не удалось атомарно заменить media.');
        } finally { if (is_file($temporary)) unlink($temporary); }
    }
    foreach (array_merge($plan['new'], $plan['replace'], $plan['identical']) as $item) {
        snapshot_volume_assert_file($item['target'], $item['source_hash']);
        snapshot_volume_permissions($item['target'], false);
    }
    foreach ($plan['roots'] as $root) {
        snapshot_volume_permissions($root, true);
        $walk = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST);
        foreach ($walk as $file) if ($file->isDir() && !$file->isLink()) snapshot_volume_permissions($file->getPathname(), true);
    }
}

/** Synthetic preflight/negative checks only; no Docker, keys or application data. */
function snapshot_volume_self_test(): void
{
    $base = sys_get_temp_dir() . '/atour-snapshot-volumes-test-' . bin2hex(random_bytes(5));
    mkdir($base, 0700);
    foreach (['/source/uploads','/source/lead-files','/target/uploads','/target/lead-files'] as $dir) mkdir($base . $dir, 0700, true);
    $targets = ['uploads'=>$base . '/target/uploads','lead-files'=>$base . '/target/lead-files'];
    $count = 0;
    $check = static function (bool $ok, string $why) use (&$count): void { if (!$ok) throw new RuntimeException($why); $count++; };
    $bad = static function (callable $work, string $why) use ($check): void {
        try { $work(); } catch (RuntimeException $error) { $check(true, $why); return; }
        throw new RuntimeException($why);
    };
    try {
        file_put_contents($base . '/source/uploads/a.jpg', 'public'); file_put_contents($base . '/source/lead-files/a.bin', 'private');
        $plan = snapshot_volume_plan($base . '/source', $targets);
        $check(count($plan['new']) === 2 && count($plan['identical']) === 0, 'new volumes');
        file_put_contents($base . '/target/uploads/a.jpg', 'public');
        $plan = snapshot_volume_plan($base . '/source', $targets);
        $check(count($plan['new']) === 1 && count($plan['identical']) === 1, 'identical file accepted');
        file_put_contents($base . '/target/uploads/a.jpg', 'changed');
        $bad(fn()=>snapshot_volume_plan($base . '/source', $targets), 'changed owner file rejected');
        $check(file_get_contents($base . '/target/uploads/a.jpg') === 'changed', 'owner bytes unchanged');
        file_put_contents($base . '/target/uploads/a.jpg', 'public');
        file_put_contents($base . '/target/lead-files/extra.bin', 'extra');
        $bad(fn()=>snapshot_volume_plan($base . '/source', $targets), 'unknown private file rejected'); unlink($base . '/target/lead-files/extra.bin');
        symlink($base . '/source/uploads/a.jpg', $base . '/target/uploads/link.jpg');
        $bad(fn()=>snapshot_volume_plan($base . '/source', $targets), 'target link rejected'); unlink($base . '/target/uploads/link.jpg');
        symlink($base . '/source/uploads/a.jpg', $base . '/source/uploads/link.jpg');
        $bad(fn()=>snapshot_volume_plan($base . '/source', $targets), 'source link rejected'); unlink($base . '/source/uploads/link.jpg');
        rmdir($base . '/target/lead-files'); symlink($base . '/source/lead-files', $base . '/target/lead-files');
        $bad(fn()=>snapshot_volume_plan($base . '/source', $targets), 'target root link rejected'); unlink($base . '/target/lead-files'); mkdir($base . '/target/lead-files', 0700);
        file_put_contents($base . '/target/uploads/bundled.jpg', 'bundled');
        $baseline = ['a.jpg'=>hash('sha256','public'), 'bundled.jpg'=>hash('sha256','bundled')];
        $plan = snapshot_volume_plan($base . '/source', $targets, $baseline);
        $check(count($plan['baseline_extras']) === 1 && count($plan['replace']) === 0, 'pristine bundled extras retained');
        file_put_contents($base . '/source/uploads/a.jpg', 'snapshot update');
        $plan = snapshot_volume_plan($base . '/source', $targets, $baseline);
        $check(count($plan['replace']) === 1 && $plan['replace'][0]['current_hash'] === $baseline['a.jpg'], 'snapshot may replace only pristine bundled file');
        file_put_contents($base . '/target/uploads/a.jpg', 'owner update');
        $bad(fn()=>snapshot_volume_plan($base . '/source', $targets, $baseline), 'changed owner file cannot use baseline exception');
        file_put_contents($base . '/target/uploads/a.jpg', 'public');
        file_put_contents($base . '/target/uploads/unknown.jpg', 'unknown');
        $bad(fn()=>snapshot_volume_plan($base . '/source', $targets, $baseline), 'unknown public extra rejected'); unlink($base . '/target/uploads/unknown.jpg');
        file_put_contents($base . '/target/uploads/bundled.jpg', 'owner changed extra');
        $bad(fn()=>snapshot_volume_plan($base . '/source', $targets, $baseline), 'changed bundled extra rejected'); file_put_contents($base . '/target/uploads/bundled.jpg', 'bundled');
        file_put_contents($base . '/target/lead-files/a.bin', 'other private');
        $bad(fn()=>snapshot_volume_plan($base . '/source', $targets, $baseline + ['a.bin'=>hash('sha256','other private')]), 'private files have no baseline exception');
        file_put_contents($base . '/target/lead-files/a.bin', 'private');
        $plan = snapshot_volume_plan($base . '/source', $targets, $baseline);
        file_put_contents($base . '/source/uploads/a.jpg', 'late source change');
        $bad(fn()=>snapshot_volume_copy($plan), 'source changed after plan rejected before replacement');
        $check(file_get_contents($base . '/target/uploads/a.jpg') === 'public' && glob($base . '/target/uploads/.snapshot-*') === [], 'failed source assertion preserves target and leaves no temp');
        file_put_contents($base . '/source/uploads/a.jpg', 'snapshot update');
        $plan = snapshot_volume_plan($base . '/source', $targets, $baseline);
        file_put_contents($base . '/target/uploads/a.jpg', 'late owner change');
        $bad(fn()=>snapshot_volume_copy($plan), 'target changed after plan rejected before replacement');
        $check(file_get_contents($base . '/target/uploads/a.jpg') === 'late owner change', 'late owner update preserved');
        file_put_contents($base . '/target/uploads/a.jpg', 'snapshot update');
        $plan = snapshot_volume_plan($base . '/source', $targets, $baseline);
        $check(count($plan['identical']) === 2 && count($plan['replace']) === 0, 'already restored files resume as identical');
        mkdir($base . '/source/uploads/dir', 0700); file_put_contents($base . '/source/uploads/dir/a.jpg', 'nested');
        file_put_contents($base . '/target/uploads/dir', 'bundled path conflict');
        $bad(fn()=>snapshot_volume_plan($base . '/source', $targets, $baseline + ['dir'=>hash('sha256','bundled path conflict')]), 'baseline cannot hide a file/directory collision');
        echo 'OK: ', $count, " synthetic runtime volume preflight checks\n";
    } finally {
        $walk = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($base, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($walk as $file) {
            if ($file->isDir() && !$file->isLink()) rmdir($file->getPathname()); else unlink($file->getPathname());
        }
        rmdir($base);
    }
}

if (realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) {
    try {
        $mode = $argv[1] ?? '';
        if ($mode === '--self-test' && count($argv) === 2) { snapshot_volume_self_test(); exit(0); }
        if (!in_array($mode, ['--check','--restore'], true) || count($argv) !== 2) throw new RuntimeException('Использование внутри app: php ops/snapshot-volumes.php --check | --restore');
        $targets = ['uploads'=>'/var/www/html/uploads', 'lead-files'=>'/var/www/html/var/lead-files'];
        $mounts = [];
        foreach (explode("\n", (string)file_get_contents('/proc/self/mountinfo')) as $line) {
            $fields = explode(' ', $line);
            if (count($fields) > 5) $mounts[$fields[4]] = $fields[5];
        }
        foreach ($targets as $target) if (!isset($mounts[$target])) throw new RuntimeException('Нужны постоянные тома uploads и lead_files на точных путях app.');
        if (!isset($mounts['/run/atour-snapshot']) || !in_array('ro', explode(',', $mounts['/run/atour-snapshot']), true)) throw new RuntimeException('Staging должен быть отдельным read-only mount вне публичного каталога.');
        $baseline = snapshot_upload_baseline('/usr/local/share/atour-upload-baseline.json');
        $plan = snapshot_volume_plan('/run/atour-snapshot', $targets, $baseline);
        if ($mode === '--restore') snapshot_volume_copy($plan);
        echo json_encode(['ok'=>true, 'mode'=>$mode, 'new_files'=>count($plan['new']), 'identical_files'=>count($plan['identical']), 'replaced_pristine_files'=>count($plan['replace']), 'retained_bundled_files'=>count($plan['baseline_extras'])], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), "\n";
    } catch (Throwable $error) {
        fwrite(STDERR, 'Runtime не восстановлен: ' . $error->getMessage() . "\n");
        exit(1);
    }
}
