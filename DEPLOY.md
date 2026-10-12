# Deploying the CommerceFlow API - free: Render + Aiven

Free, no credit card needed for either:

- **Render** (free web service) runs the API from the `Dockerfile`.
- **Aiven** (free plan) hosts the MySQL database.
- **UptimeRobot** (free) pings the API every 5 minutes so it stays awake.

If you later outgrow this, see "Moving to a paid server" at the bottom - the
database is plain MySQL, so moving is just copying it.

## Read this first: what "free" means here

| Limit | What it means for you |
|---|---|
| Render free services **sleep after 15 minutes with no requests** and take about a minute to wake up. | The UptimeRobot ping (step 6) prevents this. Without it, a customer message sent while the API sleeps reaches you late. |
| 750 free instance-hours a month. | One always-awake service uses 744 hours, so it fits - but only one. |
| Render may **restart the service at any time**. | Expect an occasional short blip. Facebook retries webhooks that fail. |
| Render's disk is wiped on every restart. | Nothing important lives on it: logs go to Render's log viewer, photos go to Cloudinary, data is in MySQL. |
| Aiven free MySQL: **1 GB, 76 connections, no uptime guarantee**; it can be powered off if unused. | The same ping also queries the database, which counts as use. Aiven emails you before powering it off; you can switch it back on. |
| **Render blocks outbound SMTP** (ports 25/465/587) on free services. | Gmail SMTP will not work. Email goes through Resend (step 7). |

## What has and has not been checked

Checked on this repo: the 93 automated tests; the app boots in production mode
from cached config using only the variables in `.env.example`; migrations run on
an empty database; `composer audit` shows no known problems in production
dependencies; the lock file installs on PHP 8.2 and later.

**Not checked: the Docker image itself.** There is no Docker on the development
PC, so the first Render build is the real test. If it fails, the build log shows
exactly where - see "Troubleshooting".

## 1. Create the database (Aiven)

1. Sign up at aiven.io (no card). Create a service: **MySQL -> Free plan**. Pick
   the region closest to Bangladesh that is offered (Singapore or India if
   available).
2. When it is running, open the service **Overview** and note: host, port, user,
   password and database name (usually `defaultdb`).
3. On the same page, copy the **CA certificate** text (starts with
   `-----BEGIN CERTIFICATE-----`). Aiven only accepts encrypted connections.

## 2. Make the app key

On your PC, in the `backend` folder:

```
php artisan key:generate --show
```

Copy the `base64:...` line. **Save it in a password manager.** It encrypts
Facebook tokens and every seller's courier keys; if it is ever lost or changed,
sellers must re-enter them.

## 3. Create the service (Render)

1. Sign up at render.com with your GitHub account. Allow access to the private
   repo `commerceflow-backend`.
2. **New -> Blueprint** -> pick `commerceflow-backend`. Render reads
   `render.yaml` (Docker, free plan, health check `/up`).
3. Render asks for the secret values. Fill in:

| Variable | Value |
|---|---|
| `APP_KEY` | from step 2 |
| `APP_URL` | `https://commerceflow-api.onrender.com` for now; correct it after step 4 if Render gave a different address |
| `FRONTEND_URL` | your React app's address, e.g. `https://your-app.vercel.app` |
| `CORS_ALLOWED_ORIGINS` | the same address (no trailing slash) |
| `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD` | from Aiven (step 1) |
| `DB_SSL_CA_PEM` | the CA certificate text from Aiven (paste the whole block) |
| `FACEBOOK_VERIFY_TOKEN` | a password you invent; the same text goes into Facebook (step 5) |
| `FACEBOOK_APP_SECRET` | Facebook app -> Settings -> Basic -> App Secret |
| `CLOUDINARY_CLOUD_NAME`, `CLOUDINARY_API_KEY`, `CLOUDINARY_API_SECRET` | from cloudinary.com |
| `RESEND_API_KEY`, `MAIL_FROM_ADDRESS` | see step 7 (can be filled in later) |

The first build takes several minutes. Watch the **Logs** tab.

## 4. Check it started

