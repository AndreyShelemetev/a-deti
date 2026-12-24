#!/usr/bin/env python3
"""A relocated standalone site's export keeps original project/code provenance without host glue."""
import json,os,subprocess,tempfile
from pathlib import Path
ROOT=Path(__file__).resolve().parents[1]
checks=0
cases=[
 (True,0,None,{'live_project':511,'source_commit':'a'*40},511,'a'*40),
 (True,9,None,{'live_project':511,'source_commit':'a'*40},9,'a'*40),
 (True,0,{'project':6,'source_commit':'b'*40},{'live_project':511,'source_commit':'a'*40},6,'b'*40),
 (True,0,{'project':6,'source_commit':'bad'},{'live_project':511,'source_commit':'a'*40},6,'a'*40),
 (False,9,None,{'live_project':511,'source_commit':'a'*40},9,''),
 (True,0,None,{},None,None),
]
with tempfile.TemporaryDirectory(prefix='atour-provenance-') as name:
 fixture=Path(name);(fixture/'assets').mkdir()
 script=fixture/'probe.php';script.write_text('''<?php
define('ATOUR_ROOT',$argv[1]);
function sg_project_id():int{return (int)getenv('AT_TEST_PROJECT_ID');}
$_SERVER['HTTP_HOST']='example.test:9443';
require $argv[2].'/inc/admin/export.php';
try{echo json_encode(adm_full_export_source(ATOUR_ROOT),JSON_THROW_ON_ERROR);}
catch(RuntimeException $e){exit(23);}
''')
 for standalone,project,marker,provenance,expected_project,expected_commit in cases:
  (fixture/'SOURCE.json').write_text(json.dumps(provenance))
  release=fixture/'assets/gdesite-release.json';release.unlink(missing_ok=True)
  if marker is not None:release.write_text(json.dumps(marker))
  before=(fixture/'SOURCE.json').read_bytes()
  result=subprocess.run(['php',str(script),str(fixture),str(ROOT)],env={**os.environ,'AT_STANDALONE':'1' if standalone else '0','AT_TEST_PROJECT_ID':str(project)},capture_output=True,check=False)
  if expected_project is None:assert result.returncode==23
  else:
   assert result.returncode==0,result.stderr.decode()
   data=json.loads(result.stdout);assert data=={'project_id':expected_project,'source_host':'example.test','source_commit':expected_commit},data
  checks+=1;assert (fixture/'SOURCE.json').read_bytes()==before;checks+=1
print(f'OK: {checks} standalone export provenance checks')
