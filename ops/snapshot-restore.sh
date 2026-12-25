#!/usr/bin/env bash
# Import a locally supplied encrypted SiteBackups snapshot, never a remote URL.
set -euo pipefail
source "$(dirname "$0")/common.sh"
umask 077
usage() {
  cat <<'HELP'
Использование:
  bash ops/snapshot-restore.sh /private/current.tar.gz.age --identity /private/age.key --inspect
  bash ops/snapshot-restore.sh /private/current.tar.gz.age --identity /private/age.key
Параметры:
  --inspect                      Проверить архив без Docker и изменений установки
  --expect-project ID            Ожидаемый project_id (по умолчанию 511)
  --allow-missing-private-files  Явно разрешить частичную копию без подтверждения вложений
Ключ должен находиться вне репозитория. Нужны age, Python 3 и подготовленный .env.
Полное восстановление разрешено только в пустую БД и новые/совпадающие runtime volumes.
HELP
}
snapshot=''
identity=''
inspect=0
allow_incomplete=0
expected_project=511
while [[ $# -gt 0 ]]; do
  case "$1" in
    --identity) identity="${2:?Укажите путь к identity age}"; shift 2 ;;
    --inspect) inspect=1; shift ;;
    --expect-project) expected_project="${2:?Укажите project_id}"; shift 2 ;;
    --allow-missing-private-files) allow_incomplete=1; shift ;;
    --help|-h) usage; exit 0 ;;
    --*) usage >&2; exit 1 ;;
    *) if [[ -n "$snapshot" ]]; then usage >&2; exit 1; fi; snapshot="$1"; shift ;;
  esac
done
[[ -n "$snapshot" && -n "$identity" && "$expected_project" =~ ^[1-9][0-9]*$ ]] || { usage >&2; exit 1; }
[[ "$snapshot" == *.tar.gz.age ]] || { echo 'Нужен локальный файл .tar.gz.age.' >&2; exit 1; }
AGE_BIN="${AGE_BIN:-age}"
command -v "$AGE_BIN" >/dev/null || { echo 'Установите age из официального пакета (macOS: brew install age).' >&2; exit 1; }
command -v python3 >/dev/null || { echo 'Требуется Python 3.' >&2; exit 1; }
# Resolve paths before passing them to a CLI. Identity contents never enter shell variables.
identity="$(python3 - "$identity" "$PROJECT_DIR" <<'PY'
import os, pathlib, stat, sys
key=pathlib.Path(sys.argv[1]).resolve(strict=True); root=pathlib.Path(sys.argv[2]).resolve()
if key==root or root in key.parents or not key.is_file(): raise SystemExit('Ключ age должен быть обычным файлом вне репозитория.')
if stat.S_IMODE(key.stat().st_mode)&0o077: raise SystemExit('Ключ age доступен группе/другим пользователям; установите права 600.')
print(key)
PY
)"
snapshot="$(python3 - "$snapshot" <<'PY'
import pathlib, sys
p=pathlib.Path(sys.argv[1]).resolve(strict=True)
if not p.is_file(): raise SystemExit('Архив не найден.')
print(p)
PY
)"
staging="$(mktemp -d "${TMPDIR:-/tmp}/atour-snapshot.XXXXXXXX")"
chmod 700 "$staging"
locked=0
cleanup() {
  rm -rf -- "$staging"
  if [[ "$locked" == 1 ]]; then rmdir "$PROJECT_DIR/.deploy/snapshot-restore.lock" 2>/dev/null || true; fi
}
trap cleanup EXIT
trap 'exit 130' INT
trap 'exit 143' TERM
python3 - "$staging" "$PROJECT_DIR" <<'PY'
import pathlib, sys
stage=pathlib.Path(sys.argv[1]).resolve(); root=pathlib.Path(sys.argv[2]).resolve()
if stage==root or root in stage.parents: raise SystemExit('Временный каталог должен находиться вне репозитория и Docker build context.')
PY
"$AGE_BIN" --decrypt --identity "$identity" "$snapshot" | python3 "$PROJECT_DIR/ops/snapshot-validate.py" --capture "$staging/snapshot.tar.gz" --max-archive-bytes "${AT_SNAPSHOT_MAX_ARCHIVE_BYTES:-4294967296}"
validator=(--archive "$staging/snapshot.tar.gz" --project "$expected_project" --report "$staging/report.json"
  --max-archive-bytes "${AT_SNAPSHOT_MAX_ARCHIVE_BYTES:-4294967296}" --max-bytes "${AT_SNAPSHOT_MAX_BYTES:-21474836480}")
if [[ "$inspect" == 0 ]]; then validator+=(--extract "$staging/extracted"); fi
python3 "$PROJECT_DIR/ops/snapshot-validate.py" "${validator[@]}"
complete="$(python3 - "$staging/report.json" <<'PY'
import json,sys
print('yes' if json.load(open(sys.argv[1]))['private_lead_files_complete'] else 'no')
PY
)"
if [[ "$complete" != yes ]]; then
  echo 'ВНИМАНИЕ: приватные вложения не подтверждены. Это не полная копия сайта.' >&2
  if [[ "$inspect" == 0 && "$allow_incomplete" != 1 ]]; then
    echo 'Импорт отменён. Нужен полный экспорт с private_lead_files="complete" либо явный --allow-missing-private-files.' >&2
    exit 1
  fi
fi
if [[ "$inspect" == 1 ]]; then
  echo 'Проверка завершена. Docker и действующая установка не изменялись; расшифрованные временные файлы удаляются.'
  exit 0
fi
mkdir -p "$PROJECT_DIR/.deploy"
chmod 700 "$PROJECT_DIR/.deploy"
mkdir -m 700 "$PROJECT_DIR/.deploy/snapshot-restore.lock" 2>/dev/null || { echo 'Другое восстановление уже выполняется. Данные не изменены.' >&2; exit 1; }
locked=1
compose build --pull app
compose up -d --wait db
tables="$(compose exec -T db sh -ec '
  export MYSQL_PWD="$(cat /run/secrets/db_password)"
  exec mariadb --user="$MARIADB_USER" --batch --skip-column-names "$MARIADB_DATABASE" \
    -e "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE()"
')"
if [[ "$tables" != 0 ]]; then
  echo 'В базе уже есть таблицы. Импорт и копирование runtime отменены. Используйте новый проект Compose.' >&2
  exit 1
fi
compose stop app
# Bind only runtime data: SQL, metadata, ciphertext and the age identity never enter the web tree.
volume_args=(run --rm --no-deps -T --user 0:0 --volume "$staging/extracted/runtime:/run/atour-snapshot:ro" app php ops/snapshot-volumes.php)
compose "${volume_args[@]}" --check
compose "${volume_args[@]}" --restore
# Existing installation flow rechecks the empty database and explicitly skips seed import.
bash "$PROJECT_DIR/ops/install.sh" --import "$staging/extracted/bootstrap/db.sql"
if [[ "$complete" == yes ]]; then
  echo 'Восстановлены SQL и runtime-данные копии с подтверждёнными приватными вложениями. Seed не запускался.'
else
  echo 'Выполнено ЧАСТИЧНОЕ восстановление: SQL и доступные runtime-файлы. Полнота приватных вложений не подтверждена.'
fi
