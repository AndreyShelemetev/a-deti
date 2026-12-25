<?php
/** Synthetic-only email validation, rendering and save-before-email semantics. */
declare(strict_types=1);
foreach (['ENABLED','HOST','PORT','SECURITY','TIMEOUT','USER','PASSWORD','FROM','TO'] as $name) {
    putenv('AT_SMTP_' . $name); putenv('AT_SMTP_' . $name . '_FILE');
}
putenv('AT_SITE_URL'); putenv('AT_SITE_URL_FILE'); putenv('AT_STANDALONE=1');
$database = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
$database->exec('CREATE TABLE requests(id INTEGER PRIMARY KEY AUTOINCREMENT,kind TEXT,status TEXT,name TEXT,email TEXT,phone TEXT,message TEXT,tour_id INT,tour_title TEXT,shift_name TEXT,amount INT,page_url TEXT,payload TEXT);
    CREATE TABLE atour_settings(k TEXT PRIMARY KEY,v TEXT); INSERT INTO atour_settings VALUES("contacts.email","orders@example.invalid")');
function db(): PDO { global $database; return $database; }
require dirname(__DIR__) . '/inc/standalone/bootstrap.php';
require_once dirname(__DIR__) . '/inc/standalone/mail.php';
require_once dirname(__DIR__) . '/inc/forms.php';
$count = 0;
$check = static function (bool $ok, string $reason) use (&$count): void { if (!$ok) throw new RuntimeException($reason); $count++; };
$bad = static function (callable $work, string $reason) use ($check): void { try { $work(); } catch (InvalidArgumentException $expected) { $check(true,$reason); return; } throw new RuntimeException($reason); };
$base = ['host'=>'smtp.example.invalid','port'=>'587','security'=>'starttls','timeout'=>'8','user'=>'','password'=>'','from'=>'sender@example.invalid','to'=>'','site_url'=>'https://site.example.invalid'];
$config = at_standalone_mail_normalize($base, 'orders@example.invalid');
$check($config['to']==='orders@example.invalid' && $config['security']==='starttls','Settings recipient and strict TLS default');
foreach ([['from',"sender@example.invalid\r\nBcc: other@example.invalid"],['to','one@example.invalid,two@example.invalid'],['to','Name <one@example.invalid>'],['host','ssl://smtp.example.invalid'],['host','one;two'],['port','65536'],['timeout','16'],['site_url','https://user:pass@site.example.invalid'],['site_url','https://site.example.invalid/?redirect=elsewhere'],['security','auto'],['user','present-without-password']] as [$key,$value]) {
    $bad(static fn()=>at_standalone_mail_normalize(array_replace($base,[$key=>$value]),'orders@example.invalid'),'Unsafe configuration rejected');
}
foreach (["bad\r\n@example.invalid",'Name <client@example.invalid>','one@example.invalid;two@example.invalid','тест@example.invalid'] as $value) $check(!at_standalone_mail_address($value),'Header recipient is a single strict ASCII mailbox');
$check(at_standalone_mail_address('client+tag@example.invalid'),'Ordinary tagged mailbox accepted');
$data=['name'=>'Мария <script>alert(1)</script>','email'=>'client@example.invalid','phone'=>'+7 (900) 000-00-00','message'=>'Строка & <img src=x onerror=alert(1)>','tour_title'=>'Лагерь «Тест»','payload'=>['Дополнение'=>'<b>literal</b>']];
$message=at_standalone_request_email(42,'REQUEST',$data,'https://site.example.invalid');
$check($message['reply_to']==='client@example.invalid','Reply-To belongs to the validated visitor');
$check(str_contains($message['html'],'&lt;script&gt;') && !str_contains($message['html'],'<script>') && !str_contains($message['html'],'<img src=x'),'Untrusted fields HTML-escaped');
$check(str_contains($message['html'],'/site-admin?tab=requests&amp;id=42') && str_contains($message['text'],'/site-admin?tab=requests&id=42'),'Protected local copy/request links');
$check(str_contains($message['html'],'mailto:client@example.invalid?subject=') && str_contains($message['html'],'Ответить клиенту'),'Reply action in branded email');
$check(str_contains($message['html'],'#004974') && str_contains($message['html'],'#ffcf27') && str_contains($message['text'],'Сообщение:'),'Brand and plain text alternative');
$invalid=at_standalone_request_email(42,'REQUEST',array_replace($data,['email'=>"client@example.invalid\r\nBcc: other@example.invalid"]),'https://site.example.invalid');
$check($invalid['reply_to']==='' && !str_contains($invalid['html'],'mailto:'),'Injected visitor email never enters an address header/action');
$_SERVER['REQUEST_METHOD']='GET'; putenv('AT_SMTP_ENABLED=1');
$check(at_standalone_notify_request(42,'REQUEST',$data)==='inactive_context','GET does not send even when enabled');
$_SERVER['REQUEST_METHOD']='POST'; putenv('AT_SMTP_ENABLED=0');
$check(at_standalone_notify_request(42,'REQUEST',$data)==='disabled','SMTP disabled by explicit default');
$log=tempnam(sys_get_temp_dir(),'atour-mail-unit-'); chmod($log,0600); ini_set('error_log',$log);
putenv('AT_SMTP_ENABLED=1');putenv('AT_SMTP_ENABLED_FILE=/this-synthetic-file-does-not-exist');
$check(at_standalone_notify_request(42,'REQUEST',$data)==='configuration_failed','Unreadable opt-in secret is contained');putenv('AT_SMTP_ENABLED_FILE');
putenv('AT_SMTP_HOST=smtp.example.invalid');putenv('AT_SMTP_FROM=' . "bad\r\nBcc: other@example.invalid");putenv('AT_SITE_URL=https://site.example.invalid');
$id=at_save_request('REQUEST',$data);
$check($id===1 && (int)db()->query('SELECT COUNT(*) FROM requests')->fetchColumn()===1,'Configuration failure preserves saved request');
$check(db()->query('SELECT name FROM requests')->fetchColumn()===$data['name'],'Saved owner data unchanged after email failure');
$contents=file_get_contents($log);unlink($log);
$check(!str_contains($contents,'client@example.invalid') && !str_contains($contents,'other@example.invalid') && !str_contains($contents,'script') && str_contains($contents,'configuration_failed'),'Failure log contains no message/contacts/credentials');
$upstream=json_decode(file_get_contents(dirname(__DIR__).'/inc/standalone/vendor/phpmailer/UPSTREAM.json'),true,512,JSON_THROW_ON_ERROR);
foreach($upstream['files_sha256'] as $relative=>$sha)$check(hash_file('sha256',dirname(__DIR__).'/inc/standalone/vendor/phpmailer/'.$relative)===$sha,'Pinned upstream source/license checksum');
$check($upstream['version']==='7.5.0' && $upstream['commit']==='1e4667f4341d9c084a5ab1f1cb8399f99f5a6741','Official pinned dependency provenance');
echo 'PASS: ', $count, " standalone mail validation/render/save checks; no SMTP connection attempted\n";
