#!/usr/bin/env bash
# Create ./.env (random passwords, cookie key) and ./secrets/signing-key.pem (a
# throwaway ES256 key) for the local evaluation. Both are git-ignored. Re-run with
# --force to replace them. Values are never printed.
set -euo pipefail
cd "$(dirname "$0")"
if [ -f .env ] && [ "${1:-}" != "--force" ]; then echo ".env exists (use --force to recreate)"; exit 0; fi
rand() { head -c "$1" /dev/urandom | od -An -tx1 | tr -d ' \n'; }
umask 077
mkdir -p secrets
openssl ecparam -name prime256v1 -genkey -noout 2>/dev/null | openssl pkcs8 -topk8 -nocrypt -out secrets/signing-key.pem
# Readable by the container's www-data through the bind mount; the secrets/ dir itself stays 0700.
chmod 0644 secrets/signing-key.pem
cat > .env <<ENV
AUTH_DB_PASSWORD=$(rand 24)
AUTH_REDIS_PASSWORD=$(rand 24)
AUTH_SERVER_COOKIE_KEY=$(rand 32)
AUTH_SIGNING_KID=eval-$(date -u +%Y%m%d)-$(rand 3)
ENV
echo "created .env and secrets/signing-key.pem (throwaway, git-ignored)"
