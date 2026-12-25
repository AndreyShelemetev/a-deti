#!/usr/bin/env python3
"""Synthetic capture/assembly regression checks; never read production data."""
import hashlib
import importlib.util
import io
import json
from pathlib import Path
import stat
import sys
import tarfile
import tempfile
import unittest
from unittest import mock

HERE=Path(__file__).resolve().parent
spec=importlib.util.spec_from_file_location('browser_assembler',HERE.parent/'ops/capture-assemble.py')
assembler=importlib.util.module_from_spec(spec);sys.modules[spec.name]=assembler;spec.loader.exec_module(assembler)


class AssemblerTests(unittest.TestCase):
    def setUp(self):
        self.temp=tempfile.TemporaryDirectory(prefix='synthetic-browser-assembly-')
        self.root=Path(self.temp.name);self.output=self.root/'snapshot.tar.gz'
        self.sql=('CREATE TABLE fixture(id INTEGER, value TEXT);\n'
                  "INSERT INTO fixture VALUES(1,'Москва, синтетический контент');\n"
                  'CREATE TABLE binary_fixture(data BLOB);\n'
                  "INSERT INTO binary_fixture VALUES(X'00ff010a');\n").encode()
        # Split in the middle of UTF-8 text: assembly must not decode SQL chunks.
        split=self.sql.index('Москва'.encode())+1
        self.parts=[self.sql[:17],self.sql[17:split],self.sql[split:]]
        self.files={'index.php':b'<?php echo "synthetic";',
            'db.php':b'<?php $secret="synthetic-test-only";',
            '.env':b'TEST_ONLY=not-a-real-secret\n',
            'uploads/photo.jpg':b'\xff\xd8synthetic-photo\xff\xd9',
            'var/lead-files/private.bin':b'\x00\xffsynthetic-private\x00\n'}

    def tearDown(self):self.temp.cleanup()

    def fixture(self,*,mutate=None,omit=(),extra=(),meta_override=None,regular_order=None):
        members=[('files',None),('files/uploads',None),('files/var',None),('files/var/lead-files',None),('database',None)]
        members += [(f'database/{i:06d}.sql',data) for i,data in enumerate(self.parts)]
        members += [('files/'+name,data) for name,data in self.files.items()]
        meta={'format':'atour-browser-export-v1','project_id':511,'complete':True,
              'captured_at':'2026-12-22T13:00:00+00:00','source_host':'fixture.example.invalid',
              'source_commit':'a'*40,'private_lead_files':'complete',
              'database':{'parts':[{'name':f'database/{i:06d}.sql','bytes':len(data),'sha256':hashlib.sha256(data).hexdigest()}for i,data in enumerate(self.parts)],
                          'bytes':len(self.sql),'sha256':hashlib.sha256(self.sql).hexdigest(),
                          'tables':[{'name':'fixture','rows':1},{'name':'binary_fixture','rows':1}]},
              'files':[{'path':name,'bytes':len(data),'sha256':hashlib.sha256(data).hexdigest()}for name,data in self.files.items()]}
        if mutate:mutate(meta)
        if regular_order:members=regular_order(members)
        members.extend(extra)
        members.append(('capture.json',json.dumps(meta).encode() if meta_override is None else meta_override))
        capture=self.root/'capture.tar.gz'
        with tarfile.open(capture,'w:gz')as archive:
            for name,data in members:
                if name in omit:continue
                if isinstance(data,tarfile.TarInfo):archive.addfile(data);continue
                member=tarfile.TarInfo(name);member.mode=0o600
                if data is None:member.type=tarfile.DIRTYPE;archive.addfile(member)
                else:member.size=len(data);archive.addfile(member,io.BytesIO(data))
        return capture

    def rejected(self,capture):
        with self.assertRaises((assembler.InvalidCapture,tarfile.TarError,EOFError,OSError)):
            assembler.assemble(capture,self.output)
        self.assertFalse(self.output.exists())
        self.assertFalse(list(self.root.glob('.*.partial')))

    def test_roundtrip_preserves_every_source_byte_and_uses_existing_validator(self):
        capture=self.fixture();before=set(self.root.iterdir())
        with (mock.patch.object(tarfile.TarFile,'extractall',side_effect=AssertionError('No plaintext extraction')),
              mock.patch.object(tarfile.TarFile,'extract',side_effect=AssertionError('No plaintext extraction'))):
            report=assembler.assemble(capture,self.output)
        self.assertEqual(set(self.root.iterdir())-before,{self.output})
        self.assertEqual(stat.S_IMODE(self.output.stat().st_mode),0o600)
        self.assertEqual((report['project_id'],report['uploads_files'],report['private_lead_files']),(511,1,1))
        self.assertTrue(report['private_lead_files_complete'])
        with tarfile.open(self.output,'r:gz')as archive:
            self.assertEqual(archive.extractfile('db.sql').read(),self.sql)
            for name,data in self.files.items():self.assertEqual(archive.extractfile('files/'+name).read(),data)
            meta=json.load(archive.extractfile('meta.json'))
            self.assertEqual(meta['db_sha256'],hashlib.sha256(self.sql).hexdigest())
            self.assertEqual(meta['head'],'a'*40)

    def test_empty_private_directory_is_retained(self):
        self.files.pop('var/lead-files/private.bin')
        report=assembler.assemble(self.fixture(),self.output)
        self.assertEqual(report['private_lead_files'],0)
        self.assertTrue(report['private_lead_files_complete'])

    def test_missing_part_rejected(self):self.rejected(self.fixture(omit=['database/000001.sql']))
    def test_missing_file_rejected(self):self.rejected(self.fixture(omit=['files/index.php']))
    def test_wrong_file_hash_rejected(self):self.rejected(self.fixture(mutate=lambda m:m['files'][0].update(sha256='0'*64)))
    def test_wrong_part_hash_rejected(self):self.rejected(self.fixture(mutate=lambda m:m['database']['parts'][0].update(sha256='0'*64)))
    def test_wrong_combined_hash_rejected(self):self.rejected(self.fixture(mutate=lambda m:m['database'].update(sha256='0'*64)))
    def test_wrong_combined_size_rejected(self):self.rejected(self.fixture(mutate=lambda m:m['database'].update(bytes=len(self.sql)+1)))
    def test_incomplete_capture_rejected(self):self.rejected(self.fixture(mutate=lambda m:m.update(complete=False)))
    def test_wrong_project_rejected(self):self.rejected(self.fixture(mutate=lambda m:m.update(project_id=6)))
    def test_private_completeness_required(self):self.rejected(self.fixture(mutate=lambda m:m.update(private_lead_files='unknown')))
    def test_empty_directory_marker_required(self):
        self.files.pop('var/lead-files/private.bin');self.rejected(self.fixture(omit=['files/var/lead-files']))
    def test_traversal_rejected(self):self.rejected(self.fixture(extra=[('files/../escape',b'no')]))
    def test_absolute_path_rejected(self):self.rejected(self.fixture(extra=[('/files/escape',b'no')]))
    def test_undeclared_file_rejected(self):self.rejected(self.fixture(extra=[('files/unknown.txt',b'no')]))
    def test_duplicate_member_rejected(self):self.rejected(self.fixture(extra=[('files/index.php',b'other')]))
    def test_git_history_rejected(self):self.rejected(self.fixture(extra=[('files/.git/config',b'no')]))
    def test_session_files_rejected(self):self.rejected(self.fixture(extra=[('files/var/sessions/one',b'no')]))
    def test_symbolic_link_rejected(self):
        link=tarfile.TarInfo('files/link');link.type=tarfile.SYMTYPE;link.linkname='/etc/passwd'
        self.rejected(self.fixture(extra=[('files/link',link)]))
    def test_nonfinal_manifest_rejected(self):
        capture=self.fixture();rows=[]
        with tarfile.open(capture,'r:gz')as old:
            for member in old:
                rows.append((member,None if member.isdir()else old.extractfile(member).read()))
        with tarfile.open(capture,'w:gz')as out:
            for member,data in rows:out.addfile(member,None if data is None else io.BytesIO(data))
            member=tarfile.TarInfo('files/after.txt');member.size=1;out.addfile(member,io.BytesIO(b'x'))
        self.rejected(capture)
    def test_reordered_parts_rejected(self):
        def reverse_parts(rows):return rows[:5]+[rows[6],rows[5]]+rows[7:]
        self.rejected(self.fixture(regular_order=reverse_parts))
    def test_duplicate_manifest_key_rejected(self):
        self.rejected(self.fixture(meta_override=b'{"format":"atour-browser-export-v1","complete":true,"complete":false}'))
    def test_gzip_truncation_rejected(self):
        capture=self.fixture();capture.write_bytes(capture.read_bytes()[:-6]);self.rejected(capture)
    def test_output_is_never_replaced(self):
        self.output.write_bytes(b'owner archive')
        with self.assertRaises(assembler.InvalidCapture):assembler.assemble(self.fixture(),self.output)
        self.assertEqual(self.output.read_bytes(),b'owner archive')
    def test_restore_validator_rejection_does_not_publish_output(self):
        self.files['uploads/not-public.php']=b'<?php echo "no";'
        self.rejected(self.fixture())
    def test_member_limits_fail_before_output(self):
        capture=self.fixture()
        with self.assertRaises(assembler.InvalidCapture):
            assembler.assemble(capture,self.output,limits=assembler.Limits(members=2))
        self.assertFalse(self.output.exists())


if __name__=='__main__':unittest.main(verbosity=2)
