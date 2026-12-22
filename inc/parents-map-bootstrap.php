<?php
/** Первичное наполнение новых полей; последующие изменения владельца не заменяются. */
declare(strict_types=1);

function at_parents_map_default(PDO $pdo, string $key, string $value): void
{
    $sql = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite'
        ? 'INSERT OR IGNORE INTO atour_settings(k,v) VALUES(?,?)'
        : 'INSERT IGNORE INTO atour_settings(k,v) VALUES(?,?)';
    $pdo->prepare($sql)->execute([$key, $value]);
}

function at_parents_map_bootstrap(PDO $pdo): void
{
    if (!at_subcamps_table_exists($pdo, 'atour_settings')) return;
    $changed = false;
    $get = $pdo->prepare('SELECT v FROM atour_settings WHERE k=?');
    $get->execute(['parents.faq.seed.20261119']);
    if ($get->fetchColumn() !== '1') {
        $file = __DIR__ . '/content/parents-faq-20261119.json';
        $raw = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
        if (is_array($raw) && $raw) {
            $items = at_parents_faq_normalize($raw);
            at_subcamps_transaction($pdo, static function () use ($pdo, $items): void {
                at_parents_map_default($pdo, 'parents.faq', json_encode($items, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
                at_parents_map_default($pdo, 'parents.faq.seed.20261119', '1');
            });
            $changed = true;
        }
    }
    $get->execute(['orlyonok.map.seed.20261119']);
    if ($get->fetchColumn() !== '1' && at_subcamps_table_exists($pdo, 'tours')) {
        $parent = $pdo->query("SELECT id FROM tours WHERE slug='vdts-orlyenok' AND legacy_id=213")->fetchColumn();
        if ($parent) {
            // Карточка организации подтверждена по официальному сайту и телефонам ВДЦ.
            $url = 'https://yandex.ru/maps/org/orlyonok/55552373167/?ll=38.822598%2C44.258104&z=14';
            at_subcamps_transaction($pdo, static function () use ($pdo, $parent, $url): void {
                at_parents_map_default($pdo, 'tour.mapUrl.' . (int) $parent, $url);
                at_parents_map_default($pdo, 'orlyonok.map.seed.20261119', '1');
            });
            $changed = true;
        }
    }
    if ($changed) at_settings(true);
}
