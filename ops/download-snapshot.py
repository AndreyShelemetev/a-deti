#!/usr/bin/env python3
"""Download and verify the encrypted A-deti release snapshot without decrypting it."""
from __future__ import annotations

import argparse
import hashlib
import http.client
import json
import os
from pathlib import Path
import re
import shutil
import ssl
import sys
import tempfile
import time
import urllib.error
import urllib.parse
import urllib.request

REPOSITORY='AndreyShelemetev/a-deti'
DEFAULT_RELEASE='live-backup-20261224'
ALLOWED_HOSTS={'github.com','release-assets.githubusercontent.com'}
INDEX_NAME='snapshot-parts.json'
MAX_INDEX=1024*1024
MAX_PARTS=64
MAX_PART=64*1024*1024
CHUNK=1024*1024

class DownloadError(ValueError):
    pass

def fail(message): raise DownloadError(message)

def safe_name(value):
    if not isinstance(value,str) or re.fullmatch('[A-Za-z0-9][A-Za-z0-9._-]{0,199}',value) is None or value in {'.','..'}:
        fail('Invalid release asset filename.')
    return value

def release_tag(value):
    if not isinstance(value,str) or re.fullmatch('[A-Za-z0-9][A-Za-z0-9._-]{0,127}',value) is None:
        fail('Invalid release tag.')
    return value

def asset_url(tag,name):
    return 'https://github.com/'+REPOSITORY+'/releases/download/'+urllib.parse.quote(release_tag(tag),safe='')+'/'+urllib.parse.quote(safe_name(name),safe='')

def check_url(value):
    parsed=urllib.parse.urlsplit(value)
    try: port=parsed.port
    except ValueError: fail('Invalid HTTPS asset address.')
    if parsed.scheme!='https' or parsed.hostname not in ALLOWED_HOSTS or parsed.username or parsed.password or port not in {None,443} or parsed.fragment or any(ord(c)<33 or ord(c)==127 for c in value):
        fail('Asset redirect is outside the permitted HTTPS hosts.')
    return value

class AssetRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self,request,fp,code,msg,headers,newurl):
        check_url(newurl)
        count=getattr(request,'_snapshot_redirects',0)+1
        if count>5: fail('Too many release asset redirects.')
        redirected=super().redirect_request(request,fp,code,msg,headers,newurl)
        if redirected is not None:redirected._snapshot_redirects=count
        return redirected

class HTTPSAssets:
    def __init__(self):
        context=ssl.create_default_context(cafile='/etc/ssl/cert.pem' if Path('/etc/ssl/cert.pem').is_file() else None)
        self.opener=urllib.request.build_opener(urllib.request.HTTPSHandler(context=context),AssetRedirect())
    def __call__(self,url,timeout):
        check_url(url)
        request=urllib.request.Request(url,headers={'User-Agent':'A-deti-encrypted-snapshot/1','Accept-Encoding':'identity'})
        return self.opener.open(request,timeout=timeout)

def unique(pairs):
    result={}
    for key,value in pairs:
        if key in result:fail('Duplicate snapshot index field.')
        result[key]=value
    return result

def integer(value,maximum,minimum=1):
    if type(value) is not int or not minimum<=value<=maximum:fail('Invalid snapshot byte count.')
    return value

def digest(value):
    if not isinstance(value,str) or re.fullmatch('[a-f0-9]{64}',value) is None:fail('Invalid snapshot SHA256.')
    return value

def validate_index(index):
    if not isinstance(index,dict) or type(index.get('version')) is not int or index['version']!=1:
        fail('Unsupported snapshot index version.')
    name=safe_name(index.get('file_name'))
    if not name.endswith('.tar.gz.age'):fail('The snapshot must remain an encrypted .tar.gz.age file.')
    total=integer(index.get('bytes'),MAX_PARTS*MAX_PART);digest(index.get('sha256'))
    parts=index.get('parts')
    if not isinstance(parts,list) or not 1<=len(parts)<=MAX_PARTS:fail('Invalid number of snapshot parts.')
    seen=set();count=0
    for part in parts:
        if not isinstance(part,dict):fail('Invalid snapshot part metadata.')
        asset=safe_name(part.get('name'))
        if asset in seen or asset in {INDEX_NAME,name}:fail('Duplicate or reserved snapshot part filename.')
        seen.add(asset);count+=integer(part.get('bytes'),MAX_PART);digest(part.get('sha256'))
    if count!=total:fail('Snapshot parts do not add up to the declared size.')
    return index

def parse_index(data):
    if not 0<len(data)<=MAX_INDEX:fail('Snapshot index is empty or larger than 1 MiB.')
    try:index=json.loads(data,object_pairs_hook=unique)
    except (ValueError,UnicodeError):fail('Invalid snapshot index JSON.')
    return validate_index(index)

def _http_error(error,attempt):
    status=error.code;error.close()
    if status in {429,500,502,503,504} and attempt==0:return
    if status==404:fail('A required release asset is missing.')
    fail('The release asset server refused the download.')

def read_index(tag,local,transport,timeout):
    if local is not None:
        with Path(local).expanduser().open('rb') as stream:data=stream.read(MAX_INDEX+1)
        return parse_index(data)
    for attempt in range(2):
        try:
            with transport(asset_url(tag,INDEX_NAME),timeout) as response:
                declared=response.headers.get('Content-Length')
                if declared is not None and (not declared.isascii() or not declared.isdigit() or int(declared)>MAX_INDEX):
                    fail('Snapshot index is larger than 1 MiB.')
                data=bytearray()
                while len(data)<=MAX_INDEX:
                    block=response.read(min(CHUNK,MAX_INDEX+1-len(data)))
                    if not block:break
                    data.extend(block)
                if declared is not None and len(data)!=int(declared):raise http.client.IncompleteRead(b'',1)
            return parse_index(data)
        except urllib.error.HTTPError as error:_http_error(error,attempt)
        except (urllib.error.URLError,OSError,http.client.HTTPException):
            if attempt:fail('Could not download the snapshot index after retrying.')

