<?php
/** Exact map points are separate from the address shown to visitors. */
declare(strict_types=1);

/** Accept direct Yandex Maps links, including its /maps/-/ share links. */
function at_tour_map_url_normalize(string $value): string
{
    $value = trim(html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    if ($value === '' || strlen($value) > 2048 || preg_match('~[\x00-\x20\x7f<>"\'\\\\]~', $value) || preg_match('~%(?![a-f0-9]{2})~i', $value)) return '';
    $parts = parse_url($value);
    if (!is_array($parts) || strtolower((string) ($parts['scheme'] ?? '')) !== 'https' || isset($parts['user']) || isset($parts['pass']) || (isset($parts['port']) && $parts['port'] !== 443)) return '';
    $host = strtolower((string) ($parts['host'] ?? ''));
    if (!in_array($host, ['yandex.ru', 'yandex.com', 'maps.yandex.ru'], true)) return '';
    $path = (string) ($parts['path'] ?? '/');
    // Encoded separators, dot segments, and redirect endpoints are not map pages.
    $decodedPath = rawurldecode($path);
    if (preg_match('~[\x00-\x20\x7f\\\\%]~', $decodedPath) || str_contains($decodedPath, '//') || preg_match('~(?:^|/)(?:\.{1,2}|redirect|redir|away|clck|go)(?:/|$)~i', $decodedPath)) return '';
    if ($host === 'maps.yandex.ru') {
        if ($path !== '/' && !str_starts_with($path, '/maps/')) return '';
    } elseif (!str_starts_with($path, '/maps/')) return '';
    if (isset($parts['query'])) {
        foreach (explode('&', $parts['query']) as $pair) {
            [$key, $target] = array_pad(explode('=', $pair, 2), 2, '');
            $key = strtolower(rawurldecode($key));
            $target = rawurldecode($target);
            // Maps links do not need a destination URL or redirect instructions.
            if (preg_match('~(?:^|[\[_.-])(?:url|uri|redirect|redirect_uri|redirect_url|redirecturl|retpath|return|returnto|return_url|next|target|destination|continue)(?:$|[\]_.-])~', $key)
                || preg_match('~[\x00-\x1f\x7f\\\\]~', $key . $target)
                || preg_match('~^(?:[a-z][a-z0-9+.-]*:|//)~i', ltrim($target))) return '';
        }
    }
    return 'https://' . $host . $path
        . (isset($parts['query']) ? '?' . $parts['query'] : '')
        . (isset($parts['fragment']) ? '#' . $parts['fragment'] : '');
}

/** Child links override the parent's point; a blank child link inherits it. */
function at_tour_map_url(array $tour, string $location = ''): string
{
    $own = at_tour_map_url_normalize((string) ($tour['map_url'] ?? ''));
    if ($own !== '') return $own;
    $id = (int) ($tour['id'] ?? 0);
    $parent = $id > 0 ? at_tour_map_url_normalize(at_setting('tour.mapUrl.' . $id)) : '';
    if ($parent !== '') return $parent;
    return $location !== '' ? 'https://yandex.ru/maps/?text=' . rawurlencode($location) : '';
}

/** Call inside the parent editor transaction; no schema change is needed. */
function at_tour_map_setting_write(PDO $pdo, int $id, string $url): void
{
    $normalized = at_tour_map_url_normalize($url);
    if ($url !== '' && $normalized === '') throw new InvalidArgumentException('Укажите безопасную ссылку https://yandex.ru/maps/ на точку в Яндекс Картах.');
    $key = 'tour.mapUrl.' . $id;
    $pdo->prepare('DELETE FROM atour_settings WHERE k = ?')->execute([$key]);
    if ($normalized !== '') $pdo->prepare('INSERT INTO atour_settings(k,v) VALUES(?,?)')->execute([$key, $normalized]);
}
