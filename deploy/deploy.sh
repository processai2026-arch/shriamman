#!/usr/bin/env bash
# Deploy the committed code to amman.kynetropo.com. Run from the project root in Git Bash:  bash deploy/deploy.sh
# Checks the branch (build/erp-v1) is clean and pushed, builds the web app, packs the committed backend + migrations +
# vendor, uploads, backs up the live copy and the live database (no dump, no deploy), swaps in the new release, runs
# migrations, checks /api/health and rolls the code back if that fails (the dump is there for the database).
set -euo pipefail
cd "$(dirname "$0")/.."
DOM=amman.kynetropo.com
D=/var/www/sites/$DOM
KEY="${VPS_KEY:-$HOME/.ssh/kyk_tailor_deploy}"
KNOWN="${VPS_KNOWN_HOSTS:-/d/startup/kynetropo-portfolio/deploy/vps/known_hosts}"
# The server address stays out of this public repository: VPS_HOST, or a "host" file beside the known_hosts file.
HOST="${VPS_HOST:-$(tr -d '[:space:]' < "$(dirname "$KNOWN")/host" 2>/dev/null || true)}"
[ -n "$HOST" ] || { echo "Set VPS_HOST=user@address, or save it in $(dirname "$KNOWN")/host (outside the repository)." >&2; exit 1; }
SSH_OPTS=(-i "$KEY" -o IdentitiesOnly=yes -o BatchMode=yes -o StrictHostKeyChecking=yes -o HostKeyAlgorithms=ssh-ed25519 -o "UserKnownHostsFile=$KNOWN")

[ -z "$(git status --porcelain --untracked-files=all)" ] || { echo "Commit or remove uncommitted/untracked changes first (deploy ships the exact committed code only)." >&2; exit 1; }
# Production ships the production line, and only what exactly matches origin, so the live release is reproducible.
BRANCH=$(git rev-parse --abbrev-ref HEAD)
DEPLOY_TARGET="${DEPLOY_BRANCH:-build/erp-v1}"
[ "$BRANCH" = "$DEPLOY_TARGET" ] || { echo "Deploy from $DEPLOY_TARGET (this is $BRANCH). Set DEPLOY_BRANCH to deploy another line on purpose." >&2; exit 1; }
git fetch -q origin "$BRANCH" || { echo "Could not reach GitHub to check the branch." >&2; exit 1; }
LOCAL_SHA=$(git rev-parse --verify HEAD^{commit})
REMOTE_SHA=$(git rev-parse --verify "origin/$BRANCH^{commit}")
[ "$LOCAL_SHA" = "$REMOTE_SHA" ] || { echo "HEAD ($LOCAL_SHA) must exactly match origin/$BRANCH ($REMOTE_SHA). Pull or push before deploying." >&2; exit 1; }
SHA=$(git rev-parse --short "$LOCAL_SHA")
TMP=$(mktemp -d); trap 'rm -rf "$TMP"' EXIT

echo "== build web app from committed archive ($SHA)"
mkdir -p "$TMP/src-web" "$TMP/rel/app" "$TMP/rel/public_html/api" "$TMP/rel/database"
git archive "$LOCAL_SHA" frontend | tar -x -C "$TMP/src-web" --strip-components=1
npm --prefix "$TMP/src-web" ci --ignore-scripts --no-audit --no-fund --prefer-offline >/dev/null
npm --prefix "$TMP/src-web" run build >/dev/null

echo "== pack ($SHA)"
git archive "$LOCAL_SHA" backend | tar -x -C "$TMP/rel/app" --strip-components=1
git archive "$LOCAL_SHA" database | tar -x -C "$TMP/rel"
if command -v composer >/dev/null 2>&1 && [ -f "$TMP/rel/app/composer.lock" ]; then
  composer install --working-dir="$TMP/rel/app" --no-dev --no-interaction --no-scripts --prefer-dist -q
elif [ -d backend/vendor ]; then
  cp -r backend/vendor "$TMP/rel/app/vendor"
else
  echo "backend/vendor is missing and composer is unavailable." >&2
  exit 1
fi
rm -rf "$TMP/rel/app/storage" "$TMP/rel/app/.env" "$TMP/rel/app/.env.example"
cp -r "$TMP/src-web/dist/." "$TMP/rel/public_html/"
printf '%s\n' '<?php' "require dirname(__DIR__, 2) . '/app/public/index.php';" > "$TMP/rel/public_html/api/index.php"
echo "$LOCAL_SHA" > "$TMP/rel/app/RELEASE"
tar czf "$TMP/rel.tgz" -C "$TMP/rel" .

echo "== upload"
scp -q "${SSH_OPTS[@]}" "$TMP/rel.tgz" "$HOST:/root/amman-rel-$SHA.tgz"

