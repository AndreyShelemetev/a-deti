#!/usr/bin/env python3
"""Synthetic HTTPS bounded capture, exact SQL/BLOB substitution and failure cleanup."""
from __future__ import annotations

import contextlib
import gzip
import hashlib
from http.server import BaseHTTPRequestHandler,ThreadingHTTPServer
import importlib.util
import io
import json
import os
from pathlib import Path
import ssl
import stat
import sys
import tarfile
import tempfile
import threading
import unittest
from unittest import mock
import urllib.parse

sys.dont_write_bytecode=True
ROOT=Path(__file__).resolve().parents[1]
SPEC=importlib.util.spec_from_file_location('legacy_https_fixture',Path(__file__).with_name('browser-export-download.py'))
OLD=importlib.util.module_from_spec(SPEC); SPEC.loader.exec_module(OLD)
CLIENT=OLD.CLIENT; BOUNDED=CLIENT._bounded_module()
LOGIN=OLD.LOGIN; PASSWORD=OLD.PASSWORD; CSRF=OLD.CSRF

def sha(data): return hashlib.sha256(data).hexdigest()

def plan_payload(plan,parts,*,extra=None,footer=True,compression=0):
    raw=io.BytesIO()
    with tarfile.open(fileobj=raw,mode='w') as archive:
        for index,data in enumerate(parts):
            member=tarfile.TarInfo(f'database/{index:06d}.sql'); member.size=len(data)
            archive.addfile(member,io.BytesIO(data))
        if footer:
            data=json.dumps(plan,ensure_ascii=False).encode()
            member=tarfile.TarInfo('plan.json'); member.size=len(data)
            archive.addfile(member,io.BytesIO(data))
        if extra is not None:
            member=tarfile.TarInfo(extra[0]); member.size=len(extra[1])
            archive.addfile(member,io.BytesIO(extra[1]))
    return gzip.compress(raw.getvalue(),compresslevel=compression)

def fixture(*,large=False,boundary=False):
    bodies=[bytes(range(256))*32769 if large else bytes(range(256))*41,b'\0\xffSecond blob\x80',b'']
    prefix=b'-- SQL snapshot: \xd0\x9f\xd1\x80\xd0\xb8\xd0\xb2\xd0\xb5\xd1\x82\nSELECT CONCAT('
    if boundary: prefix=b'-- '+b'A'*(BOUNDED.CHUNK-5)+b'\n'
    template=bytearray(prefix); blobs=[]; expected=bytearray(prefix)
    for index,data in enumerate(bodies):
        if index: template.extend(b','); expected.extend(b',')
        blobs.append({'table':'media','column':'data','primary_key':{'name':'id','value':str(index+1)},
                      'offset':len(template),'bytes':len(data),'sha256':sha(data)})
        template.extend(b"X''"); expected.extend(b"X'"+data.hex().encode()+b"'")
    template.extend(b');\n'); expected.extend(b');\n')
    split=blobs[0]['offset']+1
    parts=[bytes(template[:split]),bytes(template[split:])]
    files={'assets/фото.jpg':b'\xff\xd8synthetic JPEG\xff\xd9','var/lead-files/attachment.bin':b'private attachment\0bytes',
           'config.php':b'<?php /* synthetic configuration only */'}
    plan={'format':'atour-bounded-export-v1','index_complete':True,'project_id':511,'source_host':'127.0.0.1',
          'source_commit':'b'*40,'captured_at':'2027-01-01T10:00:00+00:00',
          'database':{'tables':[{'name':'media','rows':3,'ddl_sha256':'c'*64,'schema_sha256':'d'*64}],
                      'table_count':1,'total_rows':3,
                      'private_lead_files':{'table_present':True,'count':1,'references':[{'path':'var/lead-files/attachment.bin','size':len(files['var/lead-files/attachment.bin'])}]},
                      'parts':[{'name':f'database/{i:06d}.sql','bytes':len(data),'sha256':sha(data)} for i,data in enumerate(parts)],
                      'bytes':len(template),'sha256':sha(template),'external_blobs':blobs},
          'files':[{'path':name,'bytes':len(data),'sha256':sha(data)} for name,data in files.items()],
          'directories':['assets','var','var/lead-files'],'private_lead_files':'complete',
          'excluded':{'roots':1,'files':0,'directories':1,'links':0}}
    return plan,parts,bodies,files,bytes(expected)

