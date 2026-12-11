# Deploying to Vercel (Neon Postgres + Cloudflare R2)

Target: Vercel project **flasher_lcd**, imported from the SmartPole GitHub repo, **Root Directory = `web`**.
Nothing in this repo deploys by itself; you do each step below. The app keeps working locally on SQLite and the local
disk: production switches on only through the environment variables listed here.

How it runs: `vercel.json` uses the community runtime `vercel-php@0.7.4` (PHP 8.3) and routes everything except
`/css`, `/js`, `/img` to `api/index.php`, which points all Laravel caches and compiled views at `/tmp` before booting.
Videos never pass through Vercel: browsers upload to and download from R2 with short-lived presigned URLs.

## 1. Vercel project

1. Import the repo, then **Settings > General > Root Directory = `web`**. Framework preset: *Other*. No build or output override.
2. **Settings > Functions**: the PHP function is set to 1024 MB / 60 s in `vercel.json` (plan limits may lower this).
3. Node version 22.x (the runtime needs it).

## 2. Neon Postgres

1. Vercel dashboard > Storage / Marketplace > **Neon** > create a database and **connect it to flasher_lcd**.
2. The integration adds `DATABASE_URL` (pooled) and friends. The app reads `DATABASE_URL` for the `pgsql` connection.
   Use the **pooled** string (host contains `-pooler`). Set `DB_CONNECTION=pgsql` and `DB_SSLMODE=require`.
3. The pooler is pgbouncer in transaction mode; the app therefore uses emulated prepared statements (`DB_EMULATE_PREPARES`, default on).

## 3. Cloudflare R2

1. Create a bucket (e.g. `signage-media`), keep it **private** (no public access, no custom domain).
2. R2 > Manage API tokens > create a token **scoped to that bucket** with *Object Read & Write*. Note the Access Key ID,
   Secret Access Key and the account endpoint `https://<ACCOUNT_ID>.r2.cloudflarestorage.com`.
3. Bucket > Settings > **CORS policy** (replace the origin with your production URL, add preview URLs if you test uploads there):

```json
[
  {
    "AllowedOrigins": ["https://YOUR-APP.vercel.app"],
    "AllowedMethods": ["PUT", "GET", "HEAD"],
    "AllowedHeaders": ["Content-Type", "Content-Length", "x-amz-*"],
    "ExposeHeaders": ["ETag"],
    "MaxAgeSeconds": 3600
  }
]
```

4. **Orphans.** A browser PUTs the file before the server creates its database row, so an abandoned upload leaves an
   object with no row. A bucket lifecycle rule cannot tell those from valid files (do not add an "expire after N days"
   rule on the media prefix: it would delete real media). Instead run the included command now and then:
   `php artisan media:prune-orphans --dry-run`, then without `--dry-run` (deletes unreferenced `<account>/<uuid>` objects
   older than `--hours`, default 24). You can run it with the pulled env file (section 5). You may still add a lifecycle
   rule *Abort incomplete multipart uploads after 1 day* (harmless; the app uses single PUTs).

## 4. Environment variables (Vercel > Settings > Environment Variables, Production)

Never commit real values. Placeholders below.

