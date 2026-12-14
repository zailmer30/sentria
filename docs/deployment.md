# Deployment Guide

Sentria is a single-organization legislative management system. One deployment serves one Sanggunian. It is not multi-tenant, and the session floor is meant to keep working on the LGU local network when the public internet drops.

This guide is the production install for an on-premises Linux host (Debian or Ubuntu). PostgreSQL and Redis can come from `docker compose` or from operating-system packages. For a host with no container runtime, follow [deployment-native.md](deployment-native.md) instead. Local development stays in the [README](../README.md). Backup commands, restore drills, and incident response stay in [backup-restore.md](backup-restore.md) and [disaster-recovery.md](disaster-recovery.md).

The lockfile currently pins `laravel/framework` **v13.46.0**. Deploy with `composer install` from that lockfile. Do not run `composer update` on the server.

## What has to stay running

| Process | How it runs | Why |
| --- | --- | --- |
| Nginx | distro service | TLS, PHP, WebSocket proxy |
| PHP 8.4-FPM | distro service | The application |
| PostgreSQL 17 + pgvector | distro service or the Compose file | Sessions, votes, audit, embeddings |
| Redis 7 | distro service or the Compose file | Cache, sessions, queues, Horizon |
| Horizon | systemd | Document ingest, OCR, embeddings, transcription, mail |
| Reverb | systemd | Live floor, voting, transcript |
| Inertia SSR | systemd | First HTML paint (`inertia:start-ssr`) |
| Scheduler | cron, every minute | Chamber-audio prune and session-chat purge |
| ClamAV | host daemon | Malware scan on upload. Required before go-live |

`docker-compose.yml` starts PostgreSQL, Redis, and an optional ClamAV container. It does not run the application. The Compose ClamAV service does not share its socket with PHP, so production scanning uses `clamav-daemon` on the application host.

A chamber recording computer is a separate machine. See [chamber-capture.md](chamber-capture.md).

## Network

```
Floor tablets, PO laptop, hall display, chamber PC
        │  Wi-Fi / LAN, HTTPS :443
        ▼
   Nginx (TLS)
        ├── PHP-FPM          application
        ├── 127.0.0.1:8080   Reverb (WebSocket path /app)
        └── 127.0.0.1:13714  Inertia SSR
                │
                ├── PostgreSQL 17 (session data, votes, audit, vectors)
                ├── Redis 7 (cache, session, queue)
                └── disk or NAS  storage/app/private
Public internet, only when configured: AI APIs, cloud speech-to-text, SMTP, offsite backup copy
```

Bind PostgreSQL `5432` and Redis `6379` to localhost or a private interface. Do not publish them on the floor Wi-Fi. Reverb and the SSR process listen on localhost. Nginx is the only public port.

The browser gets the Reverb host from the Vite build (`VITE_REVERB_*`). Changing the public hostname later means editing `.env` and running `npm run build` again.

Browser microphone capture needs a secure context: `https://` on the LAN name, or `http://localhost` when the capture page is opened on the capture PC itself. A bare LAN IP over HTTP will not receive microphone permission.

## Server packages

| Component | Version |
| --- | --- |
| PHP | 8.4.28 or any later **stable** 8.4 release |
| Laravel | 13.46.0 (from `composer.lock`) |
| Node.js | 22 LTS, kept installed after the build so SSR can run |
| PostgreSQL | 17 with the `vector` extension |
| Redis | 7 |
| Web server | Nginx |
| Process manager | systemd, plus cron for the scheduler |

