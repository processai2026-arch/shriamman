# Shri Amman Dhall Mill ERP handover

## Ownership at handover

| Asset | Who holds it after handover |
| --- | --- |
| Ubuntu server, cloud account, SSH and backups | The mill owns the server account, billing, root recovery and the backups. The second developer uses a named sudo account and their own SSH key while supporting the system. |
| Domain and DNS | The mill controls its ERP domain or subdomain and the DNS records. If the ERP still uses a subdomain under Kynetropo's domain, Kynetropo controls the parent zone until DNS is delegated or the mill moves to its own domain. Agree on the final hostname before setup. |
| Private GitHub repository | The mill's designated GitHub organisation or administrator owns the repository. Invite the second developer to the private repository and grant the access they need. Transfer repository administration with the owner present. |
| AI keys and wallet | The mill owns the provider accounts, keys and billing. The owner enters new keys in Settings → AI assistant. |
| Sending mailbox | The mill owns the mailbox and recovery details. The owner configures the mailbox and alert recipients in Settings → Email. |
| ERP logins | The mill's owner controls access for owner, manager, accountant, mill and store users. Review retained and disabled accounts at cutover. |

## Get the code

1. With private GitHub access, clone `processai2026-arch/shriamman` or the transferred repository. Check out the approved release commit. Read [context.md](../context.md), [ARCHITECTURE.md](ARCHITECTURE.md) and [README.md](../README.md).
2. On the build machine, run `composer install --no-dev --optimize-autoloader` in `backend`. Run `npm ci` and `npm run build` in `frontend`. Use the PHP, Composer and Node versions supported by the release's manifests.
3. Use the same release as the old server or a newer approved release containing all migrations recorded by the old database. Find the old release in `app/RELEASE`. Keep a copy of the approved release for recovery.

## Prepare a new Ubuntu server

1. Provision Ubuntu with a supported PostgreSQL server and client at least as recent as the source server, Apache, Certbot, PHP 8.5 CLI and FPM, and PHP's PostgreSQL, cURL, mbstring, XML and OpenSSL support. Install the other base utilities used by setup and restore, including `sudo`, `python3`, `tar`, `gzip`, `curl` and `cron`. Set up the mill's named SSH accounts and firewall. Allow inbound SSH for administrators and HTTP/HTTPS for the app. Keep PostgreSQL bound to localhost.
2. Enable the Apache modules `ssl`, `rewrite`, `headers`, `proxy` and `proxy_fcgi`. Make `/var/lib/letsencrypt/four-sites/.well-known/acme-challenge` readable by Apache. On a dedicated server this path can still serve as the site's ACME webroot.
3. The supplied setup, backup and restore scripts use `amman.kynetropo.com`, `site_amman` and `/var/www/sites/amman.kynetropo.com`. If the hostname changes, update the setup script's domain, CORS origin, Apache paths and the hostname embedded in its nightly backup script. Update the restore script's site path and future release tooling to match. The existing `deploy/deploy.sh` targets the old host. Confirm its destination and pinned SSH host key before using it for subsequent releases.
4. Lower the DNS TTL before cutover. Record the old A and AAAA values. On the cutover day, put the old web app into maintenance, stop its scheduled worker and stop writes before taking the final backup. Point the A record at the new server and update or remove the AAAA record to match its IPv6 setup. Allow ACME validation to reach the new server on port 80. If the mill uses a different hostname, publish its DNS records first and leave the old hostname in maintenance at cutover.
5. Run `sudo bash deploy/server-setup.sh` from the approved release on the new server. It creates the PostgreSQL roles and database, site directories, protected app configuration, PHP-FPM pool, Apache site, Let's Encrypt certificate, worker schedule and nightly backup. Keep the new worker stopped and block public access to the app while restoring. Keep HTTP challenge requests available while setting up the certificate. On a dedicated destination, the worker can be paused by stopping `cron` during the cutover.

### Install the approved release

The server needs the backend in `app/`, migrations in `database/` and the built web app in `public_html/`. Build a release archive from the checkout using the packaging part of [deploy/deploy.sh](../deploy/deploy.sh), which adds the API shim and `app/RELEASE`. Leave the generated destination `app/.env` in place. It holds the replacement database credentials, storage path and new JWT and encryption keys. Keep the file owned by `root:site_amman` with mode `0640`. Install the code and migrations with the ownership and access shown in the release script. Preserve the new server's `storage/` and `backups/` directories for the restore.

### Certificate renewal

The setup script issues the first certificate. On a dedicated server, enable the distribution's Certbot renewal timer and configure an Apache reload deploy hook. On a host using per-domain timers, provision a one-shot service invoking `certbot renew --cert-name <hostname> --quiet --deploy-hook "systemctl reload apache2"` and a matching systemd timer with `OnCalendar=daily`, `RandomizedDelaySec=2h` and `Persistent=true`. Use one renewal schedule per certificate. Verify renewal with `certbot renew --cert-name <hostname> --dry-run` and confirm the timer in `systemctl list-timers`. Check the HTTPS vhost and expiry after the DNS change.

