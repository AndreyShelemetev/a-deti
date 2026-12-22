<?php
/** Visual-editor links and a host-only UI hint; platform access is checked by the platform. */
declare(strict_types=1);

/** @return array{project:int,panel:string,url:string}|null */
function adm_editor_metadata(?string $root = null): ?array
{
    $root ??= defined('ATOUR_ROOT') ? ATOUR_ROOT : dirname(__DIR__, 2);
    $project = @file_get_contents($root . '/.sg-project');
    $panel = @file_get_contents($root . '/.sg-panel');
    if ($project === false || $panel === false) return null;
    $project = trim($project);
    $panel = strtolower(trim($panel));
    if (!preg_match('~^[1-9][0-9]*$~D', $project)) return null;
    $id = filter_var($project, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if ($id === false || strlen($panel) > 253 || !str_contains($panel, '.')
        || !filter_var($panel, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)) return null;
    return ['project' => $id, 'panel' => $panel, 'url' => 'https://' . $panel . '/projects/' . $id . '/editor'];
}

/** A supplied public-page path is encoded as one query value, never as a destination host. */
function adm_editor_url(?string $path = null, ?string $root = null): string
{
    $metadata = adm_editor_metadata($root);
    if ($metadata === null) return '';
    if ($path === null) return $metadata['url'];
    if (!str_starts_with($path, '/') || str_starts_with($path, '//') || preg_match('~[\\\\\x00-\x1f\x7f]~', $path)) $path = '/';
    return $metadata['url'] . '?path=' . rawurlencode($path);
}

/** Omitting domain deliberately scopes creation and removal to this exact site host. */
function adm_editor_hint_options(bool $delete = false, ?int $now = null): array
{
    $now ??= time();
    return ['expires' => $now + ($delete ? -3600 : 14 * 86400), 'path' => '/', 'secure' => true,
        'httponly' => true, 'samesite' => 'Lax'];
}

/** This is only a display hint: no session, password or platform identity is changed. */
function adm_editor_hint_write(bool $delete = false): bool
{
    if (!$delete && (!function_exists('adm_user') || adm_user() === null || adm_editor_metadata() === null)) return false;
    if (headers_sent()) return false;
    return setcookie('sg_panel', $delete ? '' : '1', adm_editor_hint_options($delete));
}
