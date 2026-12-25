<?php
/** Защита публичных форм: чужой Origin и ограничение частоты до записи заявки. */
declare(strict_types=1);

const ATOUR_FORM_CHALLENGE_TTL = 7200;
const ATOUR_FORM_CHALLENGE_MIN_SECONDS = 2;

/** Ключ остаётся на сервере; отдельная публичная сессия не меняет сессию админки. */
function at_form_challenge_session_key(bool $create): ?string
{
    static $key = null;
    if (is_string($key)) return $key;
    $field = 'atour_form_secret_v1';
    if (session_status() === PHP_SESSION_ACTIVE) {
        $saved = $_SESSION[$field] ?? null;
        if (!is_string($saved) || !preg_match('~^[a-f0-9]{64}$~D', $saved)) {
            if (!$create) return null;
            $saved = $_SESSION[$field] = bin2hex(random_bytes(32));
        }
        return $key = $saved; // Не закрываем чужую, уже активную сессию.
    }
    $cookie = $_COOKIE['atourforms'] ?? null;
    $cookie = is_string($cookie) && preg_match('~^[A-Za-z0-9,-]{16,256}$~D', $cookie) ? $cookie : '';
    if (headers_sent() || (!$create && $cookie === '')) return null;

    $name = session_name();
    $id = session_id();
    // После первого session_start() PHP уже не перечитывает cookie другой сессии.
    // Сохраняем её ID до временной публичной сессии, иначе следующий запуск
    // админки создаст новую сессию и потеряет успешный вход при редиректе.
    $originalCookie = $_COOKIE[$name] ?? null;
    if ($id === '' && ini_get('session.use_cookies')
        && is_string($originalCookie) && preg_match('~^[A-Za-z0-9,-]{1,256}$~D', $originalCookie)) {
        $id = $originalCookie;
    }
    $previous = $_SESSION ?? null;
    $options = ['use_only_cookies' => 1, 'use_strict_mode' => 1, 'use_trans_sid' => 0,
        'cookie_httponly' => 1, 'cookie_samesite' => 'Lax', 'cookie_path' => '/', 'cookie_domain' => '',
        'cookie_secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
        'cache_limiter' => 'nocache', 'gc_maxlifetime' => ATOUR_FORM_CHALLENGE_TTL];
    $settings = [];
    foreach ($options as $option => $_) $settings[$option] = ini_get('session.' . $option);
    $started = false;
    try {
        session_name('atourforms');
        session_id($cookie);
        if (!@session_start($options)) throw new RuntimeException('Не удалось открыть проверку формы.');
        $started = true;
        $saved = $_SESSION[$field] ?? null;
        if (!is_string($saved) || !preg_match('~^[a-f0-9]{64}$~D', $saved)) {
            $saved = $create ? ($_SESSION[$field] = bin2hex(random_bytes(32))) : null;
        }
        if (!session_write_close()) throw new RuntimeException('Не удалось сохранить проверку формы.');
        $started = false;
        return $key = $saved;
    } catch (Throwable $error) {
        error_log('[a-tour forms] Сессия проверки недоступна (' . get_class($error) . ').');
        return null;
    } finally {
        if ($started && session_status() === PHP_SESSION_ACTIVE) session_write_close();
        session_name($name);
        session_id($id);
        foreach ($settings as $option => $value) ini_set('session.' . $option, (string) $value);
        if ($previous === null) unset($_SESSION); else $_SESSION = $previous;
    }
}

/** Выполняется до HTML: персональный токен нельзя отдавать из общего кеша. */
function at_form_challenge_prepare(): void
{
    at_form_challenge_session_key(true);
    if (!headers_sent()) {
        header('Cache-Control: private, no-store, max-age=0');
        header('Pragma: no-cache');
    }
}

function at_form_challenge_signature(string $kind, string $issued, string $nonce, string $answer, string $key, array $server): string
{
    $scope = strtolower(trim((string) ($server['HTTP_HOST'] ?? '')));
    return hash_hmac('sha256', implode("\n", ['atour-form-v1', __DIR__, $scope, $kind, $issued, $nonce, $answer]), $key);
}

/** Ответ нужен только для подписи и текста вопроса: в hidden-поле его нет. */
function at_form_challenge_issue(string $kind, string $key, array $server, ?int $now = null): array
{
    $a = random_int(1, 9);
    $b = random_int(1, 9);
    $issued = (string) ($now ?? time());
    $nonce = bin2hex(random_bytes(16));
    $answer = (string) ($a + $b);
    $signature = at_form_challenge_signature($kind, $issued, $nonce, $answer, $key, $server);
    return ['token' => '1.' . $issued . '.' . $nonce . '.' . $signature,
        'question' => 'Сколько будет ' . $a . ' + ' . $b . '?', 'answer' => $answer];
}

