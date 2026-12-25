#!/usr/bin/env bash
# Encrypted snapshot end-to-end check using synthetic data and two disposable projects.
set -euo pipefail
ROOT=$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")/.." && pwd)
cd "$ROOT"
if ! command -v docker >/dev/null 2>&1 && [[ -x /Applications/Docker.app/Contents/Resources/bin/docker ]]; then
    export PATH="/Applications/Docker.app/Contents/Resources/bin:$PATH"
fi
for tool in docker age age-keygen python3 gzip curl; do
    command -v "$tool" >/dev/null 2>&1 || { echo "Required command not found: $tool" >&2; exit 1; }
done
umask 077
TEMP_DIR=$(mktemp -d "${TMPDIR:-/tmp}/a-deti-snapshot-roundtrip.XXXXXXXX")
TOKEN="$(date +%s)_$$_$(python3 -c 'import secrets; print(secrets.token_hex(6))')"
SOURCE_PROJECT="adetisnap_${TOKEN}_source"
RESTORE_PROJECT="adetisnap_${TOKEN}_restore"
export APP_IMAGE="a-deti:snapshot-ci-${TOKEN//_/-}"
export AT_ENV_FILE="$TEMP_DIR/source/.env"
export AT_RELEASE_FILE="$TEMP_DIR/source/.release.env"
export AT_SECRETS_DIR="$TEMP_DIR/source/secrets"
export AT_BACKUP_DIR="$TEMP_DIR/source/backups"
export COMPOSE_PROJECT_NAME="$SOURCE_PROJECT"
# Do not inherit settings for an unrelated running installation.
export APP_PORT=0 BUILD=snapshot-roundtrip MARIADB_DATABASE=atour MARIADB_USER=atour
export SITE_ADDRESS=http://localhost ACME_EMAIL=none@example.invalid
unset DOCKER_BIN
# shellcheck source=../ops/common.sh
source "$ROOT/ops/common.sh"

activate() {
    local role="$1"
    case "$role" in
        source) export COMPOSE_PROJECT_NAME="$SOURCE_PROJECT" ;;
        restore) export COMPOSE_PROJECT_NAME="$RESTORE_PROJECT" ;;
        *) echo 'Unknown disposable project.' >&2; return 1 ;;
    esac
    export AT_ENV_FILE="$TEMP_DIR/$role/.env"
    export AT_RELEASE_FILE="$TEMP_DIR/$role/.release.env"
    export AT_SECRETS_DIR="$TEMP_DIR/$role/secrets"
    export AT_BACKUP_DIR="$TEMP_DIR/$role/backups"
}
cleanup() {
    local status=$? role
    trap - EXIT INT TERM
    for role in source restore; do
        activate "$role"
        [[ -f "$AT_ENV_FILE" ]] || continue
        # These names were generated here, are not configurable, and are the only cleanup targets.
        if [[ ! "$COMPOSE_PROJECT_NAME" =~ ^adetisnap_[0-9]+_[0-9]+_[a-f0-9]{12}_(source|restore)$ ]]; then
            echo 'Refusing cleanup of an unexpected Compose project.' >&2
            continue
        fi
        if (( status != 0 )); then
            printf 'Synthetic snapshot test logs (%s):\n' "$role" >&2
            compose logs --tail=45 app db >&2 || true
        fi
        compose --project-name "$COMPOSE_PROJECT_NAME" down --volumes --remove-orphans >/dev/null 2>&1 || true
    done
    "$DOCKER_BIN" image rm "$APP_IMAGE" >/dev/null 2>&1 || true
    rm -rf -- "$TEMP_DIR"
    return "$status"
}
trap cleanup EXIT
trap 'exit 130' INT
trap 'exit 143' TERM

assert_eq() {
    [[ "$1" == "$2" ]] || { echo "Assertion failed: $3" >&2; exit 1; }
}
for role in source restore; do
    activate "$role"
    mkdir -p "$AT_SECRETS_DIR" "$AT_BACKUP_DIR"
    python3 - "$AT_SECRETS_DIR" <<'PY'
from pathlib import Path
import secrets, sys
for name in ['db_password', 'db_root_password']:
    target=Path(sys.argv[1])/name
    target.write_text(secrets.token_hex(32)+'\n')
    target.chmod(0o600)
PY
    cat > "$AT_ENV_FILE" <<EOF