- Logs should end with Apache starting (migrations run on every start; "Nothing to
  migrate" is normal after the first time).
- Open `https://<your-service>.onrender.com/up` -> 200.
- Open `.../api/health` -> `{"status":"ok"}`. That means the database works too.
- If your address differs from `APP_URL`, fix `APP_URL` in the service's
  **Environment** tab. After changing any variable Render restarts the service.

## 5. Connect the other pieces

- **Vercel (frontend):** set `VITE_API_URL=https://<your-service>.onrender.com/api`
  and redeploy the frontend (Vite bakes it in at build time).
- **Facebook:** developers.facebook.com -> your app -> Messenger -> Webhooks:
  callback URL `https://<your-service>.onrender.com/api/webhooks/messenger`,
  verify token = `FACEBOOK_VERIFY_TOKEN`, subscribe to `messages`. Each seller then
  pastes their Page ID and Page Access Token in Settings.
- **Sellers** register, and enter their own courier keys in Settings -> Couriers.

## 6. Keep it awake (UptimeRobot)

1. Sign up at uptimerobot.com (free).
2. **Add monitor**: type HTTP(s), URL `https://<your-service>.onrender.com/api/health`,
   interval **5 minutes**, and turn on email alerts.

This does three jobs: stops Render from sleeping the service, keeps the Aiven
database in use, and emails you if either is down.

## 7. Email (Resend)

Order and password-reset emails go out through Resend's web API (SMTP is blocked
on Render's free tier).

1. Sign up at resend.com (free: 3,000 emails a month, 100 a day).
2. Create an API key -> `RESEND_API_KEY`.
3. **Sending to customers needs a domain you own.** Resend only lets an unverified
   test address email *yourself*. Add a domain in Resend, add the DNS records it
   shows, then set `MAIL_FROM_ADDRESS` to an address on that domain
   (e.g. `orders@yourdomain.com`). A `.com` costs about $10 a year; some cheaper
   endings cost a few dollars. A `vercel.app` address cannot be used.

Until a domain is verified: the app works, order-status emails fail quietly (they
are logged), but **"Forgot password" will return an error** for sellers.

## Updating the app

Push to the `main` branch of `commerceflow-backend`; Render rebuilds and
restarts automatically. To roll back: Render -> the service -> **Events/Deploys**
-> redeploy an earlier deploy.

## Moving to a paid server later

When real sellers depend on this, a $4-5/month VPS is more dependable (no
sleeping, no restarts). The move: `mysqldump` the Aiven database, import it on
the new server's MySQL, point `DB_*` there. Ask for the VPS setup script.

## Troubleshooting

| You see | Likely cause |
|---|---|
| Build fails at `composer install`, mentions an `ext-` | a PHP extension is missing from the base image; add it in the Dockerfile's `docker-php-ext-install` line |
| Logs: `APP_KEY is not set` | add `APP_KEY` (step 2) |
| Logs: `Database not reachable after 5 attempts` | wrong `DB_*` values, or the Aiven service is powered off - switch it on in Aiven |
| `SQLSTATE ... SSL` / `certificate verify failed` | `DB_SSL_CA_PEM` missing or incomplete - paste the full certificate including the BEGIN/END lines |
| Browser says CORS error | `CORS_ALLOWED_ORIGINS` must equal the frontend address exactly (https, no trailing slash) |
| Facebook says "Couldn't validate the callback URL" | `FACEBOOK_VERIFY_TOKEN` differs from what you typed in Facebook, or the service is asleep |
| Webhook returns 403 | `FACEBOOK_APP_SECRET` is missing or wrong (every call is rejected without it) |
| Everything slow after a quiet period | the service had gone to sleep - check the UptimeRobot monitor is running |

## Known gaps worth fixing next

- No rate limiting on `/api/login`, `/api/register`, `/api/forgot-password`.
- Behind Render's proxy every request appears to come from the proxy until trusted
  proxies are configured - needed before IP-based rate limiting means anything.
- `/api/forgot-password` tells you whether an email has an account.
- Cancelled / returned / deleted orders do not give their stock back.
- The default CORS regex matches any Vercel project named `commerceflow-frontend*`;
  set `CORS_ALLOWED_ORIGIN_PATTERNS` to an empty value to switch it off.
