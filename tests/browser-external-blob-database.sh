#!/usr/bin/env bash
# Disposable isolated DB; no host ports, source credentials or user volumes.
set -euo pipefail
image=${AT_TEST_IMAGE:-a-deti:local}
suffix="$(date +%s)-$$"
network="atour-blob-test-$suffix"
database="atour-blob-db-$suffix"
cleanup() {
  docker rm --force "$database" >/dev/null 2>&1 || true
  docker network rm "$network" >/dev/null 2>&1 || true
}
trap cleanup EXIT INT TERM
docker image inspect "$image" >/dev/null
docker network create --internal "$network" >/dev/null
docker run --detach --rm --name "$database" --network "$network" \
  --tmpfs /var/lib/mysql:rw,size=512m \
  -e MARIADB_ALLOW_EMPTY_ROOT_PASSWORD=1 mariadb:11.4 >/dev/null
ready=0
for attempt in $(seq 1 80); do
  if docker exec "$database" mariadb-admin --protocol=tcp -h127.0.0.1 ping --silent >/dev/null 2>&1; then ready=1; break; fi
  sleep 0.3
done
[[ "$ready" == 1 ]] || { echo 'Isolated SQL BLOB fixture did not become ready.' >&2; exit 1; }
docker run --rm --network "$network" --entrypoint php \
  -e "GDESITE_TEST_MYSQL_DSN=mysql:host=$database;charset=utf8mb4" \
  -e GDESITE_TEST_MYSQL_USER=root -e GDESITE_TEST_MYSQL_PASSWORD= \
  "$image" /var/www/html/tests/browser-external-blob-database.php
