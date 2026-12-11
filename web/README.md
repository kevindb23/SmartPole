# Signage web app (Laravel 13, Blade)

Setup (Windows PowerShell, PHP 8.3+ with sqlite, mbstring, fileinfo, zip; Composer):

    composer install
    copy .env.example .env
    php artisan key:generate
    New-Item database\database.sqlite -ItemType File -Force
    php artisan migrate --seed       # demo login: demo@example.com / password (dev only)
    php artisan serve --host=0.0.0.0
    php artisan test                 # 220 tests

For large uploads raise upload_max_filesize / post_max_size in php.ini (see docs/NETWORK_REVIEW.md).
Docs: docs/CONTRACT.md, docs/DEVICE_API.md (Android player protocol), docs/NETWORK_REVIEW.md, docs/QA_REPORT.md.
