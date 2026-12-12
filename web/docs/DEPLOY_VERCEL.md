# Deploying to Vercel (Neon Postgres + Cloudflare R2)

Project **flasher_lcd** (team `dummytestingv1-2860`), GitHub repo `kevindb23/SmartPole`, Root Directory `web`,
Production Branch `vercel-deploy`. Code only ever flows **GitHub -> Vercel**.

**State right now:** the app is live at https://flasherlcd.vercel.app with cookie sessions and no database.
`/login`, `/register` and the CSS/JS/images work; every page that needs the database errors until step 2.

## Owner checklist (about 20 minutes)

1. **Neon (free plan).** Vercel dashboard > project flasher_lcd > **Storage** > *Create database* > **Neon** > Free plan >
   connect it to this project (Production + Preview). Neon adds `DATABASE_URL` (use the **pooled** one) automatically.
2. **Switch the app to Postgres.** Settings > Environment Variables, edit these (Production and Preview):

   | Name | New value |
   |---|---|
   | `DB_CONNECTION` | `pgsql` |
   | `DB_SSLMODE` | `require` (new variable) |
   | `SESSION_DRIVER` | `database` |
   | `CACHE_STORE` | `database` |

3. **Create the tables** (pick one):
   - *GitHub Actions (no PHP needed):* repo > Settings > Secrets and variables > Actions > new secret `DATABASE_URL` = the Neon
     connection string (Neon dashboard > Connect; pooled, `sslmode=require`). Then Actions > **Migrate Neon database** >
     Run workflow > type `migrate`. This only runs `php artisan migrate --force`; it never seeds the demo account.
   - *Local:* needs a PHP with `pdo_pgsql` (this PC has none). `vercel env pull .env.vercel.local --environment=production`,
     `php artisan migrate --force --env=vercel.local`, then delete `.env.vercel.local` (gitignored by the `.env.*` rule).
4. **R2 bucket.** Cloudflare dashboard > R2 > *Create bucket* `signage-media` (keep it private; no public access, no custom domain).
   (R2 may ask for a payment method; the free tier is 10 GB-month storage, 1 M writes, 10 M reads, free egress.)
5. **R2 CORS.** Bucket > Settings > **CORS Policy** > Add > JSON tab, paste:

```json
[
  {
    "AllowedOrigins": ["https://flasherlcd.vercel.app", "http://127.0.0.1:8101"],
    "AllowedMethods": ["PUT", "GET", "HEAD"],
    "AllowedHeaders": ["Content-Type", "Content-MD5", "x-amz-*"],
    "ExposeHeaders": ["ETag"],
    "MaxAgeSeconds": 3600
  }
]
```

6. **R2 API token.** R2 overview > *Manage API tokens* > Create API token > permission **Object Read & Write**, scope: bucket
   `signage-media` only. Copy the **Access Key ID**, **Secret Access Key** (shown once) and the S3 endpoint
   `https://<ACCOUNT_ID>.r2.cloudflarestorage.com` (the account id is in the R2 overview sidebar).
7. **R2 variables** in Vercel (Production + Preview; mark the secrets Sensitive):

   | Name | Value |
   |---|---|
   | `MEDIA_DISK` | `s3` |
   | `R2_ENDPOINT` | `https://<ACCOUNT_ID>.r2.cloudflarestorage.com` |
   | `R2_KEY` | Access Key ID |
   | `R2_SECRET` | Secret Access Key |
   | `R2_BUCKET` | `signage-media` |

8. **Redeploy** (Deployments > latest > ... > Redeploy; variables only apply to new deployments).
9. **First account.** Open https://flasherlcd.vercel.app/register and create the owner (works because
   `SIGNAGE_REGISTRATION=first_user`). Then set `SIGNAGE_REGISTRATION=closed` and redeploy.
10. **Smoke test:** log in, upload a small mp4 in Files (the browser PUTs straight to R2), download it, then pair a device.
    Do not run the seeder (it creates the demo account). To change the password later, use Profile.

Already done for you: Root Directory `web`, Production Branch `vercel-deploy`, and these variables (names only here):
`APP_KEY` (keep it; changing it logs everyone out), `APP_NAME`, `APP_ENV`, `APP_DEBUG`, `APP_URL`, `TRUSTED_PROXIES`,
`SIGNAGE_REGISTRATION`, `SESSION_DRIVER`, `CACHE_STORE`, `LOG_CHANNEL`, `LOG_LEVEL`, `QUEUE_CONNECTION`,
`SESSION_SECURE_COOKIE`, `DB_CONNECTION`. The full list of names is in `web/.env.vercel.example`.

