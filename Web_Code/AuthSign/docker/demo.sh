#!/usr/bin/env bash
# AuthSign multi-node evaluation: bring the stack up, run a smoke test and the
# multi-node checks, then bring everything down again (volumes included).
#
#   ./demo.sh          # up → checks → down
#   KEEP=1 ./demo.sh   # leave the stack running afterwards (then: docker compose down -v)
#
# Uses only throwaway values from ./init-env.sh. Prints no secret.
set -uo pipefail
cd "$(dirname "$0")"
SERVER_DIR="$(cd .. && pwd)"
API=http://127.0.0.1:8080
ADMIN=http://127.0.0.1:8081
WORK="$(mktemp -d)"; chmod 700 "$WORK"
PASS=0; FAIL=0
ok()   { PASS=$((PASS+1)); printf '  \033[32mPASS\033[0m %s\n' "$1"; }
bad()  { FAIL=$((FAIL+1)); printf '  \033[31mFAIL\033[0m %s\n' "$1"; }
check(){ if [ "$2" = "$3" ]; then ok "$1"; else bad "$1 (expected '$3', got '$2')"; fi; }
dc()   { docker compose "$@"; }

finish() {
  echo
  echo "== result: $PASS passed, $FAIL failed"
  if [ "${KEEP:-0}" != "1" ]; then
    echo "== bringing the stack down"
    dc down -v --remove-orphans >/dev/null 2>&1
  fi
  rm -rf "$WORK"
  [ "$FAIL" -eq 0 ]
}
trap finish EXIT

./init-env.sh >/dev/null
( cd "$SERVER_DIR" && XDEBUG_MODE=off php init --env=Production --overwrite=All >/dev/null )

echo "== up (2 api nodes, 2 backend nodes, nginx LB, MySQL, Redis)"
dc up -d --build --quiet-pull >/dev/null 2>&1 || { dc up -d --build; exit 1; }
dc run --rm migrate >"$WORK/migrate.log" 2>&1 && ok "migrations applied (./yii migrate)" || { bad "migrations"; cat "$WORK/migrate.log"; exit 1; }
# Wait until every node answers by itself, then give nginx a clean slate (a node that
# was still starting would otherwise be marked failed for a few seconds).
for n in api1 api2 backend1 backend2; do
  for _ in $(seq 1 60); do dc exec -T "$n" curl -fs -o /dev/null http://127.0.0.1/.well-known/jwks.json 2>/dev/null && break
    dc exec -T "$n" curl -fs -o /dev/null http://127.0.0.1/login 2>/dev/null && break; sleep 1; done
done
dc restart lb >/dev/null 2>&1
for _ in $(seq 1 30); do curl -fs "$API/.well-known/jwks.json" >/dev/null 2>&1 && break; sleep 1; done

ADMIN_PASSWORD="$(head -c 18 /dev/urandom | od -An -tx1 | tr -d ' \n')"
dc exec -T -e ADMIN_PASSWORD="$ADMIN_PASSWORD" backend1 php /repo/Web_Code/AuthSign/yii admin/add demo-admin --interactive=0 >/dev/null \
  && ok "first admin created (./yii admin/add)" || bad "admin/add"

code() { curl -s -o /dev/null -w '%{http_code}' "$@"; }
node() { curl -s -o /dev/null -D - "$@" | tr -d '\r' | awk -F': ' 'tolower($1)=="x-authsign-node"{print $2}'; }

echo
echo "== smoke: issuer through the load balancer"
check "GET  /.well-known/jwks.json → 200" "$(code $API/.well-known/jwks.json)" 200
check "GET  /.well-known/oauth-authorization-server → 200" "$(code $API/.well-known/oauth-authorization-server)" 200
check "GET  /oauth/token (wrong method) → 404" "$(code $API/oauth/token)" 404
check "POST /oauth/token without credentials → 401" "$(code -X POST -d grant_type=client_credentials $API/oauth/token)" 401
check "GET  /oauth/revocations from outside → 403 at the LB" "$(code $API/oauth/revocations)" 403
check "GET  /oauth/revocations from the internal guard → 200" \
  "$(dc exec -T guard sh -c 'wget -q -O /dev/null -S http://172.30.0.10:8080/oauth/revocations 2>&1 | grep -c "200 OK"')" 1