echo "== release on the server"
ssh "${SSH_OPTS[@]}" "$HOST" "SHA=$SHA LOCAL_SHA=$LOCAL_SHA D=$D EXPECTED_PRIOR=${AMMAN_DEPLOY_EXPECTED_PRIOR:-} bash -s" <<'REMOTE'
set -euo pipefail
mkdir -p "$D/backups"
exec 9>"$D/.deploy.lock"
flock -n 9 || { echo "!! another deployment is already in progress" >&2; exit 1; }
if [ -n "${EXPECTED_PRIOR:-}" ]; then
  [ -f "$D/app/RELEASE" ] || { echo "!! $D/app/RELEASE missing while EXPECTED_PRIOR ($EXPECTED_PRIOR) was requested; aborting" >&2; exit 1; }
  CURRENT=$(tr -d '[:space:]' < "$D/app/RELEASE")
  case "$CURRENT" in
    "$EXPECTED_PRIOR"*) ;;
    *) echo "!! live release ($CURRENT) does not match expected prior ($EXPECTED_PRIOR); aborting" >&2; exit 1 ;;
  esac
fi
TS=$(date +%Y%m%d-%H%M%S); NEW=$(mktemp -d "$D/.staging-XXXX")
chown root:site_amman "$NEW"
chmod 0750 "$NEW"
cleanup_failed() {
  rm -rf "$NEW" "/root/amman-rel-$SHA.tgz"
}
tar xzf "/root/amman-rel-$SHA.tgz" -C "$NEW"
# keep the live copy (and its .env) before touching anything; newest 5 kept
tar czf "$D/backups/pre-deploy-$TS.tgz" -C "$D" app public_html database 2>/dev/null || tar czf "$D/backups/pre-deploy-$TS.tgz" -C "$D" app public_html
chmod 600 "$D/backups/pre-deploy-$TS.tgz"
ls -t "$D/backups"/pre-deploy-*.tgz | tail -n +6 | xargs -r rm -f
# and the live database, before any migration runs: no dump, no deploy. Newest 5 kept.
[ -f "$D/app/.env" ] || { echo "!! live .env missing; nothing changed" >&2; cleanup_failed; exit 1; }
DBN=$(sed -n 's/^DB_NAME=//p' "$D/app/.env" | head -1)
[ -n "$DBN" ] || { echo "!! DB_NAME not found in the live .env; nothing changed" >&2; cleanup_failed; exit 1; }
sudo -u postgres pg_dump --no-owner --no-privileges -Fc "$DBN" > "$D/backups/pre-deploy-$TS.dump" || { echo "!! database backup failed; nothing changed" >&2; rm -f "$D/backups/pre-deploy-$TS.dump"; cleanup_failed; exit 1; }
chmod 600 "$D/backups/pre-deploy-$TS.dump"
ls -t "$D/backups"/pre-deploy-*.dump | tail -n +6 | xargs -r rm -f
cp -p "$D/app/.env" "$NEW/app/.env"
chown -R root:site_amman "$NEW/app" "$NEW/public_html" "$NEW/database"
chmod -R u=rwX,g=rX,o=rX "$NEW/public_html"; chmod -R u=rwX,g=rX,o= "$NEW/app" "$NEW/database"; chmod 640 "$NEW/app/.env"
# Run migrations against the staged release BEFORE swapping live directories.
if ! sudo -u site_amman php "$NEW/app/scripts/migrate.php"; then
  echo "!! migration failed before switching directories; live code is untouched" >&2
  echo "!! pre-deploy database dump is $D/backups/pre-deploy-$TS.dump (check schema_migrations before restoring)" >&2
  cleanup_failed
  exit 1
fi
rollback() {
  echo "!! health check failed, rolling back the code" >&2
  rm -rf "$D/app" "$D/public_html" "$D/database"; tar xzf "$D/backups/pre-deploy-$TS.tgz" -C "$D"
  systemctl reload php8.5-fpm
  echo "!! if a migration ran, the database from before this deploy is $D/backups/pre-deploy-$TS.dump (restore with pg_restore --clean, after checking what changed since)" >&2
  exit 1
}
for x in app public_html database; do rm -rf "$D/$x.old"; [ -e "$D/$x" ] && mv "$D/$x" "$D/$x.old"; mv "$NEW/$x" "$D/$x"; done
rm -rf "$NEW" "/root/amman-rel-$SHA.tgz"
systemctl reload php8.5-fpm
sleep 1
HEALTH=$(curl -fsS --resolve amman.kynetropo.com:443:127.0.0.1 https://amman.kynetropo.com/api/health) || rollback
echo "$HEALTH" | grep -q '"db":true' || rollback
echo "$HEALTH" | grep -q "\"release\":\"$LOCAL_SHA\"" || rollback
rm -rf "$D/app.old" "$D/public_html.old" "$D/database.old"
echo "live: $(cat "$D/app/RELEASE")"
REMOTE
