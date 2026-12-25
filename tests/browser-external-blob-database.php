<?php
/** Real isolated MySQL round trip for resumable BLOB-free SQL templates. */
declare(strict_types=1);
require dirname(__DIR__) . '/inc/admin/export-database.php';

$dsn = (string) (getenv('GDESITE_TEST_MYSQL_DSN') ?: getenv('A_TUR_TEST_DSN'));
if ($dsn === '') { echo "SKIP: an explicit isolated MySQL DSN is required.\n"; exit; }
if (!str_starts_with($dsn, 'mysql:')) throw new RuntimeException('An explicit isolated MySQL DSN is required.');
$dsn = (string) preg_replace('~;?dbname=[^;]*~i', '', $dsn);
$user = (string) (getenv('GDESITE_TEST_MYSQL_USER') ?: getenv('A_TUR_TEST_USER') ?: 'root');
$password = (string) (getenv('GDESITE_TEST_MYSQL_PASSWORD') ?: getenv('A_TUR_TEST_PASSWORD'));
$options = [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES=>false];
$admin = new PDO($dsn, $user, $password, $options);
$token = bin2hex(random_bytes(6));
$sourceName = 'gd_xblob_' . $token; $targetName = $sourceName . '_restore';
$ownerName = 'gd_xb_' . $token; $ownerPassword = bin2hex(random_bytes(16));
$checks = 0;
function externalBlobCheck(bool $ok, string $message): void {
    global $checks; if (!$ok) throw new RuntimeException($message); $checks++;
}
function externalBlobFingerprint(PDO $pdo): array {
    $pdo->exec("SET time_zone='+00:00'"); $state = [];
    foreach ($pdo->query('SHOW FULL TABLES')->fetchAll(PDO::FETCH_NUM) as [$table, $type]) {
        if ($type !== 'BASE TABLE') continue;
        $columns = $pdo->query('SHOW COLUMNS FROM ' . at_admin_export_db_ident($table))->fetchAll(PDO::FETCH_ASSOC);
        $fields = [];
        foreach ($columns as $column) {
            $ident = at_admin_export_db_ident($column['Field']);
            $fields[] = 'IF(' . $ident . ' IS NULL,\'NULL\',CONCAT(\'VALUE:\',SHA2(CAST(' . $ident . ' AS BINARY),256)))';
        }
        $rows = $pdo->query('SELECT CONCAT_WS(\'|\',' . implode(',', $fields) . ') FROM ' . at_admin_export_db_ident($table))->fetchAll(PDO::FETCH_COLUMN);
        sort($rows, SORT_STRING); $state[$table] = $rows;
    }
    ksort($state); return $state;
}
/** A client hydrates exact byte positions, never regex-parses or executes the template. */
function externalBlobHydrate(string $template, array $references, array $payloads): string {
    $sql = ''; $cursor = 0;
    foreach ($references as $reference) {
        $offset = $reference['offset'];
        externalBlobCheck(is_int($offset) && $offset >= $cursor && substr($template, $offset, 3) === "X''", 'Each absolute byte offset points at one distinct three-byte placeholder');
        $key = $reference['table'] . '|' . $reference['column'] . '|' . $reference['primary_key']['value'];
        externalBlobCheck(array_key_exists($key, $payloads), 'Every non-NULL BLOB has an exact snapshot row address');
        $bytes = $payloads[$key];
        externalBlobCheck(strlen($bytes) === $reference['bytes'] && hash('sha256', $bytes) === $reference['sha256'], 'Deferred byte length and SHA256 describe the snapshot bytes');
        $sql .= substr($template, $cursor, $offset - $cursor) . "X'" . strtoupper(bin2hex($bytes)) . "'";
        $cursor = $offset + 3;
    }
    return $sql . substr($template, $cursor);
}
/** These fixed synthetic DDLs have no quoted statement separators; values are hex literals. */
function externalBlobRestoreFixture(PDO $pdo, string $sql): void {
    foreach (explode(";\n", $sql) as $statement) if (trim($statement) !== '') $pdo->exec($statement);
}

