# Deploying the CommerceFlow API (Railway)

The old `railway.json` / `nixpacks.toml` were removed. They pinned Railway's
retired Nixpacks builder and started PHP's built-in dev server (`php -S`),
which handles one request at a time - a problem because Facebook sends
Messenger webhooks concurrently. Railway now builds PHP apps with **Railpack**
(automatic: it sees `artisan`, installs Composer dependencies, serves with
FrankenPHP/Caddy). Everything is configured in the Railway dashboard.

## Verified before writing this

Done on the repo (see the test suite and a production-style dry run):

- `composer install --no-dev` works, and the lock file installs on PHP 8.2
  (`config.platform.php` is pinned to 8.2.0 so Composer never picks packages that
  need a newer PHP than the server might use).
- `composer audit --no-dev` reports 0 advisories (was 31).
- With config/route/event/view caches built from **only** the variables in
  `.env.example`, and the `.env` file then deleted, the app boots; registration,
  settings, the signed Messenger webhook, CORS and password reset all work.
- Migrations run cleanly on an empty database. The seeder creates no accounts.

**Not verified** (needs the real host): Railpack/FrankenPHP itself, MySQL on
Railway, HTTPS behind Railway's proxy. Check these in the first deploy's logs.

## 1. Create the service

1. Railway -> New Project -> **Deploy from GitHub repo** -> `commerceflow-backend`
   (grant Railway access to the private repo). If you deploy from the monorepo
   instead, set the service's **Root Directory** to `backend`.
2. In the same project: **New -> Database -> MySQL**.

## 2. Set variables on the API service (before the first deploy)

Railpack caches config during the build, so set these first; after changing any
variable later, **redeploy** the service or the change may not apply.

| Variable | Value |
|---|---|
| `APP_NAME` | `CommerceFlow` |
| `APP_ENV` | `production` |
| `APP_DEBUG` | `false` |
| `APP_KEY` | output of `php artisan key:generate --show` (run locally). **Store it in a password manager** - see "APP_KEY" below |
| `APP_URL` | `https://<your-api-domain>` (after step 4; redeploy once it is known) |
| `FRONTEND_URL` | your React app's address, e.g. `https://app.example.com` |
| `CORS_ALLOWED_ORIGINS` | the same frontend address(es), comma-separated |
| `CORS_ALLOWED_ORIGIN_PATTERNS` | leave **empty** unless you want Vercel preview URLs. If unset, the default regex still allows `commerceflow-frontend*.vercel.app` |
| `DB_CONNECTION` | `mysql` |
| `DB_URL` | reference to the MySQL service's connection URL: `${{MySQL.MYSQL_URL}}` (confirm the exact variable name on the MySQL service's Variables tab; if there is no URL, set `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD` from its `MYSQLHOST`, `MYSQLPORT`, `MYSQLDATABASE`, `MYSQLUSER`, `MYSQLPASSWORD`) |
| `SESSION_DRIVER` / `CACHE_STORE` | `database` |
| `QUEUE_CONNECTION` | `sync` |
| `LOG_CHANNEL` | `stderr` |
| `LOG_LEVEL` | `error` |
| `FACEBOOK_VERIFY_TOKEN` | a password you invent (same text goes into Facebook, step 5) |
| `FACEBOOK_APP_SECRET` | Facebook app -> Settings -> Basic -> App Secret |
| `CLOUDINARY_CLOUD_NAME`, `CLOUDINARY_API_KEY`, `CLOUDINARY_API_SECRET` | from cloudinary.com |
| `MAIL_MAILER` + `MAIL_*` (or `RESEND_API_KEY`) and `MAIL_FROM_ADDRESS`, `MAIL_FROM_NAME` | your email provider |
| `RAILPACK_SKIP_MIGRATIONS` | `true` (migrations run in the pre-deploy step below, not on every container start) |

Courier keys (SteadFast / Pathao / RedX) are **not** variables - each seller
enters their own in Settings -> Couriers.

## 3. Service settings (dashboard)

- **Pre-deploy command:** `php artisan migrate --force` (a failed migration
  stops the deploy and keeps the old version running).
- **Healthcheck path:** `/up`
- Builder: leave on the default (Railpack). Do not set a custom start command.

## 4. Public address

Service -> Settings -> Networking -> **Generate Domain** (or attach your own).
Put that address in `APP_URL`, redeploy.

## 5. Connect the other pieces

- **Vercel (frontend):** set `VITE_API_URL=https://<your-api-domain>/api`, then
  redeploy the frontend (Vite bakes it in at build time).
- **Facebook:** developers.facebook.com -> your app -> Messenger -> Webhooks:
  callback URL `https://<your-api-domain>/api/webhooks/messenger`, verify token =
  `FACEBOOK_VERIFY_TOKEN`, subscribe to `messages`. Each seller then pastes their
  Page ID and Page Access Token in Settings (the old database - and the tokens
  in it - is gone).
- **Sellers** register again and re-enter courier keys in Settings -> Couriers.
  To copy the *old shared* `.env` keys into one seller instead, set those
  variables temporarily and run `php artisan couriers:import-env <business-id>`
  from a Railway shell, then delete the variables.

## 6. Check it worked

1. Deploy log shows migrations finishing and the app starting under
   FrankenPHP/Caddy (**not** `php -S`).
2. `https://<api>/up` returns 200.
3. Register a test seller from the real frontend; sign in; open Settings.
4. Send a test message to a connected Page; it appears in Inbox. Facebook's
   "Test" button on the webhook should get a 200, and a request without a valid
   signature must get 403.
5. Book a parcel with courier **test mode** on; then a real one.

## APP_KEY

It encrypts Facebook Page tokens and every seller's courier keys in the
database. If it changes, those become unreadable and sellers must re-enter them.
Generate it once, keep it. To rotate on purpose, put the old key in
`APP_PREVIOUS_KEYS` so existing data stays readable.

## Rollback

Railway -> Deployments -> redeploy a previous one. Migrations only move forward;
the new ones in this release only add a column and re-encrypt tokens in place
(both reversible with `php artisan migrate:rollback --step=2`, taken *before* a
rollback of the code).

## Known gaps worth fixing next

- No rate limiting on `/api/login`, `/api/register`, `/api/forgot-password`.
- Behind Railway's proxy every request shares the proxy's IP unless trusted
  proxies are configured - needed before IP-based rate limiting means anything.
- `/api/forgot-password` tells you whether an email has an account.
- Cancelled / returned / deleted orders do not give their stock back.
- The default CORS regex matches any Vercel project named `commerceflow-frontend*`.
