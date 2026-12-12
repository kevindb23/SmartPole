# System Update module

See section 19 of the top-level README for the full guide. Short reference:

- Page: `/system-update` (administrators only; owners and members get 403).
- Installed version: `web/VERSION`, exposed as `config('signage.version')`.
- Source of releases: `https://api.github.com/repos/{SIGNAGE_UPDATE_REPO}/releases/latest` (default `kevindb23/SmartPole`). `SIGNAGE_UPDATE_TOKEN` is optional and never logged.
- Cache: 15 minutes (errors 1 minute). "Check now" bypasses the cache, at most once a minute.
- Command: `php artisan signage:update [--check] [--to=TAG] [--force] [--no-backup]`.
- Files: `app/Services/Update/{UpdateChecker,Updater,Shell}.php`, `app/Support/Semver.php`, `app/Http/Controllers/SystemUpdateController.php`, `resources/views/system-update/index.blade.php`.
- Runtime files: `storage/app/update/status.json`, `storage/app/update/update.log`, `storage/app/backups/db-*` (last 5 kept).

Manual update commands:

```bash
git fetch --tags
git checkout vX.Y.Z
composer install --no-dev -o
php artisan migrate --force
php artisan optimize:clear
php artisan config:cache
php artisan route:cache
php artisan view:cache
```

Back up first: copy the SQLite file, or run `mysqldump` or `pg_dump`.

The update runs as the web user when started from the page. That user needs write access to the application folder and to run `git` and `composer`; otherwise run the command as the deploy user.

## Enabling the Update button on a server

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

Status JSON: `GET /system-update/status` (administrators only, reachable in maintenance mode) returns `state`, `step`, `step_index`, `total`, `percent`, `message`, `target`, `from`, `failed_step`, `error`, `finished_at` and the log tail. It never contains secrets or paths.

Steps and weights (they add up to 100): checking the server 5, database backup 10, maintenance mode on 3, fetching the release 15, switching version 7, installing dependencies 35, migrating 8, rebuilding caches 8, fetching the player app 6, maintenance mode off 3.

## Troubleshooting

- **"Git refuses to run for the web user here (dubious ownership)"**: the folder is owned by the deploy user and git does not trust it for the web user. The update already passes `safe.directory` for its own git commands, so this appears only when git is run some other way. As root, once: `sudo git config --system --add safe.directory /var/www/signage` (use your install path).
- **"git cannot read its configuration or the .git folder"**: check the owner and permissions of `.git` and that the web user has a readable HOME. The update uses `storage/app/update/home` as HOME when the web user has none.
- **"This installation is not a git checkout"** appears only when there is really no `.git` folder. Any other git error is shown with its own reason.
- **A failed update from earlier keeps showing**: the page shows a failure only for the current attempt: not when it is older than a day, older than the last successful update (`storage/app/update/last.json`), or aimed at the installed version. Each run starts with a fresh `status.json`; if the file is owned by another user the updater deletes and recreates it, and stops with a clear message when it cannot.
