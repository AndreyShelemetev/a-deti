#!/usr/bin/env python3
"""Independent HTTP/tar reader tests selected-file export with synthetic native auth.

No database, Docker, credentials, production files or network beyond localhost.
The actual PHP handler runs inside open_basedir and never receives a source root.
"""
from __future__ import annotations

import gzip
import hashlib
import io
import json
import os
from pathlib import Path
import shutil
import socket
import subprocess
import tarfile
import tempfile
import time
import urllib.error
import urllib.parse
import urllib.request

ROOT = Path(__file__).resolve().parents[1]
SOURCE = ROOT / 'inc/admin/export-bounded.php'
CHECKS = 0


def check(ok, message):
    global CHECKS
    if not ok:
        raise AssertionError(message)
    CHECKS += 1


def main():
    php = os.environ.get('PHP_BIN', 'php')
    if not shutil.which(php):
        raise RuntimeError('PHP CLI is required for the selected-file HTTP test')
    previous_umask = os.umask(0o077)
    server = None
    try:
        with tempfile.TemporaryDirectory(prefix='atour-selected-files-') as name:
            fixture = Path(name).resolve()
            site = fixture / 'site'; site.mkdir()
            expected = {
                'uploads/photo.bin': bytes(range(256)) * 128,
                'nested/картинка №1.bin': 'Синтетическое содержимое 雪\n'.encode(),
                'var/lead-files/empty.bin': b'',
                ' leading and trailing .txt ': b'spaces are part of the exact filename',
                '.env': b'SYNTHETIC_CONFIGURATION=fixture-only\n',
            }
            for path, data in expected.items():
                target = site / path; target.parent.mkdir(parents=True, exist_ok=True); target.write_bytes(data)
            (site / 'assets').mkdir()
            commit = 'a' * 40
            (site / 'assets/gdesite-release.json').write_text(json.dumps({'project': 511, 'source_commit': commit}))
            (site / '.git').mkdir(); (site / '.git/private').write_bytes(b'excluded')
            (site / 'var/cache').mkdir(); (site / 'var/cache/private').write_bytes(b'excluded')
            (fixture / 'outside.bin').write_bytes(b'must never be downloaded')
            (site / 'link.bin').symlink_to(fixture / 'outside.bin')
            (site / 'linked-dir').symlink_to(site / 'uploads', target_is_directory=True)
            (site / 'over-one.bin').write_bytes(b'a' * (3 * 1024**2))
            (site / 'over-two.bin').write_bytes(b'b' * (2 * 1024**2))
            router = fixture / 'router.php'
            # JSON string quoting is valid PHP string syntax for these canonical fixture paths.
            router.write_text("<?php\ndeclare(strict_types=1);\n"
                + 'define(\'ATOUR_ROOT\',' + json.dumps(str(site)) + ");\n"
                + "$_SESSION=['sg_csrf'=>'fixture-csrf'];\n"
                + "function adm_user():?array {return ($_SERVER['HTTP_X_FIXTURE_USER']??'')==='yes'?['must_change'=>(int)($_SERVER['HTTP_X_FIXTURE_MUST_CHANGE']??'0')]:null;}\n"
                + "function db():never {throw new RuntimeException('This file-only test must never access a database.');}\n"
                + "function sg_project_id():int {return 511;}\n"
                + "function adm_form_open(string $action):string {return '<form method=\"post\"><input type=\"hidden\" name=\"action\" value=\"'.htmlspecialchars($action,ENT_QUOTES).'\">';}\n"
                + 'require ' + json.dumps(str(SOURCE)) + ";\n"
                + "if(($_GET['fixture_card']??'')==='1'){echo adm_selected_files_export_card();exit;}\n"
                + "adm_bounded_export_download();\n")
            with socket.socket() as sock:
                sock.bind(('127.0.0.1', 0)); port = sock.getsockname()[1]
            url = f'http://127.0.0.1:{port}/site-admin?tab=tools'
            php_errors = fixture / 'php-errors.log'
            with (fixture / 'server.log').open('wb') as log:
                server = subprocess.Popen([php, '-d', 'auto_prepend_file=', '-d', 'open_basedir=' + os.pathsep.join((str(fixture), str(SOURCE.parent))),
                    '-d', 'display_errors=0', '-d', 'log_errors=1', '-d', 'error_reporting=-1', '-d', 'error_log=' + str(php_errors),
                    '-S', f'127.0.0.1:{port}', '-t', str(fixture), str(router)], stdout=log, stderr=log)
                try:
                    for _ in range(100):
                        if server.poll() is not None:
                            raise RuntimeError('Synthetic PHP HTTP server exited before readiness')
                        try:
                            with socket.create_connection(('127.0.0.1', port), timeout=.1):
                                break
                        except OSError:
                            time.sleep(.025)
                    else:
                        raise RuntimeError('Synthetic PHP HTTP server did not start')

                    def request(fields=None, *, auth=True, csrf='fixture-csrf', must_change=0, raw=None):
                        headers = {'X-Fixture-User': 'yes' if auth else 'no', 'X-Fixture-Must-Change': str(must_change)}
                        if fields is None and raw is None:
                            body = None
                        else:
                            headers['Content-Type'] = 'application/x-www-form-urlencoded'
                            body = raw if raw is not None else urllib.parse.urlencode({'action': 'full_export_files', 'csrf': csrf, **fields}).encode()
                        req = urllib.request.Request(url, data=body, headers=headers)
                        try:
                            response = urllib.request.urlopen(req, timeout=10)
                        except urllib.error.HTTPError as error:
                            response = error
                        with response:
                            return response.status, response.headers, response.read()

                    paths = list(expected)
                    status, headers, body = request({'paths': '\r\n'.join(paths) + '\r\n\r\n'})
                    check(status == 200 and headers.get_content_type() == 'application/gzip', 'Authenticated selected-file POST returns a gzip attachment')
                    check('attachment;' in headers.get('Content-Disposition', '') and 'private' in headers.get('Cache-Control', ''), 'The download is private and is not exposed as a cacheable public file')
                    check(not php_errors.exists() or php_errors.read_bytes() == b'', 'The real open_basedir success path produces no PHP warnings or errors')
                    check(gzip.decompress(body).endswith(b'\0' * 1024), 'The complete gzip checksum/trailer and tar end blocks verify independently')
                    with tarfile.open(fileobj=io.BytesIO(body), mode='r:gz') as archive:
                        entries = archive.getmembers(); members = {member.name: member for member in entries}
                        check(entries[-1].name == 'bundle.json', 'The selected-bundle completion manifest is the final tar entry')
                        check(all(member.isdir() or member.isreg() for member in entries), 'The archive contains no symlinks or special entries')
                        check({member.name for member in entries if member.isreg()} == {'files/' + path for path in expected} | {'bundle.json'}, 'Only the requested files and bundle manifest are included')
                        for path, data in expected.items():
                            check(archive.extractfile('files/' + path).read() == data, 'The independent tar reader recovers exact file bytes: ' + path)
                        manifest = json.load(archive.extractfile('bundle.json'))
                        check(manifest['format'] == 'atour-selected-files-v1' and manifest['complete'] is True and manifest['partial'] is True, 'Completion is explicitly scoped to a partial selected-file bundle')
                        check(manifest['project_id'] == 511 and manifest['source_commit'] == commit, 'Own-site source provenance is carried without accessing the database')
                        check(manifest['files'] == [{'path': path, 'bytes': len(data), 'sha256': hashlib.sha256(data).hexdigest()} for path, data in expected.items()], 'Manifest order, sizes and SHA256 hashes match the selected source bytes')
                        check(members['files/var/lead-files'].isdir() and members['files/nested'].isdir(), 'Necessary parent directories are explicit and preserve private attachment paths')
                    check(all((site / path).read_bytes() == data for path, data in expected.items()), 'Read-only download leaves every synthetic source file unchanged')

                    rejected = [
                        ({'paths': paths[0]}, {'auth': False}, 403, 'unauthenticated request'),
                        ({'paths': paths[0]}, {'csrf': 'wrong'}, 403, 'wrong CSRF token'),
                        ({'paths': paths[0]}, {'must_change': 1}, 403, 'unrotated initial password'),
                        (None, {}, 403, 'GET cannot download files'),
                        ({'paths': paths[0] + '\n' + paths[0]}, {}, 400, 'duplicate paths'),
                        ({'paths': '../outside.bin'}, {}, 400, 'parent traversal'),
                        ({'paths': '/etc/passwd'}, {}, 400, 'absolute path'),
                        ({'paths': 'uploads//photo.bin'}, {}, 400, 'noncanonical empty path component'),
                        ({'paths': 'uploads/./photo.bin'}, {}, 400, 'noncanonical dot path component'),
                        ({'paths': '.git/private'}, {}, 400, 'excluded Git file'),
                        ({'paths': 'var/cache/private'}, {}, 400, 'excluded non-attachment var file'),
                        ({'paths': 'link.bin'}, {}, 400, 'source symlink'),
                        ({'paths': 'linked-dir/photo.bin'}, {}, 400, 'parent-directory symlink'),
                        ({'paths': 'over-one.bin\nover-two.bin'}, {}, 400, 'combined payload exceeds four MiB'),
                        ({'paths': '\n'.join('missing-' + str(index) for index in range(17))}, {}, 400, 'more than sixteen unique paths'),
                        ({'paths': ''}, {}, 400, 'empty selection'),
                        ({'paths': 'x' * 4097}, {}, 400, 'path exceeds 4096 bytes'),
                        ({'paths': 'uploads/photo.bin\x00'}, {}, 400, 'control byte in a path'),
                        ({'paths[0]': paths[0]}, {}, 400, 'array input in place of text'),
                        ({'paths': 'x' * 65537}, {}, 400, 'path-text body exceeds 64 KiB'),
                    ]
                    for fields, options, expected_status, label in rejected:
                        status, headers, body = request(fields, **options)
                        check(status == expected_status and 'Content-Disposition' not in headers and not body.startswith(b'\x1f\x8b'), 'Rejected before gzip attachment headers or bytes: ' + label)
                    status, headers, body = request(raw=b'action=full_export_files&csrf=fixture-csrf&paths=uploads%2Fphoto.bin&extra=' + b'x' * (256 * 1024))
                    check(status == 400 and 'Content-Disposition' not in headers and not body.startswith(b'\x1f\x8b'), 'Whole raw POST body is bounded before any attachment headers')
                    with urllib.request.urlopen(url + '&fixture_card=1', timeout=10) as response:
                        card = response.read().decode()
                    check('name="paths"' in card and 'Скачать выбранные файлы' in card and 'не полная резервная копия' in card, 'Native card supplies path input and clearly labels the partial download')
                    errors = php_errors.read_text() if php_errors.exists() else ''
                    check('open_basedir restriction' not in errors and 'PHP Warning' not in errors and 'PHP Fatal' not in errors, 'Rejected requests do not cause source-path PHP warnings inside the jail')
                finally:
                    server.terminate()
                    try:
                        server.wait(timeout=5)
                    except subprocess.TimeoutExpired:
                        server.kill(); server.wait(timeout=5)
                    server = None
        print(f'OK: {CHECKS} independent selected-file HTTP, gzip/tar, authorization and path checks')
    finally:
        if server is not None:
            server.kill(); server.wait(timeout=5)
        os.umask(previous_umask)


if __name__ == '__main__':
    main()
