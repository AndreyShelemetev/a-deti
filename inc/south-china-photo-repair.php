<?php
/** Remove the reviewed inherited Beijing hotel image from one South China copy. */
declare(strict_types=1);

const AT_SOUTH_CHINA_PHOTO_REPAIR = 'repair.south.china.description.photo.20261218';

/** @return array{sha256:string,old:string,new:string} */
function at_south_china_photo_repair_source(): array
{
    return [
        'sha256' => '22cf79ba0fbbc891d009d5d76a583fd82b50e3c476a043b8f82a06bc85063d4f',
        'old' => 'https://a-deti.ru/upload/vote/b76/fwd0n3c20lh18rc9io7dn0ho9ni0pab4.png',
        'new' => '/media.php?id=2809',
    ];
}

/** Remove only the old img tag; every other HTML byte, including links, survives. */
function at_south_china_photo_repair_html(string $html, array $source): ?string
{
    if (!hash_equals($source['sha256'], hash('sha256', $html))) return null;
    preg_match_all('~<img\b(?:[^\'"<>]|"[^"]*"|\'[^\']*\')*>~i', $html, $tags, PREG_OFFSET_CAPTURE);
    $old = []; $new = 0;
    foreach ($tags[0] as [$tag, $offset]) {
        if (!preg_match('~\ssrc\s*=\s*([\'"])(.*?)\1~is', $tag, $match)) continue;
        $src = html_entity_decode($match[2], ENT_QUOTES | ENT_HTML5, 'UTF-8');
        if ($src === $source['old']) $old[] = [$tag, $offset];
        if ($src === $source['new']) $new++;
    }
    if (count($old) !== 1 || $new !== 1) return null;
    return substr_replace($html, '', $old[0][1], strlen($old[0][0]));
}

/**
 * One production-only, snapshot-guarded change. This never updates the original
 * Beijing tour, galleries or programme HTML. An owner-edited source is retained
 * and marked for review. The settings backup and marker share the transaction.
 *
 * @return array{status:string,applied:array,skipped:array}
 */
function at_south_china_photo_repair(PDO $pdo, int $project): array
{
    $none = ['status' => 'not_target', 'applied' => [], 'skipped' => []];
    if ($project !== 511) return $none;
    try {
        $get = $pdo->prepare('SELECT v FROM atour_settings WHERE k=?');
        $get->execute([AT_SOUTH_CHINA_PHOTO_REPAIR]);
        $previous = $get->fetchColumn();
    } catch (PDOException $error) { return ['status' => 'unavailable', 'applied' => [], 'skipped' => []]; }
    if ($previous !== false) {
        $saved = json_decode((string) $previous, true, 512, JSON_THROW_ON_ERROR);
        return ['status' => 'already', 'applied' => $saved['applied'] ?? [], 'skipped' => $saved['skipped'] ?? []];
    }
    $mysql = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
    foreach (['tours', 'tour_sections'] as $table) {
        try { $pdo->query('SELECT 1 FROM ' . $table . ' LIMIT 0'); }
        catch (PDOException $error) { return ['status' => 'unavailable', 'applied' => [], 'skipped' => []]; }
    }
    $nested = $pdo->inTransaction();
    $savepoint = 'south_china_photo_repair_' . bin2hex(random_bytes(5));
    if ($nested) $pdo->exec('SAVEPOINT ' . $savepoint); else $pdo->beginTransaction();
    try {
        // Ordinary tour saves lock/update this parent before modifying sections.
        $find = $pdo->prepare('SELECT * FROM tours WHERE id=86' . ($mysql ? ' FOR UPDATE' : ''));
        $find->execute(); $tour = $find->fetch(PDO::FETCH_ASSOC);
        if (!$tour || ($tour['slug'] ?? '') !== 'ekskursionnyy-tur-v-pekin-copy' || ($tour['type'] ?? '') !== 'EXCURSION') {
            $result = $none;
        } else {
            // Recheck after the parent lock so concurrent requests apply once.
            $get = $pdo->prepare('SELECT v FROM atour_settings WHERE k=?' . ($mysql ? ' FOR UPDATE' : ''));
            $get->execute([AT_SOUTH_CHINA_PHOTO_REPAIR]);
            $previous = $get->fetchColumn();
            if ($previous !== false) {
                $saved = json_decode((string) $previous, true, 512, JSON_THROW_ON_ERROR);
                $result = ['status' => 'already', 'applied' => $saved['applied'] ?? [], 'skipped' => $saved['skipped'] ?? []];
            } else {
                $select = $pdo->prepare('SELECT * FROM tour_sections WHERE tour_id=86 ORDER BY id' . ($mysql ? ' FOR UPDATE' : ''));
                $select->execute(); $rows = $select->fetchAll(PDO::FETCH_ASSOC);
                $descriptions = array_values(array_filter($rows, static fn(array $row): bool => ($row['skey'] ?? '') === 'description'));
                $row = count($descriptions) === 1 ? $descriptions[0] : null;
                $after = $row !== null ? at_south_china_photo_repair_html((string) $row['html'], at_south_china_photo_repair_source()) : null;
                $insert = $pdo->prepare('INSERT INTO atour_settings(k,v) VALUES(?,?)');
                $insert->execute([AT_SOUTH_CHINA_PHOTO_REPAIR . '.backup', json_encode([
                    'createdAt' => gmdate(DATE_ATOM), 'project' => 511, 'tour' => $tour, 'sections' => $rows,
                ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)]);
                if ($after !== null) {
                    $update = $pdo->prepare('UPDATE tour_sections SET html=? WHERE id=? AND tour_id=86 AND skey=? AND html=?');
                    $update->execute([$after, $row['id'], 'description', $row['html']]);
                    if ($update->rowCount() !== 1) throw new RuntimeException('South China photo repair encountered a changed section.');
                    $result = ['status' => 'applied', 'applied' => ['description'], 'skipped' => []];
                } else {
                    $result = ['status' => 'review_required', 'applied' => [], 'skipped' => ['description']];
                }
                $insert->execute([AT_SOUTH_CHINA_PHOTO_REPAIR, json_encode($result, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)]);
            }
        }
        if ($nested) $pdo->exec('RELEASE SAVEPOINT ' . $savepoint); else $pdo->commit();
        return $result;
    } catch (Throwable $error) {
        if ($nested) { $pdo->exec('ROLLBACK TO SAVEPOINT ' . $savepoint); $pdo->exec('RELEASE SAVEPOINT ' . $savepoint); }
        elseif ($pdo->inTransaction()) $pdo->rollBack();
        throw $error;
    }
}