| Variable | Value |
|---|---|
| `APP_NAME` | `1WAN` |
| `APP_ENV` | `production` |
| `APP_DEBUG` | `false` |
| `APP_KEY` | output of `php artisan key:generate --show` (run locally; starts with `base64:`) |
| `APP_URL` | `https://YOUR-APP.vercel.app` (or your domain) |
| `TRUSTED_PROXIES` | `*` (the app is only reachable through Vercel; keeps rate limits per client IP) |
| `DB_CONNECTION` | `pgsql` |
| `DATABASE_URL` | added by the Neon integration (pooled) |
| `DB_SSLMODE` | `require` |
| `MEDIA_DISK` | `s3` (turns on R2 and direct uploads) |
| `R2_ENDPOINT` | `https://<ACCOUNT_ID>.r2.cloudflarestorage.com` |
| `R2_KEY` | R2 Access Key ID |
| `R2_SECRET` | R2 Secret Access Key |
| `R2_BUCKET` | bucket name |
| `SESSION_DRIVER` | `database` |
| `CACHE_STORE` | `database` |
| `QUEUE_CONNECTION` | `sync` |
| `LOG_CHANNEL` | `stderr` |
| `LOG_LEVEL` | `warning` |
| `SESSION_SECURE_COOKIE` | `true` |
| `SIGNAGE_REGISTRATION` | `first_user` for the very first sign-up, then `closed` (see 6) |
| `PLAYER_APK_URL` | optional: where the Android APK is hosted (Vercel has no persistent disk) |

Optional: `R2_REGION` (default `auto`), `R2_PATH_STYLE` (default `true`), `SIGNAGE_DIRECT_UPLOAD` (default: on when `MEDIA_DISK=s3`),
`DB_EMULATE_PREPARES`. `api/index.php` already defaults the `/tmp` cache paths, `LOG_CHANNEL`, `SESSION_DRIVER`, `CACHE_STORE`
and `QUEUE_CONNECTION`; set them explicitly anyway so the dashboard shows the full picture.

## 5. First migration (from your computer)

The tables are not created by the deploy. After Neon is connected:

```powershell
cd web
vercel env pull .env.vercel.local --environment=production
php artisan migrate --force --env=vercel.local
Remove-Item .env.vercel.local
```

`.env.vercel.local` matches the `.env.*` rule in `.gitignore`, so it cannot be committed by accident, and it holds
production secrets, so delete it right after. (`--env=vercel.local` makes Laravel read that file instead of `.env`.)
Do **not** run `db:seed` in production: the seeder creates the demo account.

## 6. Creating the first account safely

Open registration is on by default locally. For production:

1. Deploy with `SIGNAGE_REGISTRATION=first_user`: `/register` works only while there are no users. Register your owner account.
2. Change it to `closed` and redeploy. `/register` is then a 404 and the login page hides the link.
   More people: create virtual users from Profile > Users, or temporarily set `open`.

Alternative without a web form (with the pulled env file): `php artisan tinker --env=vercel.local`, then
`App\Models\User::create(['name'=>'Admin','email'=>'you@example.com','password'=>'<strong password>','timezone'=>'UTC']);`
(the password is hashed by the model cast).

## 7. Known limits

- **Not verified before this hand-off**: a real boot on vercel-php, a Postgres run of the test-suite, and a real R2 round trip
  (presigned PUT/GET, CORS). Do a smoke test after the first deploy: log in, upload a small mp4, download it, play it on a device.
- `vercel-php` is community maintained (not supported by Vercel). The 0.7.4 build is the PHP 8.3 one.
- Function request bodies are limited to ~4.5 MB, which is why uploads go straight to R2. The legacy multipart `files.upload`
  endpoint is only used when direct mode is off.
- Direct mode: zip (web) uploads larger than 100 MB are rejected (the `index.html` check needs the archive); files larger
  than 512 MB get `sha256 = null` (size is still verified; the player skips the hash). Both are configurable in `config/signage.php`.
- Video/audio duration is read by the browser and trusted (clamped to 1 s..24 h); null if the browser cannot read it.
- Screenshots/logs requested from devices are stored in the R2 bucket under `device-files/` in direct mode.
- The Android APK is not in the repo; host it elsewhere and set `PLAYER_APK_URL`, or the `/player/download` page has nothing to serve.
- Sessions, cache and rate limits use the database (one query each); `QUEUE_CONNECTION=sync` means jobs run inside the request.
- Static files under `public/` other than `css`, `js`, `img`, `favicon.ico`, `robots.txt` are not served directly.
- Android player changes (redirect handling, nullable sha256) are in source only: build and install a new APK before using R2 with real devices.
