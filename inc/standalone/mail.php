<?php
/** Opt-in SMTP for newly saved standalone requests. Never used by restore/GET. */
declare(strict_types=1);

function at_standalone_mail_address(string $value): bool
{
    return strlen($value) <= 254 && !preg_match('/[\x00-\x20\x7f,;<>]/', $value)
        && preg_match('~^[A-Za-z0-9.!#$%&\x27*+/=?^_`{|}\~-]+@[A-Za-z0-9](?:[A-Za-z0-9.-]*[A-Za-z0-9])?$~D', $value)
        && filter_var($value, FILTER_VALIDATE_EMAIL) !== false;
}

/** Pure validation. No network, DB writes or source-server settings/secrets. */
function at_standalone_mail_normalize(array $raw, string $contactEmail = ''): array
{
    $text = static function (string $key, int $max = 1024) use ($raw): string {
        $value = $raw[$key] ?? '';
        if (!is_string($value) || strlen($value) > $max || preg_match('/[\x00-\x1f\x7f]/', $value)) throw new InvalidArgumentException('Invalid SMTP configuration.');
        return $value;
    };
    $host = $text('host', 253);
    if ($host === '' || (!filter_var($host, FILTER_VALIDATE_IP) && !preg_match('~^[A-Za-z0-9](?:[A-Za-z0-9.-]*[A-Za-z0-9])?$~D', $host))) throw new InvalidArgumentException('Invalid SMTP host.');
    $security = $text('security', 16) ?: 'starttls';
    if (!in_array($security, ['starttls', 'smtps', 'none'], true)) throw new InvalidArgumentException('Invalid SMTP security.');
    $port = $text('port', 5) ?: ($security === 'smtps' ? '465' : '587');
    $timeout = $text('timeout', 2) ?: '8';
    if (!ctype_digit($port) || (int)$port < 1 || (int)$port > 65535 || !ctype_digit($timeout) || (int)$timeout < 1 || (int)$timeout > 15) throw new InvalidArgumentException('Invalid SMTP port/timeout.');
    $user = $text('user', 254); $password = $text('password', 1024);
    if (($user === '') !== ($password === '')) throw new InvalidArgumentException('Incomplete SMTP authentication.');
    $from = $text('from', 254); $to = $text('to', 254);
    if ($to === '') $to = $contactEmail;
    if (!at_standalone_mail_address($from) || !at_standalone_mail_address($to)) throw new InvalidArgumentException('Invalid SMTP sender/recipient.');
    $url = $text('site_url', 2048); $parts = parse_url($url);
    if (!is_array($parts) || !in_array($parts['scheme'] ?? '', ['https', 'http'], true) || empty($parts['host'])
        || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])
        || !in_array($parts['path'] ?? '', ['', '/'], true) || (isset($parts['port']) && ($parts['port'] < 1 || $parts['port'] > 65535))) throw new InvalidArgumentException('Invalid standalone site URL.');
    $urlHost = $parts['host'];
    if (!filter_var($urlHost, FILTER_VALIDATE_IP) && !preg_match('~^[A-Za-z0-9](?:[A-Za-z0-9.-]*[A-Za-z0-9])?$~D', $urlHost)) throw new InvalidArgumentException('Invalid standalone site host.');
    return ['host'=>$host, 'port'=>(int)$port, 'security'=>$security, 'timeout'=>(int)$timeout, 'user'=>$user, 'password'=>$password,
        'from'=>$from, 'to'=>$to, 'site_url'=>rtrim($url, '/')];
}

