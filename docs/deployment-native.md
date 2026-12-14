# Native package deployment

Sentria is a single-organization legislative management system. One deployment serves one Sanggunian. The session floor is meant to keep working on the LGU local network when the public internet drops.

This guide installs every process from Debian or Ubuntu packages and runs it under systemd. There is no container runtime. PostgreSQL 17, Redis, ClamAV, Nginx, and Laravel Octane (Swoole) are ordinary host services. The container path for PostgreSQL and Redis is in [deployment.md](deployment.md). Backup commands and incident response stay in [backup-restore.md](backup-restore.md) and [disaster-recovery.md](disaster-recovery.md).

Commands below assume Ubuntu 24.04 or Debian 12 (or newer) on amd64, with `sudo`. Ubuntu 24.04 and Debian 12 do not ship PHP 8.4 or PostgreSQL 17 in the default archives, so those two come from the upstream archives named in the steps. If a newer release already offers these versions, install the distro packages and skip the extra repository.

The lockfile currently pins `laravel/framework` **v13.46.0**. Deploy with `composer install` from that lockfile. Leave `composer update` off the server.

## What has to stay running

| Process | systemd unit | Why |
| --- | --- | --- |
| Nginx | `nginx` | TLS, static files, proxy to Octane and Reverb |
| Octane (Swoole) | `sentria-octane` | The application, on `127.0.0.1:8000` |
| PostgreSQL 17 + pgvector | `postgresql` | Sessions, votes, audit, embeddings |
| Redis 7 | `redis-server` | Cache, sessions, queues, Horizon |
| ClamAV | `clamav-daemon` | Malware scan on upload |
| Horizon | `sentria-horizon` | Document ingest, OCR, embeddings, transcription, mail |
| Reverb | `sentria-reverb` | Live floor, voting, transcript |
| Inertia SSR | `sentria-ssr` | First HTML paint (`inertia:start-ssr`) |
| Scheduler | cron, every minute | Chamber-audio prune and session-chat purge |

A chamber recording computer is a separate machine. See [chamber-capture.md](chamber-capture.md).

## Network

```
Floor tablets, PO laptop, hall display, chamber PC
        │  Wi-Fi / LAN, HTTPS :443
        ▼
   Nginx (TLS)
        ├── 127.0.0.1:8000   Octane / Swoole (HTTP)
        ├── 127.0.0.1:8080   Reverb (WebSocket path /app)
        └── 127.0.0.1:13714  Inertia SSR
                │
                ├── PostgreSQL 17 on 127.0.0.1:5432
                ├── Redis 7 on 127.0.0.1:6379
                └── disk or NAS  storage/app/private
Public internet, only when configured: AI APIs, cloud speech-to-text, SMTP, offsite backup copy
```

PostgreSQL, Redis, Octane, Reverb, and the SSR process listen on localhost. Nginx is the only service on a floor-facing port. Open TCP 80 and 443 in the host firewall. Leave 5432, 6379, 8000, 8080, and 13714 closed to the LAN.

The browser gets the Reverb host from the Vite build (`VITE_REVERB_*`). Changing the public hostname later means editing `.env` and running `npm run build` again.

Browser microphone capture needs a secure context: `https://` on the LAN name, or `http://localhost` when the capture page is opened on the capture PC itself. A bare LAN IP over HTTP will not receive microphone permission.

## Sizing

A small Sanggunian can start with the database on the same host: 4 vCPU and 8 GB RAM covers PHP-FPM, up to ten Horizon workers (128 MB each in `config/horizon.php`), Reverb, and the SSR Node process. Move PostgreSQL to its own host when the archive or the number of floor tablets grows. Put `storage/app/private` on a volume sized for the ordinance archive plus chamber audio (raw audio is pruned after `CHAMBER_AUDIO_RETENTION_DAYS`, default 30). Backups copy that tree, so the backup disk needs room for the retention window (`SENTRIA_BACKUP_RETENTION_DAYS`, default 30).

On disk, plan for:

| Path | Contents |
| --- | --- |
| `/var/lib/postgresql/17/main` | Database cluster |
| `/var/lib/redis` | Redis dump |
| `/var/lib/clamav` | Virus definitions |
| `/var/www/sentria/storage` | Documents, logs, backup artifacts |

