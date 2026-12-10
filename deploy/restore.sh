#!/usr/bin/env bash
# Run as root on the Ubuntu server prepared by server-setup.sh.
set -euo pipefail
umask 077

usage() {
  echo "Usage: bash deploy/restore.sh [--dry-run] [--force] NIGHTLY_DB.dump NIGHTLY_STORAGE.tgz" >&2
  exit 2
}
die() { echo "Restore stopped. $*" >&2; exit 1; }

dry_run=false
force=false
paths=()
while (($#)); do
  case "$1" in
    --dry-run) dry_run=true ;;
    --force) force=true ;;
    --) shift; paths+=("$@"); break ;;
    -*) usage ;;
    *) paths+=("$1") ;;
  esac
  shift
done
[[ ${#paths[@]} -eq 2 ]] || usage
[[ $EUID -eq 0 ]] || die "Run this script as root on the replacement server."

base=/var/www/sites/amman.kynetropo.com
db=amman
site_user=site_amman
dump=${paths[0]}
uploads=${paths[1]}
[[ -f "$dump" && -r "$dump" && -f "$uploads" && -r "$uploads" ]] || die "Choose a readable database dump and storage archive."
[[ -d "$base/storage" && ! -L "$base/storage" ]] || die "Run server-setup.sh before restoring."
id "$site_user" >/dev/null || die "The site user is missing. Run server-setup.sh."
dump_name=${dump##*/}
storage_name=${uploads##*/}
if [[ $dump_name == nightly-db-*.dump && $storage_name == nightly-storage-*.tgz ]]; then
  dump_stamp=${dump_name#nightly-db-}; dump_stamp=${dump_stamp%.dump}
  storage_stamp=${storage_name#nightly-storage-}; storage_stamp=${storage_stamp%.tgz}
  [[ $dump_stamp == "$storage_stamp" ]] || die "Use the database and storage archives with the same backup timestamp."
fi

pg() { sudo -u postgres psql -X -v ON_ERROR_STOP=1 -qAt -d "$1" -c "$2"; }
pg_restore --list "$dump" >/dev/null || die "The database dump could not be read."
gzip -t -- "$uploads" || die "The storage archive is damaged. Choose another backup."
python3 - "$uploads" <<'PY'
import sys
import tarfile
from pathlib import PurePosixPath

try:
    with tarfile.open(sys.argv[1], 'r:gz') as archive:
        found_storage = False
        for entry in archive:
            path = PurePosixPath(entry.name)
            if not path.parts or path.parts[0] != 'storage' or '..' in path.parts:
                raise ValueError(f'Unexpected archive path {entry.name!r}')
            if not (entry.isfile() or entry.isdir()):
                raise ValueError(f'Unsupported archive entry {entry.name!r}')
            found_storage |= path.parts == ('storage',) and entry.isdir()
        if not found_storage:
            raise ValueError('The storage directory is missing.')
except (OSError, EOFError, tarfile.TarError, ValueError) as error:
    sys.exit(f'Storage archive check failed. {error}')
PY

target_limit=$(pg postgres "SELECT datconnlimit FROM pg_database WHERE datname = '$db' AND datallowconn")
[[ $target_limit =~ ^-?[0-9]+$ ]] || die "The target database is unavailable. Check the new PostgreSQL setup."
target_guard() {
  local has_table has_vouchers
  has_table=$(pg "$db" "SELECT to_regclass('public.vouchers') IS NOT NULL") || die "Could not check the target schema."
  if [[ $has_table == t ]]; then
    has_vouchers=$(pg "$db" "SELECT EXISTS (SELECT 1 FROM public.vouchers)") || die "Could not check the target vouchers."
  fi
  if [[ ${has_vouchers:-f} == t ]]; then
    $force || die "The target database already has vouchers. Restore into a fresh setup or use --force in a maintenance window."
  fi
}
target_guard
if $dry_run; then
  echo "Dry run passed. The database dump and storage archive are readable, and the target passed the voucher check."
  echo "A restore will stage both archives, check the restored database, then replace the $db database and $base/storage."
  exit 0
fi

stage=$(mktemp -d "$base/.restore.XXXXXXXX")
new_db=amman_restore_$$
old_db=amman_before_restore_$$
new_created=false
limit_changed=false
target_disabled=false
db_saved=false
db_installed=false
storage_saved=false
storage_installed=false
complete=false

cleanup() {
  local result=$?
  trap - EXIT
  set +e
  if ! $complete; then
    local recovered=true
    if $storage_installed; then mv -T -- "$base/storage" "$stage/failed-storage" || recovered=false; fi
    if $storage_saved; then mv -T -- "$stage/old-storage" "$base/storage" || recovered=false; fi
    if $db_installed; then
      pg postgres "ALTER DATABASE $db WITH ALLOW_CONNECTIONS false" || recovered=false
      pg postgres "ALTER DATABASE $db RENAME TO $new_db" || recovered=false
    fi
    if $db_saved; then pg postgres "ALTER DATABASE $old_db RENAME TO $db" || recovered=false; fi
    if $limit_changed; then pg postgres "ALTER DATABASE $db WITH CONNECTION LIMIT $target_limit" || recovered=false; fi
    if $target_disabled; then pg postgres "ALTER DATABASE $db WITH ALLOW_CONNECTIONS true" || recovered=false; fi
    if $recovered; then
      if $new_created; then sudo -u postgres dropdb --if-exists "$new_db" || recovered=false; fi
    fi
    if ! $recovered; then
      echo "Restore recovery needs attention. Keep the site offline and inspect $db, $old_db, $new_db and $stage." >&2
      exit 1
    fi
  fi
  rm -rf -- "$stage"
  exit "$result"
}
trap cleanup EXIT
trap 'exit 130' INT
trap 'exit 143' TERM

tar -xzf "$uploads" -C "$stage" --no-same-owner --no-same-permissions
chown -R "$site_user:$site_user" "$stage/storage"
find "$stage/storage" -type d -exec chmod 750 {} +
find "$stage/storage" -type f -exec chmod 640 {} +

sudo -u postgres createdb --owner=amman --template=template0 "$new_db"
new_created=true
sudo -u postgres pg_restore --exit-on-error --single-transaction --dbname="$new_db" < "$dump"
[[ $(pg "$new_db" "SELECT (to_regclass('public.vouchers') IS NOT NULL AND to_regclass('public.documents') IS NOT NULL AND to_regclass('public.schema_migrations') IS NOT NULL)") == t ]] +  || die "The archive does not contain the ERP schema."

pg postgres "ALTER DATABASE $db WITH CONNECTION LIMIT 0"
limit_changed=true
[[ $(pg postgres "SELECT count(*) FROM pg_stat_activity WHERE datname = '$db'") == 0 ]] +  || die "The target still has database sessions. Stop the web app, workers and other database clients, then retry."
target_guard
pg postgres "ALTER DATABASE $db WITH ALLOW_CONNECTIONS false"
target_disabled=true
pg postgres "ALTER DATABASE $new_db WITH ALLOW_CONNECTIONS false"
pg postgres "ALTER DATABASE $db RENAME TO $old_db"
db_saved=true
pg postgres "ALTER DATABASE $new_db RENAME TO $db"
db_installed=true
mv -T -- "$base/storage" "$stage/old-storage"
storage_saved=true
mv -T -- "$stage/storage" "$base/storage"
storage_installed=true
pg postgres "ALTER DATABASE $db WITH ALLOW_CONNECTIONS true"
complete=true

if ! sudo -u postgres dropdb "$old_db"; then
  echo "Restored successfully. The previous database remains as $old_db and can be removed after verification." >&2
fi
echo "Restored $db and $base/storage. Run migrations for the installed release before starting the web app and workers."
