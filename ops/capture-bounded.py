"""Bounded native-admin capture protocol; no credentials, plaintext SQL or BLOB cache."""
from __future__ import annotations

import binascii
from datetime import datetime, timezone
import gzip
import hashlib
import http.client
import io
import json
import os
from pathlib import Path
import re
import tarfile
import tempfile
import time
import urllib.error
import urllib.parse
import urllib.request

CHUNK=1024*1024
REMOTE_CHUNK=4*CHUNK
SQL_PART=4*CHUNK
MAX_TEMPLATE=64*CHUNK
MAX_MANIFEST=64*CHUNK
MAX_PLAN=192*CHUNK
MAX_PLAN_NETWORK=256*CHUNK
MAX_OBJECT=8*1024**3
MAX_TOTAL=20*1024**3
MAX_NETWORK=16*1024**3
MAX_ENTRIES=200000

class BoundedError(ValueError):
    pass

def fail(message):
    raise BoundedError(message)

def integer(value, maximum, minimum=0):
    if type(value) is not int or not minimum<=value<=maximum:
        fail('Некорректный размер или счётчик в плане копии.')
    return value

def digest(value):
    if not isinstance(value,str) or re.fullmatch('[a-f0-9]{64}',value) is None:
        fail('Некорректная контрольная сумма в плане копии.')
    return value

def path(value):
    if not isinstance(value,str) or not value or len(value.encode('utf-8'))>4096:
        fail('Некорректный путь в плане копии.')
    if value.startswith('/') or '\\' in value or any(ord(c)<32 or ord(c)==127 for c in value):
        fail('Недопустимый путь в плане копии.')
    if any(p in {'','.','..','.git'} or ':' in p for p in value.split('/')):
        fail('Недопустимый компонент пути в плане копии.')
    if value.startswith('var/') and value!='var/lead-files' and not value.startswith('var/lead-files/'):
        fail('План содержит постороннюю служебную папку.')
    return value

def json_object(pairs):
    result={}
    for key,value in pairs:
        if key in result: fail('План содержит повторяющиеся JSON-поля.')
        result[key]=value
    return result

def header(name,size=0,directory=False):
    member=tarfile.TarInfo(name); member.size=size; member.mtime=0
    member.mode=0o700 if directory else 0o600
    member.type=tarfile.DIRTYPE if directory else tarfile.REGTYPE
    return member

class _Fetcher:
    def __init__(self,opener,base,url,csrf,timeout,client):
        self.opener=opener; self.base=base; self.url=url; self.csrf=csrf
        self.timeout=timeout; self.client=client; self.bytes=0
        self.started=self.last=time.monotonic()

    def request(self,action,fields):
        body=urllib.parse.urlencode({'action':action,'csrf':self.csrf,**fields}).encode()
        return self.opener.open(urllib.request.Request(self.url,data=body,headers={
            'Origin':self.base,'Referer':self.url,'Content-Type':'application/x-www-form-urlencoded'},method='POST'),timeout=self.timeout)

    def received(self,data):
        self.bytes+=len(data)
        if self.bytes>MAX_NETWORK: fail('Копия превысила защитный предел 16 ГиБ сети.')
        self.client['_check_disk_reserve'](self.directory)
        now=time.monotonic()
        if now-self.last>=10:
            print(f'Получено {self.bytes/CHUNK:.0f} МиБ; {self.bytes/CHUNK/max(now-self.started,1):.1f} МиБ/с',flush=True)
            self.last=now

    def chunk(self,action,fields,size):
        for attempt in range(2):
            try:
                with self.request(action,fields) as response:
                    if response.headers.get_content_type()!='application/octet-stream' or response.headers.get('Content-Length')!=str(size):
                        fail('Сервер не подтвердил тип и размер части копии.')
                    data=bytearray()
                    while len(data)<size:
                        block=response.read(min(CHUNK,size-len(data)))
                        self.received(block)
                        if not block: raise http.client.IncompleteRead(b'',size-len(data))
                        data.extend(block)
                    extra=response.read(1); self.received(extra)
                    if extra: fail('В части копии обнаружены лишние данные.')
                    return bytes(data)
            except urllib.error.HTTPError as error:
                status=error.code; error.close()
                if status in {429,500,502,503,504} and attempt==0: continue
                if status==409: fail('Данные на сайте изменились. Начните новую полную копию.')
                fail('Сервер отказал в получении части копии.')
            except (urllib.error.URLError,OSError,http.client.HTTPException):
                if attempt==0: continue
                fail('Не удалось получить часть копии после повторной попытки.')

