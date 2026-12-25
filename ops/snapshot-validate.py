#!/usr/bin/env python3
"""Validate a SiteBackups archive without trusting archive paths or extracting code.

Only db.sql/meta.json, files/uploads and files/var/lead-files can be staged.
No tar.extract()/extractall(), ownership, mode, link or executable metadata is used.
"""
from __future__ import annotations

import argparse
import hashlib
import io
import json
import os
from pathlib import Path, PurePosixPath
import re
import shutil
import stat
import sys
import tarfile
import tempfile

MAX_ARCHIVE_BYTES = 4 * 1024**3
MAX_BYTES = 20 * 1024**3
MAX_FILE_BYTES = 8 * 1024**3
MAX_MEMBERS = 200000
MAX_META_BYTES = 1024**2
PUBLIC_EXTENSIONS = {'.jpg', '.jpeg', '.png', '.gif', '.webp', '.avif', '.svg', '.ico', '.pdf', '.txt', '.csv', '.doc', '.docx', '.xls', '.xlsx', '.ppt', '.pptx', '.zip', '.rar', '.7z', '.mp4', '.webm', '.mov', '.mp3', '.ogg', '.wav', '.m4a'}


class InvalidSnapshot(ValueError):
    pass


def canonical_name(raw: str) -> str:
    if not raw or len(raw.encode('utf-8', 'surrogatepass')) > 4096 or any(ord(c) < 32 or ord(c) == 127 for c in raw) or '\\' in raw:
        raise InvalidSnapshot('Недопустимое имя файла в архиве.')
    path = PurePosixPath(raw)
    if path.is_absolute() or '..' in raw.split('/') or any(':' in p for p in path.parts):
        raise InvalidSnapshot('Абсолютный путь или переход за пределы архива запрещён.')
    name = str(path)
    if name not in {'.', 'files', 'db.sql', 'meta.json'} and not name.startswith('files/'):
        raise InvalidSnapshot('Неизвестный верхний уровень: ожидаются files/, db.sql и meta.json.')
    return name


def destination(name: str) -> str | None:
    if name in {'db.sql', 'meta.json'}:
        return 'bootstrap/' + name
    if name.startswith('files/var/lead-files/'):
        return 'runtime/lead-files/' + name[len('files/var/lead-files/'):]
    if name.startswith('files/uploads/'):
        relative = name[len('files/uploads/'):]
        if any(p.startswith('.') for p in PurePosixPath(relative).parts):
            return None  # .htaccess, .env, dot directories are configuration, not public media.
        if PurePosixPath(relative).suffix.lower() not in PUBLIC_EXTENSIONS:
            raise InvalidSnapshot('В uploads найден файл неподдерживаемого типа; публичный код из копии не импортируется.')
        return 'runtime/uploads/' + relative
    return None


def _read_member(archive: tarfile.TarFile, member: tarfile.TarInfo, limit: int) -> bytes:
    if member.size > limit:
        raise InvalidSnapshot('Слишком большой служебный файл копии.')
    source = archive.extractfile(member)
    if source is None:
        raise InvalidSnapshot('Не удалось прочитать файл копии.')
    with source:
        data = source.read(limit + 1)
    if len(data) != member.size:
        raise InvalidSnapshot('Файл копии усечён.')
    return data


def _copy_member(archive: tarfile.TarFile, member: tarfile.TarInfo, target: Path) -> None:
    target.parent.mkdir(parents=True, mode=0o700, exist_ok=True)
    # The output is a new, private tree and archive links were rejected beforehand.
    flags = os.O_WRONLY | os.O_CREAT | os.O_EXCL | getattr(os, 'O_NOFOLLOW', 0)
    source = archive.extractfile(member)
    if source is None:
        raise InvalidSnapshot('Не удалось прочитать файл копии.')
    written = 0
    with source, os.fdopen(os.open(target, flags, 0o600), 'wb') as output:
        while chunk := source.read(1024**2):
            written += len(chunk)
            if written > member.size:
                raise InvalidSnapshot('Размер файла копии не соответствует заголовку.')
            output.write(chunk)
    if written != member.size:
        raise InvalidSnapshot('Файл копии усечён.')


