<?php
/** Read-only MySQL table snapshot streamed as SQL; no HTTP, filesystem or application bootstrap. */
declare(strict_types=1);

const AT_ADMIN_EXPORT_DB_CHUNK = 8 * 1024 * 1024;

function at_admin_export_db_ident(string $name): string
{
    if ($name === '' || str_contains($name, "\0")) throw new RuntimeException('Invalid database identifier.');
    return '`' . str_replace('`', '``', $name) . '`';
}

/** Ignore only the mutable table AUTO_INCREMENT counter, not comments or quoted expressions. */
function at_admin_export_db_structural_ddl(string $ddl): string
{
    $tokens = preg_split('~((?:\'(?:[^\'\\\\]|\\\\.|\'\')*\')|(?:"(?:[^"\\\\]|\\\\.|"")*")|(?:`(?:[^`]|``)*`))~s', $ddl, -1, PREG_SPLIT_DELIM_CAPTURE);
    if ($tokens === false) throw new RuntimeException('Cannot compare database definitions.');
    foreach ($tokens as $index => &$token) {
        if ($index % 2 === 0) $token = (string) preg_replace('~\bAUTO_INCREMENT\s*=\s*\d+\b~i', 'AUTO_INCREMENT=<counter>', $token);
    }
    unset($token);
    return implode('', $tokens);
}

/** @return array{ddl:string,columns:array} */
function at_admin_export_db_table(PDO $pdo, string $database, string $table): array
{
    $row = $pdo->query('SHOW CREATE TABLE ' . at_admin_export_db_ident($table))->fetch(PDO::FETCH_NUM);
    if (!is_array($row) || !is_string($row[1] ?? null)) throw new RuntimeException('A table definition could not be read.');
    if (preg_match('~\)\s*(?:[^\'"`]|\'(?:[^\'\\\\]|\\\\.)*\'|"(?:[^"\\\\]|\\\\.)*")*\bWITH\s+SYSTEM\s+VERSIONING\s*$~is', $row[1])) throw new RuntimeException('System-versioned history requires a different complete export method.');
    $query = $pdo->prepare('SELECT COLUMN_NAME, DATA_TYPE, EXTRA, GENERATION_EXPRESSION FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=? AND TABLE_NAME=? ORDER BY ORDINAL_POSITION');
    $query->execute([$database, $table]);
    $columns = $query->fetchAll(PDO::FETCH_ASSOC);
    $query->closeCursor();
    if (!$columns) throw new RuntimeException('A table has no readable column metadata.');
    $supported = ['tinyint','smallint','mediumint','int','integer','bigint','decimal','numeric','float','double','real','bit',
        'date','datetime','timestamp','time','year','char','varchar','binary','varbinary','tinyblob','blob','mediumblob','longblob',
        'tinytext','text','mediumtext','longtext','enum','set','json'];
    foreach ($columns as &$column) {
        $type = strtolower((string) $column['DATA_TYPE']);
        if (!in_array($type, $supported, true)) throw new RuntimeException('The schema has an unsupported column type; a complete export cannot be guaranteed.');
        $column['binary'] = in_array($type, ['binary','varbinary','tinyblob','blob','mediumblob','longblob','bit'], true);
        $column['generated'] = trim((string) ($column['GENERATION_EXPRESSION'] ?? '')) !== ''
            || (bool) preg_match('~\b(?:VIRTUAL|STORED)\s+GENERATED\b~i', (string) ($column['EXTRA'] ?? ''));
    }
    unset($column);
    return ['ddl' => $row[1], 'columns' => $columns];
}