def _receive_plan(fetcher,destination,client):
    descriptor,name=tempfile.mkstemp(prefix='.atour-plan-',suffix='.partial',dir=destination.parent)
    local=Path(name); os.chmod(local,0o600)
    try:
        with os.fdopen(descriptor,'wb') as output:
            for attempt in range(2):
                output.seek(0); output.truncate()
                writer=client['_LocalGzipWriter'](output,max_network=MAX_PLAN_NETWORK,max_uncompressed=MAX_PLAN)
                try:
                    with fetcher.request('full_export_plan',{}) as response:
                        if response.headers.get_content_type()!='application/gzip':
                            fail('Сайт не выдал план полной копии.')
                        while True:
                            block=response.read(CHUNK)
                            if not block: break
                            fetcher.received(block); writer.feed(block)
                            if writer.downloaded_bytes>MAX_PLAN_NETWORK or writer.uncompressed_bytes>MAX_PLAN:
                                fail('План копии превысил допустимый размер.')
                        writer.finish()
                    break
                except urllib.error.HTTPError as error:
                    status=error.code; error.close()
                    if status in {429,500,502,503,504} and attempt==0: continue
                    fail('Сервер не выдал план копии.')
                except (urllib.error.URLError,OSError,http.client.HTTPException):
                    if attempt==0: continue
                    fail('Не удалось получить план копии после повторной попытки.')
            output.flush(); os.fsync(output.fileno())
        return local
    except BaseException:
        local.unlink(missing_ok=True)
        raise

class _BoundedGzip:
    def __init__(self,filename): self.stream=gzip.open(filename,'rb')
    def read(self,size=-1):
        if not 0<=size<=8*CHUNK or self.tell()+size>MAX_PLAN:
            fail('Слишком крупный заголовок архива плана.')
        return self.stream.read(size)
    def tell(self): return self.stream.tell()
    def seek(self,offset,whence=0):
        target=offset if whence==0 else self.tell()+offset if whence==1 else -1
        if not 0<=target<=MAX_PLAN: fail('Некорректное смещение в архиве плана.')
        return self.stream.seek(target)
    def close(self): self.stream.close()

def _plan_archive(filename):
    reader=_BoundedGzip(filename)
    try:
        archive=tarfile.open(fileobj=reader,mode='r:',ignore_zeros=True)
    except BaseException:
        reader.close(); raise
    return archive,reader

def _read_plan(filename,project,host):
    parts=[]; total=0; combined=hashlib.sha256(); plan=None
    archive,reader=_plan_archive(filename)
    try:
        for member in archive:
            if plan is not None: fail('План должен завершать архив.')
            if not member.isreg() or member.sparse is not None:
                fail('В архиве плана допустимы только обычные файлы.')
            if member.name=='plan.json':
                integer(member.size,MAX_MANIFEST,1)
                body=archive.extractfile(member).read(member.size)
                if len(body)!=member.size: fail('План копии оборвался.')
                try: plan=json.loads(body,object_pairs_hook=json_object)
                except (ValueError,UnicodeError): fail('План копии содержит некорректный JSON.')
            else:
                if member.name!=f'database/{len(parts):06d}.sql' or len(parts)>=MAX_ENTRIES:
                    fail('В архиве плана нарушен порядок SQL-файлов.')
                integer(member.size,MAX_TEMPLATE,1); total+=member.size
                if total>MAX_TEMPLATE: fail('SQL-шаблон превысил 64 МиБ.')
                checksum=hashlib.sha256(); remaining=member.size
                with archive.extractfile(member) as stream:
                    while remaining:
                        data=stream.read(min(CHUNK,remaining))
                        if not data: fail('SQL-шаблон оборвался.')
                        remaining-=len(data); checksum.update(data); combined.update(data)
                parts.append({'name':member.name,'bytes':member.size,'sha256':checksum.hexdigest()})
        while reader.read(CHUNK): pass
    finally:
        archive.close(); reader.close()
    _validate_plan(plan,project,host,parts,total,combined.hexdigest())
    return plan