def validate_snapshot(archive_path: Path, *, project: int = 511, extract: Path | None = None,
                      max_bytes: int = MAX_BYTES, max_members: int = MAX_MEMBERS,
                      max_file_bytes: int = MAX_FILE_BYTES, max_archive_bytes: int = MAX_ARCHIVE_BYTES) -> dict:
    info = archive_path.stat()
    if not stat.S_ISREG(info.st_mode) or info.st_size <= 0 or info.st_size > max_archive_bytes:
        raise InvalidSnapshot('Архив не найден, пуст или превышает ограничение размера.')
    entries: dict[str, tarfile.TarInfo] = {}
    staged: dict[str, tuple[tarfile.TarInfo, str]] = {}
    total_bytes = 0
    metadata = None
    sql_hash = None
    sql_bytes = 0
    ignored = 0
    uploads = 0
    private_files = 0
    with tarfile.open(archive_path, 'r:gz') as archive:
        for member in archive:
            if len(entries) >= max_members:
                raise InvalidSnapshot('В архиве слишком много файлов.')
            name = canonical_name(member.name)
            if name in entries:
                raise InvalidSnapshot('В архиве повторяется путь; неоднозначная копия отклонена.')
            if not (member.isdir() or member.isreg()) or member.issym() or member.islnk() or member.sparse is not None:
                raise InvalidSnapshot('Ссылки, устройства, FIFO и разрежённые файлы запрещены.')
            if name == '.' and not member.isdir():
                raise InvalidSnapshot('Корень архива должен быть каталогом.')
            if name in {'files', 'files/uploads', 'files/var', 'files/var/lead-files'} and not member.isdir():
                raise InvalidSnapshot('Каталог данных подменён файлом.')
            if name in {'db.sql', 'meta.json'} and not member.isreg():
                raise InvalidSnapshot('SQL и metadata должны быть обычными файлами.')
            if member.size < 0 or member.size > max_file_bytes:
                raise InvalidSnapshot('Файл копии превышает ограничение размера.')
            total_bytes += member.size
            if total_bytes > max_bytes:
                raise InvalidSnapshot('Распакованный размер копии превышает ограничение.')
            entries[name] = member
            if member.isdir():
                continue
            target = destination(name)
            if target is not None:
                staged[name] = (member, target)
            else:
                ignored += 1
            if name.startswith('files/uploads/') and target is not None:
                uploads += 1
            if name.startswith('files/var/lead-files/'):
                private_files += 1
            if name == 'meta.json':
                try:
                    metadata = json.loads(_read_member(archive, member, MAX_META_BYTES))
                except (UnicodeDecodeError, json.JSONDecodeError) as error:
                    raise InvalidSnapshot('Некорректный meta.json.') from error
            if name == 'db.sql':
                if member.size == 0:
                    raise InvalidSnapshot('Дамп базы пуст.')
                sql_bytes = member.size
                digest = hashlib.sha256()
                source = archive.extractfile(member)
                if source is None:
                    raise InvalidSnapshot('Не удалось прочитать дамп базы.')
                actual = 0
                with source:
                    while chunk := source.read(1024**2):
                        actual += len(chunk)
                        digest.update(chunk)
                if actual != sql_bytes:
                    raise InvalidSnapshot('Дамп базы усечён.')
                sql_hash = digest.hexdigest()
        for name, member in entries.items():
            for parent in PurePosixPath(name).parents:
                entry = entries.get(str(parent))
                if entry is not None and not entry.isdir():
                    raise InvalidSnapshot('Файл используется как родительский каталог.')
        if not any(n == 'files' or n.startswith('files/') for n in entries):
            raise InvalidSnapshot('В копии отсутствует files/.')
        if not isinstance(metadata, dict) or type(metadata.get('project_id')) is not int or metadata['project_id'] != project:
            raise InvalidSnapshot('Проект в meta.json не совпадает с ожидаемым.')
        if metadata.get('db') is not True or sql_hash is None:
            raise InvalidSnapshot('В копии нет подтверждённого дампа базы.')
        expected_hash = metadata.get('db_sha256')
        if not isinstance(expected_hash, str) or not re.fullmatch(r'[0-9a-f]{64}', expected_hash) or expected_hash != sql_hash:
            raise InvalidSnapshot('Контрольная сумма SQL не совпадает с meta.json.')
        if type(metadata.get('db_bytes')) is not int or metadata['db_bytes'] != sql_bytes:
            raise InvalidSnapshot('Размер SQL не совпадает с meta.json.')
        complete = metadata.get('private_lead_files') == 'complete'
        private_prefix = any(n == 'files/var/lead-files' or n.startswith('files/var/lead-files/') for n in entries)
        if complete and not private_prefix:
            raise InvalidSnapshot('Заявлены полные приватные вложения, но их каталог отсутствует.')
        report = {
            'format': 'SiteBackups', 'project_id': project, 'db_sha256': sql_hash, 'db_bytes': sql_bytes,
            'members': len(entries), 'uncompressed_bytes': total_bytes, 'uploads_files': uploads,
            'private_lead_files': private_files, 'private_lead_files_complete': complete,
            'ignored_code_configuration_files': ignored,
            'warnings': [] if complete else ['Обычный SiteBackups исключает var/: полнота приватных вложений не подтверждена.'],
        }
        if extract is not None:
            # Nothing is written until every header and the database checksum passed.
            required_bytes = sum(member.size for member, _ in staged.values())
            if shutil.disk_usage(extract.parent).free < required_bytes + 64 * 1024**2:
                raise InvalidSnapshot('Недостаточно свободного места для закрытого staging.')
            extract.mkdir(mode=0o700, parents=False, exist_ok=False)
            for directory in ['bootstrap', 'runtime', 'runtime/uploads', 'runtime/lead-files']:
                (extract / directory).mkdir(mode=0o700, parents=True, exist_ok=True)
            for member, target in staged.values():
                _copy_member(archive, member, extract / target)
    return report