Install **PHP 8.4.28 or a newer stable 8.4 patch**. [8.4.28](https://www.php.net/releases/8_4_28.php) (19 November 2026) is the current security release. Earlier 8.4 builds are missing fixes for PHP-FPM request smuggling ([CVE-2026-129289](https://www.php.net/ChangeLog-8.php#8.4.28)), a PHP-FPM local privilege escalation (CVE-2026-129291), and session remote code execution (CVE-2026-115560, CVE-2026-126714). Confirm the running binary before `composer install`:

```bash
php -r 'exit(version_compare(PHP_VERSION, "8.4.28", ">=") ? 0 : 1);'
php -v
```

The first command exits 0 only on 8.4.28 or newer. `composer.json` requires `~8.4.28`, so Composer refuses an older interpreter. Do not install a release candidate. PHP 8.4.29 is scheduled for 17 December 2026 and is still a candidate as of 12 December 2026; move to it after php.net publishes the stable tarball, because that release carries further memory-safety fixes.

PHP extensions: `bcmath`, `ctype`, `curl`, `dom`, `fileinfo`, `gd`, `intl`, `mbstring`, `openssl`, `pdo_pgsql`, `pgsql`, `redis`, `tokenizer`, `xml`, `zip`.

Document intake also needs these binaries on `PATH` for the PHP user:

| Binary | Package (Debian/Ubuntu) | Used for |
| --- | --- | --- |
| `tesseract` | `tesseract-ocr`, plus `tesseract-ocr-eng` and `tesseract-ocr-fil` | Scanned PDFs (`OCR_DRIVER=tesseract`) |
| `pdftoppm` | `poppler-utils` | Rendering scanned pages |
| `pdftotext`, `pdfinfo` | `poppler-utils` | Text PDFs and page counts |
| `pg_dump`, `psql` | `postgresql-client-17` | `sentria:backup` and `sentria:backup-restore` |
| `clamd` | `clamav-daemon` | Upload scanning |

A small Sanggunian can start with the database on the same host: 4 vCPU and 8 GB RAM covers PHP-FPM, up to ten Horizon workers (128 MB each in `config/horizon.php`), Reverb, and the SSR Node process. Move PostgreSQL to its own host when the archive or the number of floor tablets grows. Put `storage/app/private` on a volume sized for the ordinance archive plus chamber audio (raw audio is pruned after `CHAMBER_AUDIO_RETENTION_DAYS`, default 30). Backups copy that tree, so the backup disk needs room for the retention window (`SENTRIA_BACKUP_RETENTION_DAYS`, default 30).

## 1. Database and Redis

**Containers** (same images as CI):

```bash
docker compose up -d
```

The Postgres image runs `docker/postgres/init.sql`, which creates the `vector` extension. The published passwords in `docker-compose.yml` are for local use. On a shared server, change `POSTGRES_PASSWORD`, set `DB_PASSWORD` to match, and set a `REDIS_PASSWORD`.

**Packages** on the host:

```bash
sudo -u postgres psql -c "CREATE USER sentria WITH PASSWORD 'replace-me';"
sudo -u postgres psql -c "CREATE DATABASE sentria OWNER sentria;"
sudo -u postgres psql -d sentria -c "CREATE EXTENSION IF NOT EXISTS vector;"
```

The application user should own the database so migrations can create the append-only triggers on `votes` and `audit_logs`. It does not need to be a superuser after `vector` exists.

Redis should require a password and listen on `127.0.0.1`.

## 2. Application checkout

```bash
sudo mkdir -p /var/www/sentria
sudo chown "$USER":www-data /var/www/sentria
git clone <repository-url> /var/www/sentria
cd /var/www/sentria
git checkout <release-tag>
```

Deploy a tag or a commit you have already built in CI. The GitHub Actions workflow runs Pint, Larastan, ESLint, Prettier, TypeScript, Pest, and `npm run build`.

## 3. Environment

```bash
cp .env.example .env
php artisan key:generate
```

`key:generate` runs once, on the first install. Later deploys keep the same `APP_KEY`. Losing it invalidates encrypted sessions and other encrypted payloads.

Production values that differ from `.env.example`:

```env
APP_ENV=production
APP_DEBUG=false
APP_URL=https://sentria.lgu.example

SESSION_DRIVER=redis
SESSION_SECURE_COOKIE=true
SESSION_ENCRYPT=true
SESSION_SAME_SITE=lax

CACHE_STORE=redis
QUEUE_CONNECTION=redis
BROADCAST_CONNECTION=reverb

DB_CONNECTION=pgsql
DB_HOST=127.0.0.1
DB_PORT=5432
DB_DATABASE=sentria
DB_USERNAME=sentria
DB_PASSWORD=replace-me

REDIS_CLIENT=phpredis
REDIS_HOST=127.0.0.1
REDIS_PASSWORD=replace-me
REDIS_PORT=6379

# Public WebSocket endpoint. Baked into the frontend by `npm run build`.
REVERB_APP_ID=sentria
REVERB_APP_KEY=replace-with-a-long-random-key
REVERB_APP_SECRET=replace-with-a-long-random-secret
REVERB_HOST=sentria.lgu.example
REVERB_PORT=443
REVERB_SCHEME=https
REVERB_SERVER_HOST=127.0.0.1
REVERB_SERVER_PORT=8080

VITE_REVERB_APP_KEY="${REVERB_APP_KEY}"
VITE_REVERB_HOST="${REVERB_HOST}"
VITE_REVERB_PORT="${REVERB_PORT}"
VITE_REVERB_SCHEME="${REVERB_SCHEME}"

SENTRIA_ORG_NAME="Sangguniang Bayan"
SENTRIA_ORG_SHORT_NAME="SB"
SENTRIA_ORG_LOCALITY="Municipality of Example"

# LGU mail relay. The Mailtrap sandbox in .env.example is for development.
MAIL_MAILER=smtp
MAIL_HOST=smtp.lgu.example
MAIL_PORT=587
MAIL_USERNAME=
MAIL_PASSWORD=
MAIL_FROM_ADDRESS="no-reply@lgu.example"
MAIL_FROM_NAME="${APP_NAME}"

MALWARE_SCANNER=clamav
CLAMAV_SOCKET=/var/run/clamav/clamd.ctl

FILESYSTEM_DISK=local
AI_ENABLED=false
TRANSCRIPTION_DRIVER=null

SENTRIA_RPO_MINUTES=60
SENTRIA_RTO_MINUTES=240
```

`SESSION_SAME_SITE=strict` is appropriate when every flow, including password reset links, stays on this host.

Leave `AI_ENABLED=false` until a provider, model, and data-processing review are in place. Keys stay in this file. They are never sent to the browser. Speech-to-text is separate from chat: `TRANSCRIPTION_DRIVER=null` until ICT chooses a driver. Cloud drivers (Groq Whisper, ElevenLabs) send chamber audio off the premises and need a DPO review. A local Qwen3-ASR endpoint stays on the LAN. See [chamber-capture.md](chamber-capture.md).

`FILESYSTEM_DISK=local` stores legislative files under `storage/app/private`, outside the web root. Use `s3` only for an S3-compatible store the LGU controls, and set `AWS_*` from `.env.example`.

Electronic voting is advisory until the Sanggunian adopts it. The flag is `SENTRIA_ELECTRONIC_VOTING_BINDING` (default `false`). Image uploads are not digital signatures (`SENTRIA_ELECTRONIC_SIGNATURES_ENABLED=false`).

## 4. Build and migrate

```bash
composer install --no-dev --optimize-autoloader
npm ci
npm run build
```

`npm run build` runs `vite build` and `vite build --ssr`. The SSR bundle is written under `bootstrap/ssr/`. `php artisan inertia:start-ssr` detects it. Inertia expects that process because `INERTIA_SSR_ENABLED` defaults to true.

PHP-FPM does not load `config/php/conf.d/99-uploads.ini` (that file is only on the `composer run dev` scan path). Set the FPM pool, or a drop-in under `/etc/php/8.4/fpm/conf.d/`, to match it:

```ini
upload_max_filesize = 256M
post_max_size = 256M
```

Those limits sit above the legislation import cap (`SENTRIA_IMPORT_ZIP_MAX_KB`, default 200 MB) and the document upload cap (`SENTRIA_MAX_UPLOAD_KB`, default 50 MB). Reload PHP-FPM after editing them.

```bash
php artisan migrate --force
php artisan db:seed --class=RolePermissionSeeder --force
php artisan db:seed --class=PermissionMatrixSeeder --force
php artisan storage:link
php artisan config:cache
php artisan route:cache
php artisan view:cache
php artisan sentria:check-indexes
```

Seed the two role classes only. `php artisan migrate --seed` and `DatabaseSeeder` insert the demo accounts from the README, all with the password `password`. `MarketingDemoSeeder` is for the marketing film. Neither belongs on a production database.

Create the first administrator (replace the name, email, and password):

```bash
php artisan tinker
```

```php
$user = App\Models\User::create([
    'first_name' => 'ICT',
    'last_name' => 'Administrator',
    'display_name' => 'ICT Administrator',
    'email' => 'ict@lgu.example',
    'password' => 'replace-with-a-long-password',
    'is_active' => true,
    'is_seated_member' => false,
    'locale' => 'en',
]);
$user->assignRole('system-administrator');
```

Registration is closed. Further accounts are created in the app by a system administrator. The eight roles are `system-administrator`, `secretariat`, `presiding-officer`, `board-member`, `committee-chair`, `committee-member`, `legal-technical-reviewer`, and `public-user`.

Ownership:

```bash
sudo chown -R www-data:www-data storage bootstrap/cache
sudo find /var/www/sentria -type d -exec chmod 755 {} \;
sudo find /var/www/sentria -type f -exec chmod 644 {} \;
sudo chmod -R ug+rwx storage bootstrap/cache
sudo chmod 640 .env
```

The deploy user needs to be in the `www-data` group to run later releases. `.env` stays readable by the PHP user and unreadable by others.

## 5. Nginx

`/etc/nginx/sites-available/sentria`:

```nginx
server {
    listen 443 ssl http2;
    server_name sentria.lgu.example;
    root /var/www/sentria/public;

    ssl_certificate     /etc/ssl/sentria/fullchain.pem;
    ssl_certificate_key /etc/ssl/sentria/privkey.pem;

    add_header Strict-Transport-Security "max-age=31536000; includeSubDomains" always;

    client_max_body_size 256M;
    index index.php;

    location / {
        try_files $uri $uri/ /index.php?$query_string;
    }

    location /app {
        proxy_http_version 1.1;
        proxy_set_header Host $http_host;
        proxy_set_header Scheme $scheme;
        proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;
        proxy_set_header X-Forwarded-Proto $scheme;
        proxy_set_header Upgrade $http_upgrade;
        proxy_set_header Connection "Upgrade";
        proxy_read_timeout 60s;
        proxy_pass http://127.0.0.1:8080;
    }

    location ~ \.php$ {
        include snippets/fastcgi-php.conf;
        fastcgi_pass unix:/run/php/php8.4-fpm.sock;
        fastcgi_param HTTPS on;
    }

    location ~ /\.(?!well-known).* {
        deny all;
    }
}

server {
    listen 80;
    server_name sentria.lgu.example;
    return 301 https://$host$request_uri;
}
```

`/app` is the Reverb WebSocket path. Application routes, including `/broadcasting/auth`, stay on PHP-FPM. The application also sends its own security headers (`App\Http\Middleware\SecurityHeaders`); HSTS belongs at the proxy as well so it is present on redirects.

Install the certificate the LGU uses (internal CA or a public CA). Floor tablets must trust that CA or the service worker and the microphone will fail.

## 6. systemd

`/etc/systemd/system/sentria-horizon.service`:

```ini
[Unit]
Description=Sentria queue (Horizon)
After=network.target redis.service postgresql.service

[Service]
User=www-data
Group=www-data
Restart=always
RestartSec=3
WorkingDirectory=/var/www/sentria
ExecStart=/usr/bin/php /var/www/sentria/artisan horizon

[Install]
WantedBy=multi-user.target
```

`/etc/systemd/system/sentria-reverb.service`:

```ini
[Unit]
Description=Sentria WebSocket (Reverb)
After=network.target

[Service]
User=www-data
Group=www-data
Restart=always
RestartSec=3
WorkingDirectory=/var/www/sentria
ExecStart=/usr/bin/php /var/www/sentria/artisan reverb:start

[Install]
WantedBy=multi-user.target
```

`/etc/systemd/system/sentria-ssr.service`:

```ini
[Unit]
Description=Sentria Inertia SSR
After=network.target

[Service]
User=www-data
Group=www-data
Restart=always
RestartSec=3
WorkingDirectory=/var/www/sentria
ExecStart=/usr/bin/php /var/www/sentria/artisan inertia:start-ssr

[Install]
WantedBy=multi-user.target
```

```bash
sudo systemctl daemon-reload
sudo systemctl enable --now sentria-horizon sentria-reverb sentria-ssr
```

Horizon's dashboard is `/horizon`. In production the gate allows System Administrator and Secretariat (`app/Providers/HorizonServiceProvider.php`).

To render only in the browser, set `INERTIA_SSR_ENABLED=false`, rebuild config cache, and do not start `sentria-ssr`. Leave it on unless you have a reason to drop the Node process: the build already produces the bundle.

### Scheduler

```cron
* * * * * www-data cd /var/www/sentria && php artisan schedule:run >> /dev/null 2>&1
```

`routes/console.php` registers two daily tasks:

- `sentria:prune-chamber-audio` deletes raw chamber audio older than `CHAMBER_AUDIO_RETENTION_DAYS`. Transcript text is kept.
- `sentria:purge-session-chat` deletes expired session chat.

Backup and audit verification are not in that schedule. Add them as their own cron entries so a failure is visible:

```cron
30 1 * * * www-data cd /var/www/sentria && php artisan sentria:backup >> /var/log/sentria-backup.log 2>&1
0 2 * * 0  www-data cd /var/www/sentria && php artisan audit:verify-chain >> /var/log/sentria-audit.log 2>&1
```

Copy `storage/app/backups/` off the host. The procedure and the restore drill are in [backup-restore.md](backup-restore.md). `pg_dump` must be on the PATH of `www-data`, because that is who runs the command.

### Workers and long transcription

`config/horizon.php` gives the production supervisor a 60 second timeout and one try. Redis releases an in-flight job after `REDIS_QUEUE_RETRY_AFTER` (default 90 seconds). Cloud speech-to-text is allowed `TRANSCRIPTION_TIMEOUT` seconds (default 120). A chamber chunk that waits longer than the Horizon timeout is killed, then retried.

Before turning transcription on, set the Horizon supervisor `timeout` and `REDIS_QUEUE_RETRY_AFTER` above `TRANSCRIPTION_TIMEOUT`. `retry_after` stays higher than the job timeout so a slow chunk is not handed to a second worker while the first is still running. Then `php artisan config:cache` and `sudo systemctl restart sentria-horizon`.

## 7. ClamAV

```bash
sudo apt install clamav-daemon
sudo systemctl enable --now clamav-daemon
sudo freshclam
```

`MALWARE_SCANNER=clamav` and `CLAMAV_SOCKET=/var/run/clamav/clamd.ctl`. The PHP user must be able to read and write that socket (on Debian, add `www-data` to the `clamav` group). `SENTRIA_BLOCK_ON_SCAN_FAILURE` defaults to true: if `clamd` is down, uploads stop. That is the intended production behavior.

Confirm with a small PDF upload while `tail -f storage/logs/laravel.log` is running. A rejected test file should fail closed.

## 8. Smoke test

Run this before the first real session, and again after every release.

1. `curl -fsS https://sentria.lgu.example/up` returns HTTP 200.
2. Sign in as the administrator. `APP_DEBUG` is off (the error page must not show a stack trace).
3. Open `/horizon` and confirm the supervisor is running.
4. Open `/admin/monitoring`.
5. Upload a one-page PDF and confirm the queue moves it out of processing. `php artisan queue:failed` stays empty.
6. Open a draft session on a floor tablet. The agenda updates without a reload (Reverb). If it does not, the tablet cannot reach `wss://sentria.lgu.example/app`.
7. `php artisan sentria:check-indexes` reports the pgvector HNSW index on `document_embeddings.embedding`.
8. `php artisan audit:verify-chain` reports an intact chain.
9. `php artisan sentria:backup` writes `storage/app/backups/{timestamp}/` with `db/database.sql`, `documents/`, and `manifest.json`.
10. Unpublished portal records return 404. Confirm on a document that has not been published.

Then complete [validation-checklist-ict-legal-records-dpo.md](validation-checklist-ict-legal-records-dpo.md) with ICT, the secretariat, records, and the data protection officer.

## 9. Releasing an update

```bash
cd /var/www/sentria
git fetch
git checkout <release-tag>
composer install --no-dev --optimize-autoloader
npm ci
npm run build
php artisan migrate --force
php artisan config:cache
php artisan route:cache
php artisan view:cache
php artisan horizon:terminate
sudo systemctl restart sentria-reverb sentria-ssr
php artisan sentria:check-indexes
```

`horizon:terminate` asks the master to exit after the current jobs finish. `Restart=always` on the unit starts it again on the new code. Take a backup before a migration that touches `votes` or `audit_logs`. Those tables are append-only at the database. A bad migration is a restore, not an in-place edit.

`php artisan down` puts the site in maintenance. Floor tablets keep whatever the service worker already cached. Bring it back with `php artisan up` before the session starts.

## Production checklist

- [ ] `php -v` is 8.4.28 or a later stable 8.4 release, and `php -r 'exit(version_compare(PHP_VERSION, "8.4.28", ">=") ? 0 : 1);'` exits 0
- [ ] `APP_ENV=production`, `APP_DEBUG=false`, `APP_URL` is the https name
- [ ] `SESSION_SECURE_COOKIE=true`, sessions in Redis
- [ ] TLS certificate trusted by floor tablets; HTTP redirects to HTTPS
- [ ] Reverb reachable at `wss://<APP_URL host>/app`, and the Vite build used that host
- [ ] Horizon, Reverb, SSR, and the scheduler are enabled and survive a reboot
- [ ] `MALWARE_SCANNER=clamav` and a failed scanner blocks uploads
- [ ] PHP and Nginx allow 256M uploads
- [ ] `tesseract`, `pdftoppm`, `pdftotext`, `pdfinfo`, `pg_dump` exist for `www-data`
- [ ] Demo seeders were not applied; the administrator password is not `password`
- [ ] PostgreSQL and Redis are not reachable from the floor Wi-Fi
- [ ] `.env` is mode `640`, secrets are not in git
- [ ] Document files are under `storage/app/private` (or the LGU object store)
- [ ] Nightly `sentria:backup`, weekly `audit:verify-chain`, offsite copy of `storage/app/backups/`
- [ ] One restore drill recorded on `/admin/monitoring`
- [ ] AI and cloud transcription left off until the DPO review, or pointed at a LAN endpoint
- [ ] Validation checklist signed

## Related

- [deployment-native.md](deployment-native.md) — PostgreSQL, Redis, and ClamAV from apt, with no container runtime
- [architecture.md](architecture.md)
- [security-architecture.md](security-architecture.md)
- [backup-restore.md](backup-restore.md)
- [disaster-recovery.md](disaster-recovery.md)
- [chamber-capture.md](chamber-capture.md)
- [manuals/administrator.md](manuals/administrator.md)
- [validation-checklist-ict-legal-records-dpo.md](validation-checklist-ict-legal-records-dpo.md)
