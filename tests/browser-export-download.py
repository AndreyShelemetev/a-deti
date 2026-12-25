#!/usr/bin/env python3
"""Synthetic native-admin download through real HTTPS and an explicitly trusted fixture CA."""
from __future__ import annotations

import contextlib
import gzip
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
import importlib.util
import io
import json
import os
from pathlib import Path
import shutil
import ssl
import stat
import subprocess
import sys
import tarfile
import tempfile
import threading
import time
import unittest
from unittest import mock
import urllib.error
import urllib.parse

sys.dont_write_bytecode = True
ROOT = Path(__file__).resolve().parents[1]
SPEC = importlib.util.spec_from_file_location('atour_capture_download', ROOT / 'ops/capture-download.py')
CLIENT = importlib.util.module_from_spec(SPEC)
SPEC.loader.exec_module(CLIENT)
LOGIN = 'synthetic-admin'
PASSWORD = 'Synthetic-only-not-a-real-password'
CSRF = 'synthetic-csrf-token'


def capture(*, footer=True, complete=True, project=511, file_data=None, compression_level=0):
    raw = io.BytesIO()
    with tarfile.open(fileobj=raw, mode='w') as archive:
        # Uncompressed random fixture data makes streaming exceed multiple TLS records.
        for name, body in [('database.sql', b'-- synthetic SQL only\n'), ('files/fixture.bin', os.urandom(256 * 1024) if file_data is None else file_data)]:
            member = tarfile.TarInfo(name); member.size = len(body)
            archive.addfile(member, io.BytesIO(body))
        if footer:
            body = json.dumps({'format': 'atour-browser-export-v1', 'complete': complete, 'project_id': project,
                               'source_commit': 'a' * 40, 'database': {'table_count': 2}, 'files': ['fixture.bin']}).encode()
            member = tarfile.TarInfo('capture.json'); member.size = len(body)
            archive.addfile(member, io.BytesIO(body))
    return gzip.compress(raw.getvalue(), compresslevel=compression_level)


class FixtureServer(ThreadingHTTPServer):
    daemon_threads = True
    block_on_close = False
    mode = 'ok'
    other_origin = ''
    before_send = None

    def __init__(self, certificate, key, payload):
        super().__init__(('127.0.0.1', 0), FixtureHandler)
        context = ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER)
        context.load_cert_chain(str(certificate), str(key))
        self.socket = context.wrap_socket(self.socket, server_side=True)
        self.payload = payload
        self.requests = []
        self.authenticated_downloads = 0
        self.base = 'https://127.0.0.1:' + str(self.server_port)
        self.thread = threading.Thread(target=self.serve_forever, kwargs={'poll_interval': 0.02}, daemon=True)
        self.thread.start()

    def close(self):
        self.shutdown(); self.server_close(); self.thread.join(timeout=2)