def _validate_plan(plan,project,host,parts,total,checksum):
    if not isinstance(plan,dict) or plan.get('format')!='atour-bounded-export-v1' or plan.get('index_complete') is not True:
        fail('План копии не завершён или имеет неизвестный формат.')
    if type(plan.get('project_id')) is not int or plan['project_id']!=project or plan.get('source_host')!=host:
        fail('План относится к другому сайту или проекту.')
    if not isinstance(plan.get('source_commit'),str) or re.fullmatch('[a-f0-9]{40}',plan['source_commit']) is None:
        fail('План не содержит корректную версию исходников.')
    try: datetime.fromisoformat(plan['captured_at'].replace('Z','+00:00'))
    except (KeyError,AttributeError,TypeError,ValueError): fail('План не содержит дату снимка.')
    database=plan.get('database'); files=plan.get('files'); directories=plan.get('directories')
    if not isinstance(database,dict) or not isinstance(files,list) or not isinstance(directories,list):
        fail('В плане отсутствуют база или файлы.')
    if not isinstance(plan.get('excluded'),dict): fail('В плане отсутствует перечень исключений.')
    if not parts or database.get('parts')!=parts or database.get('bytes')!=total or database.get('sha256')!=checksum:
        fail('SQL-шаблон не соответствует контрольным суммам плана.')
    tables=database.get('tables')
    if not isinstance(tables,list) or integer(database.get('table_count'),MAX_ENTRIES)!=len(tables):
        fail('План содержит неверный перечень таблиц.')
    rows=0; names=set()
    for table in tables:
        if not isinstance(table,dict) or not isinstance(table.get('name'),str) or table['name'] in names:
            fail('План содержит повторяющиеся таблицы.')
        names.add(table['name']); rows+=integer(table.get('rows'),2**63-1)
        digest(table.get('ddl_sha256')); digest(table.get('schema_sha256'))
    if integer(database.get('total_rows'),2**63-1)!=rows:
        fail('Число строк в плане не подтверждено.')
    blobs=database.get('external_blobs')
    if not isinstance(blobs,list) or len(blobs)>MAX_ENTRIES:
        fail('В плане отсутствует перечень двоичных данных.')
    end=0; identities=set(); restored=total
    for blob in blobs:
        if not isinstance(blob,dict): fail('Некорректная запись двоичных данных.')
        key=blob.get('primary_key')
        if not isinstance(key,dict): fail('Отсутствует первичный ключ двоичных данных.')
        for ident in [blob.get('table'),blob.get('column'),key.get('name')]:
            if not isinstance(ident,str) or re.fullmatch('[A-Za-z_][A-Za-z0-9_]{0,63}',ident) is None:
                fail('Некорректный идентификатор двоичных данных.')
        if not isinstance(key.get('value'),str) or not key['value'] or len(key['value'])>4096 or '\0' in key['value']:
            fail('Некорректный первичный ключ двоичных данных.')
        identity=(blob['table'],blob['column'],key['name'],key['value'])
        if identity in identities: fail('План содержит повторяющиеся двоичные данные.')
        identities.add(identity)
        offset=integer(blob.get('offset'),total-3)
        if offset<end: fail('Смещения двоичных данных пересекаются или не упорядочены.')
        end=offset+3; restored+=2*integer(blob.get('bytes'),MAX_OBJECT)
        digest(blob.get('sha256'))
    if restored>MAX_OBJECT: fail('Восстановленная база превысила защитный предел.')
    if len(files)>MAX_ENTRIES or len(directories)>MAX_ENTRIES: fail('В плане слишком много файлов.')
    by_path={}; total_bytes=restored
    for file in files:
        if not isinstance(file,dict): fail('Некорректная запись файла в плане.')
        name=path(file.get('path'))
        if name in by_path or name in {'var','var/lead-files'}: fail('План содержит повторяющийся или служебный файл.')
        by_path[name]=file; total_bytes+=integer(file.get('bytes'),MAX_OBJECT); digest(file.get('sha256'))
    dirs=set()
    for directory in directories:
        name=path(directory)
        if name in dirs or name in by_path: fail('План содержит конфликтующие каталоги.')
        dirs.add(name)
    if len(files)+len(dirs)+(restored+SQL_PART-1)//SQL_PART+2>MAX_ENTRIES:
        fail('В итоговой копии слишком много элементов архива.')
    if not {'var','var/lead-files'}<=dirs: fail('В плане отсутствует папка приватных вложений.')
    for name in set(by_path)|dirs:
        ancestors=name.split('/')[:-1]
        for count in range(1,len(ancestors)+1):
            if '/'.join(ancestors[:count]) in by_path: fail('Файл используется как каталог.')
    if total_bytes>MAX_TOTAL: fail('Копия превысила защитный предел 20 ГиБ.')
    references=database.get('private_lead_files')
    if plan.get('private_lead_files')!='complete' or not isinstance(references,dict) or type(references.get('table_present')) is not bool:
        fail('Полнота приватных вложений не подтверждена.')
    refs=references.get('references')
    if not isinstance(refs,list) or integer(references.get('count'),MAX_ENTRIES)!=len(refs):
        fail('Некорректный перечень приватных вложений.')
    if not references['table_present'] and refs: fail('Ссылки на вложения не соответствуют базе.')
    for reference in refs:
        if not isinstance(reference,dict): fail('Некорректная ссылка на вложение.')
        name=path(reference.get('path'))
        if not name.startswith('var/lead-files/') or name not in by_path or by_path[name]['bytes']!=reference.get('size'):
            fail('Не все вложения заявок присутствуют в плане.')

