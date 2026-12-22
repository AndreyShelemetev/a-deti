#!/usr/bin/env python3
"""Privately assemble a complete HTTP capture into a verified SiteBackups archive.

No SQL, configuration, media, or attachment is extracted onto the filesystem.
Only a mode-0600 compressed output is staged; the existing restore validator
must accept it before it is atomically published without replacing any file.
"""
from __future__ import annotations

import argparse
from contextlib import contextmanager
from dataclasses import dataclass
from datetime import datetime
import gzip
import hashlib
import io
import json
import os
from pathlib import Path, PurePosixPath
import re
import stat
import subprocess
import sys
import tarfile
import tempfile

DEFAULT_VALIDATOR = Path(__file__).resolve().with_name('snapshot-validate.py')
CHUNK = 1024 * 1024


class InvalidCapture(ValueError):
    pass


@dataclass(frozen=True)
class Limits:
    archive: int = 4 * 1024**3
    total: int = 20 * 1024**3
    file: int = 8 * 1024**3
    members: int = 200000
    manifest: int = 64 * 1024**2


def canonical(raw: object, *, relative: bool = False) -> str:
    if not isinstance(raw, str) or not raw or len(raw.encode('utf-8', 'strict')) > 4096:
        raise InvalidCapture('Invalid archive path.')
    if any(ord(c) < 32 or ord(c) == 127 for c in raw) or '\\' in raw:
        raise InvalidCapture('Control characters or backslashes in archive path.')
    name = raw.rstrip('/')
    path = PurePosixPath(name)
    if path.is_absolute() or any(p in {'', '.', '..', '.git'} or ':' in p for p in name.split('/')):
        raise InvalidCapture('Absolute, ambiguous, git, or traversing archive path.')
    if relative:
        if name.startswith('var/') and name != 'var/lead-files' and not name.startswith('var/lead-files/'):
            raise InvalidCapture('Only private lead attachments may be captured from var/.')
    elif name not in {'files', 'database', 'capture.json'} and not name.startswith(('files/', 'database/')):
        raise InvalidCapture('Unknown capture member outside files/, database/, capture.json.')
    if not relative and name.startswith('files/'):
        canonical(name[6:], relative=True)
    return name


def integer(value: object, label: str, maximum: int, minimum: int = 0) -> int:
    if type(value) is not int or not minimum <= value <= maximum:
        raise InvalidCapture('Invalid ' + label + '.')
    return value


def digest(value: object) -> str:
    if not isinstance(value, str) or re.fullmatch('[a-f0-9]{64}', value) is None:
        raise InvalidCapture('Invalid SHA-256 metadata.')
    return value


def json_object(pairs: list) -> dict:
    result = {}
    for key, value in pairs:
        if key in result:
            raise InvalidCapture('Duplicate JSON object key.')
        result[key] = value
    return result


class BoundedGzip:
    """Keep tar metadata reads bounded, including before TarInfo is returned."""
    def __init__(self, source, maximum):
        self.stream = gzip.GzipFile(fileobj=source, mode='rb')
        self.maximum = maximum

    def read(self, size=-1):
        if size < 0 or size > 8 * CHUNK:
            raise InvalidCapture('Unbounded or oversized tar metadata read.')
        if self.tell() + size > self.maximum:
            raise InvalidCapture('Uncompressed tar exceeds its limit.')
        return self.stream.read(size)

    def tell(self):
        return self.stream.tell()

    def seek(self, offset, whence=0):
        target = offset if whence == 0 else self.tell() + offset if whence == 1 else -1
        if not 0 <= target <= self.maximum:
            raise InvalidCapture('Tar seek exceeds its limit.')
        return self.stream.seek(target)

    def close(self):
        self.stream.close()


@contextmanager
def capture_tar(source, limits):
    source.seek(0)
    reader = BoundedGzip(source, limits.total + limits.members * 2048 + limits.manifest)
    try:
        # ignore_zeros scans beyond ordinary tar EOF padding, so later members
        # cannot evade the final-manifest/coverage check; gzip verifies its CRC.
        with tarfile.open(fileobj=reader, mode='r:', ignore_zeros=True) as archive:
            yield archive
        while reader.read(CHUNK):
            pass
    finally:
        reader.close()


def hash_stream(stream, size, combined=None):
    checksum = hashlib.sha256()
    remaining = size
    while remaining:
        data = stream.read(min(CHUNK, remaining))
        if not data:
            raise InvalidCapture('Truncated capture member.')
        checksum.update(data)
        if combined is not None:
            combined.update(data)
        remaining -= len(data)
    return checksum.hexdigest()