/** @return array<string,array{ddl:string,columns:array}> */
function at_admin_export_db_schema(PDO $pdo, string $database): array
{
    $query = $pdo->prepare('SELECT TABLE_NAME, TABLE_TYPE, ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=? ORDER BY TABLE_NAME');
    $query->execute([$database]);
    $tables = $query->fetchAll(PDO::FETCH_ASSOC);
    $query->closeCursor();
    foreach ($tables as $table) {
        if ($table['TABLE_TYPE'] !== 'BASE TABLE') throw new RuntimeException('Views are not supported by this table-only export.');
        if (strcasecmp((string) $table['ENGINE'], 'InnoDB') !== 0) throw new RuntimeException('Non-InnoDB tables prevent a consistent read-only snapshot.');
    }
    foreach (['TRIGGERS'=>'TRIGGER_SCHEMA', 'EVENTS'=>'EVENT_SCHEMA', 'ROUTINES'=>'ROUTINE_SCHEMA'] as $object => $column) {
        $query = $pdo->prepare('SELECT COUNT(*) FROM information_schema.' . $object . ' WHERE ' . $column . '=?');
        $query->execute([$database]);
        $count = (int) $query->fetchColumn(); $query->closeCursor();
        if ($count !== 0) throw new RuntimeException('Triggers, events or routines require a different complete export method.');
    }
    $query = $pdo->prepare('SELECT COUNT(*) FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA=? AND REFERENCED_TABLE_SCHEMA IS NOT NULL AND REFERENCED_TABLE_SCHEMA<>?');
    $query->execute([$database, $database]);
    $externalReferences = (int) $query->fetchColumn(); $query->closeCursor();
    if ($externalReferences !== 0) throw new RuntimeException('Cross-database foreign keys prevent a standalone table export.');
    $schema = [];
    foreach ($tables as $table) $schema[$table['TABLE_NAME']] = at_admin_export_db_table($pdo, $database, (string) $table['TABLE_NAME']);
    return $schema;
}

/** Assert that metadata visibility covers all objects, rather than silently accepting hidden objects. */
function at_admin_export_db_privileges(PDO $pdo, string $database): void
{
    $grants = $pdo->query('SHOW GRANTS FOR CURRENT_USER')->fetchAll(PDO::FETCH_COLUMN);
    foreach ($grants as $grant) {
        if (!preg_match('~^GRANT ALL PRIVILEGES ON (\*|`(?:[^`]|``)*`)\.\* TO\b~i', (string) $grant, $match)) continue;
        if ($match[1] === '*') return;
        $name = str_replace('``', '`', substr($match[1], 1, -1));
        // SHOW GRANTS may escape the literal database underscores or percent signs.
        $name = str_replace(['\\_', '\\%'], ['_', '%'], $name);
        if ($name === $database) return;
    }
    throw new RuntimeException('Schema-wide direct privileges are required to attest complete object visibility.');
}

/** A deferred BLOB must have an unambiguous lossless row address for later authenticated reads. */
function at_admin_export_db_blob_primary(PDO $pdo, string $database, string $table, array $columns): string
{
    $query = $pdo->prepare("SELECT COLUMN_NAME FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA=? AND TABLE_NAME=? AND CONSTRAINT_NAME='PRIMARY' ORDER BY ORDINAL_POSITION");
    $query->execute([$database, $table]);
    $keys = $query->fetchAll(PDO::FETCH_COLUMN);
    $query->closeCursor();
    if (count($keys) === 1) {
        foreach ($columns as $column) {
            if ($column['COLUMN_NAME'] === $keys[0] && !$column['generated']
                && in_array(strtolower((string) $column['DATA_TYPE']), ['tinyint','smallint','mediumint','int','integer','bigint'], true)) return (string) $keys[0];
        }
    }
    throw new RuntimeException('External BLOB export requires a single non-generated integer primary key.');
}

/**
 * $emit receives a continuous SQL byte stream in pieces no larger than 8 MiB.
 * A large INSERT can span several callback calls. The caller must not mark an
 * archive complete if this function throws. No source table or schema is written.
 * With $externalBlobs, non-NULL BLOBs are three-byte X'' placeholders addressed
 * by absolute byte offsets. This template MUST be hydrated before SQL import.
 *
 * @return array{database:string,table_count:int,total_rows:int,tables:array,private_lead_files:array,external_blobs?:array}
 */
