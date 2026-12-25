#!/usr/bin/env python3
"""Synthetic injected HTTP responses only; no GitHub request or actual snapshot."""
import contextlib
from email.message import Message
import hashlib
import importlib.util
import io
import json
import os
from pathlib import Path
import stat
import sys
import tempfile
import unittest
from unittest import mock
import urllib.error
import urllib.parse
import urllib.request

sys.dont_write_bytecode=True
ROOT=Path(__file__).resolve().parents[1]
SPEC=importlib.util.spec_from_file_location('encrypted_release_downloader',ROOT/'ops/download-snapshot.py')
CLIENT=importlib.util.module_from_spec(SPEC);SPEC.loader.exec_module(CLIENT)
def sha(data):return hashlib.sha256(data).hexdigest()

class Response(io.BytesIO):
    def __init__(self,data,*,declared=None,fail_after=None):
        super().__init__(data);self.headers=Message();self.fail_after=fail_after
        if declared is not False:self.headers['Content-Length']=str(len(data) if declared is None else declared)
    def read(self,size=-1):
        if size<0 or size>CLIENT.CHUNK:raise AssertionError('Unbounded HTTP read')
        if self.fail_after is not None:
            if self.tell()>=self.fail_after:raise OSError('synthetic connection failure')
            size=min(size,self.fail_after-self.tell())
        return super().read(size)

class Transport:
    def __init__(self,index,parts):self.index=index;self.parts=parts;self.calls=[];self.mode='ok';self.once=False;self.callback=None;self.raw_index=None
    def __call__(self,url,timeout):
        CLIENT.check_url(url);self.calls.append(url);parsed=urllib.parse.urlsplit(url)
        if not url.startswith('https://github.com/'+CLIENT.REPOSITORY+'/releases/download/'+CLIENT.DEFAULT_RELEASE+'/'):
            raise AssertionError('Unexpected public repository or release URL')
        name=urllib.parse.unquote(parsed.path.rsplit('/',1)[1])
        if name==CLIENT.INDEX_NAME:
            return Response(self.raw_index if self.raw_index is not None else json.dumps(self.index).encode())
        if self.callback:self.callback()
        if name not in self.parts or self.mode=='missing':raise urllib.error.HTTPError(url,404,'missing',{},io.BytesIO())
        data=self.parts[name]
        if self.mode=='corrupt':return Response(b'Z'*len(data))
        if self.mode=='trailing':return Response(data+b'!',declared=len(data))
        if self.mode=='short':return Response(data[:-1],declared=len(data))
        if self.mode=='retry' and not self.once:
            self.once=True;return Response(data,fail_after=7)
        return Response(data,declared=False if self.mode=='chunked' else None)

