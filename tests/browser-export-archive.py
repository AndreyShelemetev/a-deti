#!/usr/bin/env python3
"""Independent Python tar/gzip reader checks the actual PHP streaming writer.

Every source byte is synthetic and temporary. No database, site, network, key,
Docker daemon, SQL shell or production source tree is accessed by this test.
"""
from __future__ import annotations

import gzip
import hashlib
import json
import os
from pathlib import Path
import subprocess
import tarfile
import tempfile

ROOT = Path(__file__).resolve().parents[1]
SOURCE = ROOT / 'inc/admin/export-archive.php'
PHP = os.environ.get('PHP_BIN', 'php')
CHECKS = 0
DRIVER = r'''
require $argv[1];
$mode=$argv[2];$root=$argv[3];
if($mode==='inventory') {echo json_encode(at_site_export_inventory($root),JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);exit;}
$compressionLevel=isset($argv[4])?(int)$argv[4]:1;
if($mode==='invalid-compression') {
    try {new AtSiteExportArchive(static function(string $bytes):void{},$compressionLevel);echo json_encode(['rejected'=>false]);}
    catch(Throwable $error) {echo json_encode(['rejected'=>true]);}
    exit;
}
$changed=false;
$out=static function(string $bytes)use($mode,$root,&$changed):void{
    echo $bytes;
    if($mode==='mutate'&&!$changed){$changed=true;file_put_contents($root.'/source.bin','changed-during-stream');}
    if($mode==='output-error') throw new RuntimeException('fixture output failed');
};
$writer=new AtSiteExportArchive($out,$compressionLevel);
try {
    if($mode==='jailed') {
        $inventory=at_site_export_inventory($root);
        foreach($inventory['directories'] as $directory) $writer->addDirectory('files/'.$directory);
        foreach($inventory['files'] as $relative=>$file) $writer->addFile('files/'.$relative,$file['path'],$file['bytes'],$file['sha256']);
        $writer->finish();exit;
    }
    if($mode==='valid') {
        $writer->addDirectory('files');$writer->addDirectory('files/var');$writer->addDirectory('files/var/lead-files');
        $writer->addDirectory('files/папка');$writer->addDirectory('files/empty');
        $writer->addString('files/plain.txt',"Программа дня\n");$writer->addString('files/empty.txt','');
        $writer->addString('files/папка/файл №1.txt',"Unicode и знаки = \$ ;\n");
        $writer->addString('files/'.str_repeat('p',70).'/'.str_repeat('q',70).'/'.str_repeat('n',95),"USTAR prefix\n");
        $writer->addString('files/'.str_repeat('long',50).'.txt',"Long basename PAX\n");
        $result=$writer->addFile('files/binary.bin',$root.'/source.bin',filesize($root.'/source.bin'),hash_file('sha256',$root.'/source.bin'));
        $sql="CREATE TABLE fixture(id INT);\n";
        $writer->addString('db.sql',$sql);
        $writer->addString('meta.json',json_encode(['project_id'=>511,'db'=>true,'db_bytes'=>strlen($sql),'db_sha256'=>hash('sha256',$sql),'private_lead_files'=>'complete'],JSON_THROW_ON_ERROR));
        $writer->finish();fwrite(STDERR,json_encode(['ok'=>true,'file'=>$result,'peak'=>memory_get_peak_usage(true)]));exit;
    }
    if($mode==='large') {
        $writer->addFile('files/large.bin',$root.'/large.bin',filesize($root.'/large.bin'),hash_file('sha256',$root.'/large.bin'));
        $writer->finish();fwrite(STDERR,json_encode(['ok'=>true,'peak'=>memory_get_peak_usage(true)]));exit;
    }
    if(str_starts_with($mode,'path:')) {$writer->addString(substr($mode,5),'must not appear');}
    elseif($mode==='duplicate') {$writer->addString('files/a.txt','first');$writer->addString('files/a.txt','second');}
    elseif($mode==='file-parent') {$writer->addString('files/parent','first');$writer->addString('files/parent/a.txt','second');}
    elseif($mode==='file-child') {$writer->addString('files/parent/a.txt','first');$writer->addString('files/parent','second');}
    elseif($mode==='wrong-size') {$writer->addFile('files/source.bin',$root.'/source.bin',filesize($root.'/source.bin')+1);}
    elseif($mode==='wrong-hash') {$writer->addFile('files/source.bin',$root.'/source.bin',filesize($root.'/source.bin'),str_repeat('0',64));}
    elseif($mode==='link') {$writer->addFile('files/link.bin',$root.'/link.bin',filesize($root.'/source.bin'));}
    elseif($mode==='parent-link') {$writer->addFile('files/link.bin',$root.'/linked/source.bin',filesize($root.'/source.bin'));}
    elseif($mode==='special') {$writer->addFile('files/pipe',$root.'/pipe',0);}
    elseif($mode==='source-traversal') {$writer->addFile('files/source.bin',$root.'/sub/../source.bin',filesize($root.'/source.bin'));}
    elseif($mode==='mutate'||$mode==='output-error') {$writer->addFile('files/source.bin',$root.'/source.bin',filesize($root.'/source.bin'),hash_file('sha256',$root.'/source.bin'));}
    elseif($mode==='finished') {$writer->finish();$writer->addString('files/too-late.txt','late');}
    else throw new RuntimeException('unknown fixture');
    fwrite(STDERR,json_encode(['ok'=>false,'reason'=>'invalid operation accepted']));exit(2);
} catch(Throwable $error) {
    $blocked=false;try{$writer->finish();}catch(Throwable $second){$blocked=true;}
    fwrite(STDERR,json_encode(['ok'=>true,'rejected'=>true,'finish_blocked'=>$blocked]));
}
'''