COMPOSE_PROJECT_NAME=$COMPOSE_PROJECT_NAME
APP_IMAGE=$APP_IMAGE
BUILD=snapshot-roundtrip
APP_PORT=0
AT_SECRETS_DIR=$AT_SECRETS_DIR
MARIADB_DATABASE=atour
MARIADB_USER=atour
SITE_ADDRESS=http://localhost
ACME_EMAIL=none@example.invalid
EOF
done
console() { compose run --rm --no-deps -T app php bin/console.php "$@"; }
query() { compose run --rm --no-deps -T app php -r 'require_once "inc/standalone/bootstrap.php"; '"$1"; }
data_state() {
    query '$p=db(); echo json_encode([
        "tour_count"=>$p->query("SELECT COUNT(*) FROM tours")->fetchColumn(),
        "title"=>$p->query("SELECT title FROM tours ORDER BY id LIMIT 1")->fetchColumn(),
        "marker"=>$p->query("SELECT v FROM atour_settings WHERE k=\"snapshot.synthetic\"")->fetchColumn(),
        "request"=>$p->query("SELECT name,email,message FROM requests WHERE name=\"Snapshot fixture\"")->fetchAll(PDO::FETCH_ASSOC),
        "media"=>$p->query("SELECT id,mime,name,size,HEX(data) AS bytes FROM media WHERE name=\"snapshot-fixture.bin\"")->fetchAll(PDO::FETCH_ASSOC)
    ], JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);'
}
runtime_state() {
    compose run --rm --no-deps -T app php -r '
    $files=[]; foreach (["uploads","var/lead-files"] as $root) {
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root,FilesystemIterator::SKIP_DOTS)) as $f) {
            if ($f->isFile()) $files[$f->getPathname()]=hash_file("sha256",$f->getPathname());
        }
    } ksort($files); echo hash("sha256",json_encode($files,JSON_THROW_ON_ERROR));'
}

printf 'Building a cached application image for disposable snapshot tests\n'
activate source
compose build app
compose up -d --wait db
console init --seed
query '$p=db();
    $p->exec("UPDATE tours SET title=\"Snapshot owner title\" WHERE id=(SELECT id FROM (SELECT MIN(id) AS id FROM tours) AS first_tour)");
    $p->prepare("INSERT INTO atour_settings(k,v) VALUES (?,?)")->execute(["snapshot.synthetic","Preserve restored owner content"]);
    $p->prepare("INSERT INTO requests(kind,name,email,message) VALUES (?,?,?,?)")
      ->execute(["REQUEST","Snapshot fixture","snapshot@example.invalid","Synthetic request, not production data"]);
    $bytes="\x00\xff\x01\xc3\x28\x00snapshot\n";
    $p->prepare("INSERT INTO media(mime,name,size,data) VALUES (?,?,?,?)")
      ->execute(["application/octet-stream","snapshot-fixture.bin",strlen($bytes),$bytes]);'
EXPECTED_DATA=$(data_state)
TOUR_SLUG=$(query 'echo db()->query("SELECT slug FROM tours ORDER BY id LIMIT 1")->fetchColumn();')
MEDIA_ID=$(query 'echo db()->query("SELECT id FROM media WHERE name=\"snapshot-fixture.bin\"")->fetchColumn();')
bash "$ROOT/ops/backup.sh" "$TEMP_DIR/source.sql.gz"
gzip -dc "$TEMP_DIR/source.sql.gz" > "$TEMP_DIR/db.sql"
compose stop db

printf 'Creating a synthetic encrypted snapshot outside the repository\n'
age-keygen -o "$TEMP_DIR/age.key" > "$TEMP_DIR/age-keygen.stdout" 2> "$TEMP_DIR/age-keygen.stderr"
chmod 600 "$TEMP_DIR/age.key"
RECIPIENT=$(age-keygen -y "$TEMP_DIR/age.key")
python3 - "$TEMP_DIR" <<'PY'
import hashlib, io, json, stat, sys, tarfile
from pathlib import Path
root=Path(sys.argv[1]); sql=(root/'db.sql').read_bytes()
public=b'Synthetic public snapshot upload\n'
private=b'\x00\xffprivate synthetic attachment\x00\n'
media=b'\x00\xff\x01\xc3\x28\x00snapshot\n'
(root/'public.expected').write_bytes(public)
(root/'private.expected').write_bytes(private)
(root/'media.expected').write_bytes(media)
meta={'project_id':511, 'db':True, 'db_bytes':len(sql),
      'db_sha256':hashlib.sha256(sql).hexdigest(), 'private_lead_files':'complete',
      'fixture':'synthetic-only, generated by tests/snapshot-roundtrip.sh'}
members=[('files/',None),('files/uploads/',None),('files/var/lead-files/',None),
         ('db.sql',sql),('meta.json',json.dumps(meta).encode()),
         ('files/uploads/snapshot-fixture/proof.txt',public),
         ('files/var/lead-files/snapshot-fixture/private.bin',private)]
with tarfile.open(root/'synthetic.tar.gz','w:gz') as archive:
    for name,value in members:
        entry=tarfile.TarInfo(name); entry.mode=0o700 if value is None else 0o600
        if value is None: entry.type=tarfile.DIRTYPE; archive.addfile(entry)
        else: entry.size=len(value); archive.addfile(entry,io.BytesIO(value))
if stat.S_IMODE((root/'age.key').stat().st_mode)!=0o600:
    raise SystemExit('Identity permissions must be exactly 600')
