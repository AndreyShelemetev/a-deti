#!/usr/bin/env python3
"""Download an authenticated native-admin capture; credentials stay in memory."""
from __future__ import annotations
import argparse
import getpass
import gzip
from html.parser import HTMLParser
import http.cookiejar
import importlib.util
import json
import os
from pathlib import Path
import shutil
import socket
import ssl
import sys
import tarfile
import tempfile
import time
import urllib.error
import urllib.parse
import urllib.request
import warnings
import zlib

NETWORK_CHUNK_BYTES=1024*1024
PLAIN_CHUNK_BYTES=1024*1024
MAX_NETWORK_BYTES=16*1024**3
MAX_UNCOMPRESSED_BYTES=20*1024**3
DISK_CHECK_INTERVAL=32*1024*1024
MIN_FREE_BYTES=2*1024**3

class CaptureError(ValueError):
    pass

class _LocalGzipWriter:
    """Recompress one verified gzip member without buffering its uncompressed tar."""
    def __init__(self, output, *, max_network=None, max_uncompressed=None):
        self.output=output
        self.decoder=zlib.decompressobj(wbits=31)
        self.encoder=zlib.compressobj(level=1,wbits=31)
        self.downloaded_bytes=0
        self.uncompressed_bytes=0
        self.saved_bytes=0
        self.max_network=MAX_NETWORK_BYTES if max_network is None else max_network
        self.max_uncompressed=MAX_UNCOMPRESSED_BYTES if max_uncompressed is None else max_uncompressed

    def _save(self, block):
        if block:
            self.output.write(block)
            self.saved_bytes+=len(block)

    def feed(self, chunk):
        self.downloaded_bytes+=len(chunk)
        if self.downloaded_bytes>self.max_network:
            raise CaptureError('Копия превысила защитный предел 16 ГиБ сети.')
        if self.decoder.eof and chunk:
            raise CaptureError('В копии обнаружены лишние данные после gzip.')
        pending=chunk
        while True:
            try:
                plain=self.decoder.decompress(pending,PLAIN_CHUNK_BYTES)
            except zlib.error:
                raise CaptureError('Повреждён поток gzip копии.') from None
            pending=self.decoder.unconsumed_tail
            if self.decoder.unused_data:
                raise CaptureError('В копии обнаружены лишние данные после gzip.')
            self.uncompressed_bytes+=len(plain)
            if self.uncompressed_bytes>self.max_uncompressed:
                raise CaptureError('Распакованная копия превысила защитный предел 20 ГиБ.')
            if plain:
                self._save(self.encoder.compress(plain))
            if self.decoder.eof:
                break
            if pending or len(plain)==PLAIN_CHUNK_BYTES:
                continue
            break

    def finish(self):
        # eof becomes true only after the input CRC and gzip length trailer pass.
        # Never use decoder.flush(): its output would not have a bounded length.
        if not self.decoder.eof:
            raise CaptureError('Поток gzip копии оборвался до завершения.')
        self._save(self.encoder.flush(zlib.Z_FINISH))

def _check_disk_reserve(directory):
    if shutil.disk_usage(directory).free<MIN_FREE_BYTES:
        raise CaptureError('На Mac осталось меньше 2 ГиБ. Освободите место и повторите выгрузку.')

class CsrfParser(HTMLParser):
    def __init__(self):
        super().__init__(); self.tokens=[]
    def handle_starttag(self, tag, attrs):
        values=dict(attrs)
        if tag=='input' and values.get('name')=='csrf' and values.get('value'):
            self.tokens.append(values['value'])

class SameOriginRedirect(urllib.request.HTTPRedirectHandler):
    def __init__(self, origin):
        super().__init__(); self.origin=origin
    def redirect_request(self, req, fp, code, msg, headers, newurl):
        parsed=urllib.parse.urlsplit(newurl)
        if (parsed.scheme,parsed.netloc)!=self.origin:
            raise CaptureError('Сайт перенаправил запрос на другой адрес. Вход остановлен.')
        return super().redirect_request(req,fp,code,msg,headers,newurl)

