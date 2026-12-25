<?php
/** Synthetic request fixture; only a disposable SQLite database is used. */
declare(strict_types=1);
putenv('AT_STANDALONE=1');
$database=new PDO('sqlite:/fixture/requests.sqlite',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
function db():PDO{global $database;return $database;}
if(($argv[1]??'')==='init'){
    $database->exec('CREATE TABLE requests(id INTEGER PRIMARY KEY AUTOINCREMENT,kind TEXT,status TEXT,name TEXT,email TEXT,phone TEXT,message TEXT,tour_id INT,tour_title TEXT,shift_name TEXT,amount INT,page_url TEXT,payload TEXT);
        CREATE TABLE atour_settings(k TEXT PRIMARY KEY,v TEXT); INSERT INTO atour_settings VALUES("contacts.email","orders@example.invalid")');
    file_put_contents('/fixture/smtp.password','fixture-smtp-pass');chmod('/fixture/smtp.password',0600);echo "{}\n";exit;
}
require '/var/www/html/inc/standalone/bootstrap.php';
require_once '/var/www/html/inc/forms.php';
require_once '/var/www/html/inc/standalone/mail.php';
$data=['name'=>'Synthetic <b>name</b>','email'=>'client@example.invalid','message'=>'Literal <script>not executable</script> & text','tour_title'=>'Synthetic camp','page_url'=>'/tour/synthetic/'];
$_SERVER['REQUEST_METHOD']=($argv[1]??'')==='get'?'GET':'POST';
if(($argv[1]??'')==='save')$result=at_save_request('REQUEST',$data);
else $result=at_standalone_notify_request(1,'REQUEST',$data);
echo json_encode(['result'=>$result,'rows'=>(int)$database->query('SELECT COUNT(*) FROM requests')->fetchColumn()],JSON_THROW_ON_ERROR),"\n";