def capture(target: Path, max_bytes: int) -> None:
    written = 0
    with os.fdopen(os.open(target, os.O_CREAT | os.O_EXCL | os.O_WRONLY | getattr(os, 'O_NOFOLLOW', 0), 0o600), 'wb') as output:
        while chunk := sys.stdin.buffer.read(1024**2):
            written += len(chunk)
            if written > max_bytes:
                raise InvalidSnapshot('Расшифрованный архив превышает ограничение размера.')
            if shutil.disk_usage(target.parent).free < len(chunk) + 64 * 1024**2:
                raise InvalidSnapshot('Недостаточно свободного места для расшифрованного архива.')
            output.write(chunk)
    if written == 0:
        raise InvalidSnapshot('Расшифрованный архив пуст.')


def self_test() -> None:
    """Synthetic archives only: no Docker, credentials, production data or cryptographic keys."""
    checks = 0
    sql = b'CREATE TABLE fixture(id INT);\nINSERT INTO fixture VALUES (1);\n'
    meta = {'project_id': 511, 'db': True, 'db_bytes': len(sql), 'db_sha256': hashlib.sha256(sql).hexdigest(), 'private_lead_files': 'complete'}
    def make(path, extra=(), metadata=None, omit=()):
        base = [('files/', None), ('files/var/lead-files/', None), ('db.sql', sql), ('meta.json', json.dumps(meta if metadata is None else metadata).encode()),
                ('files/uploads/photo.jpg', b'photo'), ('files/var/lead-files/one.bin', b'private'), ('files/inc/owner.php', b'<?php echo "untrusted";'), ('files/config.php', b'secret'), ('files/.env', b'secret')]
        with tarfile.open(path, 'w:gz') as archive:
            for name, value in base + list(extra):
                if name in omit: continue
                if isinstance(value, tarfile.TarInfo): archive.addfile(value); continue
                entry = tarfile.TarInfo(name); entry.mode = 0o777
                if value is None: entry.type = tarfile.DIRTYPE; archive.addfile(entry)
                else: entry.size = len(value); archive.addfile(entry, io.BytesIO(value))
    def check(value, why):
        nonlocal checks
        if not value: raise AssertionError(why)
        checks += 1
    with tempfile.TemporaryDirectory(prefix='atour-snapshot-validator-test-') as name:
        directory = Path(name); path = directory/'fixture.tar.gz'; make(path)
        stage = directory/'out'; report = validate_snapshot(path, extract=stage)
        check(report['private_lead_files_complete'] is True, 'full private marker')
        check(report['uploads_files'] == 1 and report['private_lead_files'] == 1, 'data file counts')
        check((stage/'bootstrap/db.sql').read_bytes() == sql, 'exact SQL bytes')
        check((stage/'runtime/lead-files/one.bin').read_bytes() == b'private', 'private attachment restored outside public data')
        check((stage/'runtime/uploads/photo.jpg').read_bytes() == b'photo', 'public media bytes')
        check(not (stage/'runtime/inc').exists() and not (stage/'config.php').exists() and not (stage/'.env').exists(), 'code/config/secrets never extracted')
        check(stat.S_IMODE(stage.stat().st_mode) == 0o700 and stat.S_IMODE((stage/'bootstrap/db.sql').stat().st_mode) == 0o600, 'private directory and SQL modes')
        check(report['ignored_code_configuration_files'] == 3, 'ignored code is reported')
        stock = dict(meta); del stock['private_lead_files']; make(path, metadata=stock, omit=('files/var/lead-files/', 'files/var/lead-files/one.bin'))
        check(validate_snapshot(path)['private_lead_files_complete'] is False, 'stock backup is visibly incomplete')
        for label, extra, metadata, omit in [
            ('absolute', [('/etc/passwd', b'x')], None, ()), ('traversal', [('files/uploads/../../outside', b'x')], None, ()),
            ('backslash', [('files/uploads/a\\b.jpg', b'x')], None, ()), ('drive path', [('C:/outside', b'x')], None, ()),
            ('newline', [('files/uploads/a\nb.jpg', b'x')], None, ()), ('foreign top', [('private/key.txt', b'x')], None, ()),
            ('duplicate', [('files/uploads/photo.jpg', b'new')], None, ()), ('alias duplicate', [('./files/uploads/photo.jpg', b'new')], None, ()),
            ('file parent', [('files/uploads/block.jpg', b'x'), ('files/uploads/block.jpg/a.jpg', b'x')], None, ()),
            ('runtime PHP', [('files/uploads/execute.php', b'<?php')], None, ()),
            ('metadata missing', [], None, ('meta.json',)), ('SQL missing', [], None, ('db.sql',)),
            ('files missing', [], None, ('files/', 'files/uploads/photo.jpg', 'files/var/lead-files/', 'files/var/lead-files/one.bin', 'files/inc/owner.php', 'files/config.php', 'files/.env')),
            ('wrong project', [], {**meta, 'project_id': 6}, ()), ('fake boolean', [], {**meta, 'db': 'true'}, ()),
            ('bad checksum', [], {**meta, 'db_sha256': '0'*64}, ()), ('bad size', [], {**meta, 'db_bytes': 0}, ()),
            ('false private claim', [], None, ('files/var/lead-files/', 'files/var/lead-files/one.bin')),
        ]:
            make(path, extra, metadata, omit)
            failed_stage = directory/('bad-'+str(checks))
            try: validate_snapshot(path, extract=failed_stage)
            except (InvalidSnapshot, tarfile.TarError): check(not failed_stage.exists(), label+' fails before extraction')
            else: raise AssertionError(label+' accepted')
        for kind in [tarfile.SYMTYPE, tarfile.LNKTYPE, tarfile.FIFOTYPE, tarfile.CHRTYPE, tarfile.BLKTYPE, tarfile.GNUTYPE_SPARSE]:
            entry = tarfile.TarInfo('files/uploads/link.jpg'); entry.type = kind; entry.linkname = '../../outside'; make(path, [('ignored', entry)])
            try: validate_snapshot(path)
            except (InvalidSnapshot, tarfile.TarError): check(True, 'special type rejected')
            else: raise AssertionError('special type accepted')
        make(path)
        for limit in [{'max_members': 2}, {'max_bytes': 2}, {'max_file_bytes': 2}, {'max_archive_bytes': 2}]:
            try: validate_snapshot(path, **limit)
            except InvalidSnapshot: check(True, 'resource limit')
            else: raise AssertionError('resource limit ignored')
        try: canonical_name('files/uploads/../photo.jpg')
        except InvalidSnapshot: check(True, 'normalization cannot hide traversal')
        else: raise AssertionError('traversal accepted')
    print(f'OK: {checks} synthetic snapshot validation checks')