check "dashboard paths are not routed on the issuer listener" "$(code $API/login)" 404
J1=$(curl -s $API/.well-known/jwks.json --resolve x:8080:127.0.0.1)
J2=$(dc exec -T api1 curl -s http://127.0.0.1/.well-known/jwks.json)
J3=$(dc exec -T api2 curl -s http://127.0.0.1/.well-known/jwks.json)
[ -n "$J2" ] && [ "$J2" = "$J3" ] && ok "api1 and api2 publish the same JWKS (same signing key)" || bad "JWKS differs between nodes"

echo
echo "== dashboard through the load balancer (sessions in Redis)"
JAR="$WORK/jar"
csrf() { grep -o 'name="_csrf-backend" value="[^"]*"' | head -1 | sed 's/.*value="//;s/"$//'; }
T=$(curl -s -c "$JAR" -b "$JAR" $ADMIN/login | csrf)
check "login → 303 /" "$(curl -s -o /dev/null -w '%{http_code} %{redirect_url}' -c "$JAR" -b "$JAR" \
  --data-urlencode "_csrf-backend=$T" --data-urlencode username=demo-admin --data-urlencode "password=$ADMIN_PASSWORD" $ADMIN/login)" "303 $ADMIN/"
NODES=""
for i in 1 2 3 4 5 6; do
  r=$(curl -s -o /dev/null -D - -c "$JAR" -b "$JAR" $ADMIN/ | tr -d '\r')
  st=$(echo "$r" | head -1 | awk '{print $2}'); n=$(echo "$r" | awk -F': ' 'tolower($1)=="x-authsign-node"{print $2}')
  [ "$st" = "200" ] || bad "dashboard request $i on $n → $st"
  NODES="$NODES $n"
done
[ "$(echo $NODES | tr ' ' '\n' | sort -u | wc -l)" -ge 2 ] && ok "one admin session valid on both backend nodes:$(echo $NODES | tr ' ' '\n' | sort -u | tr '\n' ' ')" || bad "only one backend node answered:$NODES"

T=$(curl -s -c "$JAR" -b "$JAR" $ADMIN/clients/new | csrf)
LOC=$(curl -s -o /dev/null -w '%{redirect_url}' -c "$JAR" -b "$JAR" --data-urlencode "_csrf-backend=$T" \
  -d id=demo-app -d name=Demo -d owner=eval -d 'scopes=hakeemi:read hakeemi:write' -d token_ttl=600 $ADMIN/clients)
case "$LOC" in */reveal/*) ok "client created → 303 to the one-time page";; *) bad "create client ($LOC)";; esac
SECRET=$(curl -s -c "$JAR" -b "$JAR" "$LOC" | grep -o '<pre class="v" dir="ltr">[^<]*' | sed 's/.*>//')
[ -n "$SECRET" ] && ok "one-time secret shown (served by any node)" || bad "secret not shown"
check "refreshing the one-time page shows nothing (303)" "$(code -c "$JAR" -b "$JAR" "$LOC")" 303

echo
echo "== tokens through both api nodes"
NODES=""
for i in 1 2 3 4; do
  r=$(curl -s -D "$WORK/h" -u "demo-app:$SECRET" -d grant_type=client_credentials $API/oauth/token)
  n=$(tr -d '\r' < "$WORK/h" | awk -F': ' 'tolower($1)=="x-authsign-node"{print $2}')
  echo "$r" | grep -q '"token_type":"Bearer"' || bad "token request $i on $n"
  NODES="$NODES $n"; TOKEN=$(echo "$r" | sed 's/.*"access_token":"\([^"]*\)".*/\1/')
done
[ "$(echo $NODES | tr ' ' '\n' | sort -u | wc -l)" -ge 2 ] && ok "tokens issued by both api nodes:$(echo $NODES | tr ' ' '\n' | sort -u | tr '\n' ' ')" || bad "only one api node:$NODES"
check "a token from one node introspects active on the cluster" \
  "$(curl -s -u "demo-app:$SECRET" --data-urlencode "token=$TOKEN" $API/oauth/introspect | grep -o '"active":true')" '"active":true'

echo
echo "== shared rate limit (failure-only per client id, AUTH_RL_CLIENT_FAIL=5) across both nodes"
CODES=""; NODES=""
for i in $(seq 1 8); do
  CODES="$CODES $(curl -s -o /dev/null -D "$WORK/h" -w '%{http_code}' -u "demo-app:wrong-$i" -d grant_type=client_credentials $API/oauth/token)"
  NODES="$NODES $(tr -d '\r' < "$WORK/h" | awk -F': ' 'tolower($1)=="x-authsign-node"{print $2}')"
done
check "8 wrong secrets over 2 nodes → 5×401 then 429s" "$(echo $CODES)" "401 401 401 401 401 429 429 429"
[ "$(echo $NODES | tr ' ' '\n' | sort -u | wc -l)" -ge 2 ] && ok "…and the attempts were spread over both nodes" || bad "attempts hit one node only"
check "the correct secret is still accepted" "$(code -u "demo-app:$SECRET" -d grant_type=client_credentials $API/oauth/token)" 200
check "the counters live in Redis" "$(dc exec -T redis sh -c 'redis-cli --no-auth-warning -a "$0" --scan --pattern "authsign:rl:*" | wc -l' "$(grep AUTH_REDIS_PASSWORD .env | cut -d= -f2)" | tr -d ' ' | awk '{print ($1>0)?"yes":"no"}')" yes

echo
echo "== Redis down"
dc stop redis >/dev/null 2>&1
check "token endpoint keeps issuing (counters degrade to per node)" "$(code -u "demo-app:$SECRET" -d grant_type=client_credentials $API/oauth/token)" 200
check "a wrong secret is still rejected (auth never depends on Redis)" "$(code -u "demo-app:nope" -d grant_type=client_credentials $API/oauth/token)" 401
CODES=""
for i in $(seq 1 14); do CODES="$CODES $(code -u "demo-app:down-$i" -d grant_type=client_credentials $API/oauth/token)"; done
N429=$(echo $CODES | tr ' ' '\n' | grep -c 429)
[ "$N429" -ge 1 ] && ok "failure limit still enforced per node while Redis is down ($N429 of 14 → 429)" || bad "no limit while Redis down: $CODES"
check "dashboard fails closed (session store unavailable → 500)" "$(code -c "$JAR" -b "$JAR" $ADMIN/)" 500
dc logs api1 api2 >"$WORK/api.log" 2>&1; grep -q counter_store_degraded "$WORK/api.log" && ok "degradation logged as an authsign.security event" || bad "no degradation log line"
dc start redis >/dev/null 2>&1; sleep 2
check "after Redis returns, the dashboard works again (sessions were in Redis: sign in again)" "$(code -c "$JAR" -b "$JAR" $ADMIN/login)" 200
