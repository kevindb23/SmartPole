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
