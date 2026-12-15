# 1WAN Signage

A digital signage system: a Laravel web dashboard where you upload media, build playlists and broadcasts, and push them to screens, plus an Android player app that runs on TV boxes, sticks and tablets.

| Folder | What it is |
|---|---|
| `web/` | The Laravel 13 dashboard and device API (Blade views, no JavaScript build step) |
| `player-android/` | The Android player app (Kotlin) |
| `web/docs/` | Device protocol (`DEVICE_API.md`), network review, QA report |

The demo login created by `php artisan migrate --seed` (`demo@example.com` / `password`) is for local development only. Never seed a production server.

This README is the complete installation guide for the web app on Linux. For a quick local trial on Windows, macOS or Linux see [web/README.md](web/README.md).

## Table of contents

1. [How the app works, and what it needs](#1-how-the-app-works-and-what-it-needs)
2. [Install packages](#2-install-packages)
   - [Ubuntu 22.04 and 24.04](#ubuntu-2204-and-2404)
   - [Debian 12](#debian-12)
   - [RHEL, Rocky and AlmaLinux 9](#rhel-rocky-and-almalinux-9)
   - [Arch Linux](#arch-linux)
   - [openSUSE Leap](#opensuse-leap)
3. [Install Composer](#3-install-composer)
4. [Database](#4-database)
5. [Get the code and configure the app](#5-get-the-code-and-configure-the-app)
6. [File ownership and permissions](#6-file-ownership-and-permissions)
7. [PHP settings for large uploads](#7-php-settings-for-large-uploads)
8. [Web server: Nginx](#8-web-server-nginx)
9. [Web server: Apache](#9-web-server-apache)
10. [HTTPS with Certbot](#10-https-with-certbot)
11. [Firewall](#11-firewall)
12. [Smoke test](#12-smoke-test)
    - [12a. Video encoding: FFmpeg and the queue worker](#12a-video-encoding-ffmpeg-and-the-queue-worker)
13. [Updating](#13-updating)
14. [Connect the Android player](#14-connect-the-android-player)
15. [Troubleshooting](#15-troubleshooting)
16. [What was verified](#16-what-was-verified)
17. [Email setup and verification](#17-email-setup-and-verification)
18. [Users, roles and account types](#18-users-roles-and-account-types)
19. [System Update module](#19-system-update-module)

Replace `YOUR_DOMAIN` with your host name and `CHANGE_ME_STRONG_PASSWORD` with a strong password you generate yourself (for example `openssl rand -base64 24`). Every command below that starts with `sudo` is run as a normal user with sudo rights.

---

## 1. How the app works, and what it needs

- Laravel 13 on PHP 8.3 or newer (`composer.json` requires `^8.3`).
- **No Node.js or npm is needed.** The pages are plain Blade views with CSS and JavaScript already in `web/public/`. There is no Vite build to run.
- **One background job needs a queue worker: video encoding.** Every uploaded video is re-encoded for the screens in a queued job. Run the worker from cron as described in [section 12a](#12a-video-encoding-ffmpeg-and-the-queue-worker). Without it, videos stay Waiting and never reach a screen. The jobs live in the database (`QUEUE_CONNECTION=database`, the default in `.env.example`).
- Sign-up needs working outbound email (verification code and link), see [section 17](#17-email-setup-and-verification). Accounts, roles and limits are explained in [section 18](#18-users-roles-and-account-types).
- Sessions and cache use the database (`SESSION_DRIVER=database`, `CACHE_STORE=database`), so the migrations must be run.
- Uploaded media is stored on the local disk under `web/storage/app/private/media/<account id>/<uuid>`. Back up `web/storage/app/` together with the database. Screenshots and logs requested from devices go to `web/storage/app/private/device-files/`. There is no public disk and no `storage:link` is needed.
- Upload limit in the app: 2 GB per file (`web/config/signage.php`, `max_upload_kb`). The web server and PHP limits must be raised to match, see [section 7](#7-php-settings-for-large-uploads) and the web server sections.
- Allowed upload types: mp4, avi, mp3, wav, jpg, jpeg, png, gif and zip (a zip must contain `index.html` at its root). Videos are also encoded to a player profile, see [section 12a](#12a-video-encoding-ffmpeg-and-the-queue-worker).

### Requirements

| Component | Needed | Notes |
|---|---|---|
| PHP | 8.3 or newer | CLI plus PHP-FPM |
| PHP extensions | `ctype`, `curl`, `dom`, `fileinfo`, `filter`, `iconv`, `libxml`, `mbstring`, `openssl`, `pdo_mysql` (or `pdo_sqlite`), `phar`, `session`, `simplexml`, `tokenizer`, `xml`, `xmlwriter`, `zip`, `intl` | Laravel requires most of them; the app itself needs `fileinfo` (checks real file types) and `zip` (checks web uploads). **`intl` is required** (the app and Laravel's string and number formatting use it). Package names: `php-intl` or the versioned `php8.3-intl` on Debian and Ubuntu, `php-intl` on RHEL, Rocky and Alma (from the PHP module stream or Remi), `php-intl` on Arch (then enable `extension=intl`), `php8-intl` on openSUSE. Check with `php -m \| grep intl` (it must print `intl`), and restart PHP-FPM after installing. `gd` is not required |
| Composer | 2.x | Install from the official installer, section 3 |
| Web server | Nginx or Apache 2.4 | Document root is `web/public` |
| Database | SQLite (small installs) or MySQL 8 / MariaDB 10.6+ (production) | PostgreSQL is not covered here |
| Tools | `git`, `unzip`, `curl` | |

The web UI font, Poppins (SIL Open Font License), is bundled in `web/public/fonts/poppins/`, so no external font requests are made.
On most distributions several of these extensions are compiled into the base PHP package, which is why the package lists below are shorter than the table.

---

## 2. Install packages

Pick your distribution. Each subsection installs PHP, PHP-FPM, the extensions, a database server and both web servers' packages (install only the web server you will use).

### Ubuntu 22.04 and 24.04

Ubuntu 24.04 ships PHP 8.3 itself. Ubuntu 22.04 ships PHP 8.1, which is too old: add the `ondrej/php` PPA first.

```bash
# Ubuntu 22.04 only (skip on 24.04)
sudo apt update
sudo apt install -y software-properties-common
sudo add-apt-repository -y ppa:ondrej/php
```

```bash
sudo apt update
sudo apt install -y git unzip curl ca-certificates \
  php8.3-cli php8.3-fpm php8.3-common php8.3-mysql php8.3-sqlite3 \
  php8.3-mbstring php8.3-xml php8.3-curl php8.3-zip php8.3-intl \
  mariadb-server nginx          # or: apache2 libapache2-mod-fcgid  (see section 9)
```

Facts used later: web user `www-data`, FPM socket `/run/php/php8.3-fpm.sock`, FPM config `/etc/php/8.3/fpm/`, PHP-FPM service `php8.3-fpm`. MySQL 8 can be used instead of MariaDB: `sudo apt install -y mysql-server`.

### Debian 12

Debian 12 ships PHP 8.2, which is too old. Add the Sury repository (the Debian counterpart of the Ondrej PPA, same maintainer):

```bash
sudo apt update
sudo apt install -y lsb-release ca-certificates curl apt-transport-https
sudo curl -sSLo /tmp/debsuryorg-archive-keyring.deb https://packages.sury.org/debsuryorg-archive-keyring.deb
sudo dpkg -i /tmp/debsuryorg-archive-keyring.deb
sudo sh -c 'echo "deb [signed-by=/usr/share/keyrings/deb.sury.org-php.gpg] https://packages.sury.org/php/ $(lsb_release -sc) main" > /etc/apt/sources.list.d/php.list'
sudo apt update
```

```bash
sudo apt install -y git unzip curl \
  php8.3-cli php8.3-fpm php8.3-common php8.3-mysql php8.3-sqlite3 \
  php8.3-mbstring php8.3-xml php8.3-curl php8.3-zip php8.3-intl \
  mariadb-server nginx          # or: apache2
```

Same facts as Ubuntu: web user `www-data`, socket `/run/php/php8.3-fpm.sock`, config in `/etc/php/8.3/fpm/`.

### RHEL, Rocky and AlmaLinux 9

The stock PHP is too old. Use EPEL and the Remi repository and enable the `php:remi-8.3` module stream.

```bash
sudo dnf install -y epel-release
sudo dnf config-manager --set-enabled crb          # Rocky and Alma; on RHEL: sudo subscription-manager repos --enable codeready-builder-for-rhel-9-$(arch)-rpms
sudo dnf install -y https://rpms.remirepo.net/enterprise/remi-release-9.rpm
sudo dnf module reset php -y
sudo dnf module enable php:remi-8.3 -y
```

```bash
sudo dnf install -y git unzip curl policycoreutils-python-utils \
  php-cli php-fpm php-common php-mysqlnd php-pdo php-mbstring php-xml php-curl php-zip php-intl \
  mariadb-server nginx          # or: httpd (Apache, see section 9)
sudo systemctl enable --now php-fpm mariadb
```

`php-pdo` provides `pdo_sqlite`; `php-mysqlnd` provides `pdo_mysql`. Facts used later:

- The PHP-FPM pool runs as `apache` by default. **Change it to the web server's user**: edit `/etc/php-fpm.d/www.conf` and set `user` and `group` to `nginx` (for Nginx) or leave `apache` (for Apache), then set `listen.acl_users` accordingly or use `listen.owner`/`listen.group`:
  ```ini
  user = nginx
  group = nginx
  listen.owner = nginx
  listen.group = nginx
  ```
- FPM socket: `/run/php-fpm/www.sock`; extra `php.ini` files go in `/etc/php.d/`; service name `php-fpm`.
- Web user: `nginx` or `apache`.

**SELinux (enforcing by default).** Keep it enforcing and label the writable folders (run these after step 5, once the code is in `/var/www/signage`):

```bash
sudo semanage fcontext -a -t httpd_sys_rw_content_t "/var/www/signage/web/storage(/.*)?"
sudo semanage fcontext -a -t httpd_sys_rw_content_t "/var/www/signage/web/bootstrap/cache(/.*)?"
sudo semanage fcontext -a -t httpd_sys_rw_content_t "/var/www/signage/web/database(/.*)?"   # only needed for SQLite
sudo restorecon -Rv /var/www/signage/web
sudo setsebool -P httpd_can_network_connect_db 1    # PHP may connect to MySQL/MariaDB over TCP
```

`httpd_unified` is not needed. If something is still denied, see [Troubleshooting](#15-troubleshooting).

**Firewall:** see [section 11](#11-firewall) (`firewalld`).

### Arch Linux

```bash
sudo pacman -Syu --needed git unzip curl php php-fpm php-intl composer mariadb nginx    # or apache
sudo mariadb-install-db --user=mysql --basedir=/usr --datadir=/var/lib/mysql
sudo systemctl enable --now mariadb php-fpm
```

Arch builds PHP modules as shared extensions that are not all enabled. Edit `/etc/php/php.ini` and uncomment (remove the leading `;`) these lines: `extension=iconv`, `extension=pdo_mysql`, `extension=pdo_sqlite` (if you use SQLite), `extension=zip`, `extension=curl`, `extension=fileinfo`, `extension=intl`, `extension=mbstring` is built in. Check with `php -m`. Facts: web user `http`, FPM socket `/run/php-fpm/php-fpm.sock` (check `listen =` in `/etc/php/php-fpm.d/www.conf`), extra ini files in `/etc/php/conf.d/`, service `php-fpm`. Arch has no `sites-available`; put the Nginx server block in `/etc/nginx/conf.d/signage.conf` (and add `include conf.d/*.conf;` inside `http { }` of `/etc/nginx/nginx.conf` if it is missing).

### openSUSE Leap

Leap 15.6 ships PHP 8.2, which is too old. Add the PHP development repository to get 8.3 (verify the repository path for your Leap version on [download.opensuse.org](https://download.opensuse.org/repositories/devel:/languages:/php/)):

```bash
sudo zypper addrepo -f https://download.opensuse.org/repositories/devel:languages:php/15.6/devel:languages:php.repo
sudo zypper --gpg-auto-import-keys refresh
sudo zypper install -y git unzip curl \
  php8 php8-fpm php8-mysql php8-sqlite php8-mbstring php8-intl php8-xmlreader php8-xmlwriter php8-dom php8-curl php8-zip \
  php8-fileinfo php8-openssl php8-tokenizer php8-ctype php8-iconv php8-pdo \
  mariadb nginx          # or: apache2 apache2-mod_fcgid
sudo cp /etc/php8/fpm/php-fpm.conf.default /etc/php8/fpm/php-fpm.conf
sudo cp /etc/php8/fpm/php-fpm.d/www.conf.default /etc/php8/fpm/php-fpm.d/www.conf
sudo systemctl enable --now php-fpm mariadb
```

Facts: web user `wwwrun` (Apache) or `nginx` (Nginx); set `user`, `group` and the socket (`listen = /run/php-fpm/php-fpm.sock`, `listen.owner`, `listen.group`) in `/etc/php8/fpm/php-fpm.d/www.conf`; extra ini files go in `/etc/php8/conf.d/`. This distribution path is the least tested here, adjust the paths to what `php --ini` prints.

---

## 3. Install Composer

Use the official installer and verify its checksum (works on every distribution; do not use an outdated distro package of Composer):

```bash
cd /tmp
php -r "copy('https://getcomposer.org/installer', 'composer-setup.php');"
php -r "if (hash_file('sha384', 'composer-setup.php') === trim(file_get_contents('https://composer.github.io/installer.sig'))) { echo 'Installer verified'.PHP_EOL; } else { echo 'Installer corrupt'.PHP_EOL; unlink('composer-setup.php'); exit(1); }"
sudo php composer-setup.php --install-dir=/usr/local/bin --filename=composer
php -r "unlink('composer-setup.php');"
composer --version
```

If it prints `Installer corrupt`, stop and do not run the installer.

---

## 4. Database

Choose one.

### Option A: MariaDB or MySQL (recommended for production)

Secure the fresh install (set the root authentication, remove anonymous users and the test database):

```bash
sudo systemctl enable --now mariadb        # RHEL/Arch/Debian family service name; MySQL: mysql or mysqld
sudo mariadb-secure-installation           # on MySQL: sudo mysql_secure_installation
```

Create the database and a dedicated user that only has rights on it:

```bash
sudo mysql
```

```sql
CREATE DATABASE signage CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER 'signage'@'localhost' IDENTIFIED BY 'CHANGE_ME_STRONG_PASSWORD';
GRANT ALL PRIVILEGES ON signage.* TO 'signage'@'localhost';
FLUSH PRIVILEGES;
EXIT;
```

Values for `.env` (step 5):

```ini
DB_CONNECTION=mariadb        # use "mysql" if the server is MySQL 8
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=signage
DB_USERNAME=signage
DB_PASSWORD=CHANGE_ME_STRONG_PASSWORD
```

Keep the database bound to localhost (`bind-address = 127.0.0.1`, the default) and do not open port 3306 in the firewall.

### Option B: SQLite (small installs, one server)

```bash
cd /var/www/signage/web          # after step 5.1
sudo -u www-data touch database/database.sqlite     # use your web user (nginx, apache, http, wwwrun)
```

```ini
DB_CONNECTION=sqlite
DB_DATABASE=/var/www/signage/web/database/database.sqlite
```

The file **and its folder** must be writable by the web user (SQLite creates journal files next to it), see [section 6](#6-file-ownership-and-permissions). Delete the other `DB_*` lines or leave them commented. SQLite handles one writer at a time, which is fine for a few screens; use MariaDB or MySQL when many devices poll the server.

---

## 5. Get the code and configure the app

The Laravel app is in the `web` subfolder of the repository, so the web server's document root will be `/var/www/signage/web/public`.

```bash
sudo mkdir -p /var/www/signage
sudo chown "$USER":"$USER" /var/www/signage
git clone https://github.com/kevindb23/SmartPole.git /var/www/signage
cd /var/www/signage/web
```

Install the dependencies without development packages:

```bash
composer install --no-dev --optimize-autoloader
```

Create the environment file and the application key:

```bash
cp .env.example .env
php artisan key:generate
```

Edit `.env` (`nano .env`). The important values for production:

```ini
APP_NAME=1WAN
APP_ENV=production
APP_DEBUG=false
APP_URL=https://YOUR_DOMAIN

# database: see section 4 (DB_CONNECTION, DB_DATABASE and so on)

SESSION_DRIVER=database
CACHE_STORE=database
QUEUE_CONNECTION=database
LOG_LEVEL=warning
SESSION_SECURE_COOKIE=true      # only when the site is served over HTTPS
```

**Database lines must be uncommented.** In a fresh `.env` the `DB_*` lines for MySQL, MariaDB and PostgreSQL are commented out (they start with `#`) and `DB_CONNECTION` is `sqlite`. When you use MariaDB, MySQL or PostgreSQL, set `DB_CONNECTION` and remove the `#` in front of `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME` and `DB_PASSWORD`, otherwise Laravel keeps using SQLite and ignores your values.

**Plain HTTP installs (no HTTPS yet).** With `APP_ENV=production` the app builds every link and media URL with `https://`, so a site that is only served over `http://` shows broken links and the player cannot download files. For an HTTP-only install (a test server, or a LAN) set these two lines:

```ini
APP_URL=http://YOUR_SERVER_IP_OR_NAME     # the real address, with http
SIGNAGE_FORCE_HTTPS=false                 # stop forcing https links
```

Also leave `SESSION_SECURE_COOKIE` unset or `false`, because a secure cookie is never sent over plain HTTP and sign-in would silently fail. Run `php artisan config:clear` after changing `.env`. Remove `SIGNAGE_FORCE_HTTPS`, set `APP_URL` to the `https://` address and set `SESSION_SECURE_COOKIE=true` once HTTPS works (section 10). Without `SIGNAGE_FORCE_HTTPS` the app forces https only when `APP_ENV=production`.

Never commit `.env` and never share it: it contains `APP_KEY` and the database password.

Create the tables:

```bash
php artisan migrate --force
```

**Do not seed in production.** `php artisan migrate --seed` and `db:seed` create a demo administrator with a publicly known login (`demo@example.com` / `password`). Instead open `https://YOUR_DOMAIN/register` after the site is up and register. **The first account ever registered becomes the administrator** and is verified automatically (mail may not be set up yet). Everyone who registers after that is a self-registered owner who must verify their email, and cannot see the Users module. Create more administrators from the Users module, or on the server with `php artisan signage:make-admin you@example.com`. Anyone who can reach `/register` can create a self-registered account, so set up email first (section 17) and restrict access to the site if it should stay private.

Set the mail variables in `.env` (section 17) before you go live, then run `php artisan config:cache`.

Cache the configuration for speed (see the note on trusted proxies in section 10 before using it behind a load balancer):

```bash
php artisan config:cache
php artisan route:cache
php artisan view:cache
```

Check the result:

```bash
php artisan about
```

`php artisan storage:link` is not needed: the app does not use the public disk.

---

## 6. File ownership and permissions

Laravel must be able to write to `storage/` and `bootstrap/cache/` (and `database/` for SQLite). Do not use `chmod 777`.

Web user and group per distribution:

| Distribution | Web server | User:group |
|---|---|---|
| Debian, Ubuntu | Nginx or Apache | `www-data:www-data` |
| RHEL, Rocky, Alma | Nginx | `nginx:nginx` |
| RHEL, Rocky, Alma | Apache | `apache:apache` |
| Arch | both | `http:http` |
| openSUSE | Apache / Nginx | `wwwrun:www` / `nginx:nginx` |

The simplest safe layout: your deploy user owns the code, the web group can write the two folders.

```bash
WEBUSER=www-data      # change to nginx, apache, http or wwwrun
cd /var/www/signage/web
sudo chown -R "$USER":"$WEBUSER" .
sudo find . -type d -exec chmod 755 {} \;
sudo find . -type f -exec chmod 644 {} \;
sudo chmod -R ug+rwX storage bootstrap/cache
sudo find storage bootstrap/cache -type d -exec chmod 2775 {} \;     # setgid: new files keep the group
sudo chmod 640 .env
# SQLite only:
# sudo chmod -R ug+rwX database
```

Alternative with ACLs (keeps normal ownership, adds the web user explicitly):

```bash
sudo setfacl -R  -m u:$WEBUSER:rwX -m u:"$USER":rwX storage bootstrap/cache
sudo setfacl -dR -m u:$WEBUSER:rwX -m u:"$USER":rwX storage bootstrap/cache
```

If you ever run `php artisan` as root, files it creates in `storage/` become root-owned and the site starts failing with permission errors. Run artisan as your deploy user, or `sudo -u $WEBUSER php artisan ...`.

On RHEL-family systems also apply the SELinux labels from [section 2](#rhel-rocky-and-almalinux-9).

---

## 7. PHP settings for large uploads

Videos can be up to 2 GB, so PHP must allow that. Put the overrides in their own file so package updates do not overwrite them. The values follow the project's own guidance (`web/docs/NETWORK_REVIEW.md`).

```ini
; 99-signage.ini
upload_max_filesize = 2048M
post_max_size = 2100M
memory_limit = 256M
max_execution_time = 3600
max_input_time = 3600
expose_php = Off
```

Where the file goes and how to reload PHP-FPM:

| Distribution | File | Reload |
|---|---|---|
| Debian, Ubuntu | `/etc/php/8.3/fpm/conf.d/99-signage.ini` | `sudo systemctl restart php8.3-fpm` |
| RHEL, Rocky, Alma (Remi) | `/etc/php.d/99-signage.ini` | `sudo systemctl restart php-fpm` |
| Arch | `/etc/php/conf.d/99-signage.ini` | `sudo systemctl restart php-fpm` |
| openSUSE | `/etc/php8/conf.d/99-signage.ini` | `sudo systemctl restart php-fpm` |

Example (Debian and Ubuntu):

```bash
sudo tee /etc/php/8.3/fpm/conf.d/99-signage.ini >/dev/null <<'EOF'
upload_max_filesize = 2048M
post_max_size = 2100M
memory_limit = 256M
max_execution_time = 3600
max_input_time = 3600
expose_php = Off
EOF
sudo systemctl restart php8.3-fpm
```

Confirm FPM picked them up (the CLI uses a different ini): put `<?php phpinfo();` in a temporary file under `public/`, load it in a browser, and delete it again, or run `php-fpm8.3 -i | grep upload_max_filesize` (Debian family; the binary is named `php-fpm` on RHEL).

The upload and download paths stream from and to disk, so `memory_limit = 256M` is enough even for 2 GB files. Make sure the disk holding `/tmp` (PHP's upload temp directory) and `/var/www/signage/web/storage` has enough free space for the largest file twice.

---

## 8. Web server: Nginx

Install Nginx (section 2), then create the server block. Debian and Ubuntu use `sites-available`; RHEL and Arch use `conf.d`.

Debian and Ubuntu: `/etc/nginx/sites-available/signage`. RHEL and Arch: `/etc/nginx/conf.d/signage.conf`.

```nginx
server {
    listen 80;
    listen [::]:80;
    server_name YOUR_DOMAIN;

    root /var/www/signage/web/public;
    index index.php;

    charset utf-8;

    # Large uploads (the app allows 2 GB per file; PHP is set to 2100M in section 7)
    client_max_body_size 2100m;
    client_body_timeout 3600s;
    send_timeout 3600s;

    location / {
        try_files $uri $uri/ /index.php?$query_string;
    }

    location = /favicon.ico { access_log off; log_not_found off; }
    location = /robots.txt  { access_log off; log_not_found off; }

    # Static assets
    location ~* \.(css|js|png|jpg|jpeg|gif|ico|svg|woff2?)$ {
        expires 7d;
        add_header Cache-Control "public";
        access_log off;
        try_files $uri =404;
    }

    location ~ \.php$ {
        include fastcgi_params;
        fastcgi_param SCRIPT_FILENAME $realpath_root$fastcgi_script_name;
        fastcgi_param DOCUMENT_ROOT $realpath_root;
        fastcgi_pass unix:/run/php/php8.3-fpm.sock;     # see the table below
        fastcgi_read_timeout 3600s;
        fastcgi_send_timeout 3600s;
        fastcgi_buffering off;                          # stream media downloads to slow TVs
    }

    # Never serve dotfiles or the framework internals
    location ~ /\.(?!well-known).* { deny all; }
}
```

`fastcgi_pass` per distribution:

| Distribution | `fastcgi_pass` |
|---|---|
| Debian, Ubuntu | `unix:/run/php/php8.3-fpm.sock` |
| RHEL, Rocky, Alma | `unix:/run/php-fpm/www.sock` |
| Arch | `unix:/run/php-fpm/php-fpm.sock` |
| openSUSE | the `listen =` value in your `www.conf` |

Notes on buffering: with the default request buffering Nginx writes an uploaded file to its temp directory (`/var/lib/nginx/tmp` or `/var/cache/nginx`) before handing it to PHP, so that disk needs space for a full upload. Do not enable gzip for media files (the default `gzip_types` list does not include video).

Enable it and reload:

```bash
# Debian and Ubuntu
sudo ln -s /etc/nginx/sites-available/signage /etc/nginx/sites-enabled/signage
sudo rm -f /etc/nginx/sites-enabled/default
# all distributions
sudo nginx -t
sudo systemctl enable --now nginx
sudo systemctl reload nginx
```

---

## 9. Web server: Apache

Apache uses PHP-FPM through `mod_proxy_fcgi`. The project ships `web/public/.htaccess` (the standard Laravel rewrite rules), so `AllowOverride All` and `mod_rewrite` are required.

### Debian and Ubuntu

```bash
sudo apt install -y apache2
sudo a2enmod rewrite proxy_fcgi setenvif headers
sudo a2enconf php8.3-fpm
sudo a2dissite 000-default
```

Create `/etc/apache2/sites-available/signage.conf`:

```apache
<VirtualHost *:80>
    ServerName YOUR_DOMAIN
    DocumentRoot /var/www/signage/web/public

    <Directory /var/www/signage/web/public>
        AllowOverride All
        Options -Indexes +FollowSymLinks
        Require all granted
    </Directory>

    # PHP through PHP-FPM
    <FilesMatch \.php$>
        SetHandler "proxy:unix:/run/php/php8.3-fpm.sock|fcgi://localhost"
    </FilesMatch>

    # Large uploads: 2 GB files, slow connections (0 = unlimited body size)
    LimitRequestBody 0
    Timeout 3600
    ProxyTimeout 3600

    ErrorLog ${APACHE_LOG_DIR}/signage-error.log
    CustomLog ${APACHE_LOG_DIR}/signage-access.log combined
</VirtualHost>
```

```bash
sudo a2ensite signage
sudo apachectl configtest
sudo systemctl enable --now apache2
sudo systemctl reload apache2
```

### RHEL, Rocky and AlmaLinux

```bash
sudo dnf install -y httpd mod_ssl
sudo systemctl enable --now httpd php-fpm
```

The `php-fpm` package already installs `/etc/httpd/conf.d/php.conf`, which sends `.php` files to `/run/php-fpm/www.sock`. Keep the FPM pool user as `apache` (the default). Create `/etc/httpd/conf.d/signage.conf`:

```apache
<VirtualHost *:80>
    ServerName YOUR_DOMAIN
    DocumentRoot /var/www/signage/web/public

    <Directory /var/www/signage/web/public>
        AllowOverride All
        Options -Indexes +FollowSymLinks
        Require all granted
    </Directory>

    LimitRequestBody 0
    Timeout 3600
    ProxyTimeout 3600

    ErrorLog /var/log/httpd/signage-error.log
    CustomLog /var/log/httpd/signage-access.log combined
</VirtualHost>
```

```bash
sudo apachectl configtest
sudo systemctl reload httpd
```

Arch (`apache` package, user `http`) and openSUSE (`apache2`, user `wwwrun`) work the same way: enable `mod_rewrite` and `mod_proxy_fcgi` in `httpd.conf` / `sysconfig`, use the vhost above with the correct FPM socket, and `apachectl configtest` before reloading.

---

## 10. HTTPS with Certbot

Point your DNS name at the server first, and make sure ports 80 and 443 are open ([section 11](#11-firewall)). Browsers can run the dashboard over HTTP, but the dashboard login, the device tokens and the media travel in the clear without TLS. The Android player should always use the `https://` address on anything beyond a trusted LAN.

### Debian and Ubuntu (snap, recommended by the Certbot project)

```bash
sudo apt install -y snapd
sudo snap install --classic certbot
sudo ln -sf /snap/bin/certbot /usr/bin/certbot
sudo certbot --nginx -d YOUR_DOMAIN        # or: sudo certbot --apache -d YOUR_DOMAIN
```

Without snap, the distro packages work too: `sudo apt install -y certbot python3-certbot-nginx` (or `python3-certbot-apache`).

### RHEL, Rocky and AlmaLinux

```bash
sudo dnf install -y certbot python3-certbot-nginx      # or: python3-certbot-apache
sudo certbot --nginx -d YOUR_DOMAIN                    # or: sudo certbot --apache -d YOUR_DOMAIN
```

(`certbot` and its plugins are in EPEL.) Alternatively use the snap method above.

### Renewal and HSTS

Certbot installs a renewal timer. Test it:

```bash
sudo certbot renew --dry-run
```

The app already sends `Strict-Transport-Security` on HTTPS requests. You can also add it in the server block (`add_header Strict-Transport-Security "max-age=31536000" always;` in Nginx, `Header always set Strict-Transport-Security "max-age=31536000"` in Apache). Only enable HSTS once HTTPS works for good.

After HTTPS works, set `APP_URL=https://YOUR_DOMAIN` and `SESSION_SECURE_COOKIE=true` in `.env`, then run `php artisan config:cache` again.

### Behind a load balancer or reverse proxy

If another server terminates TLS in front of this one, the app only sees the proxy's address, which breaks per-client rate limits and can make links `http://`. The app supports a `TRUSTED_PROXIES` setting (comma separated proxy IPs or CIDRs, or `*` if the app is reachable only through the proxy). **Important:** this value is read before Laravel loads `.env`, so a `TRUSTED_PROXIES=...` line in `.env` is ignored. It must be a real process environment variable. For PHP-FPM add it to the pool configuration (`www.conf`) and restart FPM:

```ini
clear_env = no
env[TRUSTED_PROXIES] = 10.0.0.5
```

You do not need this on a single server with Nginx or Apache serving the site directly.

---

## 11. Firewall

Open only 80 and 443 (and SSH). The database port 3306 must stay closed to the network.

### Ubuntu and Debian (ufw)

```bash
sudo apt install -y ufw
sudo ufw allow OpenSSH
sudo ufw allow 80/tcp
sudo ufw allow 443/tcp
sudo ufw enable
sudo ufw status
```

### RHEL, Rocky and AlmaLinux (firewalld)

```bash
sudo systemctl enable --now firewalld
sudo firewall-cmd --permanent --add-service=http --add-service=https
sudo firewall-cmd --reload
sudo firewall-cmd --list-all
```

Optional: install `fail2ban` (`sudo apt install -y fail2ban`, or `sudo dnf install -y fail2ban` from EPEL) to block repeated failed SSH logins.

---

## 12. Smoke test

```bash
# 1. The login page answers (200 over HTTP, or a redirect to HTTPS after Certbot)
curl -I http://YOUR_DOMAIN/login
curl -I https://YOUR_DOMAIN/login

# 2. Laravel's health endpoint
curl -s -o /dev/null -w "%{http_code}\n" https://YOUR_DOMAIN/up

# 3. The app sees the right environment
cd /var/www/signage/web && php artisan about

# 4. The web user can write to storage
sudo -u www-data touch storage/app/private/.write-test && sudo -u www-data rm storage/app/private/.write-test   # use your web user
```

Then in a browser: open `https://YOUR_DOMAIN/register`, create your owner account, go to **Files**, and upload a small mp4. Download it again. To test the large-file limits, upload a file a little larger than 100 MB: it should succeed (a failing upload usually points to the limits in sections 7 to 9, see Troubleshooting).

Remember the first registered account is the administrator: the demo account is not created because you did not seed. Register a second test account to see the email verification (with `MAIL_MAILER=log` the code is in `storage/logs/laravel.log`).

---

## 12a. Video encoding: FFmpeg and the queue worker

Every uploaded video is re-encoded in the background, so that it plays on every screen, including old Android 4.4 TV boxes. The player copy is:

- MP4 container, H.264 video in the Baseline profile, level 4.0 or lower, 8-bit `yuv420p`
- at most 1920 x 1080 in either orientation, and at most 30 frames per second
- AAC audio (stereo), with the index at the start of the file (faststart)

A video that already has this profile is not encoded again. The original file is always kept. Screens only ever receive the player copy, and only once it is ready. Until then the video is left out of the playlists on the screens.

On the Files page, each video shows **Waiting**, **Encoding**, **Ready** or **Failed**. Hover over Failed to read the reason. **Encode** queues the video again. The Player copy column shows the height of the copy that screens get (for example "Copy 720p").

**Resolution.** **Resolution** on a video chooses the size of its player copy: Original (up to 1080p), 720p, 480p or 360p. The video is encoded again from the original, and screens keep the current copy until the new one is ready. Videos that have no choice yet use `SIGNAGE_VIDEO_DEFAULT_HEIGHT` in `.env` (default `1080`, the original up to 1080p).

**After an update, restart the queue worker.** `queue:work` keeps the code it started with. If it runs older code, it ignores new settings such as a resolution, so stop it and start it again after every update.

The player copy takes extra disk space. The storage quota counts the original files only.

### Install FFmpeg

Ubuntu and Debian:

```bash
sudo apt install -y ffmpeg
ffmpeg -version | head -1
```

Windows: install a build with `winget install Gyan.FFmpeg` (or download one from https://www.gyan.dev/ffmpeg/builds/). Either keep it on the PATH, or set its full path in `web\.env`, for example:

```
SIGNAGE_FFMPEG=C:\ffmpeg\bin\ffmpeg.exe
```

`ffprobe` must be in the same folder. Set `SIGNAGE_FFPROBE` only if it is not. If FFmpeg is missing, each video shows Failed with the message "FFmpeg was not found", and the original file is kept. Nothing else stops working.

### Run the queue worker

Ubuntu server: as the user that owns and runs the app (section 6), add a cron job. Replace the path with the folder that holds `artisan`:

```bash
sudo crontab -u www-data -e
```

```
* * * * * cd /var/www/signage && flock -n /tmp/signage-queue.lock php artisan queue:work --stop-when-empty --timeout=7200 >> /dev/null 2>&1
```

Every minute the worker encodes what is waiting and exits. `flock` stops two workers from running at once. Long videos can take a while; the timeout allows up to two hours per video.

Windows (development): keep a terminal open next to `php artisan serve`, in the `web` folder:

```powershell
php artisan queue:work --timeout=7200
```

### After an update

Videos uploaded before this version are marked Waiting. Queue them once, as the app user, with the worker running:

```bash
cd /var/www/signage && php artisan signage:encode-pending
```

Until those videos are encoded they are not sent to the screens. On a busy screen, run the command and wait for the Files page to show Ready before you rely on those videos.

## 13. Updating

Administrators can also update from the web page, see [section 19](#19-system-update-module) (`php artisan signage:update`).

Upgrading from v1.0.0 to v1.1.0 only needs the normal steps below. `php artisan migrate` adds the role and verification columns and backfills existing data: the oldest top-level account becomes the administrator, other top-level accounts become owners, existing team members stay members, and **every existing account is marked verified** so nobody is locked out. Configure mail (section 17) before new people register.

```bash
cd /var/www/signage
git pull
cd web
composer install --no-dev --optimize-autoloader
php artisan migrate --force
php artisan config:clear
php artisan config:cache
php artisan route:cache
php artisan view:cache
sudo systemctl reload php8.3-fpm        # RHEL and Arch: php-fpm
```

Run these as your deploy user (not root), then re-check [section 6](#6-file-ownership-and-permissions) if you ever ran artisan as root. Take a backup of the database and of `web/storage/app/` before a major update.

---

## 14. Connect the Android player

The player is an Android app (`player-android/`). The release APK is attached to the GitHub release `v1.0.0` of this repository, and the dashboard's **Player app** page offers a download once you copy the APK to `web/storage/app/player/signage-player.apk` on the server. That page's link needs no login, so a TV box can download it.

1. Install the APK on the TV box, stick or tablet (allow installs from unknown sources, or `adb install -r signage-player.apk`).
2. Open **Signage Player**. On first start it asks for the server address ("Connect to a server"). Enter the address of your server, for example `https://YOUR_DOMAIN`. You can change it later with **Change server** or the on-screen menu. For provisioning over adb: `adb shell am start -n app.signage.player/.MainActivity --es server_url https://YOUR_DOMAIN`.
3. The screen now shows a **6-digit pairing code**. (The player API also supports sign-up, email verification and sign-in directly from the TV, see `web/docs/DEVICE_API.md`, section "Account sign-up and sign-in from the player".)
4. In the dashboard go to **Devices**, press **Activate device**, and enter the code and a name. The screen then receives its content.

About HTTP and HTTPS: the app allows cleartext HTTP (`usesCleartextTraffic` is on) so a trial on a local network works, for example `http://192.168.1.10`. The player does **not** follow redirects on its API calls, so if your site redirects HTTP to HTTPS, enter the final `https://` address, not the `http://` one. Use HTTPS for anything beyond a trusted LAN, because the device token and the media are otherwise unencrypted. If the Nginx or Apache site uses a self-signed certificate the player will not trust it: use a certificate from a public CA such as Let's Encrypt.

---

## 15. Troubleshooting

**Where the logs are**

| Log | Location |
|---|---|
| Laravel | `/var/www/signage/web/storage/logs/laravel.log` |
| Nginx | `/var/log/nginx/error.log` |
| Apache | `/var/log/apache2/signage-error.log` (Debian), `/var/log/httpd/signage-error.log` (RHEL) |
| PHP-FPM | `/var/log/php8.3-fpm.log` (Debian), `/var/log/php-fpm/www-error.log` (RHEL), `journalctl -u php-fpm` |
| MariaDB | `journalctl -u mariadb` |

**HTTP 500 error**: read `storage/logs/laravel.log`. If the file is empty or missing, it is usually a permission problem (next item) or an Nginx/FPM error: check the web server log. With `APP_DEBUG=false` the browser shows no details; do not turn debug on in production for more than a moment.

**`Permission denied` on `storage/` or `bootstrap/cache`**: re-run the commands in [section 6](#6-file-ownership-and-permissions). Check who owns the files with `ls -la storage`. If they are owned by root, you ran artisan as root.

**413 Request Entity Too Large**: Nginx `client_max_body_size` is too small (section 8), or on Apache `LimitRequestBody` is set. After editing, `sudo nginx -t && sudo systemctl reload nginx`.

**Upload fails with "No file received (it may exceed the server upload limit)"**: PHP `upload_max_filesize` / `post_max_size` is too low in the FPM ini (section 7), or you edited the CLI ini instead of the FPM one. Restart PHP-FPM.

**504 Gateway Timeout or an upload that stops**: raise `fastcgi_read_timeout` / `client_body_timeout` (Nginx) or `Timeout` / `ProxyTimeout` (Apache) and `max_execution_time` / `max_input_time` (PHP).

**502 Bad Gateway**: PHP-FPM is not running or the socket path in `fastcgi_pass` does not match. Check `sudo systemctl status php8.3-fpm` and the `listen =` line.

**SELinux denials (RHEL family)**: look for them with `sudo ausearch -m avc -ts recent` or `sudo journalctl -t setroubleshoot`. Re-run the `semanage fcontext` and `restorecon` commands in section 2 and confirm `ls -Z storage` shows `httpd_sys_rw_content_t`. Never fix this by running `setenforce 0` permanently.

**`could not find driver` / `Class "ZipArchive" not found` / missing extension**: run `php -m` for the CLI and check the FPM side with a temporary `phpinfo()` file. Install the missing package from your distribution's list in section 2 and restart PHP-FPM.

**`No application encryption key has been specified` or everyone is logged out**: `APP_KEY` is empty or changed. Run `php artisan key:generate` once on a new install. On an existing install keep the key: changing it invalidates sessions.

**Changes to `.env` are ignored**: you cached the configuration. Run `php artisan config:clear` (then `config:cache` again).

**Database connection refused**: check `DB_HOST`, the user and password, and `sudo systemctl status mariadb`. On RHEL also confirm `httpd_can_network_connect_db` is on (`getsebool httpd_can_network_connect_db`).

---

## 16. What was verified

This guide was written from the repository contents (`composer.json`, `.env.example`, the migrations, `config/`, `routes/`, the controllers and the Android sources), not from a full install on every distribution.

Checked on a development machine (Windows, PHP 8.3.37, Composer 2.9.5, SQLite):

- `composer validate` and `composer check-platform-reqs` (the PHP extension list in section 1 comes from this, plus `zip`, `fileinfo` and `pdo_*` which the app code uses).
- `php artisan about`, and the application test suite (`php artisan test`) on SQLite.
- That `TRUSTED_PROXIES` in `.env` is ignored and only a real environment variable works (section 10): tested by sending an `X-Forwarded-For` request through the kernel in all three setups.
- That the app's only queued job is video encoding (section 12a), and that it does not use the public disk (so no `storage:link`).
- The Android player's server prompt, cleartext setting and redirect behaviour (read from `player-android/`).
- The migrations were read for MySQL and MariaDB compatibility (standard column types, `utf8mb4` safe key lengths, JSON columns, foreign keys), but were **not run** against MySQL or MariaDB.

Not executed here, taken from the distributions' and projects' documentation: every package-manager command, the Ondrej, Sury and Remi repository setup, the SELinux and firewall commands, the Nginx and Apache configurations (read against the official docs, not run through `nginx -t` or `apachectl configtest`), Certbot, and the Arch and openSUSE paths. Those two are the least certain; check the paths with `php --ini` and the `listen =` line of your pool. If a step fails on your distribution, please open an issue with the error text.

---

## 17. Email setup and verification

### How verification works

- Self-registration sends one email with a **6 digit code** and a **signed link**. Until the address is verified, the account can only reach the "Verify your email" page, resend, and sign out; every other page redirects there (JSON endpoints answer 403).
- The code is random, stored only as a keyed hash, valid for 15 minutes, and invalid after 5 wrong attempts. The link is valid for 60 minutes and works even in a browser where the person is not signed in. A used, expired or changed link shows an explanatory page.
- Resend is limited to one email per 60 seconds and 5 per hour per account. A new code replaces the previous one.
- The first account on a fresh install, accounts created by an administrator, team members added by an owner, and accounts promoted with `signage:make-admin` are verified without an email.
- The timings are in `web/config/signage.php` (`verification`).
- If the email cannot be sent, registration still works: the person sees the verify page with an error and a Resend button, and the failure is written to `storage/logs/laravel.log` (the code itself is never logged).

### Development: the log mailer

With `MAIL_MAILER=log` (the default in `.env.example`) no email is sent. The full message, including the code and link, is written to `web/storage/logs/laravel.log`:

```bash
grep -A6 "verification code" /var/www/signage/web/storage/logs/laravel.log | tail -20
```

### Production: SMTP

Use the SMTP details from your mail provider (any transactional mail service or your own mail server works). Placeholders only here, never commit real values:

```ini
MAIL_MAILER=smtp
MAIL_HOST=smtp.example.com
MAIL_PORT=587
MAIL_SCHEME=null
MAIL_USERNAME=your-smtp-username
MAIL_PASSWORD=your-smtp-password
MAIL_FROM_ADDRESS="noreply@YOUR_DOMAIN"
MAIL_FROM_NAME="${APP_NAME}"
```

Port 587 uses STARTTLS (`MAIL_SCHEME=null`). For implicit TLS on port 465 set `MAIL_PORT=465` and `MAIL_SCHEME=smtps`. Mail is sent immediately while the request runs (`QUEUE_CONNECTION` is not used for it), so no queue worker is needed. Run `php artisan config:cache` after editing `.env`.

Test the settings without registering anyone:

```bash
cd /var/www/signage/web
php artisan tinker --execute="Mail::raw('Test from the signage server', fn (\$m) => \$m->to('you@example.com')->subject('Mail test'));"
```

No output means it was accepted by the SMTP server; an exception tells you what failed (host, port, TLS or login).

### Deliverability

- Send from an address on a domain you control (`MAIL_FROM_ADDRESS`), not a free webmail address.
- Publish an **SPF** record that includes your provider, enable **DKIM** signing at the provider, and add a **DMARC** record (`v=DMARC1; p=none; rua=mailto:you@YOUR_DOMAIN` is a safe start). Your provider's dashboard lists the exact DNS records.
- Make sure the server can reach the SMTP port (outbound 587 or 465 may be blocked by some hosting providers).
- Verification emails often land in spam at first: the verify page tells people to check the spam folder.

---

## 18. Users, roles and account types

Every user has a **role** (`admin`, `owner`, `member`) and a **source** (`signup`, `admin`, `team`). Together they give four types, shown as the Type column in the Users module:

| Type | Role / source | Created by | Account | Access |
|---|---|---|---|---|
| Administrator | admin / admin | the first registration, an administrator, or `signage:make-admin` | own account | everything in their own account, plus the Users module |
| Self-registered | owner / signup | the register page | own separate account | everything in their own account; lower limits; no Users module; cannot see any other account |
| Admin-created | member / admin | an administrator, in Users | the administrator's account | only what the role preset or ticked permissions allow |
| Team member | member / team | an account owner, in Profile > Users | that owner's account | only the permissions the owner ticked |

Self-registration never creates an administrator, except the very first account on an empty installation. Data is separated by account: a self-registered owner can never see the administrator's data and the other way round.

### Permissions

Owners and administrators have all permissions inside their own account. Members only have what they were granted (browsing pages is always allowed).

| Permission | Allows | Viewer | Operator | Manager |
|---|---|---|---|---|
| `devices.view` | View devices | yes | yes | yes |
| `devices.manage` | Activate, edit, remove devices, send commands | no | yes | yes |
| `files.manage` | Upload and delete files | no | yes | yes |
| `playlists.manage` | Create and edit playlists and apps | no | yes | yes |
| `broadcasts.manage` | Create, edit, play and stop broadcasts | no | no | yes |

Presets are defined in `web/config/signage.php` under `role_presets` and can be changed. When creating an admin-created user you pick a preset and can tick extra permissions; both are added together.

### Defaults and limits

Self-registered accounts start with the limits in `config/signage.php`, overridable in `.env`:

```ini
SIGNAGE_SIGNUP_DEVICE_LIMIT=3     # devices per account (default 3)
SIGNAGE_SIGNUP_QUOTA_MB=1024      # storage in MB (default 1024)
```

Administrators change the device limit and storage quota of any account owner in Users > the user > Limits. Other accounts keep the database defaults (10 devices, 1 GB).

### The Users module (administrators only)

- List with search, filters (type, verified, suspended), paging, and bulk Suspend and Delete. Columns: name, email, type, role, account, email verified, status, devices, storage, registered, last sign-in.
- Create user: a staff user in your account (with a preset), or another administrator. The initial password can be generated; it is shown once after saving, kept hashed, and never logged.
- Edit: details, role (administrators and owners), permissions (members), manual "mark verified", "resend verification email", suspend or re-enable, delete.
- Suspended users cannot sign in and are signed out on their next request. Suspending an owner also blocks their team members.
- Deleting an account owner permanently removes their devices, files (also from disk), playlists, broadcasts and team members. You cannot delete, suspend or demote yourself, and the last administrator can never be removed or demoted.

### Create an administrator from the command line

```bash
cd /var/www/signage/web
php artisan signage:make-admin admin@YOUR_DOMAIN "Admin Name"    # prompts for the password
```

For scripts and installers it also runs without prompts. The password is never written to a log:

```bash
# the password comes from an environment variable (recommended, it stays out of the process list)
ADMIN_PW='a long password' php artisan signage:make-admin admin@YOUR_DOMAIN "Admin Name" --password-env=ADMIN_PW

# the password on the command line (visible in the process list while the command runs)
php artisan signage:make-admin admin@YOUR_DOMAIN "Admin Name" --password='a long password'

# no password given in a non-interactive shell, or --generate: a random 20 character password is printed once
php artisan signage:make-admin admin@YOUR_DOMAIN "Admin Name" --generate
```

If the email already belongs to a top-level user, that user is promoted instead.

## 19. System Update module

Administrators can check for new releases and install them from **System update** in the sidebar (Admin group). The installed version is the single line in `web/VERSION` (also available as `config('signage.version')` and shown in the sidebar).

### What the page shows

- Installed version, latest published GitHub release, release name, date, release notes, a link to the release page and the attached files with their sizes. The result is cached for 15 minutes. **Check now** asks GitHub again (once per minute at most). A 5 second timeout and a clear message cover GitHub being unreachable, rate limited (HTTP 403 or 429) or the repository not being found (404). The page never fails when GitHub is down.
- The last 10 releases, with links to their notes.
- A preflight checklist (git, clean working tree, branch, Composer, free disk space, writable folders) and a **copy-able list of the manual commands**.

Settings in `.env` (all optional):

```ini
SIGNAGE_UPDATE_REPO=kevindb23/SmartPole      # owner/name of the GitHub repository with the releases
SIGNAGE_UPDATE_TOKEN=                        # GitHub token for a private repository or to avoid rate limits (never logged)
SIGNAGE_COMPOSER_BIN=composer                # path to composer, or to composer.phar
```

### Updating

From the page: press **Update to vX.Y.Z** and confirm (see "Enabling the Update button" below). From a shell:

```bash
cd /var/www/signage/web
php artisan signage:update --check        # only report installed and latest
php artisan signage:update                # install the latest release
php artisan signage:update --to=v1.2.0    # install a specific tag
php artisan signage:update --force        # skip the branch and clean working tree checks
php artisan signage:update --no-backup    # skip the database backup
```

The steps: preflight, database backup into `storage/app/backups` (SQLite file copy, `mysqldump` or `pg_dump`, the last 5 are kept), `php artisan down` with a secret bypass, `git fetch --tags` and `git checkout TAG` (a release zip download is used when the folder is not a git checkout), `composer install --no-dev --optimize-autoloader`, `php artisan migrate --force`, `php artisan optimize:clear`, then the caches are rebuilt in order with `php artisan config:cache`, `route:cache` and `view:cache`, and finally `php artisan up`. A failing cache step counts as a failed step and rolls the update back. If any step fails the previous version is checked out again, the database backup is restored, the site is brought back up and the error is shown. Progress goes to `storage/app/update/status.json` and `update.log`.

### Enabling the Update button on a server

The update is always manual: nothing installs unless an administrator presses **Update to vX.Y.Z** and confirms. **Check now** only checks. After the click the page shows a progress bar, a loader and the current step ("Step 6 of 10: Installing dependencies..."), and it keeps working while the app is in maintenance mode. If the page is reloaded during an update it resumes. When the update finishes the page reloads by itself; if it fails the failed step is shown and the app is rolled back.

The button stays visible but disabled, with the reason, when the web user cannot run the update. The check names the first path it cannot write (`app`, `bootstrap/cache`, `config`, `database`, `public`, `resources`, `routes`, `storage`, `vendor`, `composer.json`, `composer.lock`, `VERSION`, and the repository's `.git`). There are two supported ways to enable it:

**(a) Run PHP-FPM (or the site's pool) as the deploy user** that owns the folder. In the pool file (for example `/etc/php/8.3/fpm/pool.d/signage.conf`) set `user = deploy` and `group = www-data`, keep `listen.owner = www-data`, then `sudo systemctl restart php8.3-fpm`.

**(b) Give the web user write access** to the folders the update changes:

```bash
cd /var/www/signage
sudo chown -R deploy:www-data .
sudo chmod -R g+w web/app web/bootstrap/cache web/config web/database web/public web/resources web/routes web/storage web/vendor web/composer.json web/composer.lock web/VERSION .git
sudo -u www-data git config --global --add safe.directory /var/www/signage
```

Without either, run `php artisan signage:update` as the deploy user. Progress is written to `storage/app/update/status.json`; a copy with only state, step, percent and message goes to `public/update-status.json` (ignored by git) so the page can still show progress while the app is down.

### Releasing

`web/VERSION` must equal the release tag (Android-only releases too), and the APK asset must be named exactly `signage-player.apk`. See [web/docs/RELEASING.md](web/docs/RELEASING.md) for the checklist and `php artisan signage:release-check vX.Y.Z --apk=PATH`.

### Troubleshooting

- **"Git refuses to run for the web user here (dubious ownership)"**: the folder is owned by the deploy user and git does not trust it for the web user. The update already passes `safe.directory` for its own git commands, so this appears only when git is run some other way. As root, once: `sudo git config --system --add safe.directory /var/www/signage` (use your install path).
- **"git cannot read its configuration or the .git folder"**: check the owner and permissions of `.git` and that the web user has a readable HOME. The update uses `storage/app/update/home` as HOME when the web user has none.
- **"This installation is not a git checkout"** appears only when there is really no `.git` folder. Any other git error is shown with its own reason.
- **A failed update from earlier keeps showing**: the page shows a failure only for the current attempt: not when it is older than a day, older than the last successful update (`storage/app/update/last.json`), or aimed at the installed version. Each run starts with a fresh `status.json`; if the file is owned by another user the updater deletes and recreates it, and stops with a clear message when it cannot.

### Permissions and limits

- The update needs a shell. The web user (for example `www-data`) must be able to write the application folder (including `vendor/`, `bootstrap/cache/` and the git folder) and run `git` and `composer`. On most servers the application is owned by a deploy user and the web user is read-only. In that case the button explains why it is disabled; run `php artisan signage:update` as the deploy user, or the manual commands, instead.
- The button is also unavailable when `proc_open` or `shell_exec` are disabled in PHP, or the folder is not a git checkout.
- The working tree must be clean and on `main` (or a tag checkout), otherwise preflight refuses. Use `--force` only when you know why.
- On a hosted platform without shell access (for example Vercel) this module can show the latest version but cannot install it; deploy from GitHub there.
- Take your own backup of `web/storage/app/` (uploaded files) before a major update. Only the database is backed up automatically.

## License

See [LICENSE](LICENSE).
