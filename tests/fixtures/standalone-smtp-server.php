<?php
/** Synthetic SMTP receiver. Never relays or contacts another host. */
declare(strict_types=1);
$server=stream_socket_server('tcp://0.0.0.0:1025',$errno,$error);
if(!$server)exit(1);
file_put_contents('/tmp/smtp-ready','1');$connections=0;$tls=0;
while($connection=@stream_socket_accept($server,-1)){
    $connections++;file_put_contents('/tmp/smtp-connections',(string)$connections);
    stream_set_timeout($connection,8);$auth=false;$from='';$recipient='';
    @fwrite($connection,"220 fixture.example.invalid ESMTP\r\n");
    while(($line=fgets($connection,4096))!==false){
        $line=rtrim($line,"\r\n");$verb=strtoupper(explode(' ',$line,2)[0]);
        if($verb==='EHLO')@fwrite($connection,"250-fixture.example.invalid\r\n250-AUTH LOGIN PLAIN\r\n250 SIZE 1048576\r\n");
        elseif($verb==='HELO')@fwrite($connection,"250 fixture.example.invalid\r\n");
        elseif($verb==='AUTH'){
            if(str_starts_with(strtoupper($line),'AUTH LOGIN')){
                @fwrite($connection,"334 VXNlcm5hbWU6\r\n");$user=base64_decode(trim((string)fgets($connection,4096)),true);
                @fwrite($connection,"334 UGFzc3dvcmQ6\r\n");$pass=base64_decode(trim((string)fgets($connection,4096)),true);
            }else{
                $token=substr($line,11);if($token===''){@fwrite($connection,"334 \r\n");$token=trim((string)fgets($connection,4096));}
                $parts=explode("\0",(string)base64_decode($token,true));$user=$parts[count($parts)-2]??'';$pass=end($parts);
            }
            $auth=$user==='fixture-smtp-user'&&$pass==='fixture-smtp-pass';@fwrite($connection,$auth?"235 Authenticated\r\n":"535 Rejected\r\n");
        }elseif($verb==='STARTTLS'){$tls++;file_put_contents('/tmp/smtp-tls-attempts',(string)$tls);@fwrite($connection,"454 TLS unavailable in this synthetic receiver\r\n");}
        elseif($verb==='MAIL'){$from=$line;@fwrite($connection,$auth?"250 Sender accepted\r\n":"530 Authentication required\r\n");}
        elseif($verb==='RCPT'){
            $recipient=$line;
            if(str_contains($line,'reject@example.invalid'))@fwrite($connection,"550 Synthetic recipient refusal\r\n");
            elseif(str_contains($line,'slow@example.invalid')){sleep(3);@fwrite($connection,"250 Delayed\r\n");}
            else @fwrite($connection,"250 Recipient accepted\r\n");
        }elseif($verb==='DATA'){
            @fwrite($connection,"354 End with dot\r\n");$data='';
            while(($part=fgets($connection,65536))!==false){if(rtrim($part,"\r\n")==='.')break;if(str_starts_with($part,'..'))$part=substr($part,1);$data.=$part;if(strlen($data)>262144)exit(2);}
            $pdo=new PDO('sqlite:/fixture/requests.sqlite');$persisted=(int)$pdo->query('SELECT COUNT(*) FROM requests')->fetchColumn();
            file_put_contents('/tmp/smtp-capture.jsonl',json_encode(['authenticated'=>$auth,'from'=>$from,'recipient'=>$recipient,'persisted_before_smtp'=>$persisted,'data'=>$data],JSON_THROW_ON_ERROR)."\n",FILE_APPEND);
            @fwrite($connection,"250 Message accepted by synthetic receiver\r\n");
        }elseif($verb==='RSET')@fwrite($connection,"250 Reset\r\n");
        elseif($verb==='QUIT'){@fwrite($connection,"221 Bye\r\n");break;}
        else @fwrite($connection,"500 Unsupported\r\n");
    }
    fclose($connection);
}