/** Не одноразовый: исправление полей, reset и повтор после сетевой ошибки работают до TTL. */
function at_form_challenge_verify(array $post, string $kind, array $server, ?string $key, ?int $now = null): array
{
    $invalid = ['ok' => false, 'status' => 403, 'message' => 'Обновите страницу с формой и повторите отправку.', 'errors' => []];
    $token = $post['_form_token'] ?? null;
    if (!is_string($key) || $key === '' || !is_string($token)
        || !preg_match('~^1\.([0-9]{1,12})\.([a-f0-9]{32})\.([a-f0-9]{64})$~D', $token, $parts)) return $invalid;
    $age = ($now ?? time()) - (int) $parts[1];
    if ($age < 0 || $age > ATOUR_FORM_CHALLENGE_TTL) return $invalid;
    if ($age < ATOUR_FORM_CHALLENGE_MIN_SECONDS) return ['ok' => false, 'status' => 422,
        'message' => 'Подождите пару секунд и повторите отправку.', 'errors' => []];
    $answer = $post['_form_answer'] ?? null;
    if (!is_string($answer) || !preg_match('~^[0-9]{1,2}$~D', trim($answer))
        || !hash_equals($parts[3], at_form_challenge_signature($kind, $parts[1], $parts[2], (string) (int) trim($answer), $key, $server))) {
        return ['ok' => false, 'status' => 422, 'message' => 'Проверьте ответ на вопрос перед отправкой.',
            'errors' => ['_form_answer' => 'Сложите два числа из вопроса.']];
    }
    return ['ok' => true, 'status' => 200, 'message' => '', 'errors' => []];
}

/** Браузерный POST разрешён только с этого origin, а не с соседнего сайта платформы. */
function at_form_origin_allowed(array $server): bool
{
    $fetchSite = strtolower(trim((string) ($server['HTTP_SEC_FETCH_SITE'] ?? '')));
    if ($fetchSite !== '' && !in_array($fetchSite, ['same-origin', 'none'], true)) return false;
    if (!array_key_exists('HTTP_ORIGIN', $server)) return true; // Старые браузеры и клиенты без Fetch Metadata: их ограничивает серверный счётчик.
    $origin = is_string($server['HTTP_ORIGIN']) ? parse_url($server['HTTP_ORIGIN']) : false;
    $host = $server['HTTP_HOST'] ?? '';
    if (!is_string($host) || $host === '' || preg_match('~[\s/@?#\\\\]~', $host)) return false;
    $scheme = !empty($server['HTTPS']) && $server['HTTPS'] !== 'off' ? 'https' : 'http';
    $target = parse_url($scheme . '://' . $host);
    if (!is_array($origin) || !is_array($target) || !isset($origin['scheme'], $origin['host'], $target['host'])
        || isset($origin['user']) || isset($origin['pass']) || isset($origin['query']) || isset($origin['fragment'])
        || !in_array($origin['path'] ?? '', ['', '/'], true)) return false;
    $originScheme = strtolower($origin['scheme']);
    return $originScheme === $scheme
        && strtolower(rtrim($origin['host'], '.')) === strtolower(rtrim($target['host'], '.'))
        && ($origin['port'] ?? ($originScheme === 'https' ? 443 : 80)) === ($target['port'] ?? ($scheme === 'https' ? 443 : 80));
}

