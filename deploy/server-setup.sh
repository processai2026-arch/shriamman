#!/usr/bin/env bash
# One-time setup of amman.kynetropo.com on the shared Kynetropo VPS, following the server's per-site pattern:
# its own Linux user and PHP-FPM pool, code outside the web root, Apache vhost opened past the staging guard,
# Let's Encrypt via the shared webroot, nightly backup. Safe to re-run: every step checks before it acts.
# Secrets (database passwords, JWT and encryption keys) are generated here and written only to the site's .env.
# Run as root on the server:  bash server-setup.sh
set -euo pipefail
DOM=amman.kynetropo.com
U=site_amman
D=/var/www/sites/$DOM
POOL=/etc/php/8.5/fpm/pool.d/$U.conf
ACME=/var/lib/letsencrypt/four-sites

step() { echo "== $*"; }

step "packages (PostgreSQL + PHP driver)"
need=()
dpkg -s postgresql >/dev/null 2>&1 || need+=(postgresql)
dpkg -s php8.5-pgsql >/dev/null 2>&1 || need+=(php8.5-pgsql)
for x in php8.5-curl php8.5-mbstring; do dpkg -s $x >/dev/null 2>&1 || need+=($x); done
if ((${#need[@]})); then DEBIAN_FRONTEND=noninteractive apt-get install -y -q "${need[@]}"; else echo "already installed"; fi
systemctl enable --now postgresql >/dev/null
# PostgreSQL must only listen on this machine
sudo -u postgres psql -tAc "SHOW listen_addresses" | grep -qx "localhost" || { echo "PostgreSQL listen_addresses is not localhost; stopping" >&2; exit 1; }

step "site user and folders"
id $U >/dev/null 2>&1 || useradd --system --home-dir $D --no-create-home --shell /usr/sbin/nologin $U
install -d -o root -g $U -m 755 $D $D/app $D/public_html
install -d -o $U -g $U -m 750 $D/storage
install -d -o root -g root -m 700 $D/backups
[ -e $D/DO_NOT_UPLOAD_HERE ] || install -o root -g $U -m 644 /dev/null $D/DO_NOT_UPLOAD_HERE
install -d -m 755 /var/log/site-php
[ -e /var/log/site-php/amman-worker.log ] || install -o $U -g $U -m 640 /dev/null /var/log/site-php/amman-worker.log

step "database and .env"
if [ ! -s $D/app/.env ]; then
  if sudo -u postgres psql -tAc "SELECT 1 FROM pg_roles WHERE rolname = 'amman'" | grep -q 1; then
    echo "Role amman exists but $D/app/.env is missing; fix by hand" >&2; exit 1
  fi
  DBP=$(openssl rand -hex 24); ROP=$(openssl rand -hex 24)
  sudo -u postgres psql -v ON_ERROR_STOP=1 -q <<SQL
CREATE ROLE amman LOGIN PASSWORD '$DBP';
CREATE ROLE amman_ai_ro LOGIN PASSWORD '$ROP';
CREATE DATABASE amman OWNER amman;
SQL
  sudo -u postgres psql -v ON_ERROR_STOP=1 -q -d amman -c "CREATE EXTENSION IF NOT EXISTS pg_trgm"
  ( umask 027
    cat > $D/app/.env <<ENV
APP_ENV=production
DB_HOST=127.0.0.1
DB_PORT=5432
DB_NAME=amman
DB_USER=amman
DB_PASSWORD=$DBP
DB_AI_RO_USER=amman_ai_ro
DB_AI_RO_PASSWORD=$ROP
JWT_SECRET=$(openssl rand -hex 32)
APP_ENC_KEY=$(openssl rand -base64 32)
STORAGE_DIR=$D/storage
CORS_ORIGIN=https://$DOM,https://localhost
ENV
  )
  chown root:$U $D/app/.env; chmod 640 $D/app/.env
  unset DBP ROP
  echo "database created, .env written"
else
  echo ".env exists, database left as is"
fi

step "PHP-FPM pool"
if [ ! -f $POOL ]; then
  cat > $POOL <<POOLCONF
[$U]
user = $U
group = $U
listen = /run/php/php8.5-fpm-$U.sock
listen.owner = www-data
listen.group = www-data
listen.mode = 0660
pm = ondemand
pm.max_children = 4
pm.process_idle_timeout = 15s
pm.max_requests = 500
request_terminate_timeout = 300s
php_admin_value[memory_limit] = 256M
php_admin_value[upload_max_filesize] = 100M
php_admin_value[post_max_size] = 110M
php_admin_value[max_input_time] = 300
php_admin_value[max_execution_time] = 300
php_admin_flag[log_errors] = on
php_admin_flag[display_errors] = off
php_admin_flag[expose_php] = off
php_admin_value[error_log] = /var/log/site-php/amman.log
POOLCONF
  php-fpm8.5 -t
  systemctl reload php8.5-fpm
else
  sed -i -E '/^[[:space:]]*php_admin_value\[(upload_max_filesize|post_max_size|max_input_time)\][[:space:]]*=/d' "$POOL"
  cat >> "$POOL" <<'POOLUPLOAD'
php_admin_value[upload_max_filesize] = 100M
php_admin_value[post_max_size] = 110M
php_admin_value[max_input_time] = 300
POOLUPLOAD
  php-fpm8.5 -t
  systemctl reload php8.5-fpm
fi

step "Apache (HTTP, for the certificate and the redirect)"
VH=/etc/apache2/sites-available
if [ ! -f $VH/$DOM.conf ]; then
  cat > $VH/$DOM.conf <<APACHE
<VirtualHost *:80>
    ServerName $DOM
    DocumentRoot $D/public_html
    ErrorLog /var/log/apache2/$DOM-error.log
    CustomLog /var/log/apache2/$DOM-access.log combined
    Alias /.well-known/acme-challenge/ $ACME/.well-known/acme-challenge/
    <Directory $ACME/.well-known/acme-challenge>
        Options None
        AllowOverride None
        Require all granted
    </Directory>
    RewriteEngine On
    RewriteCond %{REQUEST_URI} !^/\.well-known/acme-challenge/
    RewriteRule ^ https://$DOM%{REQUEST_URI} [R=308,L,NE]
</VirtualHost>
APACHE
  a2ensite -q $DOM.conf
  apache2ctl configtest
  systemctl reload apache2
fi

step "certificate"
[ -d /etc/letsencrypt/live/$DOM ] || certbot certonly --webroot -w $ACME -d $DOM --non-interactive --keep-until-expiring -q
test -f /etc/letsencrypt/live/$DOM/fullchain.pem

step "Apache (HTTPS site)"
if [ ! -f $VH/$DOM-ssl.conf ]; then
  cat > $VH/$DOM-ssl.conf <<APACHE
<VirtualHost *:443>
    ServerName $DOM
    LimitRequestBody 115343360
    ProxyTimeout 300
    SSLEngine on
    SSLCertificateFile /etc/letsencrypt/live/$DOM/fullchain.pem
    SSLCertificateKeyFile /etc/letsencrypt/live/$DOM/privkey.pem
    DocumentRoot $D/public_html
    ErrorLog /var/log/apache2/$DOM-error.log
    CustomLog /var/log/apache2/$DOM-access.log combined
    <Directory $D/public_html>
        Options -Indexes +FollowSymLinks
        AllowOverride None
        CGIPassAuth On
        Require all granted
    </Directory>
    <FilesMatch "^\.">
        Require all denied
    </FilesMatch>
    <FilesMatch "\.(?:sql|log|bak|ini|conf|sh)$">
        Require all denied
    </FilesMatch>
    <FilesMatch "\.php$">
        SetHandler "proxy:unix:/run/php/php8.5-fpm-$U.sock|fcgi://localhost/"
    </FilesMatch>
    # The API: every /api/... request goes to the one PHP entry point (code lives outside the web root).
    # Anything else that is not a real file is the web app (client-side routes).
    RewriteEngine On
    RewriteRule ^/api(?:/.*)?$ /api/index.php [L,QSA]
    RewriteCond %{DOCUMENT_ROOT}%{REQUEST_URI} !-f
    RewriteRule ^ /index.html [L]
    Header always set Strict-Transport-Security "max-age=31536000"
    Header always set X-Frame-Options "SAMEORIGIN"
    Header always set X-Content-Type-Options "nosniff"
    Header always set Referrer-Policy "same-origin"
    Header always set Permissions-Policy "camera=(self), microphone=(self), geolocation=()"
    Header always set Content-Security-Policy "default-src 'self'; script-src 'self'; style-src 'self' 'unsafe-inline' https://fonts.googleapis.com; font-src 'self' https://fonts.gstatic.com; img-src 'self' data: blob:; media-src 'self' blob:; connect-src 'self' wss://generativelanguage.googleapis.com; worker-src 'self'; frame-ancestors 'self'; base-uri 'self'; form-action 'self'"
    <LocationMatch "^/(index\.html|sw\.js|manifest\.webmanifest)?$">
        Header set Cache-Control "no-cache"
    </LocationMatch>
    <LocationMatch "^/assets/">
        Header set Cache-Control "public, max-age=31536000, immutable"
    </LocationMatch>
    # BEGIN AMMAN PUBLIC (opens this site past the server-wide staging guard)
    <DirectoryMatch "^/var/www/sites/amman\.kynetropo\.com/public_html(?!/(?:database|\.git)(?:/|$))(?:/|$)">
        Require all granted
    </DirectoryMatch>
    # END AMMAN PUBLIC
</VirtualHost>
APACHE
  a2ensite -q $DOM-ssl.conf
  apache2ctl configtest
  systemctl reload apache2
else
  sed -i -E '/^[[:space:]]*(LimitRequestBody|ProxyTimeout)[[:space:]]/d; /<VirtualHost \*:443>/a\    LimitRequestBody 115343360\n    ProxyTimeout 300' "$VH/$DOM-ssl.conf"
  sed -i -E "/Content-Security-Policy/s|connect-src 'self';|connect-src 'self' wss://generativelanguage.googleapis.com;|" "$VH/$DOM-ssl.conf"
  apache2ctl configtest
  systemctl reload apache2
fi

step "worker every 5 minutes, nightly backup"
cat > /etc/cron.d/amman-worker <<CRON
*/5 * * * * $U /usr/bin/php $D/app/scripts/worker.php >> /var/log/site-php/amman-worker.log 2>&1
CRON
cat > /usr/local/sbin/amman-backup <<'BACKUP'
#!/usr/bin/env bash
# Nightly backup of Shri Amman Dhall Mill ERP: database + uploaded documents, newest 14 of each kept.
set -euo pipefail
D=/var/www/sites/amman.kynetropo.com; B=$D/backups; TS=$(date +%Y%m%d-%H%M%S)
sudo -u postgres pg_dump -Fc amman > $B/nightly-db-$TS.dump
pg_restore -l $B/nightly-db-$TS.dump > /dev/null   # fails if the dump is unreadable (runs as root: the folder is root-only)
tar czf $B/nightly-storage-$TS.tgz -C $D storage
chmod 600 $B/nightly-*-$TS.*
ls -t $B/nightly-db-*.dump | tail -n +15 | xargs -r rm -f
ls -t $B/nightly-storage-*.tgz | tail -n +15 | xargs -r rm -f
BACKUP
chmod 700 /usr/local/sbin/amman-backup
echo "20 21 * * * root /usr/local/sbin/amman-backup 2>&1 | logger -t amman-backup" > /etc/cron.d/amman-backup
chmod 644 /etc/cron.d/amman-worker /etc/cron.d/amman-backup

step "done"