def validate_capture(source, project=511, limits=Limits()):
    info = os.fstat(source.fileno())
    if not stat.S_ISREG(info.st_mode) or not 0 < info.st_size <= limits.archive:
        raise InvalidCapture('Capture must be a nonempty regular file within the size limit.')
    entries = {}; total = 0; manifest = None; manifest_hash = ''; sql = []; combined = hashlib.sha256()
    with capture_tar(source, limits) as archive:
        for member in archive:
            if manifest is not None:
                raise InvalidCapture('capture.json must be the final tar member.')
            name = canonical(member.name)
            if name in entries or len(entries) >= limits.members:
                raise InvalidCapture('Duplicate member or too many capture members.')
            if member.type not in {tarfile.REGTYPE, tarfile.AREGTYPE, tarfile.DIRTYPE} or member.sparse is not None:
                raise InvalidCapture('Only regular files and directories are allowed; no links or special files.')
            size = integer(member.size, 'member size', limits.file)
            total += size
            if total > limits.total:
                raise InvalidCapture('Capture exceeds the uncompressed size limit.')
            if name in {'files', 'database', 'files/var', 'files/var/lead-files'} and not member.isdir():
                raise InvalidCapture('A required directory was replaced by a file.')
            if name == 'capture.json' and not member.isreg():
                raise InvalidCapture('capture.json must be a regular file.')
            row = entries[name] = {'directory': member.isdir(), 'bytes': size}
            if member.isdir():
                if size != 0:
                    raise InvalidCapture('A directory has nonzero data.')
                continue
            if name.startswith('database/'):
                if name != f'database/{len(sql):06d}.sql':
                    raise InvalidCapture('SQL parts must be consecutive database/000000.sql names in order.')
                sql.append(name)
            elif name != 'capture.json' and not name.startswith('files/'):
                raise InvalidCapture('Unknown regular capture member.')
            stream = archive.extractfile(member)
            if stream is None:
                raise InvalidCapture('Unreadable capture member.')
            with stream:
                if name == 'capture.json':
                    if size > limits.manifest:
                        raise InvalidCapture('Capture manifest is too large.')
                    chunks = []; remaining = size
                    while remaining:
                        data = stream.read(min(CHUNK, remaining))
                        if not data:
                            raise InvalidCapture('Truncated capture manifest.')
                        chunks.append(data); remaining -= len(data)
                    data = b''.join(chunks)
                    manifest_hash = row['sha256'] = hashlib.sha256(data).hexdigest()
                    manifest = json.loads(data, object_pairs_hook=json_object)
                else:
                    row['sha256'] = hash_stream(stream, size, combined if name.startswith('database/') else None)
    if not isinstance(manifest, dict) or manifest.get('format') != 'atour-browser-export-v1' or manifest.get('complete') is not True:
        raise InvalidCapture('Missing, incomplete, or unsupported capture manifest.')
    if type(manifest.get('project_id')) is not int or manifest['project_id'] != project:
        raise InvalidCapture('Capture project does not match the requested project.')
    if manifest.get('private_lead_files') != 'complete':
        raise InvalidCapture('Private lead attachments are not confirmed complete.')
    for key, maximum in [('source_host',253), ('source_commit',128), ('captured_at',128)]:
        value = manifest.get(key)
        if not isinstance(value,str) or len(value)>maximum or any(ord(c)<32 or ord(c)==127 for c in value):
            raise InvalidCapture('Invalid capture provenance: '+key+'.')
    if not manifest['source_host']:
        raise InvalidCapture('Capture source host is missing.')
    try:
        datetime.fromisoformat(manifest['captured_at'].replace('Z','+00:00'))
    except ValueError as error:
        raise InvalidCapture('Invalid captured_at date.') from error
    database = manifest.get('database'); files = manifest.get('files')
    if not isinstance(database,dict) or not isinstance(files,list) or not isinstance(database.get('parts'),list) or not isinstance(database.get('tables'),(dict,list)):
        raise InvalidCapture('Incomplete database/files metadata.')
    expected = {'capture.json'}
    if not sql or len(database['parts']) != len(sql):
        raise InvalidCapture('Missing SQL part.')
    for number, part in enumerate(database['parts']):
        name = f'database/{number:06d}.sql'
        if not isinstance(part,dict) or part.get('name') != name or name not in entries:
            raise InvalidCapture('Missing or unordered declared SQL part.')
        if integer(part.get('bytes'),'SQL part size',limits.file) != entries[name]['bytes'] or digest(part.get('sha256')) != entries[name]['sha256']:
            raise InvalidCapture('SQL part size/hash mismatch.')
        expected.add(name)
    sql_size = integer(database.get('bytes'),'database size',limits.file,1)
    if sum(entries[name]['bytes'] for name in sql) != sql_size or digest(database.get('sha256')) != combined.hexdigest():
        raise InvalidCapture('Concatenated SQL size/hash mismatch.')
    for row in files:
        if not isinstance(row,dict):
            raise InvalidCapture('Invalid declared file metadata.')
        name = 'files/'+canonical(row.get('path'),relative=True)
        if name in expected or name not in entries or entries[name]['directory']:
            raise InvalidCapture('Missing, repeated, or invalid declared file.')
        if integer(row.get('bytes'),'file size',limits.file) != entries[name]['bytes'] or digest(row.get('sha256')) != entries[name]['sha256']:
            raise InvalidCapture('Captured file size/hash mismatch.')
        expected.add(name)
    if {name for name,row in entries.items() if not row['directory']} != expected:
        raise InvalidCapture('Capture contains undeclared or missing regular files.')
    for name in entries:
        for parent in PurePosixPath(name).parents:
            if str(parent) in entries and not entries[str(parent)]['directory']:
                raise InvalidCapture('A regular file is used as a parent directory.')
    if not any(n=='files/var/lead-files' or n.startswith('files/var/lead-files/') for n in entries):
        raise InvalidCapture('Confirmed private attachment directory is absent, including its empty-directory marker.')
    return {'manifest':manifest,'manifest_sha256':manifest_hash,'entries':entries,'sql':sql,'total':total,
            'identity':(info.st_dev,info.st_ino,info.st_size,info.st_mtime_ns)}