/** Отдельная техническая таблица; ни содержимое сайта, ни номер схемы не меняются. */
function at_form_rate_store(PDO $pdo): string
{
    static $ready = null;
    $ready ??= new WeakMap();
    $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
    if (!in_array($driver, ['mysql', 'sqlite'], true)) throw new RuntimeException('Неподдерживаемое хранилище защиты форм.');
    if (!isset($ready[$pdo])) {
        if ($pdo->inTransaction()) throw new RuntimeException('Защиту форм нужно проверять до транзакции заявки.');
        $pdo->exec($driver === 'mysql'
            ? 'CREATE TABLE IF NOT EXISTS atour_form_rate_limits (
                client_hash CHAR(64) NOT NULL PRIMARY KEY,
                attempts TEXT NOT NULL,
                updated_at BIGINT NOT NULL,
                KEY idx_form_rate_updated (updated_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
            : 'CREATE TABLE IF NOT EXISTS atour_form_rate_limits (client_hash TEXT PRIMARY KEY, attempts TEXT NOT NULL, updated_at INTEGER NOT NULL)');
        if ($driver === 'sqlite') $pdo->exec('CREATE INDEX IF NOT EXISTS idx_form_rate_updated ON atour_form_rate_limits(updated_at)');
        $ready[$pdo] = true;
    }
    return $driver;
}

/** Скользящие окна общие для всех форм: 8 за 10 минут и 40 за сутки. */
function at_form_rate_check(PDO $pdo, string $ip, ?int $now = null): array
{
    if (filter_var($ip, FILTER_VALIDATE_IP) === false) throw new RuntimeException('Не определён адрес посетителя.');
    $driver = at_form_rate_store($pdo);
    if ($pdo->inTransaction()) throw new RuntimeException('Защиту форм нужно проверять до транзакции заявки.');
    $now ??= time();
    // В базе только хеш адреса в пределах этого сайта и метки времени, без контактных данных.
    $key = hash('sha256', __DIR__ . '|' . bin2hex((string) inet_pton($ip)));
    $started = false;
    try {
        if ($driver === 'mysql') $pdo->beginTransaction();
        else $pdo->exec('BEGIN IMMEDIATE'); // Блокировка до чтения счётчика нужна и в офлайн-проверке конкурентных запросов.
        $started = true;
        $pdo->prepare($driver === 'mysql'
            ? 'INSERT INTO atour_form_rate_limits (client_hash,attempts,updated_at) VALUES (?,?,?) ON DUPLICATE KEY UPDATE client_hash=VALUES(client_hash)'
            : 'INSERT INTO atour_form_rate_limits (client_hash,attempts,updated_at) VALUES (?,?,?) ON CONFLICT(client_hash) DO NOTHING')
            ->execute([$key, '[]', $now]);
        $query = $pdo->prepare('SELECT attempts FROM atour_form_rate_limits WHERE client_hash=?' . ($driver === 'mysql' ? ' FOR UPDATE' : ''));
        $query->execute([$key]);
        $hits = json_decode((string) $query->fetchColumn(), true, 64, JSON_THROW_ON_ERROR);
        if (!is_array($hits) || !array_is_list($hits)) throw new RuntimeException('Повреждён счётчик защиты форм.');
        foreach ($hits as $hit) if (!is_int($hit) || $hit < 0) throw new RuntimeException('Повреждён счётчик защиты форм.');
        $hits = array_values(array_filter($hits, static fn(int $t): bool => $t > $now - 86400));
        sort($hits, SORT_NUMERIC);
        $recent = array_values(array_filter($hits, static fn(int $t): bool => $t > $now - 600));
        $retry = max(count($recent) >= 8 ? $recent[0] + 600 - $now : 0, count($hits) >= 40 ? $hits[0] + 86400 - $now : 0);
        if ($retry > 0) {
            if ($driver === 'mysql') $pdo->rollBack(); else $pdo->exec('ROLLBACK');
            $started = false;
            return ['ok' => false, 'status' => 429, 'retry_after' => $retry,
                'message' => 'Слишком много заявок подряд. Попробуйте позже или позвоните нам.'];
        }
        $hits[] = $now;
        $pdo->prepare('UPDATE atour_form_rate_limits SET attempts=?,updated_at=? WHERE client_hash=?')
            ->execute([json_encode($hits, JSON_THROW_ON_ERROR), $now, $key]);
        if ($driver === 'mysql') $pdo->commit(); else $pdo->exec('COMMIT');
        $started = false;
    } catch (Throwable $error) {
        if ($started) {
            try { if ($driver === 'mysql') $pdo->rollBack(); else $pdo->exec('ROLLBACK'); }
            catch (Throwable $rollbackError) { error_log('[a-tour forms] Не удалось отменить проверку частоты (' . get_class($rollbackError) . ').'); }
        }
        throw $error;
    }
    // Ограниченная уборка вне блокировки посетителя: ошибка уборки не отменяет уже записанный счётчик.
    try {
        $pdo->prepare('DELETE FROM atour_form_rate_limits WHERE client_hash IN (
            SELECT client_hash FROM (SELECT client_hash FROM atour_form_rate_limits WHERE updated_at < ? ORDER BY updated_at LIMIT 50) expired
        )')->execute([$now - 86400]);
    } catch (Throwable $error) {
        error_log('[a-tour forms] Не удалось убрать устаревшие счётчики (' . get_class($error) . ').');
    }
    return ['ok' => true, 'status' => 200, 'retry_after' => 0, 'message' => ''];
}

/** При недоступном счётчике заявка не сохраняется; IP и заголовки в журнал не попадают. */
function at_form_guard(array $server, ?PDO $pdo = null, ?int $now = null): array
{
    if (!at_form_origin_allowed($server)) return ['ok' => false, 'status' => 403, 'retry_after' => 0,
        'message' => 'Откройте форму на нашем сайте и повторите отправку.'];
    try {
        return at_form_rate_check($pdo ?? db(), (string) ($server['REMOTE_ADDR'] ?? ''), $now);
    } catch (Throwable $error) {
        error_log('[a-tour forms] Хранилище защиты форм недоступно (' . get_class($error) . ', код ' . $error->getCode() . ').');
        return ['ok' => false, 'status' => 503, 'retry_after' => 60,
            'message' => 'Приём заявок временно недоступен. Попробуйте чуть позже или позвоните нам.'];
    }
}
