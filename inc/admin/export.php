<?php
/** Authenticated, CSRF-protected streaming capture. No archive is staged on the source server. */
declare(strict_types=1);

require_once __DIR__ . '/export-archive.php';
require_once __DIR__ . '/export-database.php';

function adm_full_export_authorized(): bool
{
    $user = adm_user();
    return ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST'
        && is_array($user) && (int) ($user['must_change'] ?? 1) === 0
        && isset($_POST['csrf']) && is_string($_POST['csrf'])
        && isset($_SESSION['sg_csrf']) && is_string($_SESSION['sg_csrf'])
        && hash_equals($_SESSION['sg_csrf'], $_POST['csrf']);
}

/** Values used in the completion manifest, never credentials or source configuration. */
function adm_full_export_source(string $root): array
{
    $release = [];
    $marker = $root . '/assets/gdesite-release.json';
    if (is_file($marker) && !is_link($marker) && filesize($marker) < 32768) {
        $decoded = json_decode((string) file_get_contents($marker), true);
        if (is_array($decoded)) $release = $decoded;
    }
    $commit = (string) ($release['source_commit'] ?? '');
    $host = strtolower((string) ($_SERVER['HTTP_HOST'] ?? ''));
    $host = preg_replace('~:[0-9]+$~D', '', $host);
    if (!preg_match('~^[a-z0-9.-]{1,253}$~D', (string) $host)) $host = '';
    $project = function_exists('sg_project_id') ? (int) sg_project_id() : 0;
    if ($project < 1) $project = (int) ($release['project'] ?? 0);
    // The portable build records the original project in a public, versioned provenance file.
    if (getenv('AT_STANDALONE') === '1' && ($project < 1 || !preg_match('~^[a-f0-9]{40}$~D', $commit))) {
        $provenance = $root . '/SOURCE.json';
        if (is_file($provenance) && !is_link($provenance) && filesize($provenance) < 32768) {
            $decoded = json_decode((string) file_get_contents($provenance), true);
            if (is_array($decoded)) {
                if ($project < 1) $project = (int) ($decoded['live_project'] ?? 0);
                if (!preg_match('~^[a-f0-9]{40}$~D', $commit)) $commit = (string) ($decoded['source_commit'] ?? '');
            }
        }
    }
    if ($project < 1) throw new RuntimeException('Не удалось определить проект для полной копии.');
    return ['project_id' => $project, 'source_host' => $host,
        'source_commit' => preg_match('~^[a-f0-9]{40}$~D', $commit) ? $commit : ''];
}

/** Canonical inventory fields omit local absolute paths and incidental mtimes. */
function adm_full_export_inventory_manifest(array $inventory): array
{
    $files = [];
    foreach ($inventory['files'] as $path => $info) {
        $files[] = ['path' => (string) $path, 'bytes' => (int) $info['bytes'], 'sha256' => (string) $info['sha256']];
    }
    return $files;
}

function adm_full_export_check_attachments(array $references, array $inventory): void
{
    foreach ($references as $reference) {
        $path = (string) ($reference['path'] ?? '');
        if (!str_starts_with($path, 'var/lead-files/') || !isset($inventory['files'][$path])
            || (int) $inventory['files'][$path]['bytes'] !== (int) ($reference['size'] ?? -1)) {
            throw new RuntimeException('Не все вложения заявок доступны: полная копия не завершена.');
        }
    }
}

