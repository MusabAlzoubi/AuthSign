#!/usr/bin/env bash
# Run every test suite on PHP 7.4 and PHP 8.4 (official yiisoftware/yii2-php images),
# against a throwaway MySQL 8 and Redis 7. Nothing is published on the host network;
# the database password is random per run and never printed. Containers and the
# network are removed at the end, also on failure.
#
#   Web_Code/AuthSign/tests/run-docker.sh            # both PHP versions
#   PHP_VERSIONS="8.4" Web_Code/AuthSign/tests/run-docker.sh
#
# Prerequisite: composer install in Web_Code/AuthSign/ (vendor is mounted, not rebuilt).
set -euo pipefail

SERVER_DIR="$(cd "$(dirname "$0")/.." && pwd)"
REPO_DIR="$(cd "$SERVER_DIR/../.." && pwd)"
RUN_ID="authsign-test-$$"
NET="$RUN_ID-net"
DB_PASSWORD="$(head -c 24 /dev/urandom | od -An -tx1 | tr -d ' \n')"
PHP_VERSIONS="${PHP_VERSIONS:-7.4 8.4}"

cleanup() {
  docker rm -f "$RUN_ID-mysql" "$RUN_ID-redis" >/dev/null 2>&1 || true
  docker network rm "$NET" >/dev/null 2>&1 || true
}
trap cleanup EXIT

docker network create "$NET" >/dev/null
docker run -d --name "$RUN_ID-mysql" --network "$NET" \
  -e MYSQL_RANDOM_ROOT_PASSWORD=yes -e MYSQL_DATABASE=authsign_test \
  -e MYSQL_USER=authsign -e MYSQL_PASSWORD="$DB_PASSWORD" mysql:8.0 >/dev/null
docker run -d --name "$RUN_ID-redis" --network "$NET" redis:7-alpine >/dev/null

echo "waiting for MySQL…"
for _ in $(seq 1 90); do
  if docker exec "$RUN_ID-mysql" mysql -uauthsign -p"$DB_PASSWORD" -e 'SELECT 1' authsign_test >/dev/null 2>&1; then break; fi
  sleep 1
done

# ./init writes the (git-ignored) dev entry scripts and *-local.php configs.
if [ ! -f "$SERVER_DIR/yii" ]; then (cd "$SERVER_DIR" && php init --env=Development --overwrite=All >/dev/null); fi

status=0
for v in $PHP_VERSIONS; do
  echo
  echo "================ PHP $v ================"
  docker run --rm --network "$NET" --user "$(id -u):$(id -g)" --entrypoint bash \
    -v "$REPO_DIR:/app" -w /app \
    -e XDEBUG_MODE=off -e HOME=/tmp \
    -e AUTH_TEST_DB_DSN="mysql:host=$RUN_ID-mysql;port=3306;dbname=authsign_test" \
    -e AUTH_TEST_DB_USER=authsign -e AUTH_TEST_DB_PASSWORD="$DB_PASSWORD" \
    -e AUTH_TEST_REDIS_HOST="$RUN_ID-redis" -e AUTH_TEST_REDIS_PORT=6379 \
    "yiisoftware/yii2-php:$v-apache" -c '
      set -eo pipefail
      php -v | head -1
      php -r "require \"Web_Code/AuthSign/vendor/autoload.php\"; echo \"Yii \", (new ReflectionClass(\"yii\\BaseYii\"))->getMethod(\"getVersion\")->invoke(null), PHP_EOL;"
      rc=0
      echo "--- core (php tests/run.php)"
      php tests/run.php >/tmp/core.out 2>&1 || rc=1
      grep -v "^  ok " /tmp/core.out
      echo "--- server (phpunit: common, console, api, backend, contract)"
      cd Web_Code/AuthSign
      vendor/bin/phpunit --log-junit /tmp/junit.xml >/tmp/phpunit.out 2>&1 || rc=1
      grep -E "^(Tests: |OK \()" /tmp/phpunit.out || tail -20 /tmp/phpunit.out
      if grep -qE "^[0-9]+\) " /tmp/phpunit.out; then
        echo "--- failing tests"
        grep -E "^[0-9]+\) " /tmp/phpunit.out
        echo "--- details"
        sed -n "/^There w/,\$p" /tmp/phpunit.out | grep -v "^\[" | head -300
      fi
      exit $rc
    ' || status=1
done
exit $status