/** Same A-tour layout as platform/views/emails/lead.php; actions stay local. */
function at_standalone_request_email(int $id, string $kind, array $data, string $siteUrl): array
{
    if ($id < 1) throw new InvalidArgumentException('Invalid saved request.');
    $form = (string) (defined('ATOUR_REQUEST_KINDS') ? (ATOUR_REQUEST_KINDS[$kind] ?? 'Заявка с сайта') : 'Заявка с сайта');
    $heading = 'Новая заявка №' . $id; $host = (string) parse_url($siteUrl, PHP_URL_HOST);
    $reply = is_string($data['email'] ?? null) && at_standalone_mail_address($data['email']) ? $data['email'] : '';
    $phone = is_scalar($data['phone'] ?? null) ? mb_substr((string)$data['phone'],0,60) : '';
    $phoneHref = (string)preg_replace('~[^\d+]~', '', $phone);
    if (!preg_match('~^\+?\d{7,15}$~D', $phoneHref)) $phoneHref = '';
    $requestUrl = $siteUrl . '/site-admin?tab=requests&id=' . $id; $crmUrl = $siteUrl . '/site-admin?tab=requests';
    $name = is_scalar($data['name'] ?? null) ? mb_substr((string)$data['name'],0,120) : '';
    $replyUrl = $reply !== '' ? 'mailto:' . $reply . '?subject=' . rawurlencode('Re: ' . $form)
        . '&body=' . rawurlencode('Здравствуйте' . ($name !== '' ? ', ' . $name : '') . '!') : '';
    $rows = [];
    foreach (['Имя'=>'name','Телефон'=>'phone','E-mail'=>'email','Сообщение'=>'message','Тур'=>'tour_title','Смена'=>'shift_name','Сумма'=>'amount','Страница'=>'page_url'] as $label=>$key) {
        $value = $data[$key] ?? '';
        if (is_scalar($value) && trim((string)$value) !== '') $rows[] = [$label, mb_substr((string)$value,0,$key === 'message' ? 3000 : 500)];
    }
    foreach ((array)($data['payload'] ?? []) as $key=>$value) {
        if (count($rows) >= 24) break;
        if (is_scalar($value) && trim((string)$value) !== '') $rows[] = [mb_substr((string)$key,0,80),mb_substr((string)$value,0,500)];
    }
    $lines = [$heading, $form, 'Сайт: ' . $siteUrl, ''];
    foreach ($rows as [$label,$value]) $lines[] = $label . ': ' . $value;
    $lines[] = ''; $lines[] = 'Открыть и скопировать данные: ' . $requestUrl;
    if ($replyUrl !== '') $lines[] = 'Ответить клиенту: ' . $replyUrl;
    if ($phoneHref !== '') $lines[] = 'Позвонить: tel:' . $phoneHref;
    $lines[] = 'Все заявки: ' . $crmUrl;
    $e = static fn(string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    ob_start();
    try { require __DIR__ . '/mail-template.php'; $html = (string)ob_get_contents(); }
    finally { ob_end_clean(); }
    return ['subject'=>'А-тур — новая заявка №' . $id . ' · ' . $host, 'text'=>implode("\n", $lines), 'html'=>$html, 'reply_to'=>$reply];
}

/** PHPMailer protocol implementation with one deadline for the whole delivery. */
function at_standalone_smtp_transport(int $seconds): \PHPMailer\PHPMailer\SMTP
{
    return new class($seconds) extends \PHPMailer\PHPMailer\SMTP {
        private float $deadline;
        public function __construct(int $seconds) { $this->deadline = microtime(true) + $seconds; $this->Timeout = $this->Timelimit = $seconds; }
        private function remaining(): int { return max(0, (int)ceil($this->deadline - microtime(true))); }
        public function connect($host, $port = null, $timeout = 30, $options = [])
        {
            $remaining = $this->remaining();
            if ($remaining < 1) { $this->setError('SMTP deadline exceeded'); return false; }
            return parent::connect($host, $port, min($timeout, $remaining), $options);
        }
        protected function get_lines()
        {
            $remaining = $this->remaining();
            if ($remaining < 1) { $this->setError('SMTP deadline exceeded'); return ''; }
            $this->Timeout = $this->Timelimit = $remaining;
            return parent::get_lines();
        }
    };
}

function at_standalone_smtp_send(array $config, array $message): bool
{
    require_once __DIR__ . '/vendor/phpmailer/src/Exception.php';
    require_once __DIR__ . '/vendor/phpmailer/src/PHPMailer.php';
    require_once __DIR__ . '/vendor/phpmailer/src/SMTP.php';
    $mail = new \PHPMailer\PHPMailer\PHPMailer(true);
    try {
        $mail->isSMTP(); $mail->Host = $config['host']; $mail->Port = $config['port'];
        $mail->SMTPDebug = 0; $mail->SMTPAutoTLS = false; $mail->SMTPKeepAlive = false;
        $mail->SMTPSecure = ['starttls'=>'tls','smtps'=>'ssl','none'=>''][$config['security']];
        $mail->SMTPOptions = ['ssl'=>['verify_peer'=>true,'verify_peer_name'=>true,'allow_self_signed'=>false]];
        $mail->Timeout = $config['timeout']; $mail->setSMTPInstance(at_standalone_smtp_transport($config['timeout']));
        $mail->SMTPAuth = $config['user'] !== ''; $mail->Username = $config['user']; $mail->Password = $config['password'];
        $mail->CharSet = 'UTF-8'; $mail->Encoding = 'quoted-printable'; $mail->XMailer = '';
        $mail->setFrom($config['from'], 'А-тур'); $mail->addAddress($config['to']);
        if ($message['reply_to'] !== '') $mail->addReplyTo($message['reply_to']);
        $mail->Subject = $message['subject']; $mail->isHTML(true); $mail->Body = $message['html']; $mail->AltBody = $message['text'];
        return $mail->send();
    } catch (Throwable $ignored) { return false; }
    finally { $mail->smtpClose(); }
}

/** Called once, only after INSERT succeeds; failure never removes the request. */
function at_standalone_notify_request(int $id, string $kind, array $data): string
{
    if (getenv('AT_STANDALONE') !== '1' || ($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || $id < 1) return 'inactive_context';
    try {
        if (at_standalone_env('AT_SMTP_ENABLED', '0') !== '1') return 'disabled';
        $raw = [];
        foreach (['host','port','security','timeout','user','password','from','to'] as $key) $raw[$key] = at_standalone_env('AT_SMTP_' . strtoupper($key));
        $raw['site_url'] = at_standalone_env('AT_SITE_URL');
        $config = at_standalone_mail_normalize($raw, function_exists('at_setting') ? at_setting('contacts.email', '') : '');
        $ok = at_standalone_smtp_send($config, at_standalone_request_email($id, $kind, $data, $config['site_url']));
        if (!$ok) error_log('[atour-standalone-mail] request#' . $id . ' transport_failed');
        return $ok ? 'accepted' : 'transport_failed';
    } catch (Throwable $ignored) {
        error_log('[atour-standalone-mail] request#' . $id . ' configuration_failed');
        return 'configuration_failed';
    }
}