## Restore the database and uploads

1. On the old server with writes stopped, run `/usr/local/sbin/amman-backup` as root. From `/var/www/sites/amman.kynetropo.com/backups`, take `nightly-db-YYYYMMDD-HHMMSS.dump` and `nightly-storage-YYYYMMDD-HHMMSS.tgz` with the same timestamp. Record SHA-256 checksums and transfer the files over SSH to a root-only directory on the new server. Keep the archived pair and checksums in the mill's protected backup storage.
2. Keep web requests and old and new workers paused. Check that no other clients are using the destination database. Run the dry run as root, then restore with the same paths.

   ```bash
   bash deploy/restore.sh --dry-run /root/amman-backup/nightly-db-YYYYMMDD-HHMMSS.dump /root/amman-backup/nightly-storage-YYYYMMDD-HHMMSS.tgz
   bash deploy/restore.sh /root/amman-backup/nightly-db-YYYYMMDD-HHMMSS.dump /root/amman-backup/nightly-storage-YYYYMMDD-HHMMSS.tgz
   ```

   The dry run checks archive format, archive paths and the destination voucher guard. The restore first extracts the uploads into a private staging directory, then restores the dump into a staging database with the original ownership and grants. After validation it swaps in the database and storage. If the destination has vouchers, the command refuses unless you explicitly pass `--force`. First take and verify a separate backup of that destination before authorising its replacement.

3. Rotate secrets while the site is in maintenance. Then run migrations as the site user and check the list of applied migrations.

   ```bash
   sudo -u site_amman php /var/www/sites/amman.kynetropo.com/app/scripts/migrate.php
   sudo -u site_amman php /var/www/sites/amman.kynetropo.com/app/scripts/migrate.php --status
   ```

## Rotate secrets and hand over logins

- Keep the new `DB_PASSWORD` and `DB_AI_RO_PASSWORD` generated by setup. The dump restores ownership and grants. It does not carry the roles' passwords. If reusing a server, set fresh values for both roles and update the protected app configuration together. Test the read-only account's grants and read-only access.
- Keep the new `JWT_SECRET`, which expires tokens from the old server. Restart the FPM pool after configuration changes. Ask users to sign in again.
- Use the new `APP_ENC_KEY`. Restored ciphertext still uses the old key. For AI provider and SMTP secrets, the owner can replace them completely. With the site offline, clear `ai_providers.api_keys_enc` and `email_settings.smtp_pass_enc` in a transaction so the screens can load under the new key, then enter freshly issued provider keys and a new mailbox password. Check for encrypted transporter bank fields in `transporters.bank_acct_enc`. If any contain data, use a trusted offline PHP migration to decrypt with the old and re-encrypt with the new key using `App\Core\Fmt`. Do that in one database transaction and abort if any ciphertext cannot be read. Keep old key material in the mill's encrypted recovery storage for backups that still require it. Values stay in secure storage or process memory during rotation.
- Replace any provider keys or SMTP secrets supplied via server environment, including `GEMINI_API_KEY`, `GROQ_API_KEY`, `ANTHROPIC_API_KEY` and `SMTP_PASS` if set. Test AI and email on the destination, then revoke the old credentials at the providers. Use the production document OCR route for bank scans.
- Issue new SSH keys for maintainers, update deploy keys and pinned host keys, and revoke obsolete server, GitHub and automation access. Rotate DNS and registrar credentials or API tokens, and any backup store credentials, and review account recovery and MFA with the mill. Issue the new TLS key on the destination and retire old key material when the old server is decommissioned.
- Existing ERP users come across in the dump. Remove or disable access for former staff and support users. Have users change passwords after the move. For new logins, create a temporary directory with mode `0700` owned by `site_amman`, and run the following command with a unique unused login and output file. Share the generated password securely with that user, then remove the temporary password file. The owner login used by the jobs worker is `owner` unless the worker's configuration is changed.

   ```bash
   sudo -u site_amman php /var/www/sites/amman.kynetropo.com/app/scripts/create_user.php NEW_LOGIN "Full Name" accountant /path/to/private-directory/new-login.txt
   ```

## Verify and open the site

1. Verify Apache and PHP-FPM configuration. Check `/api/health` on the new IP and through public DNS. It should return `"db":true`. Verify HTTPS, the expected release and that an unauthenticated request to `/api/me` returns 401.
2. Compare voucher, ledger and document counts with the final source backup. Sign in as owner and as a restricted role. Open a restored document, reconcile sample Day Book totals, check stock and Outstandings, and confirm banking and voucher exports require an accounts role.
3. Check an authorised OCR test using invented data, test the new sending account, and verify that the Settings → Automations list loads. Inspect pending jobs and the email outbox before restarting the worker so the same pending mail is handled on only one host.
4. Open the new site to users and restart the worker and nightly backup schedule. Verify one worker run and one new backup pair. Keep the old host stopped and its final backup available during the agreed rollback window. If rollback is needed after writes have resumed, reconcile the new transactions and files before switching DNS back.
