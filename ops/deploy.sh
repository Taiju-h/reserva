#!/usr/bin/env bash
# Deployment for isolated /var/www/hanamaru. Run as the restricted deploy account.
# Usage: bash ops/deploy.sh <full-main-commit-sha>
set -Eeuo pipefail
umask 022
APP_DIR=/var/www/hanamaru
TARGET="${1:-}"
DOMAIN=hanamaru.uzero.style
if [[ ! "$TARGET" =~ ^[0-9a-f]{40}$ ]]; then echo "Expected full commit SHA" >&2; exit 2; fi
cd "$APP_DIR"
if [[ ! -d .git || ! -f public/index.php ]]; then echo "Invalid application checkout" >&2; exit 1; fi
if [[ ! -f .env ]]; then echo "Missing .env; refusing deployment" >&2; exit 1; fi
if ! git diff --quiet || ! git diff --cached --quiet; then
  echo "Tracked working-tree changes detected; refusing to overwrite" >&2; exit 1
fi
PREVIOUS="$(git rev-parse HEAD)"
BACKUP_DIR="$APP_DIR/storage/deploy-backups"
install -d -m 700 "$BACKUP_DIR"
git fetch --no-tags origin main
if ! git cat-file -e "$TARGET^{commit}" 2>/dev/null; then
  echo "Target not fetched from origin" >&2; exit 1
fi
if ! git merge-base --is-ancestor "$TARGET" "origin/main"; then
  echo "Target SHA is not on main" >&2; exit 1
fi
TMP="$(mktemp -d)"
cleanup() { rm -rf "$TMP"; }
trap cleanup EXIT
git archive "$TARGET" | tar -x -C "$TMP"
find "$TMP/public" "$TMP/app" -type f -name '*.php' -print0 | xargs -0 -r -n1 php8.3 -l >/dev/null
# The MySQL backup MUST finish before updating the application code.
command -v docker >/dev/null || { echo "Docker is required" >&2; exit 1; }
TIMESTAMP="$(date -u +%Y%m%dT%H%M%SZ)"
BACKUP="$BACKUP_DIR/mysql-$TIMESTAMP-$PREVIOUS.sql"
(umask 077; docker compose --env-file /dev/null exec -T mysql sh -ec \
  'MYSQL_PWD="$DB_PASSWORD" exec mysqldump --no-tablespaces --single-transaction --quick --set-gtid-purged=OFF -u "$DB_USERNAME" "$DB_DATABASE"' > "$BACKUP")
test -s "$BACKUP" || { echo "MySQL backup is empty" >&2; exit 1; }
chmod 600 "$BACKUP"
echo "MySQL snapshot: $BACKUP"

rollback() {
  code="$?"
  trap - EXIT
  if [[ "$code" -ne 0 && "${SWITCHED:-0}" == 1 ]]; then
    echo "Deployment failed, restoring previous code revision: $PREVIOUS" >&2
    git reset --hard "$PREVIOUS" || true
    git ls-files -z -- app public | while IFS= read -r -d '' file; do
      if [[ -f "$file" && ! -L "$file" ]]; then chmod a+r "$file"; fi
    done
    docker compose --env-file /dev/null up -d --build || true
    echo "MySQL snapshot preserved at: $BACKUP" >&2
    echo "No automatic database restore: migrations require a coordinated procedure." >&2
  fi
  cleanup
  exit "$code"
}
trap rollback EXIT
git reset --hard "$TARGET"
SWITCHED=1
# Restore web-readable permissions for tracked public/application files only.
git ls-files -z -- app public | while IFS= read -r -d '' file; do
  if [[ -f "$file" && ! -L "$file" ]]; then chmod a+r "$file"; fi
done
find public app -type f -name '*.php' -print0 | xargs -0 -r -n1 php8.3 -l >/dev/null
docker compose --env-file /dev/null config --quiet
docker compose --env-file /dev/null up -d --build
# Verify the app inside Docker, rather than host Apache (which has its own PHP runtime).
HTTP_CODE=000
for attempt in {1..15}; do
  HTTP_CODE="$(curl -sS --connect-timeout 3 --max-time 5 -o "$TMP/response.json" -w '%{http_code}' "http://127.0.0.1:18081/?action=config")" || HTTP_CODE=000
  [[ "$HTTP_CODE" == 200 ]] && break
  sleep 2
done
if [[ "$HTTP_CODE" != "200" ]]; then
  echo "Container HTTP health check failed: $HTTP_CODE" >&2; exit 1
fi
python3 - "$TMP/response.json" <<'PY'
import json,sys
with open(sys.argv[1],encoding="utf-8") as f: data=json.load(f)
if not isinstance(data.get("menus"),list) or not isinstance(data.get("settings"),dict):
    raise SystemExit("Unexpected API health response")
PY
echo "DEPLOY SUCCESS: $PREVIOUS -> $TARGET"
echo "MySQL backup: ${BACKUP:-none}"
if command -v sendmail >/dev/null 2>&1; then
  echo 'Host sendmail: available'
else
  echo 'Host sendmail: unavailable'
fi
if command -v postconf >/dev/null 2>&1 && [[ -n "$(postconf -h relayhost 2>/dev/null || true)" ]]; then
  echo 'Host Postfix relay: configured'
fi
if timeout 3 bash -c 'exec 3<>/dev/tcp/127.0.0.1/25; IFS= read -r greeting <&3; [[ "$greeting" == 220* ]]' 2>/dev/null; then
  echo 'Host loopback SMTP: available'
else
  echo 'Host loopback SMTP: unavailable'
fi
docker compose --env-file /dev/null exec -T -u www-data hanamaru php -r '
  require "app/corporate-email.php";
  $ready=corporateEmailHostSocket()!==null&&corporateEmailSmtp(["method"=>"sendmail"],[CURLOPT_CUSTOMREQUEST=>"NOOP"]);
  echo "Application host SMTP: ".($ready?"ready":"unavailable")."\n";
' || true
docker compose --env-file /dev/null exec -T -u www-data hanamaru php ops/check-corporate-readiness.php --mail 2>/dev/null || true
if command -v postconf >/dev/null 2>&1; then
  python3 ops/restore-smtp2go-relay.py || true
  case "$(postconf -h relayhost 2>/dev/null || true)" in
    *smtp2go*) echo 'Host outbound mail: SMTP2GO' ;;
    *gmail.com*) echo 'Host outbound mail: Gmail SMTP' ;;
    "") echo 'Host outbound mail: direct' ;;
    *) echo 'Host outbound mail: configured relay' ;;
  esac
  {
    if [[ -r /var/log/mail.log ]]; then
      tail -n 12000 /var/log/mail.log || true
    elif command -v journalctl >/dev/null 2>&1; then
      journalctl -q --no-pager -o cat --since '48 hours ago' -n 12000 SYSLOG_FACILITY=2 2>/dev/null || true
    fi
  } | python3 ops/check-host-mail.py || true
  if command -v postqueue >/dev/null 2>&1; then
    postqueue -j 2>/dev/null | python3 ops/check-host-mail.py --queue || true
  fi
fi