class HashReader:
    def __init__(self, stream):
        self.stream=stream; self.sha=hashlib.sha256(); self.bytes=0

    def read(self,size=-1):
        if size<0 or size>CHUNK:
            raise InvalidCapture('Unbounded archive output read.')
        data=self.stream.read(size);self.sha.update(data);self.bytes+=len(data);return data


def tar_header(name,size=0,directory=False):
    header=tarfile.TarInfo(name);header.size=size;header.mode=0o700 if directory else 0o600
    header.type=tarfile.DIRTYPE if directory else tarfile.REGTYPE;header.mtime=0
    return header


def sql_chunks(source, validated, limits):
    with capture_tar(source,limits) as archive:
        for member in archive:
            name=canonical(member.name)
            if not name.startswith('database/') or not member.isreg():
                continue
            with archive.extractfile(member) as stream:
                part=HashReader(stream);remaining=member.size
                while remaining:
                    data=part.read(min(CHUNK,remaining))
                    if not data:raise InvalidCapture('SQL part changed or was truncated during assembly.')
                    remaining-=len(data);yield data
                if part.sha.hexdigest()!=validated['entries'][name]['sha256']:
                    raise InvalidCapture('SQL part changed during assembly.')


class JoinedReader:
    def __init__(self,chunks):self.chunks=iter(chunks);self.pending=b''
    def read(self,size=-1):
        if size<0 or size>CHUNK:raise InvalidCapture('Unbounded SQL output read.')
        result=bytearray()
        while len(result)<size:
            if not self.pending:
                try:self.pending=next(self.chunks)
                except StopIteration:break
            take=min(size-len(result),len(self.pending));result+=self.pending[:take];self.pending=self.pending[take:]
        return bytes(result)
    def close(self):
        if hasattr(self.chunks,'close'):self.chunks.close()