class FixtureHandler(BaseHTTPRequestHandler):
    protocol_version = 'HTTP/1.1'

    def log_message(self, *_):
        pass  # Neither credentials nor fixture HTTP traffic enter test output.

    def respond(self, status, body=b'', content_type='text/html; charset=utf-8', headers=None):
        self.send_response(status)
        self.send_header('Content-Type', content_type)
        self.send_header('Content-Length', str(len(body)))
        self.send_header('Connection', 'close')
        for key, value in (headers or {}).items():
            self.send_header(key, value)
        self.end_headers()
        if body:
            self.wfile.write(body)

    def do_GET(self):
        self.server.requests.append(('GET', self.path))
        self.respond(200, '<h1>Вход в управление сайтом</h1>'.encode(), headers={
            'Set-Cookie': 'preauth=1; Path=/; Secure; HttpOnly; SameSite=Lax'})

    def do_POST(self):
        data = urllib.parse.parse_qs(self.rfile.read(int(self.headers.get('Content-Length', '0'))).decode())
        operation = data.get('do', data.get('action', ['unknown']))[0]
        self.server.requests.append(('POST', operation))
        if self.headers.get('Origin') != self.server.base:
            self.respond(403); return
        cookies = self.headers.get('Cookie', '')
        if operation == 'login':
            if ('preauth=1' not in cookies or data.get('login') != [LOGIN] or data.get('password') != [PASSWORD]):
                self.respond(200, '<h1>Вход в управление сайтом</h1>'.encode()); return
            page = '<h1>Сервис</h1><input type="hidden" name="csrf" value="' + CSRF + '"><button>Скачать полную копию сайта</button>'
            self.respond(200, page.encode(), headers={'Set-Cookie': 'nativeadmin=ok; Path=/; Secure; HttpOnly; SameSite=Lax'})
            return
        if operation != 'full_export' or 'nativeadmin=ok' not in cookies or data.get('csrf') != [CSRF] or self.headers.get('Referer') != self.server.base + '/site-admin?tab=tools':
            self.respond(403); return
        self.server.authenticated_downloads += 1
        if self.server.mode == 'redirect':
            self.respond(302, headers={'Location': self.server.other_origin + '/not-authorized'}); return
        if self.server.mode == 'html':
            self.respond(200, b'<p>Fixture export did not start</p>'); return
        if self.server.before_send:
            self.server.before_send()
        payload = self.server.payload
        if self.server.mode == 'truncated-gzip':
            payload = payload[:-8]
        self.send_response(200)
        self.send_header('Content-Type', 'application/gzip')
        self.send_header('Content-Disposition', 'attachment; filename="capture.tar.gz"')
        self.send_header('Content-Length', str(len(payload)))
        self.send_header('Connection', 'close')
        self.end_headers()
        try:
            if self.server.mode == 'slow':
                for offset in range(0, len(payload), 8192):
                    self.wfile.write(payload[offset:offset + 8192]); self.wfile.flush()
                    time.sleep(0.055)
            elif self.server.mode == 'stall':
                self.wfile.write(payload[:1024]); self.wfile.flush()
                time.sleep(0.6)
                self.wfile.write(payload[1024:])
            else:
                self.wfile.write(payload)
        except (BrokenPipeError, ConnectionResetError, ssl.SSLError):
            pass


