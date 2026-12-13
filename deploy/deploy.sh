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

[ -z "$(git status --porcelain)" ] || { echo "Commit your changes first (deploy ships the committed code only)." >&2; exit 1; }
# Production ships the production line, and only what GitHub already has, so the live release can always be found.
BRANCH=$(git rev-parse --abbrev-ref HEAD)
[ "$BRANCH" = "${DEPLOY_BRANCH:-build/erp-v1}" ] || { echo "Deploy from ${DEPLOY_BRANCH:-build/erp-v1} (this is $BRANCH). Set DEPLOY_BRANCH to deploy another line on purpose." >&2; exit 1; }
git fetch -q origin "$BRANCH" || { echo "Could not reach GitHub to check the branch." >&2; exit 1; }
git merge-base --is-ancestor HEAD "origin/$BRANCH" || { echo "Push $BRANCH to GitHub first; the live release must be a pushed commit." >&2; exit 1; }
SHA=$(git rev-parse --short HEAD)
TMP=$(mktemp -d); trap 'rm -rf "$TMP"' EXIT

echo "== build web app ($SHA)"
npm --prefix frontend run build >/dev/null

echo "== pack"
mkdir -p "$TMP/rel/app" "$TMP/rel/public_html/api" "$TMP/rel/database"
git archive HEAD backend | tar -x -C "$TMP/rel/app" --strip-components=1
git archive HEAD database | tar -x -C "$TMP/rel"
cp -r backend/vendor "$TMP/rel/app/vendor"
rm -rf "$TMP/rel/app/storage" "$TMP/rel/app/.env" "$TMP/rel/app/.env.example"
cp -r frontend/dist/. "$TMP/rel/public_html/"
printf '%s\n' '<?php' "require dirname(__DIR__, 2) . '/app/public/index.php';" > "$TMP/rel/public_html/api/index.php"
echo "$SHA" > "$TMP/rel/app/RELEASE"
tar czf "$TMP/rel.tgz" -C "$TMP/rel" .

echo "== upload"
scp -q "${SSH_OPTS[@]}" "$TMP/rel.tgz" "$HOST:/root/amman-rel-$SHA.tgz"

echo "== release on the server"
ssh "${SSH_OPTS[@]}" "$HOST" "SHA=$SHA D=$D bash -s" <<'REMOTE'
set -euo pipefail
TS=$(date +%Y%m%d-%H%M%S); NEW=$(mktemp -d /root/amman-new-XXXX)
tar xzf /root/amman-rel-$SHA.tgz -C $NEW
# keep the live copy (and its .env) before touching anything; newest 5 kept
tar czf $D/backups/pre-deploy-$TS.tgz -C $D app public_html database 2>/dev/null || tar czf $D/backups/pre-deploy-$TS.tgz -C $D app public_html
chmod 600 $D/backups/pre-deploy-$TS.tgz
ls -t $D/backups/pre-deploy-*.tgz | tail -n +6 | xargs -r rm -f
# and the live database, before any migration runs: no dump, no deploy. Newest 5 kept.
DBN=$(sed -n 's/^DB_NAME=//p' $D/app/.env | head -1)
[ -n "$DBN" ] || { echo "!! DB_NAME not found in the live .env; nothing changed" >&2; exit 1; }
sudo -u postgres pg_dump --no-owner --no-privileges -Fc "$DBN" > $D/backups/pre-deploy-$TS.dump || { echo "!! database backup failed; nothing changed" >&2; rm -f $D/backups/pre-deploy-$TS.dump; exit 1; }
chmod 600 $D/backups/pre-deploy-$TS.dump
ls -t $D/backups/pre-deploy-*.dump | tail -n +6 | xargs -r rm -f
cp -p $D/app/.env $NEW/app/.env
chown -R root:site_amman $NEW/app $NEW/public_html $NEW/database
chmod -R u=rwX,g=rX,o=rX $NEW/public_html; chmod -R u=rwX,g=rX,o= $NEW/app $NEW/database; chmod 640 $NEW/app/.env
rollback() {
  echo "!! health check failed, rolling back the code" >&2
  rm -rf $D/app $D/public_html $D/database; tar xzf $D/backups/pre-deploy-$TS.tgz -C $D
  systemctl reload php8.5-fpm
  echo "!! if a migration ran, the database from before this deploy is $D/backups/pre-deploy-$TS.dump (restore with pg_restore --clean, after checking what changed since)" >&2
  exit 1
}
for x in app public_html database; do rm -rf $D/$x.old; [ -e $D/$x ] && mv $D/$x $D/$x.old; mv $NEW/$x $D/$x; done
rm -rf $NEW /root/amman-rel-$SHA.tgz
sudo -u site_amman php $D/app/scripts/migrate.php || rollback
systemctl reload php8.5-fpm
sleep 1
curl -fsS --resolve amman.kynetropo.com:443:127.0.0.1 https://amman.kynetropo.com/api/health | grep -q '"db":true' || rollback
rm -rf $D/app.old $D/public_html.old $D/database.old
echo "live: $(cat $D/app/RELEASE)"
REMOTE