try {
    foreach ([$sourceName, $targetName] as $name) $admin->exec('CREATE DATABASE ' . at_admin_export_db_ident($name) . ' CHARACTER SET utf8mb4');
    $admin->exec('CREATE USER ' . $admin->quote($ownerName) . "@'%' IDENTIFIED BY " . $admin->quote($ownerPassword));
    $admin->exec('GRANT ALL PRIVILEGES ON ' . at_admin_export_db_ident($sourceName) . '.* TO ' . $admin->quote($ownerName) . "@'%'");
    $owner = new PDO($dsn . ';dbname=' . $sourceName . ';charset=utf8mb4', $ownerName, $ownerPassword, $options);
    $target = new PDO($dsn . ';dbname=' . $targetName . ';charset=utf8mb4', $user, $password, $options);
    $concurrent = new PDO($dsn . ';dbname=' . $sourceName . ';charset=utf8mb4', $ownerName, $ownerPassword, $options);
    $owner->exec("CREATE TABLE aa_preface (id INT PRIMARY KEY,body LONGTEXT) ENGINE=InnoDB;
        CREATE TABLE article_images (image_key BIGINT PRIMARY KEY,data MEDIUMBLOB NULL,small BLOB NULL,
          generated_payload MEDIUMBLOB AS (data) STORED,generated_length INT AS (OCTET_LENGTH(data)) VIRTUAL) ENGINE=InnoDB;
        CREATE TABLE media (media_key BIGINT UNSIGNED PRIMARY KEY,parent_id INT NOT NULL,payload LONGBLOB NOT NULL,tiny TINYBLOB NULL,
          fixed BINARY(4),variable VARBINARY(10),bits BIT(9),note VARCHAR(80) COMMENT 'Описание 雪 😀',
          generated_length BIGINT AS (OCTET_LENGTH(payload)) STORED,
          CHECK (OCTET_LENGTH(payload)>0),FOREIGN KEY(parent_id) REFERENCES aa_preface(id)) ENGINE=InnoDB;");
    $preface = str_repeat("prefix 雪\n", 500000); // Its hex SQL crosses the callback boundary before BLOB tables.
    $owner->prepare('INSERT INTO aa_preface VALUES(?,?)')->execute([0, $preface]); unset($preface);
    $large = str_repeat("\x00\xFF\x27\x5C\x0A\x01", 800000);
    $payloads = [
        'article_images|small|-2'=>"\0negative-key",
        'article_images|data|0'=>'', 'article_images|small|0'=>'',
        'article_images|data|7'=>"\0medium\xff", 'article_images|small|7'=>"small\nblob",
        'media|payload|1'=>$large, 'media|payload|18446744073709551615'=>"nonempty\0",
        'media|tiny|18446744073709551615'=>'',
    ];
    $insert = $owner->prepare('INSERT INTO article_images(image_key,data,small) VALUES(?,?,?)');
    $insert->execute(['-2', null, $payloads['article_images|small|-2']]); $insert->execute(['0', '', '']);
    $insert->execute(['7', $payloads['article_images|data|7'], $payloads['article_images|small|7']]);
    $insert = $owner->prepare("INSERT INTO media(media_key,parent_id,payload,tiny,fixed,variable,bits,note) VALUES(?,0,?,?,?, ?,b'100000001',?)");
    $insert->execute(['1', $large, null, "\0\xff", "\0\x01", "ordinary X'' text 雪"]);
    $insert->execute(['18446744073709551615', $payloads['media|payload|18446744073709551615'], '', "ab", '', 'second row']);
    $before = externalBlobFingerprint($owner);
    $owner->exec("SET time_zone='+03:00'");
    $template = ''; $chunks = []; $readOnly = false;
    $metadata = at_admin_export_database($owner, static function (string $chunk) use (&$template, &$chunks, &$readOnly, $owner): void {
        $template .= $chunk; $chunks[] = strlen($chunk);
        if (!$readOnly) {
            try { $owner->exec('UPDATE aa_preface SET id=id WHERE id=0'); }
            catch (PDOException $error) {
                $code = (int) ($error->errorInfo[1] ?? 0);
                if ($code === 1792) $readOnly = true;
                elseif ($code !== 2014) throw $error; // A streaming cursor is still active until the last callback.
            }
        }
    }, true);
    externalBlobCheck($readOnly, 'The same connection remains in a database-enforced READ ONLY transaction while emitting');
    externalBlobCheck(!$owner->inTransaction() && $owner->query('SELECT @@time_zone')->fetchColumn() === '+03:00', 'Export releases its snapshot and restores the original session time zone');
    externalBlobCheck($metadata['table_count'] === 3 && $metadata['total_rows'] === 6 && count($metadata['external_blobs']) === count($payloads), 'Both BLOB tables and all ordinary rows/counts are preserved');
    externalBlobCheck(max($chunks) <= AT_ADMIN_EXPORT_DB_CHUNK && count($chunks) > 1, 'External SQL templates preserve the existing bounded callback contract');
    externalBlobCheck(!str_contains($template, strtoupper(bin2hex(substr($large, 0, 1000)))), 'Large BLOB bytes are absent from the SQL template');
    externalBlobCheck(str_contains($template, "X'00FF0000'") && str_contains($template, "X'0001'") && str_contains($template, "X'0101'"), 'BINARY, VARBINARY and BIT remain inline rather than becoming deferred BLOBs');
    $references = $metadata['external_blobs'];
    externalBlobCheck(!array_filter($references, static fn(array $reference): bool => str_starts_with($reference['column'], 'generated_') || ($reference['primary_key']['value'] === '-2' && $reference['column'] === 'data')), 'Generated BLOBs are omitted from INSERTs; nullable BLOBs remain NULL without a reference');
    externalBlobCheck(count(array_filter($references, static fn(array $reference): bool => $reference['primary_key']['value'] === '-2')) === 1, 'A signed negative primary key is preserved losslessly in a deferred row address');
    externalBlobCheck(count(array_filter($references, static fn(array $reference): bool => $reference['bytes'] === 0)) === 3, 'Zero-byte BLOBs are distinct deferred objects with the SHA256 of empty bytes');
    externalBlobCheck(array_column(array_column(array_filter($references, static fn(array $reference): bool => $reference['table'] === 'media'), 'primary_key'), 'name') === ['media_key','media_key','media_key'], 'The sole integer primary key need not be named id');
    $hydrated = externalBlobHydrate($template, $references, $payloads);
    externalBlobRestoreFixture($target, $hydrated);
    externalBlobCheck(externalBlobFingerprint($target) === $before, 'Hydrated SQL preserves every column fingerprint, generated value, CHECK constraint, FK, NULL, zero BLOB and unsigned BIGINT key');
    externalBlobCheck(externalBlobFingerprint($owner) === $before, 'Successful external export never writes source row values');
    foreach ($metadata['tables'] as $table) externalBlobCheck(strlen($table['ddl_sha256']) === 64 && strlen($table['schema_sha256']) === 64, 'Exact and structural DDL evidence are retained');

    $inlineSql = ''; $inline = at_admin_export_database($owner, static function (string $chunk) use (&$inlineSql): void { $inlineSql .= $chunk; });
    externalBlobCheck(!array_key_exists('external_blobs', $inline), 'The default two-argument API preserves the old metadata contract');
    externalBlobRestoreFixture($target, $inlineSql);
    externalBlobCheck(externalBlobFingerprint($target) === $before, 'The original inline export still restores exactly');
    unset($inlineSql, $hydrated, $template);

    $changed = false; $consistentTemplate = '';
    $snapshot = at_admin_export_database($owner, static function (string $chunk) use (&$consistentTemplate, &$changed, $concurrent): void {
        $consistentTemplate .= $chunk;
        if (!$changed) {
            $concurrent->exec("UPDATE article_images SET data=X'6368616E676564',small=X'6368616E676564' WHERE image_key=7; INSERT INTO article_images(image_key,data,small) VALUES(9,X'6E6577',NULL)");
            $changed = true;
        }
    }, true);
    externalBlobCheck($changed && count($snapshot['external_blobs']) === count($payloads), 'A concurrent insert after the snapshot is excluded even when it commits before the BLOB table is read');
    externalBlobCheck($snapshot['external_blobs'] === $references, 'Deferred row IDs, offsets, sizes and hashes all come from the same repeatable-read snapshot');
    externalBlobRestoreFixture($target, externalBlobHydrate($consistentTemplate, $snapshot['external_blobs'], $payloads));
    externalBlobCheck(externalBlobFingerprint($target) === $before, 'Snapshot BLOB bytes plus original metadata reconstruct the pre-concurrent state exactly');

    foreach ([
        'no_primary' => 'CREATE TABLE no_primary (data BLOB) ENGINE=InnoDB',
        'compound_primary' => 'CREATE TABLE compound_primary (a INT,b INT,data BLOB,PRIMARY KEY(a,b)) ENGINE=InnoDB',
        'text_primary' => 'CREATE TABLE text_primary (key_name VARCHAR(20) PRIMARY KEY,data BLOB) ENGINE=InnoDB',
    ] as $table => $ddl) {
        $owner->exec($ddl); $emitted = 0; $rejected = false;
        try { at_admin_export_database($owner, static function (string $chunk) use (&$emitted): void { $emitted += strlen($chunk); }, true); }
        catch (RuntimeException $error) { $rejected = true; }
        externalBlobCheck($rejected && $emitted === 0 && !$owner->inTransaction(), 'Unsupported BLOB row addressing fails before any template bytes: ' . $table);
        $owner->exec('DROP TABLE ' . at_admin_export_db_ident($table));
    }
    $unchanged = externalBlobFingerprint($owner); $failed = false;
    try { at_admin_export_database($owner, static function (string $chunk): void { throw new RuntimeException('Synthetic downstream failure.'); }, true); }
    catch (RuntimeException $error) { $failed = true; }
    externalBlobCheck($failed && !$owner->inTransaction() && externalBlobFingerprint($owner) === $unchanged, 'Downstream failures roll back read-only state without changing the source');
    echo 'OK: ', $checks, " isolated MySQL external-BLOB snapshot checks\n";
} finally {
    $owner = null; $target = null; $concurrent = null;
    foreach ([$sourceName, $targetName] as $name) $admin->exec('DROP DATABASE IF EXISTS ' . at_admin_export_db_ident($name));
    $admin->exec('DROP USER IF EXISTS ' . $admin->quote($ownerName) . "@'%'");
}