class SnapshotDownloadTests(unittest.TestCase):
    def setUp(self):
        self.temp=tempfile.TemporaryDirectory(prefix='synthetic-encrypted-release-');self.directory=Path(self.temp.name).resolve();self.output=self.directory/'snapshot.tar.gz.age'
        self.parts={'site.part000':b'age-encryption.org/v1\n'+bytes(range(256))*100,'site.part001':b'opaque ciphertext\0\xff'*35,'site.part002':b'opaque final bytes'}
        whole=b''.join(self.parts.values());self.expected=whole
        self.index={'version':1,'file_name':'site.tar.gz.age','bytes':len(whole),'sha256':sha(whole),
                    'parts':[{'name':name,'bytes':len(data),'sha256':sha(data)} for name,data in self.parts.items()]}
        self.transport=Transport(self.index,self.parts);self.stdout=io.StringIO()
    def tearDown(self):self.temp.cleanup()
    def download(self,**kwargs):
        with contextlib.redirect_stdout(self.stdout):
            return CLIENT.download_snapshot(CLIENT.DEFAULT_RELEASE,kwargs.pop('output',self.output),_transport=self.transport,**kwargs)
    def absent(self):self.assertFalse(self.output.exists());self.assertEqual(list(self.directory.glob('.snapshot-download-*')),[])
    def test_exact_ciphertext_order_hash_and_private_atomic_output(self):
        observed=[]
        def private():
            for path in self.directory.glob('.snapshot-download-*'):
                observed.append(stat.S_IMODE(path.stat().st_mode));self.assertEqual(stat.S_IMODE((path/'encrypted.partial').stat().st_mode),0o600)
        self.transport.callback=private;result=self.download()
        self.assertEqual(self.output.read_bytes(),self.expected);self.assertEqual(result['sha256'],sha(self.expected));self.assertEqual(result['bytes'],len(self.expected))
        self.assertEqual(stat.S_IMODE(self.output.stat().st_mode),0o600);self.assertTrue(observed);self.assertEqual(set(observed),{0o700})
        self.assertEqual(list(self.directory.iterdir()),[self.output])
    def test_local_index_skips_index_http_and_preserves_fixed_repository(self):
        local=self.directory/'index.json';local.write_text(json.dumps(self.index));self.download(index=local)
        self.assertEqual(len(self.transport.calls),len(self.parts));self.assertFalse(any(CLIENT.INDEX_NAME in url for url in self.transport.calls))
    def test_duplicate_traversal_absolute_and_reserved_names_are_refused(self):
        for name in ['../bad','/absolute','bad\\name','.hidden','https://bad.invalid','snapshot-parts.json','site.tar.gz.age','site.part000']:
            with self.subTest(name=name):
                original=self.index['parts'][1]['name'];self.index['parts'][1]['name']=name
                with self.assertRaises(CLIENT.DownloadError):self.download()
                self.index['parts'][1]['name']=original;self.absent()
    def test_invalid_version_counts_sizes_hashes_or_total_are_refused(self):
        changes=[('version',True),('version',2),('bytes',len(self.expected)+1),('sha256','not-a-hash'),('parts',[]),('parts',self.index['parts']*22)]
        for key,value in changes:
            with self.subTest(key=key):
                old=self.index[key];self.index[key]=value
                with self.assertRaises(CLIENT.DownloadError):self.download()
                self.index[key]=old;self.absent()
        with mock.patch.object(CLIENT,'MAX_PART',10):
            with self.assertRaises(CLIENT.DownloadError):self.download()
        self.absent()
    def test_duplicate_json_fields_and_oversized_index_are_refused(self):
        for data in [b'{"version":1,"version":1}',b' '* (CLIENT.MAX_INDEX+1),b'not-json']:
            with self.subTest(size=len(data)):
                self.transport.raw_index=data
                with self.assertRaises(CLIENT.DownloadError):self.download()
                self.absent()
    def test_missing_part_is_not_retried_or_published(self):
        self.transport.mode='missing'
        with self.assertRaises(CLIENT.DownloadError):self.download()
        self.assertEqual(len(self.transport.calls),2);self.absent()
    def test_tampered_part_or_trailing_bytes_are_never_published(self):
        for mode in ['corrupt','trailing']:
            with self.subTest(mode=mode):
                self.transport.mode=mode
                with self.assertRaises(CLIENT.DownloadError):self.download()
                self.absent()
    def test_wrong_combined_sha_fails_after_valid_individual_parts(self):
        self.index['sha256']='f'*64
        with self.assertRaises(CLIENT.DownloadError):self.download()
        self.absent()
    def test_short_transfer_retries_once_then_cleans_up(self):
        self.transport.mode='short'
        with self.assertRaises(CLIENT.DownloadError):self.download()
        self.assertEqual(len(self.transport.calls),3);self.absent()
    def test_interrupted_part_retries_at_its_start_without_duplicating_ciphertext(self):
        self.transport.mode='retry';result=self.download()
        self.assertEqual(self.output.read_bytes(),self.expected);self.assertEqual(result['sha256'],sha(self.expected))
        self.assertEqual(self.transport.calls[1],self.transport.calls[2])
    def test_missing_content_length_still_requires_exact_size_and_hash(self):
        self.transport.mode='chunked';self.download();self.assertEqual(self.output.read_bytes(),self.expected)
    def test_existing_or_concurrently_created_output_is_never_replaced(self):
        self.output.write_bytes(b'owner file')
        with self.assertRaises(CLIENT.DownloadError):self.download()
        self.assertEqual(self.output.read_bytes(),b'owner file');self.assertEqual(self.transport.calls,[])
        self.output.unlink();self.transport.callback=lambda:self.output.write_bytes(b'concurrent owner')
        with self.assertRaises(FileExistsError):self.download()
        self.assertEqual(self.output.read_bytes(),b'concurrent owner');self.assertEqual(list(self.directory.glob('.snapshot-download-*')),[])
    def test_output_inside_git_tree_symlink_or_unencrypted_suffix_is_refused(self):
        checkout=self.directory/'checkout';checkout.mkdir();(checkout/'.git').write_text('gitdir: synthetic')
        for output in [checkout/'snapshot.tar.gz.age',self.directory/'snapshot.tar.gz']:
            with self.subTest(output=output.name):
                with self.assertRaises(CLIENT.DownloadError):self.download(output=output)
        link=self.directory/'link.tar.gz.age';link.symlink_to(self.directory/'absent')
        with self.assertRaises(CLIENT.DownloadError):self.download(output=link)
        self.assertTrue(link.is_symlink());self.assertEqual(self.transport.calls,[])
    def test_only_allowed_https_redirect_hosts_without_credentials_or_ports(self):
        for url in ['http://github.com/x','https://github.com.evil.invalid/x','https://objects.githubusercontent.com/x','https://evil.invalid/x','https://u:p@github.com/x','https://github.com:444/x','https://github.com/x#fragment']:
            with self.subTest(url=url):
                with self.assertRaises(CLIENT.DownloadError):CLIENT.check_url(url)
        handler=CLIENT.AssetRedirect();request=urllib.request.Request(CLIENT.asset_url(CLIENT.DEFAULT_RELEASE,'site.part000'))
        redirected=handler.redirect_request(request,None,302,'found',{},'https://release-assets.githubusercontent.com/asset?sig=synthetic')
        self.assertEqual(redirected.host,'release-assets.githubusercontent.com')
        with self.assertRaises(CLIENT.DownloadError):handler.redirect_request(request,None,302,'found',{},'https://evil.invalid/asset')
        request._snapshot_redirects=5
        with self.assertRaises(CLIENT.DownloadError):handler.redirect_request(request,None,302,'found',{},'https://github.com/asset')
    def test_invalid_release_tag_is_refused_before_transport(self):
        for tag in ['../bad','a/b','https://evil.invalid','bad\nname']:
            with self.subTest(tag=tag):
                with self.assertRaises(CLIENT.DownloadError):CLIENT.download_snapshot(tag,self.output,_transport=self.transport)
        self.assertEqual(self.transport.calls,[])

if __name__=='__main__':unittest.main(verbosity=2)