class Server(ThreadingHTTPServer):
    daemon_threads=True; block_on_close=False
    def __init__(self,certificate,key):
        super().__init__(('127.0.0.1',0),Handler)
        context=ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER); context.load_cert_chain(str(certificate),str(key))
        self.socket=context.wrap_socket(self.socket,server_side=True)
        self.base='https://127.0.0.1:'+str(self.server_port)
        self.plan,self.parts,self.blobs,self.files,self.expected=fixture()
        self.requests=[]; self.mode='ok'; self.redirect=''; self.extra=None; self.footer=True; self.before_file=None
        self.thread=threading.Thread(target=self.serve_forever,kwargs={'poll_interval':0.02},daemon=True); self.thread.start()
    def close(self): self.shutdown(); self.server_close(); self.thread.join(timeout=2)

class Handler(BaseHTTPRequestHandler):
    protocol_version='HTTP/1.1'
    def log_message(self,*_): pass
    respond=OLD.FixtureHandler.respond
    def do_GET(self):
        self.server.requests.append(('GET',self.path))
        self.respond(200,b'Login',headers={'Set-Cookie':'preauth=1; Path=/; Secure; HttpOnly'})
    def do_POST(self):
        data=urllib.parse.parse_qs(self.rfile.read(int(self.headers['Content-Length'])).decode(),keep_blank_values=True)
        action=data.get('do',data.get('action',['unknown']))[0]
        cookies=self.headers.get('Cookie','')
        if self.headers.get('Origin')!=self.server.base: self.respond(403); return
        if action=='login':
            self.server.requests.append(('POST','login'))
            if 'preauth=1' not in cookies or data.get('login')!=[LOGIN] or data.get('password')!=[PASSWORD]:
                self.respond(200,'Вход в управление сайтом'.encode()); return
            self.respond(200,('<input name="csrf" value="'+CSRF+'">Скачать полную копию сайта').encode(),
                         headers={'Set-Cookie':'nativeadmin=ok; Path=/; Secure; HttpOnly'})
            return
        if 'nativeadmin=ok' not in cookies or data.get('csrf')!=[CSRF] or self.headers.get('Referer')!=self.server.base+'/site-admin?tab=tools':
            self.respond(403); return
        if action=='full_export_plan':
            self.server.requests.append(('POST',action))
            if self.server.mode=='redirect': self.respond(302,headers={'Location':self.server.redirect}); return
            payload=plan_payload(self.server.plan,self.server.parts,extra=self.server.extra,footer=self.server.footer)
            if self.server.mode=='corrupt-gzip':
                payload=bytearray(payload); payload[-8]^=0x40; payload=bytes(payload)
            if self.server.mode=='truncated-plan': payload=payload[:-8]
            self.respond(200,payload,'application/gzip'); return
        if action not in {'full_export_blob','full_export_file'}: self.respond(400); return
        offset=int(data['offset'][0]); length=int(data['length'][0])
        if not 0<length<=4194304: self.respond(400); return
        if action=='full_export_blob':
            number=int(data['key_value'][0])-1; blob=self.server.blobs[number]
            if data['table']!=['media'] or data['column']!=['data'] or data['key_name']!=['id']:
                self.respond(400); return
            expected=int(data['expected_bytes'][0]); checksum=data['expected_sha256'][0]
            self.server.requests.append((action,number,offset,length))
            if self.server.mode=='blob-changed': self.respond(409); return
            if expected!=len(blob) or checksum!=sha(blob): self.respond(409); return
            if self.server.mode=='blob-corrupt': blob=b'Z'*len(blob)
            body=blob[offset:offset+length]
        else:
            name=data['path'][0]; blob=self.server.files[name]
            self.server.requests.append((action,name,offset,length))
            if self.server.before_file: self.server.before_file()
            if self.server.mode=='file-changed': self.respond(409); return
            if int(data['expected_bytes'][0])!=len(blob): self.respond(409); return
            if self.server.mode=='file-corrupt': blob=b'Z'*len(blob)
            body=blob[offset:offset+length]
        if self.server.mode=='retry-once' and sum(1 for entry in self.server.requests if entry[:3]==(action,number if action=='full_export_blob' else name,offset))==1:
            self.respond(503); return
        if self.server.mode=='always-fail': self.respond(503); return
        if self.server.mode=='short-length':
            self.respond(200,body[:-1],'application/octet-stream'); return
        if self.server.mode=='disconnect-once' and action=='full_export_blob' and offset==0 and sum(1 for entry in self.server.requests if entry[:3]==(action,number,offset))==1:
            self.send_response(200); self.send_header('Content-Type','application/octet-stream'); self.send_header('Content-Length',str(len(body)))
            self.send_header('Connection','close'); self.end_headers(); self.wfile.write(body[:7]); self.wfile.flush(); self.close_connection=True; return
        self.respond(200,body,'application/octet-stream')

