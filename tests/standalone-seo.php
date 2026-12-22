<?php
/** Imported SEO parity through the real layout, with read-only database enforcement. */
declare(strict_types=1);

if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) throw new RuntimeException('pdo_sqlite is required for this isolated test.');

final class StandaloneSeoFixturePdo extends PDO
{
    public bool $readOnly = false;
    public array $unexpected = [];
    public array $reads = [];

    public function __construct()
    {
        parent::__construct('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    }

    private function observe(string $sql): void
    {
        if (!$this->readOnly) return;
        if (!preg_match('~^\s*SELECT\b~i', $sql)) {
            $this->unexpected[] = $sql;
            throw new RuntimeException('The SEO request attempted a non-SELECT statement.');
        }
        $this->reads[] = $sql;
    }

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        $this->observe($query);
        return parent::prepare($query, $options);
    }

    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
    {
        $this->observe($query);
        return $fetchMode === null ? parent::query($query) : parent::query($query, $fetchMode, ...$fetchModeArgs);
    }

    public function exec(string $statement): int|false
    {
        $this->observe($statement);
        return parent::exec($statement);
    }
}

$database = new StandaloneSeoFixturePdo();
$database->exec('CREATE TABLE seo_meta (id INTEGER PRIMARY KEY, page_key VARCHAR(191) UNIQUE, label VARCHAR(191), title VARCHAR(255), h1 VARCHAR(255), description VARCHAR(500), canonical VARCHAR(500), updated_at TEXT);
    CREATE TABLE site_settings (k VARCHAR(64) PRIMARY KEY, v TEXT);
    CREATE TABLE atour_settings (k VARCHAR(64) PRIMARY KEY, v TEXT)');
$manualTitle = 'Пекин «для семьи» & <новый> "маршрут"';
$manualDescription = str_repeat('Описание & "кавычки". ', 19) . '<script>literal text</script>';
$manualCanonical = 'https://other.example.test/author-page/?a=1&b=two';
$brand = 'А-тур & друзья';
$insert = $database->prepare('INSERT INTO seo_meta VALUES(?,?,?,?,?,?,?,?)');
$insert->execute([1, 'home', 'Главная', $manualTitle, 'Клиентский <strong>H1</strong> — ' . $brand, $manualDescription, $manualCanonical, '2026-12-22']);
$insert->execute([2, 'empty-values', 'Пустые поля', '', '', '', '', '2026-12-22']);
$insert->execute([3, 'unsafe-canonical', 'Некорректная ссылка', 'Обычный заголовок', '', 'Обычное описание', 'javascript:alert(1)', '2026-12-22']);
$insert->execute([4, 'relative-canonical', 'Своя страница', 'Заголовок ' . $brand, '', 'Описание', '/owner-path/?a=1&b=2', '2026-12-22']);
$insert->execute([5, 'h1-markup', 'Форматирование', '', '<em>Ручной</em> <span class="blue">заголовок</span><img src=x onerror=alert(1)><script>alert(2)</script><span class="blue" onclick="alert(3)">текст</span>', '', '', '2026-12-22']);
$insert->execute([6, "quote'key", 'Подготовленный запрос', 'Точный ключ', '', '', '', '2026-12-22']);
$settings = $database->prepare('INSERT INTO site_settings VALUES(?,?)');
$settings->execute(['site_name', $brand]);
$settings->execute(['custom_head', '<script>UNSAFE_FROM_SETTINGS</script>']);
$settings->execute(['model_api_token', 'SECRET_SHOULD_STAY_PRIVATE']);
$settings->execute(['smtp_password', 'SMTP_SECRET_SHOULD_STAY_PRIVATE']);
$database->exec('PRAGMA query_only=ON');
$database->readOnly = true;

function db(): PDO
{
    global $database;
    if (!$database instanceof PDO) throw new PDOException('No database in this fixture.');
    return $database;
}
function seoState(PDO $pdo): array
{
    $result = [];
    foreach (['seo_meta', 'site_settings', 'atour_settings'] as $table) $result[$table] = $pdo->query('SELECT * FROM ' . $table . ' ORDER BY 1')->fetchAll();
    return $result;
}
$before = seoState($database);
putenv('AT_STANDALONE=1');
$_SERVER['HTTP_HOST'] = 'preview.example.test:8443';
$_SERVER['HTTPS'] = 'on';
$_SERVER['SERVER_PORT'] = '8443';
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['REQUEST_URI'] = '/tour/current/?utm_source=ignored';
require dirname(__DIR__) . '/inc/standalone/bootstrap.php';
require dirname(__DIR__) . '/inc/layout.php';

$checks = 0;
function seoCheck(bool $ok, string $message): void
{
    global $checks;
    if (!$ok) throw new RuntimeException($message);
    $checks++;
}
function seoRender(array $options): string
{
    ob_start();
    try { at_page_start($options); return (string) ob_get_contents(); }
    finally { ob_end_clean(); }
}
function seoDocument(string $html): DOMXPath
{
    $doc = new DOMDocument(); $previous = libxml_use_internal_errors(true);
    $doc->loadHTML('<?xml encoding="UTF-8">' . $html);
    libxml_clear_errors(); libxml_use_internal_errors($previous);
    return new DOMXPath($doc);
}
function seoValue(DOMXPath $xpath, string $query, ?string $attribute = null): string
{
    $node = $xpath->query($query)->item(0);
    return $node === null ? '' : ($attribute === null ? $node->textContent : $node->getAttribute($attribute));
}

seoCheck(!function_exists('sg_head'), 'Standalone SEO never enables the platform sg_head/synchronization path');
$html = seoRender(['key'=>'home', 'title'=>'Заголовок из кода', 'description'=>'Описание из кода', 'canonical'=>'/code-path/']);
$head = seoDocument($html);
$expectedTitle = $manualTitle . ' — ' . $brand;
seoCheck(seoValue($head, '//title') === $expectedTitle, 'Imported manual title and centralized brand suffix are used');
seoCheck(seoValue($head, '//meta[@name="description"]', 'content') === $manualDescription, 'The imported description is not truncated to the 300-character default or treated as markup');
seoCheck(seoValue($head, '//link[@rel="canonical"]', 'href') === $manualCanonical, 'A manually chosen external HTTP(S) canonical is preserved');
foreach (['title'=>$expectedTitle, 'description'=>$manualDescription, 'url'=>$manualCanonical, 'site_name'=>$brand] as $property=>$expected) {
    seoCheck(seoValue($head, '//meta[@property="og:' . $property . '"]', 'content') === $expected, 'Open Graph ' . $property . ' agrees with resolved metadata');
}
seoCheck($head->query('//title')->length === 1 && $head->query('//link[@rel="canonical"]')->length === 1, 'No duplicate title or canonical is emitted');
seoCheck(str_contains($html, '&lt;новый&gt;') && str_contains($html, '&quot;маршрут&quot;') && !str_contains($html, '<script>literal text</script>'), 'Imported title/description characters are escaped in text and attributes');
seoCheck(!str_contains($html, 'UNSAFE_FROM_SETTINGS') && !str_contains($html, 'SECRET_SHOULD_STAY_PRIVATE') && !str_contains($html, 'SMTP_SECRET_SHOULD_STAY_PRIVATE'), 'Arbitrary settings scripts, model tokens and SMTP secrets are not rendered');
seoCheck(sg_h1('home', 'Заголовок из кода') === 'Клиентский <strong>H1</strong>', 'Imported H1 is independent of title and removes only the site suffix');

foreach (['empty-values', 'missing-page'] as $key) {
    $html = seoRender(['key'=>$key, 'title'=>'Новая страница', 'description'=>'Новое описание', 'canonical'=>'/current-path/?page=2']);
    $head = seoDocument($html);
    seoCheck(seoValue($head, '//title') === 'Новая страница — ' . $brand && seoValue($head, '//meta[@name="description"]', 'content') === 'Новое описание', $key . ': empty/missing overrides retain page defaults');
    seoCheck(seoValue($head, '//link[@rel="canonical"]', 'href') === 'https://preview.example.test:8443/current-path/?page=2', $key . ': explicit page canonical is retained');
    seoCheck(sg_h1($key, '<em>Новый</em> лагерь') === '<em>Новый</em> лагерь', $key . ': default H1 formatting is retained without first-visit registration');
}
$html = seoRender(['key'=>'relative-canonical', 'title'=>'Код', 'description'=>'Код', 'canonical'=>'/code/']); $head = seoDocument($html);
seoCheck(seoValue($head, '//link[@rel="canonical"]', 'href') === 'https://preview.example.test:8443/owner-path/?a=1&b=2', 'Imported root-relative canonical resolves against the standalone origin');
seoCheck(seoValue($head, '//title') === 'Заголовок ' . $brand, 'An already present brand is not appended twice');
$html = seoRender(['key'=>'unsafe-canonical', 'canonical'=>'/safe-fallback/']); $head = seoDocument($html);
seoCheck(seoValue($head, '//link[@rel="canonical"]', 'href') === 'https://preview.example.test:8443/safe-fallback/', 'An unsafe imported canonical falls back to the explicit page URL');
foreach (['javascript:alert(1)', 'data:text/html,test', '//elsewhere.example/x', "https://valid.example/\r\nInjected: x", 'https://name:password@other.example/x', 'https://other.example/" onload="x', '/\\other.example/x'] as $unsafe) {
    seoCheck(at_standalone_seo_canonical($unsafe) === '', 'Unsafe canonical is rejected without making a network request');
}
seoCheck(at_standalone_seo_canonical('http://external.example:8080/a?x=1&b=2') === 'http://external.example:8080/a?x=1&b=2', 'A deliberate external HTTP canonical and query are supported');
$h1 = sg_h1('h1-markup', 'Код');
$h1Doc = seoDocument('<h1>' . $h1 . '</h1>');
seoCheck($h1Doc->query('//h1/em|//h1/span[@class="blue"]')->length === 2, 'The imported safe inline H1 vocabulary is preserved');
seoCheck($h1Doc->query('//h1/script|//h1/img|//h1/*[@onclick or @onerror]')->length === 0, 'Executable H1 tags and attributes cannot be restored');
seoCheck(at_standalone_seo_options(['key'=>"quote'key", 'title'=>'Fallback'])['title'] === 'Точный ключ — ' . $brand, 'An imported page key is queried with a prepared statement');
at_seo_sync('missing-page', 'No write', 'No write');
seoCheck(seoState($database) === $before && $database->unexpected === [], 'Real GET rendering and H1 reads do not create rows, update SEO, synchronize defaults or write settings');
seoCheck(count($database->reads) > 0 && !array_filter($database->reads, static fn(string $sql): bool => str_contains($sql, 'custom_head') || str_contains($sql, 'model_api_token') || str_contains($sql, 'smtp_password')), 'SEO reads only the whitelisted public site-name setting');

$originalDatabase = $database;
$database = new StandaloneSeoFixturePdo(); $database->exec('PRAGMA query_only=ON'); $database->readOnly = true;
$fallback = at_standalone_seo_options(['key'=>'no-table', 'title'=>'Without imported tables', 'description'=>'Default', 'canonical'=>'/default/']);
seoCheck($fallback['title'] === 'Without imported tables' && $fallback['description'] === 'Default' && $fallback['canonical'] === 'https://preview.example.test:8443/default/', 'An installation without optional SEO tables keeps its native defaults');
seoCheck(sg_h1('no-table', 'Safe default') === 'Safe default' && $database->unexpected === [], 'Missing SEO tables do not trigger schema creation or H1 registration');
$database = null;
seoCheck(at_standalone_seo_options(['key'=>'offline', 'title'=>'Offline default'])['title'] === 'Offline default' && sg_h1('offline', 'Offline H1') === 'Offline H1', 'A failed optional database read does not leak connection details or break default metadata');
$database = $originalDatabase;
echo 'OK: ', $checks, " read-only standalone SEO checks\n";