class BrowserExportDownloadTests(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        if shutil.which('openssl') is None:
            raise RuntimeError('OpenSSL is required for the local trusted-CA fixture.')
        cls.temp = tempfile.TemporaryDirectory(prefix='atour-https-export-test-')
        cls.directory = Path(cls.temp.name)
        cls.directory.chmod(0o700)
        openssl = shutil.which('openssl')
        def run(*arguments):
            subprocess.run([openssl, *arguments], check=True, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
        cls.ca = cls.directory / 'ca.pem'
        cls.ca_key = cls.directory / 'ca.key'
        cls.certificate = cls.directory / 'server.pem'
        cls.server_key = cls.directory / 'server.key'
        request = cls.directory / 'server.csr'
        extensions = cls.directory / 'extensions.cnf'
        extensions.write_text('subjectAltName=IP:127.0.0.1,DNS:localhost\nextendedKeyUsage=serverAuth\nkeyUsage=digitalSignature,keyEncipherment\nbasicConstraints=CA:FALSE\n')
        run('req', '-x509', '-newkey', 'rsa:2048', '-nodes', '-days', '1', '-subj', '/CN=ATour synthetic test CA', '-keyout', str(cls.ca_key), '-out', str(cls.ca), '-addext', 'basicConstraints=critical,CA:TRUE', '-addext', 'keyUsage=critical,keyCertSign,cRLSign')
        run('req', '-new', '-newkey', 'rsa:2048', '-nodes', '-subj', '/CN=localhost', '-keyout', str(cls.server_key), '-out', str(request))
        run('x509', '-req', '-in', str(request), '-CA', str(cls.ca), '-CAkey', str(cls.ca_key), '-CAcreateserial', '-days', '1', '-out', str(cls.certificate), '-extfile', str(extensions))
        cls.context = ssl.create_default_context(cafile=str(cls.ca))
        assert cls.context.verify_mode == ssl.CERT_REQUIRED and cls.context.check_hostname
        cls.payload = capture()

    @classmethod
    def tearDownClass(cls):
        cls.temp.cleanup()

    def setUp(self):
        self.files = tempfile.TemporaryDirectory(prefix='atour-download-output-')
        self.output_directory = Path(self.files.name)
        self.destination = self.output_directory / 'private-capture.tar.gz'
        self.server = FixtureServer(self.certificate, self.server_key, self.payload)
        self.stdout = io.StringIO(); self.stderr = io.StringIO()

    def tearDown(self):
        self.server.close()
        self.files.cleanup()

    def download(self, *, password=PASSWORD, timeout=3, destination=None, trusted=True):
        with contextlib.redirect_stdout(self.stdout), contextlib.redirect_stderr(self.stderr):
            kwargs = {'_legacy': True}
            if trusted: kwargs['_context']=self.context
            return CLIENT.download(self.server.base, LOGIN, password, destination or self.destination, 511, timeout, **kwargs)

    def assert_no_publication(self):
        self.assertFalse(self.destination.exists())
        self.assertFalse(list(self.output_directory.glob('.atour-download-*.partial')))
        output = self.stdout.getvalue() + self.stderr.getvalue()
        self.assertNotIn(PASSWORD, output); self.assertNotIn(CSRF, output)

    def test_https_cookie_csrf_flow_and_private_atomic_file(self):
        result = self.download()
        self.assertEqual(self.server.requests, [('GET', '/site-admin?tab=tools'), ('POST', 'login'), ('POST', 'full_export')])
        self.assertEqual(self.server.authenticated_downloads, 1)
        self.assertEqual(gzip.decompress(self.destination.read_bytes()), gzip.decompress(self.payload))
        self.assertEqual(stat.S_IMODE(self.destination.stat().st_mode), 0o600)
        self.assertEqual(result['bytes'], self.destination.stat().st_size)
        self.assertEqual(result['downloaded_bytes'], len(self.payload)); self.assertEqual(result['project_id'], 511)
        self.assertEqual(result['table_count'], 2); self.assertEqual(result['files'], 1)
        self.assertNotIn(PASSWORD, self.stdout.getvalue() + self.stderr.getvalue())

    def test_untrusted_certificate_is_not_bypassed(self):
        with self.assertRaises(urllib.error.URLError):
            self.download(trusted=False)
        self.assertEqual(self.server.requests, [])
        self.assert_no_publication()

    def test_wrong_password_never_starts_export(self):
        with self.assertRaises(CLIENT.CaptureError):
            self.download(password='wrong-synthetic-password')
        self.assertEqual(self.server.authenticated_downloads, 0)
        self.assert_no_publication()

    def test_redirect_to_another_origin_is_not_followed(self):
        other = FixtureServer(self.certificate, self.server_key, self.payload)
        try:
            self.server.mode = 'redirect'; self.server.other_origin = other.base
            with self.assertRaises(CLIENT.CaptureError):
                self.download()
            self.assertEqual(other.requests, [])
            self.assert_no_publication()
        finally:
            other.close()

    def test_truncated_gzip_trailer_is_rejected(self):
        self.server.mode = 'truncated-gzip'
        with self.assertRaises((CLIENT.CaptureError, EOFError, gzip.BadGzipFile, tarfile.TarError)):
            self.download()
        self.assert_no_publication()

    def test_corrupt_input_crc_is_rejected(self):
        corrupted = bytearray(self.payload); corrupted[-8] ^= 0x40
        self.server.payload = bytes(corrupted)
        with self.assertRaises(CLIENT.CaptureError):
            self.download()
        self.assert_no_publication()

    def test_chained_gzip_or_any_trailing_bytes_are_rejected(self):
        for suffix in [self.payload, b'\x00', b'unexpected trailer']:
            with self.subTest(suffix_length=len(suffix)):
                self.server.payload = self.payload + suffix
                with self.assertRaises(CLIENT.CaptureError):
                    self.download()
                self.assert_no_publication()

    def test_network_and_uncompressed_caps_reject_without_huge_fixtures(self):
        with mock.patch.object(CLIENT, 'MAX_NETWORK_BYTES', 64 * 1024):
            with self.assertRaises(CLIENT.CaptureError):
                self.download()
        self.assert_no_publication()
        self.server.payload = capture(file_data=b'A' * (2 * 1024 * 1024), compression_level=9)
        with mock.patch.object(CLIENT, 'MAX_UNCOMPRESSED_BYTES', 1024 * 1024):
            with self.assertRaises(CLIENT.CaptureError):
                self.download()
        self.assert_no_publication()

    def test_disk_reserve_refuses_publication(self):
        disk = shutil._ntuple_diskusage(10 * 1024**3, 9 * 1024**3, 1024**3)
        with mock.patch.object(CLIENT.shutil, 'disk_usage', return_value=disk):
            with self.assertRaises(CLIENT.CaptureError):
                self.download()
        self.assert_no_publication()

    def test_large_level_zero_input_is_recompressed_locally_in_bounded_chunks(self):
        data = b'0123456789ABCDEF' * (8 * 1024 * 1024 // 16)
        self.server.payload = capture(file_data=data)
        sizes = []
        original = CLIENT.zlib.compressobj
        class ObservedEncoder:
            def __init__(self, encoder): self.encoder = encoder
            def compress(self, plain):
                sizes.append(len(plain)); return self.encoder.compress(plain)
            def flush(self, *args): return self.encoder.flush(*args)
        def encoder(*args, **kwargs):
            return ObservedEncoder(original(*args, **kwargs))
        with mock.patch.object(CLIENT.zlib, 'compressobj', side_effect=encoder):
            result = self.download()
        self.assertGreater(result['downloaded_bytes'], 8 * 1024 * 1024)
        self.assertEqual(result['downloaded_bytes'], len(self.server.payload))
        self.assertEqual(result['bytes'], self.destination.stat().st_size)
        self.assertLess(result['bytes'], result['downloaded_bytes'] // 8)
        self.assertGreater(len(sizes), 1)
        self.assertLessEqual(max(sizes), 1024 * 1024)
        self.assertEqual(gzip.decompress(self.destination.read_bytes()), gzip.decompress(self.server.payload))

    def test_gzip_header_body_and_trailer_chunk_boundaries_preserve_tar(self):
        # Also exercise a tiny highly compressed body whose expansion is >1 MiB.
        original = capture(file_data=b'X' * (2 * 1024 * 1024), compression_level=9)
        plain = gzip.decompress(original)
        for size in [1, 2, 7, 31, 1024, CLIENT.NETWORK_CHUNK_BYTES]:
            with self.subTest(chunk_size=size):
                output = io.BytesIO(); writer = CLIENT._LocalGzipWriter(output)
                for offset in range(0, len(original), size):
                    writer.feed(original[offset:offset + size])
                writer.finish()
                self.assertEqual(writer.downloaded_bytes, len(original))
                self.assertEqual(writer.uncompressed_bytes, len(plain))
                self.assertEqual(writer.saved_bytes, len(output.getvalue()))
                self.assertEqual(gzip.decompress(output.getvalue()), plain)

    def test_missing_completion_footer_is_rejected(self):
        self.server.payload = capture(footer=False)
        with self.assertRaises((CLIENT.CaptureError, KeyError, tarfile.TarError)):
            self.download()
        self.assert_no_publication()

    def test_incomplete_or_wrong_project_footer_is_rejected(self):
        for options in [{'complete': False}, {'project': 6}]:
            with self.subTest(options=options):
                self.server.payload = capture(**options)
                with self.assertRaises(CLIENT.CaptureError):
                    self.download()
                self.assert_no_publication()

    def test_html_error_is_never_saved_as_an_archive(self):
        self.server.mode = 'html'
        with self.assertRaises(CLIENT.CaptureError):
            self.download()
        self.assert_no_publication()

    def test_existing_destination_is_unchanged_without_network(self):
        self.destination.write_bytes(b'owner-selected-existing-file')
        with self.assertRaises(CLIENT.CaptureError):
            self.download()
        self.assertEqual(self.destination.read_bytes(), b'owner-selected-existing-file')
        self.assertEqual(self.server.requests, [])

    def test_destination_created_during_transfer_is_not_overwritten(self):
        self.server.before_send = lambda: self.destination.write_bytes(b'concurrent-owner-file')
        with self.assertRaises(FileExistsError):
            self.download()
        self.assertEqual(self.destination.read_bytes(), b'concurrent-owner-file')
        self.assertFalse(list(self.output_directory.glob('.atour-download-*.partial')))

    def test_repository_and_symlink_to_repository_are_refused(self):
        inside = ROOT / 'this-sensitive-test-file-must-not-be-created.tar.gz'
        link = self.output_directory / 'repo-link'; link.symlink_to(ROOT, target_is_directory=True)
        for path in [inside, link / inside.name]:
            with self.subTest(path=path):
                with self.assertRaises(CLIENT.CaptureError):
                    self.download(destination=path)
                self.assertFalse(inside.exists())
        self.assertEqual(self.server.requests, [])

    def test_timeout_is_idle_not_a_total_transfer_limit(self):
        self.server.mode = 'slow'
        started = time.monotonic()
        result = self.download(timeout=0.25)
        elapsed = time.monotonic() - started
        self.assertGreater(elapsed, 1.0)
        self.assertEqual(result['downloaded_bytes'], len(self.payload))
        self.assertEqual(result['bytes'], self.destination.stat().st_size)
        self.assertEqual(gzip.decompress(self.destination.read_bytes()), gzip.decompress(self.payload))

    def test_an_actual_socket_idle_stall_times_out_and_cleans_up(self):
        self.server.mode = 'stall'
        with self.assertRaises((TimeoutError, OSError, urllib.error.URLError)):
            self.download(timeout=0.2)
        self.assert_no_publication()


class MainPasswordPromptTests(unittest.TestCase):
    def run_main(self, prompt, *, success=False):
        stdout=io.StringIO(); stderr=io.StringIO()
        arguments=['capture-download.py','https://synthetic.invalid','/outside-repository/synthetic-capture.tar.gz']
        with (mock.patch.object(CLIENT.sys,'argv',arguments),
              mock.patch.object(CLIENT.socket,'getaddrinfo',CLIENT.socket.getaddrinfo),
              mock.patch.object(CLIENT.getpass,'getpass',side_effect=prompt),
              mock.patch.object(CLIENT,'download',return_value={'project_id':511}) as download,
              contextlib.redirect_stdout(stdout),contextlib.redirect_stderr(stderr)):
            result=CLIENT.main()
        if success:
            download.assert_called_once()
            self.assertEqual(download.call_args.args[2],PASSWORD)
        else:
            download.assert_not_called()
            self.assertEqual(stdout.getvalue(),'')
        text=stdout.getvalue()+stderr.getvalue()
        self.assertNotIn(PASSWORD,text); self.assertNotIn('Traceback',text)
        return result,stderr.getvalue()

    def test_getpass_warning_refuses_before_visible_stdin_fallback(self):
        # Exercise the actual stdlib fallback: its warning must abort before
        # _raw_input can read or echo even a single password character.
        with mock.patch.object(CLIENT.getpass,'_raw_input') as visible_input:
            result,error=self.run_main(CLIENT.getpass.fallback_getpass)
        visible_input.assert_not_called()
        self.assertEqual(result,1)
        self.assertIn('Скрытый ввод пароля недоступен',error)
        self.assertNotIn('Password input may be echoed',error)
        self.assertNotIn('GetPassWarning',error)

    def test_password_eof_returns_short_failure_without_network(self):
        def ended(*_): raise EOFError
        result,error=self.run_main(ended)
        self.assertEqual(result,1); self.assertIn('Ввод пароля отменён',error)
        self.assertNotIn('EOFError',error)

    def test_password_keyboard_interrupt_returns_short_failure_without_network(self):
        def cancelled(*_): raise KeyboardInterrupt
        result,error=self.run_main(cancelled)
        self.assertEqual(result,1); self.assertIn('Ввод пароля отменён',error)
        self.assertNotIn('KeyboardInterrupt',error)

    def test_hidden_password_prompt_still_starts_normal_download(self):
        result,error=self.run_main(lambda *_:PASSWORD,success=True)
        self.assertEqual(result,0); self.assertEqual(error,'')


if __name__ == '__main__':
    unittest.main(verbosity=2)