## Alternative: an S3-compatible store from the Vercel Marketplace instead of Cloudflare R2

Installing a storage integration (Storage tab > connect to flasher_lcd) injects standard variables. The app reads them when the
`R2_*` ones are not set, in this order: key `R2_KEY` then `AWS_ACCESS_KEY_ID`; secret `R2_SECRET` then `AWS_SECRET_ACCESS_KEY`;
endpoint `R2_ENDPOINT` then `AWS_ENDPOINT_URL_S3` then `AWS_ENDPOINT`; bucket `R2_BUCKET` then `AWS_BUCKET` then `BUCKET_NAME`;
region `R2_REGION` then `AWS_REGION` (default `auto`). So after connecting you only add `MEDIA_DISK=s3` and redeploy. If the
integration prefixes the names (for example `STORAGE_AWS_ACCESS_KEY_ID`), add the plain names (or the `R2_*` ones) by hand with the same values.
`MEDIA_PATH_STYLE` (default `true`) can be set to `false` if the store needs virtual-hosted URLs.

CORS must still be set on the bucket (dashboard if the provider has one, otherwise the AWS CLI). Generic S3 form, saved as `cors.json`:

```json
{
  "CORSRules": [
    {
      "AllowedOrigins": ["https://flasherlcd.vercel.app", "http://127.0.0.1:8101"],
      "AllowedMethods": ["PUT", "GET", "HEAD"],
      "AllowedHeaders": ["Content-Type", "Content-MD5", "x-amz-*"],
      "ExposeHeaders": ["ETag"],
      "MaxAgeSeconds": 3600
    }
  ]
}
```

```powershell
aws s3api put-bucket-cors --bucket BUCKET_NAME --cors-configuration file://cors.json --endpoint-url https://ENDPOINT_HOST
```

(Use the store's access key and secret as `AWS_ACCESS_KEY_ID` / `AWS_SECRET_ACCESS_KEY` in your own shell for that one command. If the CLI
rejects it with a checksum error, add `--checksum-algorithm` options per the provider docs or use the provider's dashboard.)

## How it works

- `vercel.json`: runtime `vercel-php@0.7.4` (PHP 8.3), `public/` is the static output, everything else goes to `api/index.php`,
  which points every Laravel cache/compiled-view/storage path at `/tmp` (the rest of the disk is read-only) and then boots `public/index.php`.
  The npm/vite build is switched off (the views do not use Vite).
- Videos never pass through Vercel: the browser PUTs to R2 with a presigned URL (`files.upload.init`), then calls
  `files.upload.complete`, which re-checks size, real content type, zip `index.html`, quota and hashes the file.
  Dashboard downloads and device downloads are 302 redirects to short-lived presigned GET URLs.
- Postgres: the app uses emulated prepared statements (Neon's pooler is pgbouncer in transaction mode); `DB_EMULATE_PREPARES` turns that off.
- Abandoned uploads leave objects with no database row. A lifecycle rule cannot tell them from real files, so run
  `php artisan media:prune-orphans --dry-run` (then without `--dry-run`) now and then, with the same pulled env file as in step 3.

## Known limits

- **Not verified before go-live:** Postgres (the test-suite ran on SQLite only; no Postgres was available), and a real R2 round trip
  (presigned PUT/GET, CORS). The presigned URLs were checked offline with the real SDK (path-style S3 endpoint, signed header = `host` only,
  no checksum parameters). Do the smoke test in step 10.
- `vercel-php` is community maintained, not supported by Vercel. 0.7.4 is its PHP 8.3 build; its extension list is only documented for the
  newest build, so if the first migration or a page says a PHP extension is missing (`pdo_pgsql`), tell the developer.
- Function request bodies are limited to 4.5 MB, which is why uploads go straight to R2; the multipart `files.upload` endpoint is refused in direct mode.
- Direct mode: zip (web) uploads larger than 100 MB are rejected; files larger than 512 MB get `sha256 = null` (size is still verified, the
  player skips the hash). Video/audio duration comes from the browser (null if unreadable). Limits live in `config/signage.php`.
- Screenshots/logs from devices are stored in the bucket under `device-files/` in direct mode.
- The Android APK is not in the repo: host it elsewhere and set `PLAYER_APK_URL` (optional) or `/player/download` has nothing to serve.
  The Android source was changed to follow R2's redirect and tolerate a null sha256; build and install a new APK before real devices use R2.
- Sessions, cache and rate limits use the database (a query each); `QUEUE_CONNECTION=sync` runs jobs inside the request.
- Vendor size without dev packages is about 116 MB (limit 250 MB).