PY
age --recipient "$RECIPIENT" --output "$TEMP_DIR/synthetic.tar.gz.age" "$TEMP_DIR/synthetic.tar.gz"
printf 'Inspecting ciphertext without Docker or an installation environment\n'
DOCKER_BIN="$TEMP_DIR/must-not-call-docker" AT_ENV_FILE="$TEMP_DIR/no-installation.env" \
    bash "$ROOT/ops/snapshot-restore.sh" "$TEMP_DIR/synthetic.tar.gz.age" --identity "$TEMP_DIR/age.key" --inspect > "$TEMP_DIR/inspect.log"
python3 - "$TEMP_DIR/inspect.log" <<'PY'
import json,sys
report,_=json.JSONDecoder().raw_decode(open(sys.argv[1]).read().lstrip())
assert report['project_id']==511 and report['uploads_files']==1
assert report['private_lead_files']==1 and report['private_lead_files_complete'] is True
PY

printf 'Restoring into a second, empty disposable project\n'
activate restore
bash "$ROOT/ops/snapshot-restore.sh" "$TEMP_DIR/synthetic.tar.gz.age" --identity "$TEMP_DIR/age.key"
assert_eq "$(data_state)" "$EXPECTED_DATA" 'Restored SQL must retain custom title, request and exact BLOB'
console status
compose exec -T app cat /var/www/html/var/lead-files/snapshot-fixture/private.bin > "$TEMP_DIR/private.actual"
cmp "$TEMP_DIR/private.expected" "$TEMP_DIR/private.actual"
BASELINE=$(compose exec -T app php -r '
$r="/var/www/html/uploads/"; $baseline=json_decode(file_get_contents("/usr/local/share/atour-upload-baseline.json"),true,512,JSON_THROW_ON_ERROR);
foreach($baseline as $path=>$hash) if(!is_file($r.$path)||hash_file("sha256",$r.$path)!==$hash) exit(1);
echo count($baseline);')
[[ "$BASELINE" -gt 0 ]] || { echo 'The image has no bundled uploads baseline to verify.' >&2; exit 1; }
BASE_URL="http://$(compose port app 80)"
http_status() { curl --silent --show-error --output "$TEMP_DIR/http-body" --write-out '%{http_code}' "$BASE_URL$1"; }
assert_eq "$(http_status /healthz.php)" 200 'Restored app must be healthy'
assert_eq "$(http_status /uploads/snapshot-fixture/proof.txt)" 200 'Snapshot upload must be publicly readable'
cmp "$TEMP_DIR/public.expected" "$TEMP_DIR/http-body"
assert_eq "$(http_status "/media.php?id=$MEDIA_ID")" 200 'Imported database BLOB must be readable under its original ID'
cmp "$TEMP_DIR/media.expected" "$TEMP_DIR/http-body"
assert_eq "$(http_status "/tour/$TOUR_SLUG/")" 200 'Restored custom tour must render'
grep -Fq 'Snapshot owner title' "$TEMP_DIR/http-body"
for path in /var/lead-files/snapshot-fixture/private.bin /inc/standalone/bootstrap.php /.secrets/db_password /backups/db.sql; do
    CODE=$(http_status "$path")
    [[ "$CODE" == 403 || "$CODE" == 404 ]] || { echo "Private fixture path was exposed: $path ($CODE)" >&2; exit 1; }
done
assert_eq "$(data_state)" "$EXPECTED_DATA" 'Public GET must not replace restored owner content with seed'

printf 'Refusing a second restore without changing existing SQL or runtime files\n'
bash "$ROOT/ops/backup.sh" "$TEMP_DIR/before-refusal.sql.gz"
BEFORE_RUNTIME=$(runtime_state)
if bash "$ROOT/ops/snapshot-restore.sh" "$TEMP_DIR/synthetic.tar.gz.age" --identity "$TEMP_DIR/age.key" > "$TEMP_DIR/refused.log" 2>&1; then
    echo 'Restore unexpectedly accepted a nonempty target database.' >&2
    exit 1
fi
grep -Fq 'В базе уже есть таблицы' "$TEMP_DIR/refused.log"
bash "$ROOT/ops/backup.sh" "$TEMP_DIR/after-refusal.sql.gz"
gzip -dc "$TEMP_DIR/before-refusal.sql.gz" > "$TEMP_DIR/before-refusal.sql"
gzip -dc "$TEMP_DIR/after-refusal.sql.gz" > "$TEMP_DIR/after-refusal.sql"
cmp "$TEMP_DIR/before-refusal.sql" "$TEMP_DIR/after-refusal.sql"
assert_eq "$(runtime_state)" "$BEFORE_RUNTIME" 'Refused restore must preserve every public/private runtime file'
assert_eq "$(data_state)" "$EXPECTED_DATA" 'Refused restore must preserve the restored owner data'
assert_eq "$(http_status /healthz.php)" 200 'Refusal must leave the existing application running'
printf 'PASS: encrypted inspect, separate-project SQL/BLOB/runtime restore, retained bundled media, private-file isolation and nonempty-DB refusal\n'