function at_admin_export_database(PDO $pdo, callable $emit, bool $externalBlobs = false): array
{
    if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'mysql') throw new RuntimeException('A MySQL PDO connection is required.');
    if ($pdo->inTransaction()) throw new RuntimeException('Export requires a dedicated connection without an active transaction.');
    $database = (string) $pdo->query('SELECT DATABASE()')->fetchColumn();
    if ($database === '') throw new RuntimeException('No source database is selected.');
    at_admin_export_db_privileges($pdo, $database);
    $session = $pdo->query('SELECT @@SESSION.character_set_client AS client, @@SESSION.character_set_results AS results, @@SESSION.collation_connection AS collation, @@SESSION.time_zone AS timezone')->fetch(PDO::FETCH_ASSOC);
    try { $isolation = (string) $pdo->query('SELECT @@SESSION.transaction_isolation')->fetchColumn(); }
    catch (PDOException $error) { $isolation = (string) $pdo->query('SELECT @@SESSION.tx_isolation')->fetchColumn(); }
    $buffered = $pdo->getAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY);
    $stringified = $pdo->getAttribute(PDO::ATTR_STRINGIFY_FETCHES);
    $started = false; $buffer = ''; $position = 0;
    $write = static function (string $fragment) use ($emit, &$buffer, &$position): void {
        $offset = 0; $length = strlen($fragment);
        if ($length > PHP_INT_MAX - $position) throw new RuntimeException('SQL export byte offsets exceed the supported integer range.');
        $position += $length;
        while ($offset < $length) {
            $take = min(AT_ADMIN_EXPORT_DB_CHUNK - strlen($buffer), $length - $offset);
            $buffer .= substr($fragment, $offset, $take); $offset += $take;
            if (strlen($buffer) === AT_ADMIN_EXPORT_DB_CHUNK) { $emit($buffer); $buffer = ''; }
        }
    };
    try {
        $pdo->exec('SET NAMES utf8mb4');
        $pdo->exec("SET SESSION time_zone='+00:00'");
        $pdo->exec('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        $pdo->exec('START TRANSACTION WITH CONSISTENT SNAPSHOT, READ ONLY');
        $started = true;
        $schema = at_admin_export_db_schema($pdo, $database);
        $blobColumns = []; $blobPrimaries = [];
        if ($externalBlobs) {
            foreach ($schema as $table => $definition) {
                foreach ($definition['columns'] as $column) {
                    if (!$column['generated'] && in_array(strtolower((string) $column['DATA_TYPE']), ['tinyblob','blob','mediumblob','longblob'], true)) $blobColumns[$table][$column['COLUMN_NAME']] = true;
                }
                if (isset($blobColumns[$table])) $blobPrimaries[$table] = at_admin_export_db_blob_primary($pdo, $database, $table, $definition['columns']);
            }
        }
        $result = ['database'=>$database, 'table_count'=>count($schema), 'total_rows'=>0, 'tables'=>[],
            'private_lead_files'=>['table_present'=>isset($schema['lead_files']), 'count'=>0, 'references'=>[]]];
        if ($externalBlobs) $result['external_blobs'] = [];
        $write("-- Read-only application table snapshot\nSET @AT_OLD_SQL_MODE=@@SQL_MODE;\nSET @AT_OLD_TIME_ZONE=@@TIME_ZONE;\nSET @AT_OLD_FOREIGN_KEY_CHECKS=@@FOREIGN_KEY_CHECKS;\nSET NAMES utf8mb4;\nSET TIME_ZONE='+00:00';\nSET SQL_MODE='NO_AUTO_VALUE_ON_ZERO';\nSET FOREIGN_KEY_CHECKS=0;\n");
        foreach ($schema as $table => $definition) {
            $ident = at_admin_export_db_ident($table);
            $columns = array_values(array_filter($definition['columns'], static fn(array $column): bool => !$column['generated']));
            $names = array_column($columns, 'COLUMN_NAME');
            if ($table === 'lead_files' && (!in_array('path', $names, true) || !in_array('size', $names, true))) throw new RuntimeException('Lead attachment reference metadata is incomplete.');
            $write('DROP TABLE IF EXISTS ' . $ident . ";\n" . $definition['ddl'] . ";\n");
            $select = [];
            foreach ($columns as $column) {
                $name = at_admin_export_db_ident($column['COLUMN_NAME']);
                // Force server-side text representation: PDO's native DOUBLE->PHP
                // float->string conversion can otherwise discard significant digits.
                $select[] = (isset($blobColumns[$table][$column['COLUMN_NAME']])
                    ? "CONCAT(OCTET_LENGTH(" . $name . "),':',LOWER(SHA2(" . $name . ',256)))'
                    : ($column['binary'] ? 'HEX(' . $name . ')' : 'CAST(' . $name . ' AS CHAR CHARACTER SET utf8mb4)')) . ' AS ' . $name;
            }
            $pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, false);
            $pdo->setAttribute(PDO::ATTR_STRINGIFY_FETCHES, true);
            $query = $pdo->query('SELECT ' . ($select ? implode(',', $select) : '1') . ' FROM ' . $ident);
            $rows = 0;
            try {
                while (($row = $query->fetch(PDO::FETCH_ASSOC)) !== false) {
                    $primary = $blobPrimaries[$table] ?? null;
                    if ($primary !== null && (!is_string($row[$primary]) || !preg_match('~^-?(?:0|[1-9][0-9]*)$~D', $row[$primary]))) throw new RuntimeException('An external BLOB primary key was not fetched losslessly as an integer string.');
                    if ($table === 'lead_files') {
                        $path = $row['path']; $size = $row['size'];
                        if (!is_string($path) || $path === '' || !is_string($size) || !ctype_digit($size) || strlen($size) > strlen((string) PHP_INT_MAX) || (strlen($size) === strlen((string) PHP_INT_MAX) && strcmp($size, (string) PHP_INT_MAX) > 0)) throw new RuntimeException('A lead attachment has an invalid path or size.');
                        $result['private_lead_files']['references'][] = ['path'=>$path, 'size'=>(int) $size];
                    }
                    $write('INSERT INTO ' . $ident . ' (' . implode(',', array_map('at_admin_export_db_ident', $names)) . ') VALUES (');
                    foreach ($columns as $index => $column) {
                        if ($index > 0) $write(',');
                        $value = $row[$column['COLUMN_NAME']];
                        if ($value === null) { $write('NULL'); continue; }
                        if (!is_string($value)) throw new RuntimeException('A database value was not fetched losslessly as a string.');
                        if (isset($blobColumns[$table][$column['COLUMN_NAME']])) {
                            if (!preg_match('~^(0|[1-9][0-9]*):([a-f0-9]{64})$~D', $value, $blob)
                                || strlen($blob[1]) > strlen((string) PHP_INT_MAX)
                                || (strlen($blob[1]) === strlen((string) PHP_INT_MAX) && strcmp($blob[1], (string) PHP_INT_MAX) > 0)) throw new RuntimeException('An external BLOB has invalid byte-length or digest metadata.');
                            $result['external_blobs'][] = ['table'=>$table, 'column'=>$column['COLUMN_NAME'],
                                'primary_key'=>['name'=>$primary, 'value'=>$row[$primary]], 'offset'=>$position,
                                'bytes'=>(int) $blob[1], 'sha256'=>$blob[2]];
                            $write("X''");
                        } elseif ($column['binary']) {
                            if (!ctype_xdigit($value) && $value !== '') throw new RuntimeException('A binary database value could not be represented losslessly.');
                            $hex = strlen($value) % 2 ? '0' . $value : $value;
                            $write("X'" . $hex . "'");
                        } else {
                            $write("CONVERT(X'" . bin2hex($value) . "' USING utf8mb4)");
                        }
                    }
                    $write(");\n"); $rows++;
                }
            } finally {
                $query->closeCursor();
                $pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, $buffered);
            }
            $result['tables'][] = ['name'=>$table, 'rows'=>$rows, 'ddl_sha256'=>hash('sha256', $definition['ddl']),
                'schema_sha256'=>hash('sha256', at_admin_export_db_structural_ddl($definition['ddl']))];
            $result['total_rows'] += $rows;
        }
        $result['private_lead_files']['count'] = count($result['private_lead_files']['references']);
        $after = at_admin_export_db_schema($pdo, $database);
        if (array_keys($after) !== array_keys($schema)) throw new RuntimeException('Database definitions changed during export; retry a fresh snapshot.');
        foreach ($schema as $table => $definition) {
            if (at_admin_export_db_structural_ddl($after[$table]['ddl']) !== at_admin_export_db_structural_ddl($definition['ddl']) || $after[$table]['columns'] !== $definition['columns']) throw new RuntimeException('Database definitions changed during export; retry a fresh snapshot.');
        }
        $write("SET FOREIGN_KEY_CHECKS=@AT_OLD_FOREIGN_KEY_CHECKS;\nSET SQL_MODE=@AT_OLD_SQL_MODE;\nSET TIME_ZONE=@AT_OLD_TIME_ZONE;\n");
        if ($buffer !== '') $emit($buffer);
        return $result;
    } finally {
        if ($started) $pdo->exec('ROLLBACK');
        $pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, $buffered);
        $pdo->setAttribute(PDO::ATTR_STRINGIFY_FETCHES, $stringified);
        $pdo->exec('SET SESSION time_zone=' . $pdo->quote((string) $session['timezone']));
        $allowedIsolation = str_replace('-', ' ', strtoupper($isolation));
        if (in_array($allowedIsolation, ['READ UNCOMMITTED','READ COMMITTED','REPEATABLE READ','SERIALIZABLE'], true)) $pdo->exec('SET SESSION TRANSACTION ISOLATION LEVEL ' . $allowedIsolation);
        $pdo->exec('SET SESSION character_set_client=' . $pdo->quote((string) $session['client']));
        $pdo->exec('SET SESSION character_set_results=' . ($session['results'] === null ? 'NULL' : $pdo->quote((string) $session['results'])));
        $pdo->exec('SET SESSION collation_connection=' . $pdo->quote((string) $session['collation']));
    }
}
