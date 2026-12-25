<?php
/** One reviewed repair for the spring copy; no photo is inferred from its age or season. */
declare(strict_types=1);

const AT_KOMOK_SPRING_PHOTO_REPAIR = 'repair.komok.spring.photos.20261203';

/** @return array<string,array{sha256:string,old:string,new:string}> */
function at_komok_spring_photo_repair_sources(): array
{
    return [
        'location' => ['sha256' => '762b234826756dd200e5588762590bc4c21e761d0de5e4fae0665af31c12bf58',
            'old' => 'https://a-deti.ru/upload/vote/16b/xk4xe3a3koxwnewi1pjayvivx05t07fm.jpg', 'new' => '/media.php?id=2230'],
        'residence' => ['sha256' => '37b9959da3da40ae53539f14c41e49ee0b6c133a4096c59c841f4bfa4de2ffa6',
            'old' => 'https://a-deti.ru/upload/vote/e61/v1surkceon85ivw0zi1dye06j1qoberl.webp', 'new' => '/media.php?id=2231'],
        'nutrition' => ['sha256' => '0b14fbc637d63c8cc93db49f9fb9cf67cf7c0d7e17c66757538033cf6ab582c6',
            'old' => 'https://a-deti.ru/upload/vote/a6a/kovieoqv3g65ksx9odawjqzfeufkntxf.PNG', 'new' => '/media.php?id=2232'],
        'infrastructure' => ['sha256' => '70521e4c7e608d77a19c82297cc1438cb5a52ddf3bed3b9ecbe4b3a874d5c0ad',
            'old' => 'https://a-deti.ru/upload/vote/d82/5hnln09vw5p6kq1e8pz4ru6urnnpry3o.jpg', 'new' => '/media.php?id=2233'],
        'programm' => ['sha256' => '2d0b409ae38aecd944f7385c35754e5da6992a58d2f54482a6014ecdc0762d74',
            'old' => 'https://a-deti.ru/upload/vote/195/2pnbiihvj2h4glb0v43jbbb3qdfq18zb.jpg', 'new' => '/media.php?id=2237'],
    ];
}

/** Remove the exact old image tag while preserving every other source byte. */
function at_komok_spring_photo_repair_html(string $html, array $source): ?string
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
 * Nothing is written outside the exact production copy. Changed sections are
 * skipped individually and reported, never regenerated from an old snapshot.
 * The existing settings table holds both rollback data and the one-time marker.
 *
 * @return array{status:string,applied:array,skipped:array}
 */
function at_komok_spring_photo_repair(PDO $pdo, int $project): array
{
    $none = ['status' => 'not_target', 'applied' => [], 'skipped' => []];
    if ($project !== 511) return $none;
    // Once applied, ordinary public requests read one indexed marker and take no locks.
    try {
        $get = $pdo->prepare('SELECT v FROM atour_settings WHERE k=?');
        $get->execute([AT_KOMOK_SPRING_PHOTO_REPAIR]);
        $previous = $get->fetchColumn();
    } catch (PDOException $error) { return ['status' => 'unavailable', 'applied' => [], 'skipped' => []]; }
    if ($previous !== false) {
        $saved = json_decode((string) $previous, true, 512, JSON_THROW_ON_ERROR);
        return ['status' => 'already', 'applied' => $saved['applied'] ?? [], 'skipped' => $saved['skipped'] ?? []];
    }
    $mysql = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
    // Missing tables are normal in a fresh installation; no DDL is performed here.
    foreach (['tours', 'tour_sections'] as $table) {
        try { $pdo->query('SELECT 1 FROM ' . $table . ' LIMIT 0'); }
        catch (PDOException $error) { return ['status' => 'unavailable', 'applied' => [], 'skipped' => []]; }
    }
    $nested = $pdo->inTransaction();
    $savepoint = 'komok_photo_repair_' . bin2hex(random_bytes(5));
    if ($nested) $pdo->exec('SAVEPOINT ' . $savepoint); else $pdo->beginTransaction();
    try {
        // All ordinary tour saves update the same parent row before its sections.
        $find = $pdo->prepare('SELECT * FROM tours WHERE id=71' . ($mysql ? ' FOR UPDATE' : ''));
        $find->execute(); $tour = $find->fetch(PDO::FETCH_ASSOC);
        if (!$tour || ($tour['slug'] ?? '') !== 'lager-komok-vesna' || ($tour['type'] ?? '') !== 'CAMP'
            || !in_array('SPRING', array_map('trim', explode(',', (string) ($tour['seasons'] ?? ''))), true)) {
            $result = $none;
        } else {
            $get = $pdo->prepare('SELECT v FROM atour_settings WHERE k=?');
            $get->execute([AT_KOMOK_SPRING_PHOTO_REPAIR]);
            $previous = $get->fetchColumn();
            if ($previous !== false) {
                $saved = json_decode((string) $previous, true, 512, JSON_THROW_ON_ERROR);
                $result = ['status' => 'already', 'applied' => $saved['applied'] ?? [], 'skipped' => $saved['skipped'] ?? []];
            } else {
                $select = $pdo->prepare('SELECT * FROM tour_sections WHERE tour_id=71 ORDER BY id' . ($mysql ? ' FOR UPDATE' : ''));
                $select->execute(); $rows = $select->fetchAll(PDO::FETCH_ASSOC);
                $byKey = [];
                foreach ($rows as $row) $byKey[(string) $row['skey']][] = $row;
                $changes = []; $skipped = [];
                foreach (at_komok_spring_photo_repair_sources() as $key => $source) {
                    $candidates = $byKey[$key] ?? [];
                    $row = count($candidates) === 1 ? $candidates[0] : null;
                    $after = $row !== null ? at_komok_spring_photo_repair_html((string) $row['html'], $source) : null;
                    if ($after === null) { $skipped[] = $key; continue; }
                    $changes[] = ['row' => $row, 'after' => $after];
                }
                $insert = $pdo->prepare('INSERT INTO atour_settings(k,v) VALUES(?,?)');
                $insert->execute([AT_KOMOK_SPRING_PHOTO_REPAIR . '.backup', json_encode([
                    'createdAt' => gmdate(DATE_ATOM), 'project' => 511, 'tour' => $tour, 'sections' => $rows,
                ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)]);
                $update = $pdo->prepare('UPDATE tour_sections SET html=? WHERE id=? AND tour_id=71 AND html=?');
                foreach ($changes as $change) {
                    $row = $change['row'];
                    $update->execute([$change['after'], $row['id'], $row['html']]);
                    if ($update->rowCount() !== 1) throw new RuntimeException('Photo repair encountered a changed section.');
                }
                $result = ['status' => $changes ? 'applied' : 'review_required', 'applied' => array_column(array_column($changes, 'row'), 'skey'), 'skipped' => $skipped];
                $insert->execute([AT_KOMOK_SPRING_PHOTO_REPAIR, json_encode($result, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)]);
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