function adm_full_export_download(): never
{
    if (!adm_full_export_authorized()) {
        http_response_code(403);
        header('Content-Type: text/plain; charset=utf-8');
        exit('Для экспорта войдите в админку и повторите действие со страницы «Сервис».');
    }
    $started = gmdate('c');
    $root = ATOUR_ROOT;
    $streamStarted = false;
    try {
        @set_time_limit(0);
        // An admin-level execution limit cannot be changed here; stored gzip blocks avoid compression CPU.
        $compressionLevel = (int) ini_get('max_execution_time') > 0 ? 0 : 1;
        // Inventory hashing can be lengthy too; authorization above has already read the session.
        if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
        if (!function_exists('deflate_init')) throw new RuntimeException('На сервере требуется расширение zlib.');
        // The entire own site is scanned; var contains only private attachment files in this capture.
        $inventory = at_site_export_inventory($root);
        $files = adm_full_export_inventory_manifest($inventory);
        $source = adm_full_export_source($root);
        @ini_set('zlib.output_compression', '0');
        @ini_set('display_errors', '0');
        while (ob_get_level() > 0) {
            if (!@ob_end_clean()) throw new RuntimeException('Не удалось подготовить поток выгрузки.');
        }
        if (headers_sent()) throw new RuntimeException('Ответ уже начался. Обновите страницу и повторите экспорт.');
        header('Content-Type: application/gzip');
        header('Content-Disposition: attachment; filename="atour-live-export-' . gmdate('Ymd-His') . '.tar.gz"');
        header('Cache-Control: private, no-store, max-age=0');
        header('Pragma: no-cache');
        header('X-Content-Type-Options: nosniff');
        header('X-Accel-Buffering: no');
        header('X-Robots-Tag: noindex, nofollow');
        $archive = new AtSiteExportArchive(static function (string $bytes) use (&$streamStarted): void {
            $streamStarted = true;
            echo $bytes;
            flush();
            if (connection_aborted()) throw new RuntimeException('Скачивание прервано.');
        }, $compressionLevel);
        $parts = [];
        $sqlHash = hash_init('sha256');
        $sqlBytes = 0;
        $buffer = '';
        $writePart = static function (string $bytes) use (&$parts, &$sqlBytes, $sqlHash, $archive): void {
            if ($bytes === '') return;
            $name = sprintf('database/%06d.sql', count($parts));
            $archive->addString($name, $bytes);
            $parts[] = ['name' => $name, 'bytes' => strlen($bytes), 'sha256' => hash('sha256', $bytes)];
            $sqlBytes += strlen($bytes);
            hash_update($sqlHash, $bytes);
        };
        $database = at_admin_export_database(db(), static function (string $bytes) use (&$buffer, $writePart): void {
            $limit = 4 * 1024 * 1024;
            $offset = 0;
            $length = strlen($bytes);
            while ($offset < $length) {
                $take = min($limit - strlen($buffer), $length - $offset);
                $buffer .= substr($bytes, $offset, $take);
                $offset += $take;
                if (strlen($buffer) === $limit) {
                    $writePart($buffer);
                    $buffer = '';
                }
            }
        });
        $writePart($buffer);
        unset($buffer);
        adm_full_export_check_attachments((array) ($database['private_lead_files']['references'] ?? []), $inventory);
        $archive->addDirectory('files/');
        $directories = ['files/' => true];
        foreach ($inventory['directories'] as $path) {
            $name = 'files/' . rtrim($path, '/') . '/';
            if (!isset($directories[$name])) $archive->addDirectory($name);
            $directories[$name] = true;
        }
        // A missing private directory is an empty directory only if the consistent SQL snapshot has no references.
        if (empty($inventory['private_lead_files']['exists'])) {
            if (!isset($directories['files/var/'])) $archive->addDirectory('files/var/');
            if (!isset($directories['files/var/lead-files/'])) $archive->addDirectory('files/var/lead-files/');
        }
        foreach ($inventory['files'] as $path => $info) {
            $archive->addFile('files/' . $path, $info['path'], (int) $info['bytes'], $info['sha256']);
        }
        $after = at_site_export_inventory($root);
        if ($files !== adm_full_export_inventory_manifest($after)
            || $inventory['directories'] !== $after['directories']) {
            throw new RuntimeException('Файлы сайта изменились во время экспорта. Повторите скачивание.');
        }
        $database['parts'] = $parts;
        $database['bytes'] = $sqlBytes;
        $database['sha256'] = hash_final($sqlHash);
        $manifest = ['format' => 'atour-browser-export-v1', 'complete' => true] + $source + [
            'captured_at' => $started, 'completed_at' => gmdate('c'), 'compression_level' => $compressionLevel,
            'database' => $database, 'files' => $files, 'private_lead_files' => 'complete',
            'excluded' => $inventory['skipped'],
        ];
        // Only this final, validated marker makes a capture restorable. A truncated HTTP download is incomplete.
        $archive->addString('capture.json', json_encode($manifest, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        $archive->finish();
        exit;
    } catch (Throwable $error) {
        if (!$streamStarted && !headers_sent()) {
            header_remove('Content-Disposition');
            header_remove('Content-Type');
            adm_redirect('tools', ['err' => 'Экспорт не создан: ' . $error->getMessage()]);
        }
        // No success manifest or gzip footer is written after a failure. Never append an HTML error to the archive.
        error_log('ATour full export failed: ' . get_class($error));
        exit;
    }
}

function adm_full_export_card(): string
{
    return '<div class="card"><h2>Полная копия для переноса сайта</h2>'
        . '<p>Скачайте текущую базу, фотографии, документы, заявки, настройки и файлы сайта. Копия передаётся сразу в браузер; большой временный архив на сервере не создаётся.</p>'
        . '<p class="muted">Файл содержит персональные данные и служебные настройки. Храните его в закрытом месте; для публикации в GitHub используйте шифрование. Во время скачивания не редактируйте сайт. Если скачивание прервалось, повторите его.</p>'
        . '<p class="muted" data-atour-export="bounded-v1">Для большого сайта используйте утилиту переноса по HTTPS: она скачивает SQL-снимок и фотографии небольшими проверяемыми частями. Это обходит лимит времени одного PHP-запроса без SSH и большого архива на сервере.</p>'
        . adm_form_open('full_export_plan') . '<button class="btn">Скачать план выгрузки небольшими частями</button></form>'
        . '<p class="muted">План содержит SQL-снимок без тел BLOB и список файлов; сам по себе он ещё не является полной копией. Утилита скачает все части и проверит их перед сборкой.</p>'
        . adm_form_open('full_export') . '<button class="btn">Скачать полную копию сайта</button></form></div>';
}

function adm_selected_files_export_card(): string
{
    return '<div class="card"><h2>Дозагрузка файлов для переноса (до 4 МБ)</h2>'
        . '<p>Скачайте до 16 выбранных файлов этого сайта одним небольшим архивом. Это дополнение к ранее сохранённому плану переноса, а не полная резервная копия.</p>'
        . '<p class="muted">Файлы и база на сайте не изменяются. Архив может содержать служебные настройки: храните его в закрытом месте.</p>'
        . adm_form_open('full_export_files')
        . '<label for="atour-export-selected-paths">Пути файлов (по одному в строке)</label>'
        . '<textarea id="atour-export-selected-paths" name="paths" rows="8" maxlength="65536" required placeholder="assets/design/logo.svg&#10;uploads/photo.jpg"></textarea>'
        . '<button class="btn">Скачать выбранные файлы</button></form></div>';
}
