#!/usr/bin/env python3
"""Synthetic SMTP integration on an internal Docker network; never sends externally."""
import email.parser,email.policy,hashlib,json,os,pathlib,re,secrets,subprocess,time
ROOT=pathlib.Path(__file__).resolve().parents[1]
class Fixture:
 def __init__(self):
  self.name='at_smtp_test_'+secrets.token_hex(7);self.client=self.name+'_client';self.server=self.name+'_server';self.volume=self.name+'_fixture';self.created=False;self.checks=0
  self.env=os.environ.copy();self.image=self.env.get('AT_SMTP_TEST_IMAGE','a-deti:local')
  self.env.update({'AT_STANDALONE':'1','AT_SMTP_ENABLED':'1','AT_SMTP_HOST':'smtp','AT_SMTP_PORT':'1025','AT_SMTP_SECURITY':'none','AT_SMTP_TIMEOUT':'2','AT_SMTP_USER':'fixture-smtp-user','AT_SMTP_PASSWORD':'fixture-smtp-pass','AT_SMTP_FROM':'sender@example.invalid','AT_SMTP_TO':'','AT_SITE_URL':'https://site.example.invalid'})
 def command(self,*args,check=True):
  result=subprocess.run(['docker',*args],env=self.env,capture_output=True,timeout=60)
  if check and result.returncode:raise RuntimeError('Synthetic Docker command failed; no application data or credentials are printed.')
  return result
 def check(self,ok,why):
  if not ok:raise AssertionError(why)
  self.checks+=1
 def start(self):
  self.command('image','inspect',self.image);self.command('network','create','--internal',self.name);self.created=True;self.command('volume','create',self.volume)
  args=['run','--pull=never','-d','--name',self.client,'--network',self.name,'--mount',f'type=volume,source={self.volume},target=/fixture','--mount',f'type=bind,source={ROOT}/inc/standalone,target=/var/www/html/inc/standalone,readonly','--mount',f'type=bind,source={ROOT}/inc/forms.php,target=/var/www/html/inc/forms.php,readonly','--mount',f'type=bind,source={ROOT}/tests/fixtures/standalone-smtp-client.php,target=/tmp/smtp-client.php,readonly']
  for key in ['AT_STANDALONE','AT_SITE_URL','AT_SMTP_ENABLED','AT_SMTP_HOST','AT_SMTP_PORT','AT_SMTP_SECURITY','AT_SMTP_TIMEOUT','AT_SMTP_USER','AT_SMTP_PASSWORD','AT_SMTP_FROM','AT_SMTP_TO']:args+=['-e',key]
  self.command(*args,self.image,'sleep','infinity');self.call('init')
  self.command('run','--pull=never','-d','--name',self.server,'--network',self.name,'--network-alias','smtp','--entrypoint','php','--mount',f'type=volume,source={self.volume},target=/fixture,readonly','--mount',f'type=bind,source={ROOT}/tests/fixtures/standalone-smtp-server.php,target=/tmp/fake-smtp.php,readonly',self.image,'-d','auto_prepend_file=','/tmp/fake-smtp.php')
  for _ in range(50):
   if self.command('exec',self.server,'test','-f','/tmp/smtp-ready',check=False).returncode==0:break
   time.sleep(.1)
  else:raise RuntimeError('Synthetic SMTP did not become ready.')
  info=json.loads(self.command('network','inspect',self.name).stdout);self.check(info[0]['Internal']is True,'SMTP fixture must have no outbound network.')
 def call(self,action,**env):
  args=['exec']
  for k,v in env.items():args+=['-e',k+'='+v]
  result=self.command(*args,self.client,'php','-d','auto_prepend_file=','/tmp/smtp-client.php',action)
  self.check(b'fixture-smtp-pass'not in result.stderr and b'client@example.invalid'not in result.stderr,'SMTP failure leaked credentials/contacts.')
  return json.loads(result.stdout)
 def connections(self):
  r=self.command('exec',self.server,'cat','/tmp/smtp-connections',check=False);return int(r.stdout)if r.returncode==0 else 0
 def captures(self):
  r=self.command('exec',self.server,'cat','/tmp/smtp-capture.jsonl',check=False);return[json.loads(x)for x in r.stdout.splitlines()]if r.returncode==0 else[]
 def tests(self):
  result=self.call('save');records=self.captures();self.check(result['rows']==1 and result['result']==1 and len(records)==1,'A newly saved request must produce one message.')
  row=records[0];self.check(row['persisted_before_smtp']==1 and row['authenticated']is True,'Request must already be committed before SMTP accepts DATA.')
  self.check('sender@example.invalid'in row['from']and'orders@example.invalid'in row['recipient'],'Sender/configured settings recipient mismatch.')
  msg=email.parser.BytesParser(policy=email.policy.default).parsebytes(row['data'].encode())
  self.check(str(msg['Reply-To'])=='client@example.invalid','Client Reply-To mismatch.')
  parts={p.get_content_type():p.get_content()for p in msg.walk()if p.get_content_type()in('text/plain','text/html')}
  self.check(set(parts)=={'text/plain','text/html'},'Both email formats are required.')
  self.check('&lt;script&gt;'in parts['text/html']and'<script>'not in parts['text/html'],'HTML fields must be escaped.')
  self.check('https://site.example.invalid/site-admin?tab=requests&amp;id=1'in parts['text/html']and'Ответить клиенту'in parts['text/html'],'Branded reply/copy links must use the configured local site.')
  before=self.connections();self.check(self.call('get')['result']=='inactive_context','GET must never send.');self.check(self.call('notify',AT_SMTP_ENABLED='0')['result']=='disabled','Opt-in must default off.');self.check(self.connections()==before,'GET/disabled delivery contacted SMTP.')
  self.check(self.call('notify',AT_SMTP_TO='bad\r\nBcc: other@example.invalid')['result']=='configuration_failed','Header injection must fail closed.');self.check(self.connections()==before,'Invalid header configuration contacted SMTP.')
  self.check(self.call('save',AT_SMTP_PASSWORD='',AT_SMTP_PASSWORD_FILE='/fixture/smtp.password')['rows']==2 and len(self.captures())==2,'Container-readable _FILE secret must authenticate without leaking.')
  self.check(self.call('save',AT_SMTP_SECURITY='starttls')['rows']==3 and len(self.captures())==2,'STARTTLS failure must preserve request and never downgrade to plaintext DATA.')
  self.check(self.call('save',AT_SMTP_TO='reject@example.invalid')['rows']==4 and len(self.captures())==2,'SMTP rejection must preserve request without an email.')
  begin=time.monotonic();self.check(self.call('save',AT_SMTP_TO='slow@example.invalid',AT_SMTP_TIMEOUT='1')['rows']==5,'Timed-out email must preserve saved request.');self.check(time.monotonic()-begin<3,'Whole SMTP attempt exceeded bounded deadline.')
 def cleanup(self):
  if self.created and re.fullmatch('at_smtp_test_[a-f0-9]{14}',self.name):
   for name in(self.client,self.server):self.command('rm','-f','-v',name,check=False)
   self.command('volume','rm',self.volume,check=False);self.command('network','rm',self.name,check=False)
   for args,names in[(['ps','-a','--format','{{.Names}}'],{self.client,self.server}),(['volume','ls','--format','{{.Name}}'],{self.volume}),(['network','ls','--format','{{.Name}}'],{self.name})]:self.check(not(set(self.command(*args).stdout.decode().splitlines())&names),'Synthetic SMTP resource cleanup incomplete.')
def main():
 f=Fixture()
 try:f.start();f.tests()
 finally:f.cleanup()
 print(json.dumps({'synthetic_only':True,'checks':f.checks,'external_email_sent':False,'internal_network':True,'request_preserved_on_mail_failure':True}))
if __name__=='__main__':main()
