<?php
/** Read imported platform SEO overrides without creating tables or registering pages. */
declare(strict_types=1);

/** @return array<string,string> */
function at_standalone_seo_row(string $key): array
{
    if (!function_exists('db')) return [];
    try {
        $query = db()->prepare('SELECT title, h1, description, canonical FROM seo_meta WHERE page_key = ?');
        $query->execute([mb_substr($key, 0, 191)]);
        $row = $query->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? array_map(static fn(mixed $value): string => (string) $value, $row) : [];
    } catch (Throwable $error) {
        // A new installation may not have the optional imported platform tables.
        return [];
    }
}

/** Only this public branding field is read; scripts, integrations and model tokens are not. */
function at_standalone_seo_site_name(): string
{
    if (!function_exists('db')) return '';
    try {
        $query = db()->prepare("SELECT v FROM site_settings WHERE k = 'site_name'");
        $query->execute();
        $name = $query->fetchColumn();
        return $name === false ? '' : trim((string) $name);
    } catch (Throwable $error) {
        return '';
    }
}

/** Allow explicit HTTP(S) canonical targets, including manually chosen external sites. */
function at_standalone_seo_canonical(string $url): string
{
    $url = trim($url);
    if ($url === '' || preg_match('~[\x00-\x20<>"\'\\\\]~', $url)) return '';
    if (str_starts_with($url, '/') && !str_starts_with($url, '//')) return at_abs($url);
    $parts = parse_url($url);
    if (!is_array($parts) || !in_array(strtolower((string) ($parts['scheme'] ?? '')), ['http', 'https'], true)
        || empty($parts['host']) || isset($parts['user']) || isset($parts['pass'])) return '';
    return $url;
}

/**
 * Resolve only public metadata before the layout prints title, canonical and OG.
 * Deliberately do not define sg_head(): that would enable at_seo_sync() writes.
 *
 * @param array<string,mixed> $defaults Already computed page defaults.
 * @return array<string,mixed>
 */
function at_standalone_seo_options(array $defaults): array
{
    $key = (string) ($defaults['key'] ?? (trim(at_current_path(), '/') ?: 'home'));
    $row = at_standalone_seo_row($key);
    $title = trim($row['title'] ?? '') !== '' ? $row['title'] : (string) ($defaults['title'] ?? ATOUR_SITE_NAME);
    $description = trim($row['description'] ?? '') !== '' ? $row['description'] : (string) ($defaults['description'] ?? '');
    $canonical = at_standalone_seo_canonical((string) ($row['canonical'] ?? ''))
        ?: at_standalone_seo_canonical((string) ($defaults['canonical'] ?? ''))
        ?: at_abs(at_current_path());
    $site = at_standalone_seo_site_name();
    if ($site !== '' && $title !== '' && mb_stripos($title, $site) === false) $title .= ' — ' . $site;
    elseif ($title === '' && $site !== '') $title = $site;
    return array_replace($defaults, ['title' => $title, 'description' => $description, 'canonical' => $canonical,
        'siteName' => $site !== '' ? $site : ATOUR_SITE_NAME]);
}

/** Same limited inline H1 vocabulary as the imported admin schema, with no executable attributes. */
function at_standalone_seo_h1_markup(string $h1): string
{
    $h1 = html_entity_decode($h1, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $out = htmlspecialchars($h1, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $out = preg_replace('~&lt;(/?)(em|strong|b|i|mark|small|sup|sub)&gt;~i', '<$1$2>', $out) ?? $out;
    $out = preg_replace('~&lt;br\s*/?&gt;~i', '<br>', $out) ?? $out;
    $out = preg_replace('~&lt;span class=&quot;([a-z0-9 _-]{1,60})&quot;&gt;~i', '<span class="$1">', $out) ?? $out;
    return str_ireplace('&lt;/span&gt;', '</span>', $out);
}

if (!function_exists('sg_h1')) {
    /** Read-only compatibility for native page headings; no first-visit UPDATE. */
    function sg_h1(string $key = '', string $default = ''): string
    {
        $key = $key !== '' ? $key : (trim(at_current_path(), '/') ?: 'home');
        $default = $default !== '' ? $default : ATOUR_SITE_NAME;
        $row = at_standalone_seo_row($key);
        $h1 = trim($row['h1'] ?? '') !== '' ? $row['h1'] : $default;
        $site = at_standalone_seo_site_name();
        if ($site !== '') {
            $name = preg_quote($site, '~');
            $separator = '\s*[—\-–|:·]\s*';
            $h1 = (string) preg_replace('~^' . $name . $separator . '~ui', '', $h1);
            $h1 = (string) preg_replace('~' . $separator . $name . '\s*$~ui', '', $h1);
        }
        return at_standalone_seo_h1_markup(trim($h1));
    }
}
