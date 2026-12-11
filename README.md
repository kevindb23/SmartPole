# Signage: setup

PHP and Composer were not available in my sandbox, so I could not generate a full Laravel skeleton. This folder is an **overlay**: the app-specific files, ready to drop into a fresh Laravel project. Read `docs/PLAN.md` first.

## Steps (Windows, PowerShell, needs PHP 8.3+ and Composer)
```
cd E:\Development\Web\EvavisionTV\signage
composer create-project laravel/laravel app
cd app
composer require laravel/breeze --dev
php artisan breeze:install blade
php artisan install:api   # answer yes to migrations if asked
# copy overlay into the app (merges folders)
xcopy ..\laravel-overlay\* . /E /Y
```
Then:
1. `routes/web.php`: add `require __DIR__.'/signage.php';` at the end.
2. `routes/api.php`: add `require __DIR__.'/signage-api.php';`
3. `bootstrap/app.php`: inside `->withMiddleware(function (Middleware $middleware) { ... })` add
   `$middleware->alias(['screen' => \App\Http\Middleware\AuthenticateScreen::class]);`
4. `php artisan migrate`, `php artisan serve --host=0.0.0.0`.
5. Large videos: raise `upload_max_filesize` and `post_max_size` in `php.ini`.

Not yet tested (no PHP here). Expect to fix small things on first run; tell me the errors.