def origin(value):
    parsed=urllib.parse.urlsplit(value)
    if parsed.scheme!='https' or not parsed.hostname or parsed.username or parsed.password or parsed.query or parsed.fragment or parsed.path not in ('','/'):
        raise CaptureError('Укажите HTTPS-адрес сайта без пути, пароля и параметров.')
    return parsed.scheme+'://'+parsed.netloc

def verify_capture(path:Path, project:int):
    # Drain gzip as well as tar so a truncated trailer never counts as success.
    with gzip.open(path,'rb') as stream:
        while stream.read(1024*1024): pass
    with tarfile.open(path,'r:gz') as archive:
        member=archive.getmember('capture.json')
        if not member.isfile() or not 1<=member.size<=64*1024*1024:
            raise CaptureError('Некорректный завершающий manifest.')
        metadata=json.load(archive.extractfile(member))
        if metadata.get('format')!='atour-browser-export-v1' or metadata.get('complete') is not True or metadata.get('project_id')!=project:
            raise CaptureError('Копия не завершена или относится к другому проекту.')
    return {'project_id':project,'source_commit':metadata.get('source_commit'),'table_count':metadata.get('database',{}).get('table_count'),'files':len(metadata.get('files',[]))}

def _destination(destination):
    destination=Path(destination).expanduser().resolve()
    repository=Path(__file__).resolve().parents[1]
    if destination==repository or repository in destination.parents:
        raise CaptureError('Сохраняйте персональные данные вне репозитория.')
    if destination.exists(): raise CaptureError('Итоговый файл уже существует. Выберите новое имя.')
    destination.parent.mkdir(mode=0o700,parents=True,exist_ok=True)
    return destination

def _login_session(base, login, password, timeout, context):
    base=origin(base)
    _context=context
    context=_context if _context is not None else ssl.create_default_context(cafile='/etc/ssl/cert.pem' if Path('/etc/ssl/cert.pem').is_file() else None)
    parsed=urllib.parse.urlsplit(base)
    opener=urllib.request.build_opener(urllib.request.HTTPSHandler(context=context),SameOriginRedirect((parsed.scheme,parsed.netloc)),urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))
    opener.addheaders=[('User-Agent','ATour-authorized-backup/1'),('Cache-Control','no-cache')]
    url=base+'/site-admin?tab=tools'
    with opener.open(url,timeout=timeout) as response:
        response.read(2*1024*1024)
    body=urllib.parse.urlencode({'do':'login','login':login,'password':password}).encode()
    request=urllib.request.Request(url,data=body,headers={'Origin':base,'Content-Type':'application/x-www-form-urlencoded'},method='POST')
    with opener.open(request,timeout=timeout) as response:
        page=response.read(2*1024*1024).decode('utf-8','replace')
    password=''; body=b''
    parser=CsrfParser(); parser.feed(page)
    if not parser.tokens or 'Скачать полную копию сайта' not in page or 'Вход в управление сайтом' in page:
        raise CaptureError('Вход не подтверждён. Проверьте пароль и наличие обновления экспорта в админке.')
    return base,opener,url,parser.tokens[0]

