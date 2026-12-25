<?php
/** Short authenticated requests: one SQL snapshot/index, then verified raw pieces. */
declare(strict_types=1);
require_once __DIR__ . '/export.php';

const AT_BOUNDED_EXPORT_PIECE = 4 * 1024 * 1024;
const AT_BOUNDED_EXPORT_TEMPLATE_LIMIT = 64 * 1024 * 1024;

function adm_bounded_export_integer(string $field, int $maximum = 21474836480): int
{
    $value = $_POST[$field] ?? null;
    if (!is_string($value) || !preg_match('~^(?:0|[1-9][0-9]{0,19})$~D', $value)
        || strlen($value) > strlen((string) $maximum)
        || (strlen($value) === strlen((string) $maximum) && strcmp($value, (string) $maximum) > 0)) {
        throw new RuntimeException('Invalid bounded export integer.');
    }
    return (int) $value;
}

function adm_bounded_export_text(string $field, int $maximum = 64): string
{
    $value = $_POST[$field] ?? null;
    if (!is_string($value) || $value === '' || strlen($value) > $maximum
        || preg_match('~[\x00-\x1f\x7f]~', $value) || preg_match('//u', $value) !== 1) {
        throw new RuntimeException('Invalid bounded export field.');
    }
    return $value;
}

function adm_bounded_export_headers(string $type, string $filename, ?int $bytes = null): void
{
    @ini_set('zlib.output_compression', '0');
    @ini_set('display_errors', '0');
    while (ob_get_level() > 0) {
        if (!@ob_end_clean()) throw new RuntimeException('Cannot prepare bounded export response.');
    }
    if (headers_sent()) throw new RuntimeException('Bounded export response already started.');
    header('Content-Type: ' . $type);
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Cache-Control: private, no-store, max-age=0');
    header('Pragma: no-cache');
    header('X-Content-Type-Options: nosniff');
    header('X-Accel-Buffering: no');
    header('X-Robots-Tag: noindex, nofollow');
    if ($bytes !== null) header('Content-Length: ' . $bytes);
}