class BoundedDownloadTests(unittest.TestCase):
    setUpClass=classmethod(OLD.BrowserExportDownloadTests.setUpClass.__func__)
    tearDownClass=classmethod(OLD.BrowserExportDownloadTests.tearDownClass.__func__)
    def setUp(self):
        self.temp=tempfile.TemporaryDirectory(prefix='atour-bounded-download-')
        self.directory=Path(self.temp.name); self.destination=self.directory/'capture.tar.gz'
        self.server=Server(self.certificate,self.server_key); self.stdout=io.StringIO(); self.stderr=io.StringIO()
    def tearDown(self): self.server.close(); self.temp.cleanup()
    def download(self,**kwargs):
        with contextlib.redirect_stdout(self.stdout),contextlib.redirect_stderr(self.stderr):
            return CLIENT.download(self.server.base,LOGIN,PASSWORD,kwargs.pop('destination',self.destination),511,3,_context=self.context,**kwargs)
    def absent(self):
        self.assertFalse(self.destination.exists()); self.assertEqual(list(self.directory.glob('.atour-*.partial')),[])
        self.assertNotIn(PASSWORD,self.stdout.getvalue()+self.stderr.getvalue()); self.assertNotIn(CSRF,self.stdout.getvalue()+self.stderr.getvalue())
    def contents(self):
        with tarfile.open(self.destination,'r:gz') as archive:
            members=archive.getmembers(); self.assertEqual(members[-1].name,'capture.json')
            data={member.name:archive.extractfile(member).read() for member in members if member.isfile()}
        manifest=json.loads(data.pop('capture.json')); sql=b''.join(data[name] for name in sorted(data) if name.startswith('database/'))
        self.assertEqual(manifest['format'],'atour-browser-export-v1'); self.assertIs(manifest['complete'],True)
        self.assertNotIn('external_blobs',manifest['database'])
        self.assertEqual(manifest['database']['sha256'],sha(sql)); self.assertEqual(manifest['database']['bytes'],len(sql))
        self.assertEqual(stat.S_IMODE(self.destination.stat().st_mode),0o600)
        for part in manifest['database']['parts']:
            self.assertEqual(part['sha256'],sha(data[part['name']])); self.assertEqual(part['bytes'],len(data[part['name']]))
        for file in manifest['files']:
            self.assertEqual(file['sha256'],sha(data['files/'+file['path']])); self.assertEqual(data['files/'+file['path']],self.server.files[file['path']])
        return manifest,sql
    def test_exact_v1_capture_binary_unicode_empty_blob_and_private_files(self):
        result=self.download(); manifest,sql=self.contents()
        self.assertEqual(sql,self.server.expected); self.assertEqual(result['bytes'],self.destination.stat().st_size)
        self.assertGreater(result['downloaded_bytes'],0); self.assertEqual(result['project_id'],511)
        self.assertEqual(self.server.requests[:3],[('GET','/site-admin?tab=tools'),('POST','login'),('POST','full_export_plan')])
        self.assertFalse(any(row[0]=='full_export_blob' and row[1]==2 for row in self.server.requests))
        self.assertEqual(manifest['database']['tables'],self.server.plan['database']['tables'])
        self.assertEqual(list(self.directory.iterdir()),[self.destination])
        self.assertIn('Все части получены. Проверяю архив',self.stdout.getvalue())
    def test_completed_capture_passes_existing_full_assembler_validator(self):
        self.download()
        name='bounded_capture_assembler_validation'
        spec=importlib.util.spec_from_file_location(name,ROOT/'ops/capture-assemble.py')
        module=importlib.util.module_from_spec(spec); sys.modules[name]=module
        try:
            spec.loader.exec_module(module)
            with self.destination.open('rb') as source: verified=module.validate_capture(source)
        finally: sys.modules.pop(name,None)
        self.assertEqual(verified['manifest']['database']['sha256'],sha(self.server.expected))
        self.assertEqual(len([entry for entry in verified['entries'] if entry.startswith('files/') and not verified['entries'][entry]['directory']]),len(self.server.files))
    def test_placeholder_crosses_template_part_and_read_chunk_then_next_ref(self):
        self.server.plan,self.server.parts,self.server.blobs,self.server.files,self.server.expected=fixture(boundary=True)
        offset=self.server.plan['database']['external_blobs'][0]['offset']
        self.assertEqual(offset,BOUNDED.CHUNK-1); self.assertTrue(self.server.parts[0].endswith(b'X'))
        self.download(); _,sql=self.contents(); self.assertEqual(sql,self.server.expected)
    def test_large_blob_streams_in_short_requests_and_four_mib_sql_parts(self):
        self.server.plan,self.server.parts,self.server.blobs,self.server.files,self.server.expected=fixture(large=True)
        sizes=[]; original=BOUNDED.binascii.hexlify
        def hexlify(data): sizes.append(len(data)); return original(data)
        with mock.patch.object(BOUNDED.binascii,'hexlify',side_effect=hexlify): self.download()
        manifest,sql=self.contents(); self.assertEqual(sql,self.server.expected)
        self.assertGreater(len(manifest['database']['parts']),4)
        self.assertTrue(all(part['bytes']==4*1024**2 for part in manifest['database']['parts'][:-1]))
        self.assertLessEqual(max(sizes),1024**2)
        requests=[row for row in self.server.requests if row[0]=='full_export_blob' and row[1]==0]
        self.assertEqual([row[2] for row in requests],[0,4194304,8388608]); self.assertLessEqual(max(row[3] for row in requests),4194304)
    def test_partial_remote_buffer_still_obeys_file_read_contract(self):
        with mock.patch.object(BOUNDED,'REMOTE_CHUNK',4093): self.download()
        _,sql=self.contents(); self.assertEqual(sql,self.server.expected)
    def test_wrong_blob_or_file_hash_never_publishes(self):
        for mode in ['blob-corrupt','file-corrupt']:
            with self.subTest(mode=mode):
                self.server.mode=mode
                with self.assertRaises(CLIENT.CaptureError): self.download()
                self.absent()
    def test_changed_blob_or_file_refuses_without_retry(self):
        for mode in ['blob-changed','file-changed']:
            with self.subTest(mode=mode):
                self.server.requests=[]; self.server.mode=mode
                with self.assertRaises(CLIENT.CaptureError): self.download()
                matches=[row for row in self.server.requests if row[0]==('full_export_blob' if mode=='blob-changed' else 'full_export_file')]
                self.assertEqual(len(matches),1); self.absent()
    def test_short_content_length_is_refused(self):
        self.server.mode='short-length'
        with self.assertRaises(CLIENT.CaptureError): self.download()
        self.absent()
    def test_transient_remote_error_retries_only_the_failed_chunk(self):
        self.server.mode='retry-once'; self.download(); _,sql=self.contents(); self.assertEqual(sql,self.server.expected)
        self.assertEqual(self.server.requests.count(('POST','full_export_plan')),1)
        requests=[row for row in self.server.requests if row[0]=='full_export_blob' and row[1]==0]
        self.assertEqual(len(requests),2)
    def test_mid_chunk_disconnect_retries_without_duplicating_sql(self):
        self.server.mode='disconnect-once'; self.download(); _,sql=self.contents(); self.assertEqual(sql,self.server.expected)
        requests=[row for row in self.server.requests if row[0]=='full_export_blob' and row[1]==0]
        self.assertEqual(len(requests),2)
    def test_persistent_failure_has_two_attempts_and_removes_all_partials(self):
        self.server.mode='always-fail'
        with self.assertRaises(CLIENT.CaptureError): self.download()
        requests=[row for row in self.server.requests if row[0]=='full_export_blob']
        self.assertEqual(len(requests),2); self.absent()
    def test_corrupt_or_truncated_plan_gzip_never_starts_blob_requests(self):
        for mode in ['corrupt-gzip','truncated-plan']:
            with self.subTest(mode=mode):
                self.server.requests=[]; self.server.mode=mode
                with self.assertRaises(CLIENT.CaptureError): self.download()
                self.assertFalse(any(row[0]=='full_export_blob' for row in self.server.requests)); self.absent()
    def test_incomplete_wrong_project_or_wrong_sql_hash_plan_is_refused(self):
        for change in ['incomplete','project','host','hash','parts','empty-blob-sha']:
            with self.subTest(change=change):
                self.server.plan,self.server.parts,self.server.blobs,self.server.files,self.server.expected=fixture()
                plan=self.server.plan
                if change=='incomplete': plan['index_complete']=False
                elif change=='project': plan['project_id']=6
                elif change=='host': plan['source_host']='other.invalid'
                elif change=='hash': plan['database']['sha256']='f'*64
                elif change=='parts': plan['database']['parts'][0]['sha256']='f'*64
                else: plan['database']['external_blobs'][-1]['sha256']='f'*64
                with self.assertRaises(CLIENT.CaptureError): self.download()
                self.absent()
    def test_missing_plan_or_any_member_after_plan_is_refused(self):
        for footer,extra in [(False,None),(True,('plan.json',b'{}')),(True,('../escape',b'x'))]:
            with self.subTest(footer=footer,extra=extra):
                self.server.footer=footer; self.server.extra=extra
                with self.assertRaises(CLIENT.CaptureError): self.download()
                self.absent()
    def test_offsets_must_be_sorted_unique_in_range_and_match_exact_placeholder(self):
        for change in ['reverse','overlap','negative','past-end','wrong-marker']:
            with self.subTest(change=change):
                self.server.plan,self.server.parts,self.server.blobs,self.server.files,self.server.expected=fixture()
                blobs=self.server.plan['database']['external_blobs']
                if change=='reverse': blobs.reverse()
                elif change=='overlap': blobs[1]['offset']=blobs[0]['offset']+2
                elif change=='negative': blobs[0]['offset']=-1
                elif change=='past-end': blobs[-1]['offset']=self.server.plan['database']['bytes']
                else: blobs[0]['offset']-=1
                with self.assertRaises(CLIENT.CaptureError): self.download()
                self.absent()
    def test_paths_links_duplicates_and_missing_private_attachments_are_refused(self):
        for change in ['../escape','/absolute','var/sessions/secret','.git/config','assets/../escape','assets\\escape','duplicate','directory-file','missing-attachment']:
            with self.subTest(change=change):
                self.server.plan,self.server.parts,self.server.blobs,self.server.files,self.server.expected=fixture()
                plan=self.server.plan
                if change=='duplicate': plan['files'].append(dict(plan['files'][0]))
                elif change=='directory-file': plan['directories'].append('config.php')
                elif change=='missing-attachment': plan['files']=[file for file in plan['files'] if not file['path'].startswith('var/')]
                else: plan['files'][0]['path']=change
                with self.assertRaises(CLIENT.CaptureError): self.download()
                self.absent()
    def test_size_cap_and_disk_reserve_refuse_without_large_fixtures(self):
        with mock.patch.object(BOUNDED,'MAX_OBJECT',100):
            with self.assertRaises(CLIENT.CaptureError): self.download()
        self.absent()
        with mock.patch.object(CLIENT,'_check_disk_reserve',side_effect=CLIENT.CaptureError('Disk reserve')):
            with self.assertRaises(CLIENT.CaptureError): self.download()
        self.absent()
    def test_existing_or_concurrently_created_output_is_never_overwritten(self):
        self.destination.write_bytes(b'owner file')
        with self.assertRaises(CLIENT.CaptureError): self.download()
        self.assertEqual(self.server.requests,[]); self.assertEqual(self.destination.read_bytes(),b'owner file')
        self.destination.unlink(); self.server.before_file=lambda:self.destination.write_bytes(b'concurrent owner')
        with self.assertRaises(FileExistsError): self.download()
        self.assertEqual(self.destination.read_bytes(),b'concurrent owner'); self.assertEqual(list(self.directory.glob('.atour-*.partial')),[])
    def test_redirect_to_another_origin_and_repository_output_are_refused(self):
        other=Server(self.certificate,self.server_key)
        try:
            self.server.mode='redirect'; self.server.redirect=other.base+'/not-authorized'
            with self.assertRaises(CLIENT.CaptureError): self.download()
            self.assertEqual(other.requests,[]); self.absent()
        finally: other.close()
        self.server.requests=[]
        with self.assertRaises(CLIENT.CaptureError): self.download(destination=ROOT/'must-not-create.tar.gz')
        self.assertEqual(self.server.requests,[])

if __name__=='__main__': unittest.main(verbosity=2)