def _download_legacy(base, login, password, destination, project=511, timeout=120, *, _context=None):
    destination=_destination(destination)
    base,opener,url,csrf=_login_session(base,login,password,timeout,_context)
    body=urllib.parse.urlencode({'action':'full_export','csrf':csrf}).encode()
    request=urllib.request.Request(url,data=body,headers={'Origin':base,'Referer':url,'Content-Type':'application/x-www-form-urlencoded'},method='POST')
    temporary=None
    try:
        with opener.open(request,timeout=timeout) as response:
            if response.headers.get_content_type()!='application/gzip' or 'attachment' not in response.headers.get('Content-Disposition','').lower():
                raise CaptureError('Сайт не выдал файл копии. Проверьте сообщение во вкладке «Сервис».')
            descriptor,name=tempfile.mkstemp(prefix='.atour-download-',suffix='.partial',dir=destination.parent)
            temporary=Path(name); os.chmod(temporary,0o600)
            total=0; started=last=time.monotonic(); next_disk_check=DISK_CHECK_INTERVAL
            with os.fdopen(descriptor,'wb') as output:
                _check_disk_reserve(destination.parent)
                recompressed=_LocalGzipWriter(output)
                while True:
                    chunk=response.read(NETWORK_CHUNK_BYTES)
                    if not chunk: break
                    recompressed.feed(chunk); total=recompressed.downloaded_bytes
                    if total>=next_disk_check:
                        _check_disk_reserve(destination.parent)
                        next_disk_check=(total//DISK_CHECK_INTERVAL+1)*DISK_CHECK_INTERVAL
                    now=time.monotonic()
                    if now-last>=10:
                        print(f'Получено {total/1024**2:.0f} МиБ; {total/1024**2/max(now-started,1):.1f} МиБ/с',flush=True); last=now
                recompressed.finish()
                output.flush(); os.fsync(output.fileno())
                saved_bytes=recompressed.saved_bytes
            _check_disk_reserve(destination.parent)
            if temporary.stat().st_size!=saved_bytes:
                raise CaptureError('Размер сохранённой копии не подтверждён.')
        print('Проверяю завершение gzip и manifest…',flush=True)
        summary=verify_capture(temporary,project)
        # Exclusive publication, including on macOS: never replace an existing destination.
        os.link(temporary,destination); temporary.unlink(); temporary=None
        return {'path':str(destination),'bytes':saved_bytes,'downloaded_bytes':total,**summary}
    finally:
        if temporary is not None: temporary.unlink(missing_ok=True)

_BOUNDED=None

def _bounded_module():
    global _BOUNDED
    if _BOUNDED is None:
        spec=importlib.util.spec_from_file_location('atour_capture_bounded',Path(__file__).with_name('capture-bounded.py'))
        _BOUNDED=importlib.util.module_from_spec(spec); spec.loader.exec_module(_BOUNDED)
    return _BOUNDED

def download(base, login, password, destination, project=511, timeout=120, *, _context=None, _legacy=False):
    # Compatibility is explicit and private; the CLI always uses bounded v2.
    if _legacy:
        return _download_legacy(base,login,password,destination,project,timeout,_context=_context)
    destination=_destination(destination)
    base,opener,url,csrf=_login_session(base,login,password,timeout,_context)
    module=_bounded_module()
    try:
        return module.download(opener,base,url,csrf,destination,project,timeout,client=globals())
    except module.BoundedError as error:
        raise CaptureError(str(error)) from None

def main():
    parser=argparse.ArgumentParser(description=__doc__)
    parser.add_argument('site'); parser.add_argument('output',type=Path)
    parser.add_argument('--login',default='admingd'); parser.add_argument('--project',type=int,default=511)
    parser.add_argument('--timeout',type=int,default=120,help='Ожидание одного чтения сети; не общий лимит скачивания.')
    args=parser.parse_args()
    if args.project<1 or args.timeout<1: parser.error('Неверный проект или сетевой таймаут.')
    # This application hosts on IPv4; avoid a broken IPv6 route while retaining normal TLS verification.
    original=socket.getaddrinfo
    socket.getaddrinfo=lambda h,p,family=0,type=0,proto=0,flags=0:original(h,p,socket.AF_INET,type,proto,flags)
    secret=''
    try:
        try:
            # getpass warns before its stdin fallback; turn that warning into a
            # refusal so an unavailable TTY never leads to visible password input.
            with warnings.catch_warnings():
                warnings.simplefilter('error',getpass.GetPassWarning)
                secret=getpass.getpass('Пароль админки сайта (ввод скрыт): ')
        except getpass.GetPassWarning:
            raise CaptureError('Скрытый ввод пароля недоступен; запустите команду в обычном терминале') from None
        except (EOFError,KeyboardInterrupt):
            raise CaptureError('Ввод пароля отменён') from None
        result=download(args.site,args.login,secret,args.output,args.project,args.timeout)
        print(json.dumps(result,ensure_ascii=False),flush=True)
    except (CaptureError,EOFError,tarfile.TarError,urllib.error.URLError,OSError,KeyError,json.JSONDecodeError) as error:
        # The request, credentials, response body and SQL never enter diagnostics.
        detail=str(error) if isinstance(error,CaptureError) else type(error).__name__
        print('Выгрузка не завершена: '+detail+'. Итоговый файл не опубликован.',file=sys.stderr)
        return 1
    finally:
        secret=''
    return 0

if __name__=='__main__': raise SystemExit(main())