/** This index is deliberately NOT a complete backup. No source archive or SQL file is staged. */
function adm_bounded_export_plan(): void
{
    if ((new ReflectionFunction('at_admin_export_database'))->getNumberOfParameters() < 3) throw new RuntimeException('Bounded SQL snapshot support is not installed.');
    $started = gmdate('c');
    $inventory = at_site_export_inventory(ATOUR_ROOT);
    $files = adm_full_export_inventory_manifest($inventory);
    $source = adm_full_export_source(ATOUR_ROOT);
    adm_bounded_export_headers('application/gzip', 'atour-export-plan-' . gmdate('Ymd-His') . '.tar.gz');
    $archive = new AtSiteExportArchive(static function (string $bytes): void {
        echo $bytes; flush();
        if (connection_aborted()) throw new RuntimeException('Bounded plan download interrupted.');
    }, 0);
    $parts = []; $hash = hash_init('sha256'); $size = 0; $buffer = '';
    $part = static function (string $bytes) use ($archive, &$parts, $hash, &$size): void {
        if ($bytes === '') return;
        if ($size + strlen($bytes) > AT_BOUNDED_EXPORT_TEMPLATE_LIMIT) throw new RuntimeException('SQL template exceeds bounded export limit.');
        $name = sprintf('database/%06d.sql', count($parts));
        $info = $archive->addString($name, $bytes);
        $parts[] = ['name'=>$name] + $info;
        $size += strlen($bytes); hash_update($hash, $bytes);
    };
    $database = at_admin_export_database(db(), static function (string $bytes) use (&$buffer, $part): void {
        $offset = 0;
        while ($offset < strlen($bytes)) {
            $take = min(AT_BOUNDED_EXPORT_PIECE - strlen($buffer), strlen($bytes) - $offset);
            $buffer .= substr($bytes, $offset, $take); $offset += $take;
            if (strlen($buffer) === AT_BOUNDED_EXPORT_PIECE) { $part($buffer); $buffer = ''; }
        }
    }, true);
    $part($buffer); unset($buffer);
    if (!isset($database['external_blobs']) || !is_array($database['external_blobs'])) throw new RuntimeException('Bounded SQL snapshot metadata is missing.');
    adm_full_export_check_attachments((array) ($database['private_lead_files']['references'] ?? []), $inventory);
    $after = at_site_export_inventory(ATOUR_ROOT);
    if ($files !== adm_full_export_inventory_manifest($after) || $inventory['directories'] !== $after['directories']) {
        throw new RuntimeException('Source files changed during bounded snapshot.');
    }
    $database['parts'] = $parts; $database['bytes'] = $size; $database['sha256'] = hash_final($hash);
    $plan = ['format'=>'atour-bounded-export-v1', 'index_complete'=>true] + $source + [
        'captured_at'=>$started, 'completed_at'=>gmdate('c'), 'database'=>$database,
        'files'=>$files, 'directories'=>$inventory['directories'], 'private_lead_files'=>'complete', 'excluded'=>$inventory['skipped'],
    ];
    $json = json_encode($plan, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    if (strlen($json) > 16 * 1024 * 1024) throw new RuntimeException('Bounded export index exceeds limit.');
    $archive->addString('plan.json', $json); $archive->finish();
}

/** Restrict this endpoint to a real own-database InnoDB BLOB with a sole integer primary key. */
function adm_bounded_export_blob_definition(PDO $pdo, string $table, string $column, string $key): void
{
    $database = (string) $pdo->query('SELECT DATABASE()')->fetchColumn();
    $query = $pdo->prepare('SELECT TABLE_TYPE,ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=? AND TABLE_NAME=?');
    $query->execute([$database, $table]); $info = $query->fetch(PDO::FETCH_ASSOC); $query->closeCursor();
    if (!is_array($info) || $info['TABLE_TYPE'] !== 'BASE TABLE' || strcasecmp((string) $info['ENGINE'], 'InnoDB') !== 0) throw new RuntimeException('Unsupported bounded BLOB table.');
    $definition = at_admin_export_db_table($pdo, $database, $table);
    $columns = array_column($definition['columns'], null, 'COLUMN_NAME');
    if (!isset($columns[$column], $columns[$key]) || $columns[$column]['generated']
        || !in_array(strtolower((string) $columns[$column]['DATA_TYPE']), ['tinyblob','blob','mediumblob','longblob'], true)
        || !in_array(strtolower((string) $columns[$key]['DATA_TYPE']), ['tinyint','smallint','mediumint','int','integer','bigint'], true)) throw new RuntimeException('Unsupported bounded BLOB key or column.');
    $primary = $pdo->query('SHOW INDEX FROM ' . at_admin_export_db_ident($table) . " WHERE Key_name='PRIMARY'")->fetchAll(PDO::FETCH_ASSOC);
    if (count($primary) !== 1 || (string) $primary[0]['Column_name'] !== $key) throw new RuntimeException('Bounded BLOB export requires a sole integer primary key.');
}

function adm_bounded_export_blob(): void
{
    $pdo = db(); $table = adm_bounded_export_text('table'); $column = adm_bounded_export_text('column');
    $key = adm_bounded_export_text('key_name'); $value = adm_bounded_export_text('key_value', 21);
    if (!preg_match('~^(?:0|-?[1-9][0-9]{0,19})$~D', $value)) throw new RuntimeException('Invalid bounded BLOB key.');
    $offset = adm_bounded_export_integer('offset'); $length = adm_bounded_export_integer('length', AT_BOUNDED_EXPORT_PIECE);
    $expected = adm_bounded_export_integer('expected_bytes'); $hash = adm_bounded_export_text('expected_sha256');
    if ($length < 1 || $offset > $expected || !preg_match('~^[0-9a-f]{64}$~D', $hash)) throw new RuntimeException('Invalid bounded BLOB request.');
    adm_bounded_export_blob_definition($pdo, $table, $column, $key);
    $want = min($length, $expected - $offset); $ident = at_admin_export_db_ident($column);
    // Size, digest and bytes come from the SAME InnoDB statement snapshot. Never SELECT the full BLOB into PHP.
    $query = $pdo->prepare('SELECT CAST(OCTET_LENGTH(' . $ident . ') AS CHAR),LOWER(SHA2(' . $ident . ',256)),SUBSTRING(' . $ident . ',?,?) FROM '
        . at_admin_export_db_ident($table) . ' WHERE ' . at_admin_export_db_ident($key) . '=?');
    $query->bindValue(1, $offset + 1, PDO::PARAM_INT); $query->bindValue(2, $want, PDO::PARAM_INT); $query->bindValue(3, $value, PDO::PARAM_STR);
    $query->execute(); $row = $query->fetch(PDO::FETCH_NUM); $query->closeCursor();
    if (!is_array($row) || (string) $row[0] !== (string) $expected || !is_string($row[1]) || !hash_equals($hash, $row[1])
        || !is_string($row[2]) || strlen($row[2]) !== $want) {
        http_response_code(409); throw new RuntimeException('BLOB changed since the SQL snapshot.');
    }
    adm_bounded_export_headers('application/octet-stream', 'atour-export-blob.bin', $want);
    echo $row[2];
}

function adm_bounded_export_file(): void
{
    $relative = adm_bounded_export_text('path', 4096); at_site_export_safe_name($relative);
    if ($relative === 'var' || $relative === 'var/lead-files' || at_site_export_excluded($relative)) throw new RuntimeException('Excluded bounded export file.');
    $root = realpath(ATOUR_ROOT);
    if (!is_string($root) || $root === '/') throw new RuntimeException('Invalid own site root.');
    $path = rtrim($root, '/') . '/' . $relative;
    $before = at_site_export_source_stat($path);
    $expected = adm_bounded_export_integer('expected_bytes'); $offset = adm_bounded_export_integer('offset');
    $length = adm_bounded_export_integer('length', AT_BOUNDED_EXPORT_PIECE);
    if ($length < 1 || $offset > $expected || (int) $before['size'] !== $expected) {
        http_response_code(409); throw new RuntimeException('File size changed since export index.');
    }
    $source = @fopen($path, 'rb');
    if ($source === false) throw new RuntimeException('Cannot open bounded export file.');
    try {
        $opened = fstat($source);
        if (!is_array($opened) || !at_site_export_same_source($before, $opened)
            || !at_site_export_same_source($before, at_site_export_source_stat($path))) throw new RuntimeException('File replaced before bounded export.');
        $want = min($length, $expected - $offset);
        if (fseek($source, $offset) !== 0) throw new RuntimeException('Cannot seek bounded export file.');
        $bytes = '';
        while (strlen($bytes) < $want) {
            $chunk = fread($source, $want - strlen($bytes));
            if ($chunk === false || $chunk === '') throw new RuntimeException('Short bounded export file read.');
            $bytes .= $chunk;
        }
        $after = fstat($source);
        if (!is_array($after) || !at_site_export_same_source($before, $after)
            || !at_site_export_same_source($before, at_site_export_source_stat($path))) throw new RuntimeException('File changed during bounded export.');
    } finally { fclose($source); }
    adm_bounded_export_headers('application/octet-stream', 'atour-export-file.bin', strlen($bytes));
    echo $bytes;
}

/** Small read-only complement to a previously captured plan, never a complete site backup. */
function adm_bounded_export_files(): void
{
    $bodyLimit = 256 * 1024; // URL encoding can triple the bounded 64 KiB path text.
    $contentLength = $_SERVER['CONTENT_LENGTH'] ?? null;
    if ($contentLength !== null && (!is_string($contentLength) || !ctype_digit($contentLength)
        || strlen($contentLength) > strlen((string) $bodyLimit) || (int) $contentLength > $bodyLimit)) {
        throw new RuntimeException('Selected file request exceeds the body limit.');
    }
    $body = @file_get_contents('php://input', false, null, 0, $bodyLimit + 1);
    if (!is_string($body) || strlen($body) > $bodyLimit) throw new RuntimeException('Selected file request exceeds the body limit.');
    $raw = $_POST['paths'] ?? null;
    if (!is_string($raw) || strlen($raw) > 65536) throw new RuntimeException('Invalid selected file paths.');
    $paths = [];
    foreach (explode("\n", str_replace("\r\n", "\n", $raw)) as $relative) {
        if ($relative === '') continue;
        at_site_export_safe_name($relative);
        if ($relative === 'var' || $relative === 'var/lead-files' || at_site_export_excluded($relative)
            || isset($paths[$relative]) || count($paths) >= 16) throw new RuntimeException('Invalid, excluded or repeated selected file.');
        $paths[$relative] = true;
    }
    if (!$paths) throw new RuntimeException('Select at least one own-site file.');
    $root = @realpath(ATOUR_ROOT);
    if (!is_string($root) || $root === '/') throw new RuntimeException('Invalid own site root.');
    $root = rtrim($root, '/');
    $started = gmdate('c'); $sizes = []; $total = 0;
    // Stat every entry first so an oversized request is rejected before hashing or sending headers.
    foreach ($paths as $relative => $_) {
        $stat = at_site_export_source_stat($root . '/' . $relative);
        $total += (int) $stat['size'];
        if ($total > AT_BOUNDED_EXPORT_PIECE) throw new RuntimeException('Selected files exceed the four MiB bundle limit.');
        $sizes[$relative] = (int) $stat['size'];
    }
    $snapshots = []; $files = [];
    foreach ($sizes as $relative => $size) {
        $snapshot = at_site_export_file_snapshot($root . '/' . $relative);
        if ($snapshot['bytes'] !== $size) throw new RuntimeException('A selected file changed before export.');
        $snapshots[$relative] = $snapshot;
        $files[] = ['path'=>(string) $relative, 'bytes'=>$snapshot['bytes'], 'sha256'=>$snapshot['sha256']];
    }
    $source = adm_full_export_source($root);
    adm_bounded_export_headers('application/gzip', 'atour-selected-files-' . gmdate('Ymd-His') . '.tar.gz');
    $archive = new AtSiteExportArchive(static function (string $bytes): void {
        echo $bytes; flush();
        if (connection_aborted()) throw new RuntimeException('Selected file download interrupted.');
    }, 0);
    $archive->addDirectory('files/'); $directories = ['files'=>true];
    foreach ($snapshots as $relative => $snapshot) {
        $parts = explode('/', (string) $relative); array_pop($parts); $directory = 'files';
        foreach ($parts as $part) {
            $directory .= '/' . $part;
            if (!isset($directories[$directory])) { $archive->addDirectory($directory); $directories[$directory] = true; }
        }
        $archive->addFile('files/' . $relative, $snapshot['path'], $snapshot['bytes'], $snapshot['sha256']);
    }
    // A changed file cannot yield the success marker, even if it changed after its own tar entry.
    foreach ($snapshots as $snapshot) {
        $after = at_site_export_file_snapshot($snapshot['path']);
        if ($after['bytes'] !== $snapshot['bytes'] || !hash_equals($snapshot['sha256'], $after['sha256'])) throw new RuntimeException('A selected file changed during export.');
    }
    $manifest = ['format'=>'atour-selected-files-v1'] + $source + [
        'captured_at'=>$started, 'files'=>$files, 'complete'=>true, 'partial'=>true,
    ];
    $archive->addString('bundle.json', json_encode($manifest, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    $archive->finish();
}

function adm_bounded_export_download(): never
{
    if (!adm_full_export_authorized()) {
        http_response_code(403); header('Content-Type: text/plain; charset=utf-8'); exit('Export authorization required.');
    }
    if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
    try {
        match ((string) ($_POST['action'] ?? '')) {
            'full_export_plan' => adm_bounded_export_plan(),
            'full_export_blob' => adm_bounded_export_blob(),
            'full_export_file' => adm_bounded_export_file(),
            'full_export_files' => adm_bounded_export_files(),
            default => throw new RuntimeException('Unknown bounded export action.'),
        };
    } catch (Throwable $error) {
        error_log('ATour bounded export failed: ' . get_class($error));
        if (!headers_sent()) {
            header_remove('Content-Disposition'); header_remove('Content-Length');
            if (http_response_code() < 400) http_response_code(400);
            header('Content-Type: text/plain; charset=utf-8');
            echo 'Export part unavailable or changed. Restart a fresh snapshot.';
        }
        // No plan.json/completion trailer is written after a failed plan.
    }
    exit;
}