def main() -> None:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--archive', type=Path)
    parser.add_argument('--extract', type=Path)
    parser.add_argument('--report', type=Path)
    parser.add_argument('--project', type=int, default=511)
    parser.add_argument('--max-bytes', type=int, default=MAX_BYTES)
    parser.add_argument('--max-members', type=int, default=MAX_MEMBERS)
    parser.add_argument('--max-file-bytes', type=int, default=MAX_FILE_BYTES)
    parser.add_argument('--max-archive-bytes', type=int, default=MAX_ARCHIVE_BYTES)
    parser.add_argument('--capture', type=Path)
    parser.add_argument('--self-test', action='store_true')
    args = parser.parse_args()
    if args.self_test: self_test(); return
    if min(args.max_bytes, args.max_members, args.max_file_bytes, args.max_archive_bytes, args.project) <= 0: parser.error('Limits and project must be positive')
    if args.capture: capture(args.capture, args.max_archive_bytes); return
    if args.archive is None: parser.error('--archive is required')
    report = validate_snapshot(args.archive, project=args.project, extract=args.extract, max_bytes=args.max_bytes, max_members=args.max_members, max_file_bytes=args.max_file_bytes, max_archive_bytes=args.max_archive_bytes)
    encoded = json.dumps(report, ensure_ascii=False, indent=2) + '\n'
    if args.report:
        with os.fdopen(os.open(args.report, os.O_CREAT | os.O_EXCL | os.O_WRONLY, 0o600), 'w') as stream: stream.write(encoded)
    print(encoded, end='')


if __name__ == '__main__':
    try: main()
    except (InvalidSnapshot, OSError, tarfile.TarError, EOFError) as error:
        print('Копия не принята: ' + str(error), file=sys.stderr)
        raise SystemExit(1)