def output_path(value):
    raw=Path(value).expanduser().absolute()
    safe_name(raw.name)
    if not raw.name.endswith('.tar.gz.age') or raw.name in {'.tar.gz.age','..tar.gz.age'}:
        fail('Choose an output filename ending in .tar.gz.age.')
    if os.path.lexists(raw):fail('The output already exists; choose a new filename.')
    destination=raw.parent.resolve()/raw.name
    for directory in destination.parents:
        if os.path.lexists(directory/'.git'):fail('Save the encrypted snapshot outside Git working trees.')
    if os.path.lexists(destination):fail('The output already exists; choose a new filename.')
    destination.parent.mkdir(mode=0o700,parents=True,exist_ok=True)
    return destination

def _receive_part(transport,url,part,output,combined,progress,timeout):
    start=output.tell();baseline=combined.copy()
    for attempt in range(2):
        output.seek(start);output.truncate();combined=baseline.copy();checksum=hashlib.sha256();received=0
        try:
            with transport(url,timeout) as response:
                declared=response.headers.get('Content-Length')
                if declared is not None and declared!=str(part['bytes']):fail('Snapshot part has an unexpected length.')
                while received<part['bytes']:
                    block=response.read(min(CHUNK,part['bytes']-received))
                    if not block:raise http.client.IncompleteRead(b'',part['bytes']-received)
                    if len(block)>part['bytes']-received:fail('Snapshot part exceeded its declared length.')
                    try:written=output.write(block)
                    except OSError:fail('Could not save the encrypted snapshot.')
                    if written!=len(block):fail('Could not save the complete encrypted snapshot.')
                    received+=len(block);checksum.update(block);combined.update(block);progress(len(block))
                extra=response.read(1)
                if extra:fail('Snapshot part contains trailing data.')
            if received!=part['bytes'] or checksum.hexdigest()!=part['sha256']:fail('Snapshot part SHA256 does not match the index.')
            return combined
        except urllib.error.HTTPError as error:_http_error(error,attempt)
        except (urllib.error.URLError,OSError,http.client.HTTPException):
            if attempt:fail('Could not download a snapshot part after retrying.')
    fail('Snapshot part did not finish.')

def download_snapshot(release,output,*,index=None,timeout=120,_transport=None):
    tag=release_tag(release);destination=output_path(output)
    if type(timeout) is not int or timeout<1:fail('The network idle timeout must be positive.')
    transport=_transport or HTTPSAssets();metadata=read_index(tag,index,transport,timeout)
    if shutil.disk_usage(destination.parent).free<metadata['bytes']:fail('There is not enough free space for the encrypted snapshot.')
    network_bytes=0;last=started=time.monotonic()
    def progress(size):
        nonlocal network_bytes,last
        network_bytes+=size;now=time.monotonic()
        if now-last>=10:
            print(f'Downloaded {network_bytes/CHUNK:.0f} MiB ({network_bytes/CHUNK/max(now-started,1):.1f} MiB/s)',flush=True);last=now
    # One ciphertext file, never individual part files or decrypted material.
    with tempfile.TemporaryDirectory(prefix='.snapshot-download-',dir=destination.parent) as directory:
        os.chmod(directory,0o700);partial=Path(directory)/'encrypted.partial'
        descriptor=os.open(partial,os.O_WRONLY|os.O_CREAT|os.O_EXCL|getattr(os,'O_NOFOLLOW',0),0o600)
        with os.fdopen(descriptor,'wb') as stream:
            os.fchmod(stream.fileno(),0o600);combined=hashlib.sha256()
            for number,part in enumerate(metadata['parts'],1):
                combined=_receive_part(transport,asset_url(tag,part['name']),part,stream,combined,progress,timeout)
                print(f'Verified part {number}/{len(metadata["parts"])}',flush=True)
            stream.flush();os.fsync(stream.fileno());size=stream.tell()
        if size!=metadata['bytes'] or partial.stat().st_size!=size or combined.hexdigest()!=metadata['sha256']:
            fail('Complete encrypted snapshot SHA256 or size does not match the index.')
        os.link(partial,destination)
    return {'path':str(destination),'bytes':size,'sha256':combined.hexdigest(),'parts':len(metadata['parts']),'downloaded_bytes':network_bytes}

def main():
    parser=argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--release',default=DEFAULT_RELEASE);parser.add_argument('--output',type=Path,required=True)
    parser.add_argument('--index',type=Path,help='Optional locally saved snapshot-parts.json; part URLs still use the fixed repository.')
    parser.add_argument('--timeout',type=int,default=120,help='Network idle timeout, not a total download limit.')
    args=parser.parse_args()
    try:
        print(json.dumps(download_snapshot(args.release,args.output,index=args.index,timeout=args.timeout)),flush=True);return 0
    except (Exception,KeyboardInterrupt) as error:
        detail=str(error) if isinstance(error,DownloadError) else type(error).__name__
        print('Encrypted snapshot download failed: '+detail+'. No existing file was replaced.',file=sys.stderr);return 1

if __name__=='__main__':raise SystemExit(main())