## 1. Base packages

```bash
sudo apt update
sudo apt install -y \
  ca-certificates curl gnupg unzip git acl \
  nginx \
  redis-server \
  tesseract-ocr tesseract-ocr-eng tesseract-ocr-fil \
  poppler-utils \
  clamav-daemon clamav-freshclam
```

`poppler-utils` provides `pdftotext`, `pdfinfo`, and `pdftoppm`. Confirm Redis is 7 or newer:

```bash
redis-server --version
```

If that prints 6.x, this host's archive is too old. Use a release that ships Redis 7 (Ubuntu 24.04 and Debian 12 both do).

## 2. PHP 8.4.28

The package to install is still named `php8.4`. The patch level has to be **8.4.28 or a newer stable 8.4 release**. [PHP 8.4.28](https://www.php.net/releases/8_4_28.php) (19 November 2026) is the current security release. Builds before it are missing fixes for PHP-FPM request smuggling ([CVE-2026-129289](https://www.php.net/ChangeLog-8.php#8.4.28)), a PHP-FPM local privilege escalation (CVE-2026-129291), and session remote code execution (CVE-2026-115560, CVE-2026-126714). `composer.json` requires `~8.4.28`, so Composer will not install Sentria on an older interpreter.

Do not install a release candidate. PHP 8.4.29 is scheduled for 17 December 2026 and is still a candidate as of 12 December 2026. Upgrade to it after php.net publishes the stable packages. That release includes further memory-safety fixes on top of 8.4.28.

Ubuntu and Debian both install PHP from [packages.sury.org](https://packages.sury.org/php/). The Launchpad archive `ppa:ondrej/php` was frozen on 20 November 2026. It still contains 8.4.28, and it will not publish later security releases. `apt update` also stops on that archive because its label changed to "PPA for PHP (deprecated)".

```bash
curl -sSLf https://packages.sury.org/php/README.txt | sudo bash
```

That adds the signed `php.sources` entry for this release's codename and refreshes the package lists. Install the `php8.4-*` packages by name. The unversioned `php` package on this archive follows the newest branch, which is 8.6 and is outside Sentria's `~8.4.28` constraint.

```bash
sudo apt install -y \
  php8.4-fpm php8.4-cli php8.4-pgsql php8.4-redis \
  php8.4-mbstring php8.4-xml php8.4-curl php8.4-gd \
  php8.4-zip php8.4-bcmath php8.4-intl php8.4-readline php8.4-opcache \
  php8.4-swoole

php8.4 -m | grep -E 'pdo_pgsql|pgsql|redis|mbstring|gd|zip|bcmath|intl|curl|swoole'
php8.4 -r 'exit(version_compare(PHP_VERSION, "8.4.28", ">=") ? 0 : 1);'
php8.4 -v
```

Each extension name should print, and the version check must exit 0. Stop if it does not. `apt-cache policy php8.4-cli` has to show an installed version of `8.4.28` or newer, and the candidate line must come from `packages.sury.org`. A lower candidate means the package lists are stale: run `sudo apt update` and install again. A version string that contains `RC` is not a production build.

A host that already added `ppa:ondrej/php` has to leave it before the next security update will install. Accept the label change once so apt can see the migration package, switch repositories, then upgrade. The new package revision sorts lower than the old PPA revision, so apt treats a newer build as a downgrade unless told otherwise:

```bash
sudo apt-get update --allow-releaseinfo-change-label
sudo apt-get install -y debsuryorg-repository-php
sudo add-apt-repository --remove -y ppa:ondrej/php
sudo apt-get update
sudo apt-get install -y --allow-downgrades \
  php8.4-fpm php8.4-cli php8.4-pgsql php8.4-redis \
  php8.4-mbstring php8.4-xml php8.4-curl php8.4-gd \
  php8.4-zip php8.4-bcmath php8.4-intl php8.4-readline php8.4-opcache \
  php8.4-swoole
sudo update-alternatives --set php /usr/bin/php8.4
php8.4 -r 'exit(version_compare(PHP_VERSION, "8.4.28", ">=") ? 0 : 1);'
```

Limit that install to the `php8.4-*` names. A full `apt upgrade` from this archive can move the unversioned `php` package onto 8.6.

Point the `php` command at this binary so Composer, cron, and artisan agree:

```bash
sudo update-alternatives --set php /usr/bin/php8.4
php -v
```

Octane workers are PHP CLI processes, so they do not read the FPM pool. `config/php/conf.d/99-uploads.ini` in the repository is only on the `composer run dev` scan path. Legislation import allows a 200 MB zip (`SENTRIA_IMPORT_ZIP_MAX_KB`) and document upload allows 50 MB (`SENTRIA_MAX_UPLOAD_KB`). Write the limits where the CLI binary scans:

```bash
sudo tee /etc/php/8.4/cli/conf.d/99-sentria.ini >/dev/null <<'EOF'
upload_max_filesize = 256M
post_max_size = 256M
memory_limit = 512M
max_execution_time = 120
EOF
```

Swoole also caps the HTTP body with `package_max_length` in `config/octane.php` (256 MB). Nginx `client_max_body_size` must match.

## 3. Node.js 22 and Composer

Node stays installed after the build. Inertia SSR runs the bundle with `node`.

```bash
curl -fsSL https://deb.nodesource.com/setup_22.x | sudo -E bash -
sudo apt install -y nodejs
node -v
npm -v
```

`node -v` should report v22.

Swoole 6 is the HTTP server Octane runs. PHP 8.4 does not load Swoole 5. The package from packages.sury.org is `php8.4-swoole` (6.3.0 as of this writing). Install it for the same PHP binary that systemd will call:

```bash
sudo apt install -y php8.4-swoole
php8.4 -m | grep -i swoole
php8.4 -r 'echo "swoole ".swoole_version(), "\n";'
```

The module line must print `swoole`, and the version must be 6 or newer. The extension ini lands in `/etc/php/8.4/cli/conf.d/`. Octane reads that CLI configuration, not the FPM pool.

```bash
curl -fsSL https://getcomposer.org/installer -o /tmp/composer-setup.php
sudo php8.4 /tmp/composer-setup.php --install-dir=/usr/local/bin --filename=composer
rm /tmp/composer-setup.php
composer --version
```

## 4. PostgreSQL 17 and pgvector

The PostgreSQL Global Development Group archive supplies version 17 and the matching `pgvector` package.

```bash
sudo apt install -y postgresql-common
sudo /usr/share/postgresql-common/pgdg/apt.postgresql.org.sh -y
sudo apt install -y postgresql-17 postgresql-client-17 postgresql-17-pgvector
sudo systemctl enable --now postgresql
```

If another PostgreSQL major version is already installed, clusters can land on different ports. Confirm 17 owns `5432`:

```bash
pg_lsclusters
```

`17/main` should show port `5432` and status `online`. If an older cluster holds 5432, stop that cluster (`sudo pg_dropcluster` only after its data is expendable) or point `DB_PORT` at the port `pg_lsclusters` prints for 17.

Keep the server on localhost. In `/etc/postgresql/17/main/postgresql.conf`:

```
listen_addresses = 'localhost'
```

In `/etc/postgresql/17/main/pg_hba.conf`, local TCP uses a password and the socket stays peer authentication for the `postgres` OS user:

```
local   all             postgres                                peer
local   all             all                                     peer
host    all             all             127.0.0.1/32            scram-sha-256
host    all             all             ::1/128                 scram-sha-256
```

```bash
sudo systemctl reload postgresql
```

Create the application role and database. The role owns the database so migrations can install the append-only triggers on `votes` and `audit_logs`. It does not need superuser after `vector` exists. Replace the password:

```bash
sudo -u postgres psql <<'SQL'
CREATE USER sentria WITH PASSWORD 'replace-me';
CREATE DATABASE sentria OWNER sentria;
SQL
sudo -u postgres psql -d sentria -c "CREATE EXTENSION IF NOT EXISTS vector;"
sudo -u postgres psql -d sentria -c "SELECT extname, extversion FROM pg_extension WHERE extname = 'vector';"
```

The last query returns one row. Check the password path Sentria will use:

```bash
PGPASSWORD='replace-me' psql -h 127.0.0.1 -U sentria -d sentria -c 'SELECT version();'
```

`postgresql-client-17` provides `pg_dump` and `psql`. `sentria:backup` and `sentria:backup-restore` call those binaries, and the PHP user (`www-data`) must be able to find them on `PATH`. `/usr/bin` is already on that path after this package install.

## 5. Redis

Edit `/etc/redis/redis.conf`:

```
bind 127.0.0.1 -::1
protected-mode yes
requirepass replace-me
supervised systemd
```

`replace-me` is the same value you will put in `REDIS_PASSWORD`. Avoid `#` and spaces in the password, or quote it the way `redis.conf` expects.

```bash
sudo systemctl enable --now redis-server
sudo systemctl restart redis-server
redis-cli -a 'replace-me' --no-auth-warning ping
```

The reply is `PONG`. A connection without the password is rejected.

## 6. ClamAV

Fresh definitions before the daemon, then allow PHP to use the local socket:

```bash
sudo systemctl stop clamav-freshclam
sudo freshclam
sudo systemctl start clamav-freshclam
sudo systemctl enable --now clamav-daemon
sudo adduser www-data clamav
sudo systemctl restart php8.4-fpm
ls -l /var/run/clamav/clamd.ctl
```

The socket group is `clamav`. Debian ships it group-writable. `MALWARE_SCANNER=clamav` and `CLAMAV_SOCKET=/var/run/clamav/clamd.ctl` (that path and `/run/clamav/clamd.ctl` are the same directory). `SENTRIA_BLOCK_ON_SCAN_FAILURE` defaults to true: if `clamd` is down, uploads stop.

## 7. Application checkout

```bash
sudo mkdir -p /var/www/sentria
sudo chown "$USER":www-data /var/www/sentria
sudo usermod -aG www-data "$USER"
git clone <repository-url> /var/www/sentria
cd /var/www/sentria
git checkout <release-tag>
```

Log out and back in if the new group membership is not visible yet (`id` should list `www-data`). Deploy a tag or a commit CI has already built. The GitHub Actions workflow runs Pint, Larastan, ESLint, Prettier, TypeScript, Pest, and `npm run build`.

```bash
cp .env.example .env
php8.4 artisan key:generate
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
OCTANE_SERVER=swoole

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
OCR_DRIVER=tesseract
OCR_TESSERACT_BIN=/usr/bin/tesseract
OCR_PDFTOPPM_BIN=/usr/bin/pdftoppm

AI_ENABLED=false
TRANSCRIPTION_DRIVER=null

SENTRIA_RPO_MINUTES=60
SENTRIA_RTO_MINUTES=240
```

`SESSION_SAME_SITE=strict` is appropriate when every flow, including password reset links, stays on this host.

`DB_PASSWORD` matches the PostgreSQL role. `REDIS_PASSWORD` matches `requirepass`. The Mailtrap sandbox in `.env.example` is for development. Point `MAIL_*` at the LGU mail relay.

Leave `AI_ENABLED=false` until a provider, model, and data-processing review are in place. Keys stay in this file. They are never sent to the browser. Speech-to-text is separate from chat: `TRANSCRIPTION_DRIVER=null` until ICT chooses a driver. Cloud drivers (Groq Whisper, ElevenLabs) send chamber audio off the premises and need a DPO review. A local Qwen3-ASR endpoint stays on the LAN. See [chamber-capture.md](chamber-capture.md).

`FILESYSTEM_DISK=local` stores legislative files under `storage/app/private`, outside the web root. Use `s3` only for an S3-compatible store the LGU controls, and set `AWS_*` from `.env.example`.

Electronic voting is advisory until the Sanggunian adopts it. The flag is `SENTRIA_ELECTRONIC_VOTING_BINDING` (default `false`). Image uploads are not digital signatures (`SENTRIA_ELECTRONIC_SIGNATURES_ENABLED=false`).

Build and migrate:

```bash
composer install --no-dev --optimize-autoloader
npm ci
npm run build
php8.4 artisan migrate --force
php8.4 artisan db:seed --class=RolePermissionSeeder --force
php8.4 artisan db:seed --class=PermissionMatrixSeeder --force
php8.4 artisan storage:link
php8.4 artisan config:cache
php8.4 artisan route:cache
php8.4 artisan view:cache
php8.4 artisan sentria:check-indexes
```

`npm run build` runs `vite build` and `vite build --ssr`. The SSR bundle is written under `bootstrap/ssr/`. `php artisan inertia:start-ssr` detects it. Inertia expects that process because `INERTIA_SSR_ENABLED` defaults to true.

Seed the two role classes only. `php artisan migrate --seed` and `DatabaseSeeder` insert the demo accounts from the README, all with the password `password`. `MarketingDemoSeeder` is for the marketing film. Neither belongs on a production database.

Create the first administrator (replace the name, email, and password):

```bash
php8.4 artisan tinker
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
sudo chgrp www-data .env
```

`.env` stays readable by the PHP user and unreadable by others.

## 8. Nginx

`/etc/nginx/sites-available/sentria`:

```nginx
map $http_upgrade $connection_upgrade {
    default upgrade;
    ''      close;
}

server {
    listen 443 ssl http2;
    server_name sentria.lgu.example;
    root /var/www/sentria/public;

    ssl_certificate     /etc/ssl/sentria/fullchain.pem;
    ssl_certificate_key /etc/ssl/sentria/privkey.pem;

    add_header Strict-Transport-Security "max-age=31536000; includeSubDomains" always;

    client_max_body_size 256M;
    index index.php;

    location /index.php {
        try_files /not_exists @octane;
    }

    location / {
        try_files $uri $uri/ @octane;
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

    location @octane {
        set $suffix "";

        if ($uri = /index.php) {
            set $suffix ?$query_string;
        }

        proxy_http_version 1.1;
        proxy_set_header Host $http_host;
        proxy_set_header Scheme $scheme;
        proxy_set_header SERVER_PORT $server_port;
        proxy_set_header REMOTE_ADDR $remote_addr;
        proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;
        proxy_set_header X-Forwarded-Proto $scheme;
        proxy_set_header Upgrade $http_upgrade;
        proxy_set_header Connection $connection_upgrade;
        proxy_read_timeout 120s;
        proxy_send_timeout 120s;
        proxy_pass http://127.0.0.1:8000$suffix;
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

`/app` is the Reverb WebSocket path and stays on port 8080. Every other request is a static file or a proxy to Octane on `127.0.0.1:8000`. The application also sends its own security headers (`App\Http\Middleware\SecurityHeaders`). HSTS belongs at Nginx as well so it is present on redirects.

Install the certificate the LGU uses (internal CA or a public CA) at the two `ssl_certificate` paths. Floor tablets must trust that CA, or the service worker and the microphone will fail.

```bash
sudo ln -sfn /etc/nginx/sites-available/sentria /etc/nginx/sites-enabled/sentria
sudo rm -f /etc/nginx/sites-enabled/default
sudo nginx -t
sudo systemctl enable --now nginx
sudo systemctl reload nginx
```

If the host firewall is UFW:

```bash
sudo ufw allow OpenSSH
sudo ufw allow 80/tcp
sudo ufw allow 443/tcp
sudo ufw enable
```

## 9. Sentria systemd units

These units call `/usr/bin/php8.4` directly, so a later PHP package cannot take over the workers. Octane and Horizon wait until PostgreSQL and Redis are up. On Debian and Ubuntu those units are `postgresql.service` and `redis-server.service`.

`/etc/systemd/system/sentria-octane.service`:

```ini
[Unit]
Description=Sentria HTTP (Octane / Swoole)
After=network.target postgresql.service redis-server.service
Requires=redis-server.service

[Service]
User=www-data
Group=www-data
Restart=always
RestartSec=3
WorkingDirectory=/var/www/sentria
ExecStart=/usr/bin/php8.4 /var/www/sentria/artisan octane:start --server=swoole --host=127.0.0.1 --port=8000 --max-requests=500
ExecReload=/usr/bin/php8.4 /var/www/sentria/artisan octane:reload

[Install]
WantedBy=multi-user.target
```

Octane listens only on localhost. `--max-requests=500` recycles a worker after 500 requests so a leak cannot grow for the life of the process. `config/octane.php` sets `OCTANE_SERVER` default `swoole`, a 120 second request limit, and a 256 MB `package_max_length`.

`/etc/systemd/system/sentria-horizon.service`:

```ini
[Unit]
Description=Sentria queue (Horizon)
After=network.target postgresql.service redis-server.service
Requires=redis-server.service

[Service]
User=www-data
Group=www-data
Restart=always
RestartSec=3
WorkingDirectory=/var/www/sentria
ExecStart=/usr/bin/php8.4 /var/www/sentria/artisan horizon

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
ExecStart=/usr/bin/php8.4 /var/www/sentria/artisan reverb:start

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
ExecStart=/usr/bin/php8.4 /var/www/sentria/artisan inertia:start-ssr

[Install]
WantedBy=multi-user.target
```

```bash
sudo systemctl daemon-reload
sudo systemctl enable --now sentria-octane sentria-horizon sentria-reverb sentria-ssr
systemctl status sentria-octane sentria-horizon sentria-reverb sentria-ssr --no-pager
```

Horizon's dashboard is `/horizon`. In production the gate allows System Administrator and Secretariat (`app/Providers/HorizonServiceProvider.php`).

To render only in the browser, set `INERTIA_SSR_ENABLED=false`, run `php8.4 artisan config:cache`, and do not start `sentria-ssr`. Leave SSR on unless you have a reason to drop the Node process: the build already produces the bundle.

### Scheduler

```cron
* * * * * www-data cd /var/www/sentria && /usr/bin/php8.4 artisan schedule:run >> /dev/null 2>&1
```

Install that with `sudo crontab -u www-data -e`, or as a file `/etc/cron.d/sentria` (cron.d lines need a user field, which the line above has).

`routes/console.php` registers two daily tasks:

- `sentria:prune-chamber-audio` deletes raw chamber audio older than `CHAMBER_AUDIO_RETENTION_DAYS`. Transcript text is kept.
- `sentria:purge-session-chat` deletes expired session chat.

Backup and audit verification are not in that schedule. Add them as their own cron entries so a failure is visible:

```cron
30 1 * * * www-data cd /var/www/sentria && /usr/bin/php8.4 artisan sentria:backup >> /var/log/sentria-backup.log 2>&1
0 2 * * 0  www-data cd /var/www/sentria && /usr/bin/php8.4 artisan audit:verify-chain >> /var/log/sentria-audit.log 2>&1
```

```bash
sudo touch /var/log/sentria-backup.log /var/log/sentria-audit.log
sudo chown www-data:www-data /var/log/sentria-backup.log /var/log/sentria-audit.log
```

Copy `storage/app/backups/` off the host. The procedure and the restore drill are in [backup-restore.md](backup-restore.md).

### Workers and long transcription

`config/horizon.php` gives the production supervisor a 60 second timeout and one try. Redis releases an in-flight job after `REDIS_QUEUE_RETRY_AFTER` (default 90 seconds). Cloud speech-to-text is allowed `TRANSCRIPTION_TIMEOUT` seconds (default 120). A chamber chunk that waits longer than the Horizon timeout is killed, then retried.

Before turning transcription on, set the Horizon supervisor `timeout` and `REDIS_QUEUE_RETRY_AFTER` above `TRANSCRIPTION_TIMEOUT`. `retry_after` stays higher than the job timeout so a slow chunk is not handed to a second worker while the first is still running. Then `php8.4 artisan config:cache` and `sudo systemctl restart sentria-horizon`.

## 10. Smoke test

Run this before the first real session, and again after every release.

1. `systemctl is-active postgresql redis-server nginx clamav-daemon sentria-octane sentria-horizon sentria-reverb sentria-ssr` prints `active` for each. `ss -ltnp | grep 8000` shows Octane on `127.0.0.1:8000` only.
2. `curl -fsS https://sentria.lgu.example/up` returns HTTP 200.
3. Sign in as the administrator. `APP_DEBUG` is off (the error page must not show a stack trace).
4. Open `/horizon` and confirm the supervisor is running.
5. Open `/admin/monitoring`.
6. Upload a one-page PDF and confirm the queue moves it out of processing. `php8.4 artisan queue:failed` stays empty. A scanner outage must reject the upload.
7. Open a draft session on a floor tablet. The agenda updates without a reload (Reverb). If it does not, the tablet cannot reach `wss://sentria.lgu.example/app`.
8. `php8.4 artisan sentria:check-indexes` reports the pgvector HNSW index on `document_embeddings.embedding`.
9. `php8.4 artisan audit:verify-chain` reports an intact chain.
10. `php8.4 artisan sentria:backup` writes `storage/app/backups/{timestamp}/` with `db/database.sql`, `documents/`, and `manifest.json`.
11. Unpublished portal records return 404. Confirm on a document that has not been published.

Then complete [validation-checklist-ict-legal-records-dpo.md](validation-checklist-ict-legal-records-dpo.md) with ICT, the secretariat, records, and the data protection officer.

## 11. Releasing an update

```bash
cd /var/www/sentria
git fetch
git checkout <release-tag>
composer install --no-dev --optimize-autoloader
npm ci
npm run build
php8.4 artisan migrate --force
php8.4 artisan config:cache
php8.4 artisan route:cache
php8.4 artisan view:cache
php8.4 artisan horizon:terminate
php8.4 artisan octane:reload
sudo systemctl restart sentria-reverb sentria-ssr
php8.4 artisan sentria:check-indexes
```

`horizon:terminate` asks the master to exit after the current jobs finish. `Restart=always` on the unit starts it again on the new code. Take a backup before a migration that touches `votes` or `audit_logs`. Those tables are append-only at the database. A bad migration is a restore, not an in-place edit.

`php8.4 artisan down` puts the site in maintenance. Floor tablets keep whatever the service worker already cached. Bring it back with `php8.4 artisan up` before the session starts.

Package updates for PostgreSQL, Redis, PHP, Swoole, and ClamAV go through `apt` during a maintenance window, then the smoke test above. After a PHP or Swoole upgrade, restart Octane and Horizon so workers pick up the new binary: `sudo systemctl restart sentria-octane sentria-horizon`.

## Production checklist

- [ ] `APP_ENV=production`, `APP_DEBUG=false`, `APP_URL` is the https name
- [ ] `php8.4 -v` is 8.4.28 or a later stable 8.4 release (no `RC` in the version string), and the systemd units call `/usr/bin/php8.4`
- [ ] `SELECT extname FROM pg_extension` on database `sentria` includes `vector`
- [ ] PostgreSQL `listen_addresses` is `localhost`, and `psql -h 127.0.0.1` works with the Sentria password
- [ ] `redis-cli -a "$REDIS_PASSWORD" ping` returns `PONG`, and Redis is bound to localhost
- [ ] `SESSION_SECURE_COOKIE=true`, sessions in Redis
- [ ] TLS certificate trusted by floor tablets; HTTP redirects to HTTPS
- [ ] Host firewall allows 80 and 443 only
- [ ] Reverb reachable at `wss://<APP_URL host>/app`, and the Vite build used that host
- [ ] `php8.4 -m` includes `swoole` 6 or newer, and `sentria-octane` is listening on `127.0.0.1:8000`
- [ ] `postgresql`, `redis-server`, `nginx`, `clamav-daemon`, Octane, Horizon, Reverb, SSR, and cron are enabled and survive a reboot
- [ ] `www-data` is in the `clamav` group, and a stopped `clamd` blocks uploads
- [ ] CLI `upload_max_filesize` / `post_max_size`, Nginx `client_max_body_size`, and Swoole `package_max_length` all allow 256 MB
- [ ] `tesseract`, `pdftoppm`, `pdftotext`, `pdfinfo`, and `pg_dump` exist for `www-data`
- [ ] Demo seeders were not applied; the administrator password is not `password`
- [ ] `.env` is mode `640`, secrets are not in git
- [ ] Document files are under `storage/app/private` (or the LGU object store)
- [ ] Nightly `sentria:backup`, weekly `audit:verify-chain`, offsite copy of `storage/app/backups/`
- [ ] One restore drill recorded on `/admin/monitoring`
- [ ] AI and cloud transcription left off until the DPO review, or pointed at a LAN endpoint
- [ ] Validation checklist signed

## Related

- [deployment.md](deployment.md) — same application, with PostgreSQL and Redis from `docker compose`
- [architecture.md](architecture.md)
- [security-architecture.md](security-architecture.md)
- [backup-restore.md](backup-restore.md)
- [disaster-recovery.md](disaster-recovery.md)
- [chamber-capture.md](chamber-capture.md)
- [manuals/administrator.md](manuals/administrator.md)
- [validation-checklist-ict-legal-records-dpo.md](validation-checklist-ict-legal-records-dpo.md)