class _Template:
    def __init__(self,filename):
        self.archive,self.reader=_plan_archive(filename); self.members=iter(self.archive)
        self.stream=None; self.remaining=0; self.position=0
    def read(self,size):
        if not 0<=size<=CHUNK: fail('Непредусмотренный размер чтения SQL-шаблона.')
        while self.remaining==0:
            if self.stream is not None: self.stream.close()
            member=next(self.members,None)
            if member is None or member.name=='plan.json': return b''
            self.remaining=member.size; self.stream=self.archive.extractfile(member)
        data=self.stream.read(min(size,self.remaining))
        if not data: fail('SQL-шаблон оборвался при сборке.')
        self.remaining-=len(data); self.position+=len(data)
        return data
    def exact(self,size):
        data=bytearray()
        while len(data)<size:
            block=self.read(min(CHUNK,size-len(data)))
            if not block: fail('Смещение двоичных данных выходит за SQL-шаблон.')
            data.extend(block)
        return bytes(data)
    def close(self):
        if self.stream is not None: self.stream.close()
        self.archive.close(); self.reader.close()

class _RemoteReader:
    def __init__(self,fetcher,action,fields,size,checksum):
        self.fetcher=fetcher; self.action=action; self.fields=fields
        self.size=size; self.expected=checksum; self.position=0; self.requested=0
        self.buffer=b''; self.buffer_offset=0; self.sha=hashlib.sha256()
    def read(self,size):
        if not 0<=size<=CHUNK: fail('Непредусмотренный размер чтения части копии.')
        if not size or self.position==self.size: return b''
        target=min(size,self.size-self.position); result=bytearray()
        while len(result)<target:
            if self.buffer_offset==len(self.buffer):
                length=min(REMOTE_CHUNK,self.size-self.requested)
                self.buffer=self.fetcher.chunk(self.action,{**self.fields,'offset':self.requested,'length':length},length)
                self.requested+=length; self.buffer_offset=0
            take=min(target-len(result),len(self.buffer)-self.buffer_offset)
            result.extend(memoryview(self.buffer)[self.buffer_offset:self.buffer_offset+take]); self.buffer_offset+=take
        result=bytes(result)
        self.position+=len(result); self.sha.update(result)
        return result
    def finish(self):
        if self.position!=self.size or self.sha.hexdigest()!=self.expected:
            fail('Контрольная сумма двоичных данных или файла не совпала со снимком.')

class _SqlWriter:
    def __init__(self,archive):
        self.archive=archive; self.buffer=bytearray(); self.parts=[]; self.bytes=0; self.sha=hashlib.sha256()
    def write(self,data):
        view=memoryview(data)
        while view:
            length=min(SQL_PART-len(self.buffer),len(view)); self.buffer.extend(view[:length]); view=view[length:]
            if len(self.buffer)==SQL_PART: self.flush()
    def flush(self):
        if not self.buffer: return
        data=bytes(self.buffer); self.buffer.clear(); name=f'database/{len(self.parts):06d}.sql'
        self.archive.addfile(header(name,len(data)),io.BytesIO(data))
        self.parts.append({'name':name,'bytes':len(data),'sha256':hashlib.sha256(data).hexdigest()})
        self.bytes+=len(data); self.sha.update(data)

class _DiskWriter:
    def __init__(self,output,directory,check): self.output=output; self.directory=directory; self.check=check; self.bytes=0; self.next=32*CHUNK
    def write(self,data):
        if self.bytes+len(data)>=self.next:
            self.check(self.directory); self.next=(self.bytes+len(data))//(32*CHUNK)*(32*CHUNK)+32*CHUNK
        written=self.output.write(data)
        if written!=len(data): fail('Не удалось записать всю часть копии на Mac.')
        self.bytes+=written; return written
    def flush(self): self.output.flush()