def check(value, why):
    global CHECKS
    if not value:
        raise AssertionError(why)
    CHECKS += 1


def run(mode: str, fixture: Path, output: Path | None = None, *, compression_level: int | None = None, jailed: bool = False):
    args = [PHP, '-d', 'auto_prepend_file=', '-d', 'memory_limit=24M']
    if jailed:
        args += ['-d', 'open_basedir=' + os.pathsep.join((str(fixture), str(SOURCE.parent))), '-d', 'display_errors=stderr', '-d', 'error_reporting=-1', '-d', 'log_errors=0']
    args += ['-r', DRIVER, str(SOURCE), mode, str(fixture)]
    if compression_level is not None:
        args.append(str(compression_level))
    if output is None:
        return subprocess.run(args, check=False, capture_output=True)
    with output.open('xb') as archive:
        return subprocess.run(args, check=False, stdout=archive, stderr=subprocess.PIPE)


def main():
    previous_umask = os.umask(0o077)
    try:
        with tempfile.TemporaryDirectory(prefix='atour-export-archive-fixture-') as name:
            fixture = Path(name).resolve()
            binary = bytes(range(256)) * 8192
            (fixture / 'source.bin').write_bytes(binary)
            (fixture / 'sub').mkdir()
            (fixture / 'link.bin').symlink_to(fixture / 'source.bin')
            (fixture / 'linked').symlink_to(fixture, target_is_directory=True)
            if hasattr(os, 'mkfifo'):
                os.mkfifo(fixture / 'pipe')
            output = fixture / 'valid.tar.gz'
            result = run('valid', fixture, output)
            check(result.returncode == 0, 'Valid export completes: ' + result.stderr.decode(errors='replace'))
            report = json.loads(result.stderr)
            check(report['file'] == {'bytes': len(binary), 'sha256': hashlib.sha256(binary).hexdigest()}, 'Returned file bytes/hash describe the exact stream')
            with gzip.open(output, 'rb') as stream:
                while stream.read(1024 * 1024):
                    pass  # Force verification of the full gzip CRC/trailer, not just tar's end blocks.
            check(True, 'gzip stream has its complete CRC and size trailer')
            expected = {
                'files/plain.txt': 'Программа дня\n'.encode(), 'files/empty.txt': b'',
                'files/папка/файл №1.txt': 'Unicode и знаки = $ ;\n'.encode(),
                'files/' + 'p'*70 + '/' + 'q'*70 + '/' + 'n'*95: b'USTAR prefix\n',
                'files/' + 'long'*50 + '.txt': b'Long basename PAX\n',
                'files/binary.bin': binary, 'db.sql': b'CREATE TABLE fixture(id INT);\n',
            }
            with tarfile.open(output, 'r:gz') as archive:
                members = {member.name: member for member in archive}
                check(all(member.isdir() or member.isreg() for member in members.values()), 'No links or special archive members are created')
                for path, data in expected.items():
                    member = members[path]
                    source = archive.extractfile(member)
                    check(source is not None and source.read() == data and member.size == len(data), 'Independent tar reader recovers exact bytes: ' + path)
                check(members['files/empty'].isdir() and members['files/var/lead-files'].isdir(), 'Empty and private directories are explicit')
                check(members['files/папка/файл №1.txt'].pax_headers.get('path') == 'files/папка/файл №1.txt', 'Unicode names use standard PAX UTF-8 path')
                long_path = 'files/' + 'long'*50 + '.txt'
                check(members[long_path].pax_headers.get('path') == long_path, 'Long basenames use standard PAX without truncation')
                ustar_path = 'files/' + 'p'*70 + '/' + 'q'*70 + '/' + 'n'*95
                check('path' not in members[ustar_path].pax_headers, 'A fitting USTAR prefix/name does not need PAX')
                metadata = json.load(archive.extractfile('meta.json'))
                check(metadata['db_sha256'] == hashlib.sha256(expected['db.sql']).hexdigest(), 'The tar can carry a compatible SQL completion manifest')
            stored_output = fixture / 'stored.tar.gz'
            stored_result = run('valid', fixture, stored_output, compression_level=0)
            check(stored_result.returncode == 0 and json.loads(stored_result.stderr)['ok'], 'Level 0 finishes a valid gzip/tar stream')
            check(stored_output.stat().st_size > len(binary), 'Level 0 stores source data without compression work')
            check(gzip.decompress(stored_output.read_bytes()).endswith(b'\0' * 1024), 'Level 0 has a verified gzip trailer and tar end blocks')
            with tarfile.open(stored_output, 'r:gz') as archive:
                check(all(archive.extractfile(path).read() == data for path, data in expected.items()), 'Level 0 preserves all binary, Unicode, long-name and SQL bytes')
            for level in (-1, 2):
                result = run('invalid-compression', fixture, compression_level=level)
                check(result.returncode == 0 and json.loads(result.stdout)['rejected'] and result.stderr == b'', 'Unsupported compression level is rejected cleanly: ' + str(level))

            # Production PHP-FPM allows the site and helper, not their /var or /Users ancestors.
            # No warning may corrupt the authenticated download or fill the FPM error log.
            jail = fixture / 'jail'; jail.mkdir()
            jail_expected = {'uploads/nested/photo.bin': binary, 'db.php': b'fixture config', 'var/lead-files/request.bin': b'fixture attachment'}
            for relative, data in jail_expected.items():
                target = jail / relative; target.parent.mkdir(parents=True, exist_ok=True); target.write_bytes(data)
            jailed_output = fixture / 'jailed.tar.gz'
            result = run('jailed', jail, jailed_output, jailed=True)
            check(result.returncode == 0, 'Actual PHP open_basedir permits a complete nested source capture')
            check(result.stderr == b'', 'Actual PHP open_basedir capture emits no warnings to stderr')
            check(gzip.decompress(jailed_output.read_bytes()).endswith(b'\0' * 1024), 'Jailed stream has a complete verified gzip trailer')
            with tarfile.open(jailed_output, 'r:gz') as archive:
                check(all(archive.extractfile('files/' + path).read() == data for path, data in jail_expected.items()), 'Independent parser recovers every jailed source byte')
            large = fixture / 'large.bin'
            with large.open('wb') as stream:
                for _ in range(48):
                    stream.write(binary[:1024*1024])
            large_output = fixture / 'large.tar.gz'
            result = run('large', fixture, large_output)
            check(result.returncode == 0, 'A 48 MiB file is streamed under the PHP 24 MiB memory limit')
            large_report = json.loads(result.stderr)
            check(large_report['peak'] < 16 * 1024**2, 'The PHP writer does not buffer a whole source file')
            with tarfile.open(large_output, 'r:gz') as archive:
                member = archive.getmember('files/large.bin')
                digest = hashlib.sha256()
                with archive.extractfile(member) as stream:
                    while chunk := stream.read(1024*1024): digest.update(chunk)
                with large.open('rb') as stream:
                    expected_digest = hashlib.file_digest(stream, 'sha256').hexdigest() if hasattr(hashlib, 'file_digest') else hashlib.sha256(stream.read()).hexdigest()
                check(member.size == large.stat().st_size and digest.hexdigest() == expected_digest, 'Large-file stream size and hash survive independent parsing')
            invalid_paths = ['/absolute', '../escape', 'files/../escape', 'files//double', 'files/./dot', 'files/a\\b', 'C:/drive', 'files/new\nline', 'files/carriage\rreturn']
            modes = ['path:' + value for value in invalid_paths] + ['duplicate','file-parent','file-child','wrong-size','wrong-hash','link','parent-link','source-traversal','mutate','output-error']
            if hasattr(os, 'mkfifo'): modes += ['special']
            for i, mode in enumerate(modes):
                (fixture / 'source.bin').write_bytes(binary)
                broken = fixture / ('broken-' + str(i) + '.tar.gz')
                result = run(mode, fixture, broken)
                report = json.loads(result.stderr)
                check(result.returncode == 0 and report.get('rejected') and report.get('finish_blocked'), 'Unsafe or changing operation prevents completion: ' + mode)
                try:
                    gzip.decompress(broken.read_bytes())
                except (EOFError, OSError):
                    incomplete = True
                else:
                    incomplete = broken.stat().st_size == 0
                check(incomplete, 'Rejected operations cannot produce a complete gzip archive: ' + mode)
            result = run('finished', fixture)
            check(result.returncode == 0 and json.loads(result.stderr).get('rejected'), 'No entry can be appended after finish')

            # Capture all own-site roots, even cache/log/tmp names that may contain durable owner files.
            site = fixture / 'site'; site.mkdir()
            for relative, data in {'index.php': b'<?php fixture;', 'db.php': b'private placeholder', 'config.php': b'ownsite config', '.env': b'fixture-only', 'sg_api.php': b'ownsite token placeholder', '.sg-owner': b'ownsite marker', 'uploads/photo.jpg': b'photo', 'var/lead-files/attachment.bin': b'private attachment', 'var/sessions/ignored': b'temporary', 'var/cache/ignored': b'cache', 'var/unknown-state/ignored': b'not part of this configured export', 'logs/owner-notes.txt': b'durable owner notes', 'cache/owner-map.jpg': b'durable map', 'tmp/owner-brochure.pdf': b'durable brochure', 'sessions/owner-note.txt': b'durable note'}.items():
                target = site / relative; target.parent.mkdir(parents=True, exist_ok=True); target.write_bytes(data)
            (site / '.git').symlink_to(fixture, target_is_directory=True)
            inventory_result = run('inventory', site)
            check(inventory_result.returncode == 0, 'Inventory succeeds with an excluded .git symlink')
            inventory = json.loads(inventory_result.stdout)
            files = inventory['files']
            for relative in ['index.php','db.php','config.php','.env','sg_api.php','.sg-owner','uploads/photo.jpg','var/lead-files/attachment.bin','logs/owner-notes.txt','cache/owner-map.jpg','tmp/owner-brochure.pdf','sessions/owner-note.txt']:
                data = (site / relative).read_bytes()
                check(files[relative]['bytes'] == len(data) and files[relative]['sha256'] == hashlib.sha256(data).hexdigest(), 'Inventory preserves and hashes its own site file: ' + relative)
            check(not any(p.startswith(('var/sessions/','var/cache/','var/unknown-state/','.git/')) for p in files), 'Only Git and non-lead var state are excluded; similarly named root directories stay captured')
            check(inventory['private_lead_files'] == {'complete': True, 'exists': True, 'count': 1}, 'Inventory explicitly confirms private attachments')
            check('var/lead-files' in inventory['directories'] and inventory['skipped']['links'] == 1, 'Private directories and skipped links are reported')
            (site / 'uploads/photo.jpg').write_bytes(b'owner changed photo')
            later = json.loads(run('inventory', site).stdout)
            check(later['files']['uploads/photo.jpg']['sha256'] != files['uploads/photo.jpg']['sha256'], 'A later inventory exposes changed owner bytes')
            (site / 'uploads/link.jpg').symlink_to(fixture / 'source.bin')
            check(run('inventory', site).returncode != 0, 'Unknown source links abort inventory')
            (site / 'uploads/link.jpg').unlink()
            if hasattr(os, 'mkfifo'):
                os.mkfifo(site / 'uploads/pipe')
                check(run('inventory', site).returncode != 0, 'Special source files abort inventory'); (site / 'uploads/pipe').unlink()
            empty = fixture / 'empty-site'; empty.mkdir()
            zero = json.loads(run('inventory', empty).stdout)
            check(zero['files'] == [] and zero['private_lead_files'] == {'complete': True, 'exists': False, 'count': 0} and 'var/lead-files' in zero['directories'], 'A verified zero-attachment case still emits a private directory')
        print(f'OK: {CHECKS} independent PHP tar/gzip and source-inventory checks')
    finally:
        os.umask(previous_umask)


if __name__ == '__main__':
    main()