def write_snapshot(source,target,validated,limits):
    capture=validated['manifest'];database=capture['database']
    meta={'project_id':capture['project_id'],'kind':'browser-export','created_at':capture['captured_at'],
          'head':capture['source_commit'],'source_host':capture['source_host'],'source_format':capture['format'],
          'capture_manifest_sha256':validated['manifest_sha256'],'files':len(capture['files']),
          'files_bytes':sum(r['bytes'] for r in capture['files']), 'db':True,
          'db_bytes':database['bytes'],'db_sha256':database['sha256'],'private_lead_files':'complete',
          'database_tables':len(database['tables'])}
    metadata=(json.dumps(meta,ensure_ascii=False,indent=2)+'\n').encode()
    with gzip.GzipFile(filename='',fileobj=target,mode='wb',mtime=0) as compressed:
        with tarfile.open(fileobj=compressed,mode='w|',format=tarfile.PAX_FORMAT) as output:
            output.addfile(tar_header('meta.json',len(metadata)),io.BytesIO(metadata))
            joined=JoinedReader(sql_chunks(source,validated,limits));sql=HashReader(joined)
            try:output.addfile(tar_header('db.sql',database['bytes']),sql)
            finally:joined.close()
            if sql.bytes!=database['bytes'] or sql.sha.hexdigest()!=database['sha256']:
                raise InvalidCapture('Concatenated SQL changed during assembly.')
            directories={'files','files/var/lead-files'}
            for name in sorted(directories):output.addfile(tar_header(name,directory=True))
            with capture_tar(source,limits) as archive:
                for member in archive:
                    name=canonical(member.name)
                    if name!='files' and not name.startswith('files/'):continue
                    if member.isdir():
                        if name not in directories:output.addfile(tar_header(name,directory=True));directories.add(name)
                        continue
                    if name not in validated['entries']:raise InvalidCapture('Capture changed during assembly.')
                    with archive.extractfile(member) as stream:
                        reader=HashReader(stream);output.addfile(tar_header(name,member.size),reader)
                        row=validated['entries'][name]
                        if reader.bytes!=row['bytes'] or reader.sha.hexdigest()!=row['sha256']:
                            raise InvalidCapture('Captured file changed during assembly.')


def assemble(capture:Path,output:Path,validator:Path=DEFAULT_VALIDATOR,project=511,limits=Limits()):
    capture=Path(capture);output=Path(output);validator=Path(validator).resolve(strict=True)
    if output.exists() or output.is_symlink():raise InvalidCapture('Output already exists; replacement is prohibited.')
    if not output.parent.is_dir():raise InvalidCapture('Create a private output directory first.')
    parent=output.parent.stat()
    if parent.st_uid!=os.getuid() or stat.S_IMODE(parent.st_mode)&0o022:
        raise InvalidCapture('Output directory must be owned by this user and not writable by group/others.')
    fd=os.open(capture,os.O_RDONLY|getattr(os,'O_NOFOLLOW',0));temporary=None
    try:
        with os.fdopen(fd,'rb') as source:
            validated=validate_capture(source,project,limits)
            initial=validated['identity']
            def stable():
                now=os.fstat(source.fileno())
                if (now.st_dev,now.st_ino,now.st_size,now.st_mtime_ns)!=initial:
                    raise InvalidCapture('Input capture changed during assembly.')
            stable()
            handle,name=tempfile.mkstemp(prefix='.'+output.name+'.',suffix='.partial',dir=output.parent);temporary=Path(name)
            with os.fdopen(handle,'wb') as target:
                os.fchmod(target.fileno(),0o600);write_snapshot(source,target,validated,limits);target.flush();os.fsync(target.fileno())
            stable()
            result=subprocess.run([sys.executable,str(validator),'--archive',str(temporary),'--project',str(project),
                '--max-archive-bytes',str(limits.archive),'--max-bytes',str(limits.total),
                '--max-file-bytes',str(limits.file),'--max-members',str(limits.members)],capture_output=True,text=True)
            if result.returncode!=0:raise InvalidCapture('Existing snapshot validator rejected assembled output: '+result.stderr.strip())
            report=json.loads(result.stdout);stable()
            # Atomic publication without clobbering another assembly's output.
            # link+unlink provides portable RENAME_NOREPLACE semantics on macOS/Linux.
            os.link(temporary,output,follow_symlinks=False);temporary.unlink();temporary=None
            return report
    finally:
        if temporary is not None:temporary.unlink(missing_ok=True)


def main():
    parser=argparse.ArgumentParser(description=__doc__)
    parser.add_argument('capture',type=Path);parser.add_argument('output',type=Path)
    parser.add_argument('--validator',type=Path,default=DEFAULT_VALIDATOR);parser.add_argument('--project',type=int,default=511)
    args=parser.parse_args()
    if args.project<=0:parser.error('project must be positive')
    report=assemble(args.capture,args.output,args.validator,args.project)
    print(json.dumps({'output':str(args.output),'project_id':report['project_id'],'db_bytes':report['db_bytes'],
        'db_sha256':report['db_sha256'],'uploads_files':report['uploads_files'],
        'private_lead_files':report['private_lead_files'],'complete':report['private_lead_files_complete']},indent=2))


if __name__=='__main__':
    try:main()
    except (InvalidCapture,OSError,tarfile.TarError,EOFError,UnicodeError,json.JSONDecodeError) as error:
        print('Capture not assembled: '+str(error),file=sys.stderr);raise SystemExit(1)