def _restore_sql(plan_filename,plan,fetcher,writer):
    template=_Template(plan_filename)
    try:
        for blob in plan['database']['external_blobs']:
            remaining=blob['offset']-template.position
            while remaining:
                data=template.exact(min(CHUNK,remaining)); writer.write(data); remaining-=len(data)
            if template.exact(3)!=b"X''": fail('На ожидаемом смещении нет SQL-маркера двоичных данных.')
            key=blob['primary_key']
            remote=_RemoteReader(fetcher,'full_export_blob',{
                'table':blob['table'],'column':blob['column'],'key_name':key['name'],'key_value':key['value'],
                'expected_bytes':blob['bytes'],'expected_sha256':blob['sha256']},blob['bytes'],blob['sha256'])
            writer.write(b"X'")
            while True:
                data=remote.read(CHUNK)
                if not data: break
                writer.write(binascii.hexlify(data))
            remote.finish(); writer.write(b"'")
        while True:
            data=template.read(CHUNK)
            if not data: break
            writer.write(data)
        if template.position!=plan['database']['bytes']: fail('Прочитан не весь SQL-шаблон.')
        writer.flush()
    finally: template.close()

def download(opener,base,url,csrf,destination,project,timeout,*,client):
    plan_filename=None; temporary=None
    fetcher=_Fetcher(opener,base,url,csrf,timeout,client); fetcher.directory=destination.parent
    check=client['_check_disk_reserve']; check(destination.parent)
    try:
        print('Получаю согласованный снимок базы и план файлов…',flush=True)
        plan_filename=_receive_plan(fetcher,destination,client)
        plan=_read_plan(plan_filename,project,urllib.parse.urlsplit(base).hostname)
        descriptor,name=tempfile.mkstemp(prefix='.atour-download-',suffix='.partial',dir=destination.parent)
        temporary=Path(name); os.chmod(temporary,0o600)
        with os.fdopen(descriptor,'wb') as output:
            saved=_DiskWriter(output,destination.parent,check)
            with gzip.GzipFile(fileobj=saved,mode='wb',compresslevel=1,mtime=0) as compressed:
                with tarfile.open(fileobj=compressed,mode='w|',format=tarfile.PAX_FORMAT) as archive:
                    writer=_SqlWriter(archive); _restore_sql(plan_filename,plan,fetcher,writer)
                    archive.addfile(header('files/',directory=True))
                    for directory in plan['directories']:
                        archive.addfile(header('files/'+directory+'/',directory=True))
                    for file in plan['files']:
                        remote=_RemoteReader(fetcher,'full_export_file',{'path':file['path'],'expected_bytes':file['bytes']},file['bytes'],file['sha256'])
                        archive.addfile(header('files/'+file['path'],file['bytes']),remote)
                        remote.finish()
                    database={key:value for key,value in plan['database'].items() if key!='external_blobs'}
                    database.update(parts=writer.parts,bytes=writer.bytes,sha256=writer.sha.hexdigest())
                    manifest={key:plan[key] for key in ['project_id','source_host','source_commit','captured_at','files','private_lead_files','excluded']}
                    manifest.update(format='atour-browser-export-v1',complete=True,database=database,compression_level=1,
                                    completed_at=datetime.now(timezone.utc).isoformat())
                    data=json.dumps(manifest,ensure_ascii=False,separators=(',',':')).encode('utf-8')
                    if len(data)>MAX_MANIFEST: fail('Итоговый manifest превысил 64 МиБ.')
                    archive.addfile(header('capture.json',len(data)),io.BytesIO(data))
            output.flush(); os.fsync(output.fileno()); saved_bytes=saved.bytes
        check(destination.parent)
        if temporary.stat().st_size!=saved_bytes: fail('Размер сохранённой копии не подтверждён.')
        print('Все части получены. Проверяю архив…',flush=True)
        summary=client['verify_capture'](temporary,project)
        os.link(temporary,destination); temporary.unlink(); temporary=None
        return {'path':str(destination),'bytes':saved_bytes,'downloaded_bytes':fetcher.bytes,**summary}
    finally:
        if plan_filename is not None: plan_filename.unlink(missing_ok=True)
        if temporary is not None: temporary.unlink(missing_ok=True)
