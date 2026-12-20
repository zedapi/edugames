# EduGames.uz

Laravel 12 application for educational materials and online games.

Production deployment, worker, scheduler, monitoring, rollback, backup, restore and health-check procedures are operated from a separate private repository and are not part of this one. The host-side artefacts this application ships with live under `deploy/` and `scripts/`.

## Continuous Integration

Four workflows run in GitHub Actions. `CI` is the pull-request gate and runs four jobs in
parallel: `deploy-artefacts` checks the shell and nginx artefacts under `deploy/` and
`scripts/`, `checks` runs the static gates and the JavaScript, realtime and Python suites,
`browser` runs the Playwright specs, and `tests` runs the PHP suite. `Release` builds the
deployment artifact behind the same gate, `Security audit` re-runs the dependency audits
weekly, and `Lockfile refresh` completes `package-lock.json` on Linux.

`bash scripts/ci-local.sh` runs the fast gates on a development machine and leaves the build,
the browser suite, the PHP suite and the dependency audits to Actions; add `--full` to run those
too, as a change to a risk area does before its push.

## Requirements

- PHP `8.3+`
- Composer
- Node.js `20+` and npm
- MySQL `8+`
- Redis `6+` recommended for realtime and cache

## First Setup

```bash
composer install
npm install
cp .env.example .env
php artisan key:generate
php artisan migrate --seed
```

If you use Windows PowerShell, replace `cp` with:

```powershell
Copy-Item .env.example .env
```

## Important `.env` Values

Minimum local configuration:

```env
APP_URL=http://127.0.0.1:8000
PUBLIC_APP_URL=https://your-public-app-domain.example

DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=edugames
DB_USERNAME=root
DB_PASSWORD=

REDIS_HOST=127.0.0.1
REDIS_PORT=6379
REDIS_PASSWORD=

GAME_ONLINE_TOKEN_SECRET=<generate-a-unique-64-character-random-secret>
GAME_ONLINE_INTERNAL_SECRET=<generate-a-different-64-character-random-secret>
GAME_ONLINE_APP_URL=http://127.0.0.1:8000
GAME_ONLINE_SOCKET_URL=http://127.0.0.1:3100
GAME_ONLINE_SOCKET_PATH=/socket.io
GAME_ONLINE_SOCKET_SCHEME=http
GAME_ONLINE_HOST=127.0.0.1
GAME_ONLINE_PORT=3100
```

Notes:

- `GAME_ONLINE_SOCKET_URL` can be left empty if `GAME_ONLINE_HOST`, `GAME_ONLINE_PORT`, and `GAME_ONLINE_SOCKET_SCHEME` are set correctly.
- `PUBLIC_APP_URL` should point to the public HTTPS domain used in emails, payment receipts, and queue-driven links. Keep `APP_URL` local for development if needed.
- `TRUSTED_PROXIES` should contain only your real reverse proxies or load balancers. Do not use `*` on an internet-facing app unless you fully control every hop in front of it.
- `GAME_ONLINE_TOKEN_SECRET` and `GAME_ONLINE_INTERNAL_SECRET` are required for the online game websocket server.
- `php artisan migrate --seed` creates the initial plans, education catalog, and roles. It creates a bootstrap superadmin only when both `SUPERADMIN_EMAIL` and `SUPERADMIN_PASSWORD` are explicitly configured.
- `SUPERADMIN_NAME` and `SUPERADMIN_USERNAME` are optional. If both required superadmin values are absent, seeding safely skips superadmin creation; partial credentials fail seeding.
- If `OPENAI_CROSSWORD_KEY` or `OPENAI_TOPIC_KEY` are missing, AI-backed generators will not work, but worksheet, math-crossword, and most local UI flows still run.

## Run The App

Backend:

```bash
php artisan serve --host=127.0.0.1 --port=8000
```

Frontend dev server:

```bash
npm run dev
```

Production frontend build:

```bash
npm run build
```

## Run Online Game Websocket

Start the websocket server in a separate terminal:

```bash
npm run game-online:ws
```

Expected local endpoints:

- App: `http://127.0.0.1:8000`
- Websocket: `http://127.0.0.1:3100`

If the online page shows a server boot error, verify:

- Laravel app is running
- database migrations are applied
- `.env` has valid `GAME_ONLINE_*` values
- MySQL is reachable
- Redis is reachable; the realtime servers intentionally fail startup when the Redis adapter cannot connect

## Support Realtime Setup

User-side support chat already includes realtime listeners through Laravel Reverb + Echo. For the chat to update instantly between user and staff, keep all of the following enabled:

```env
BROADCAST_CONNECTION=reverb
QUEUE_CONNECTION=database

REVERB_APP_ID=local-app
REVERB_APP_KEY=local-key
REVERB_APP_SECRET=local-secret
REVERB_HOST=127.0.0.1
REVERB_PORT=8080
REVERB_SCHEME=http
REVERB_SERVER_PATH=

VITE_REALTIME_ENABLED=true
VITE_REVERB_APP_KEY="${REVERB_APP_KEY}"
VITE_REVERB_HOST="${REVERB_HOST}"
VITE_REVERB_PORT="${REVERB_PORT}"
VITE_REVERB_SCHEME="${REVERB_SCHEME}"
VITE_REVERB_PATH="${REVERB_SERVER_PATH}"
```

Start the extra processes in separate terminals:

```bash
php artisan reverb:start --host=127.0.0.1 --port=8080
php artisan queue:work
```

Operational notes:

- Support chat ticket, message, and presence broadcasts are sent immediately after commit, so websocket updates do not wait for `queue:work`.
- `queue:work` is still required for queued mail, notifications, and other background jobs.
- `VITE_REALTIME_ENABLED=false` disables Echo on the frontend intentionally.
- If you expose the app through `ngrok` or a reverse proxy, `REVERB_HOST`, `REVERB_PORT`, and `REVERB_SCHEME` must match the public websocket entrypoint.
- The user-facing support thread uses websocket updates. The Filament admin support list also auto-refreshes every `5s`, so new replies appear in the queue without a manual reload even if Echo is disabled in the panel.

## Telegram Notification Bot

Delivers billing notifications to users who link their Telegram account from their profile page. Users link with `/start` (deep link or manual code) and unlink with `/stop`.

Two things are required and are easy to miss:

- **a public HTTPS URL** — Telegram only delivers to a public endpoint, never to `127.0.0.1`
- **a running queue worker** — incoming updates and outgoing messages are both queued

### 1. Create the bot

Talk to [@BotFather](https://t.me/BotFather) → `/newbot` → copy the token and the bot username.

Generate a webhook secret (min. 32 chars, letters/digits/`_`/`-` only):

```bash
php artisan tinker --execute="echo Str::random(48);"
```

### 2. Configure

Set the values in **Admin → Settings → Telegram bot**. The token and webhook secret are stored encrypted, never echoed back to the browser, and redacted from the audit log. Leave a secret field blank to keep the stored value.

For a fresh install you can bootstrap from `.env` instead, then move them into the encrypted store:

```env
TELEGRAM_NOTIFICATIONS_ENABLED=true
TELEGRAM_BOT_TOKEN=
TELEGRAM_BOT_USERNAME=@YourBot
TELEGRAM_WEBHOOK_SECRET=
```

```bash
php artisan settings:import-env
```

After importing, the four `TELEGRAM_*` keys can be removed from `.env`.

### 3. Register the webhook

```bash
php artisan telegram:webhook set     # uses PUBLIC_APP_URL + /webhooks/telegram
php artisan telegram:webhook info    # show current status
php artisan telegram:webhook delete  # unregister
```

Options: `--url=https://host/webhooks/telegram` to override the target, `--drop-pending` to discard updates Telegram queued while no webhook was registered.

The command refuses `http://` and localhost targets, because Telegram cannot reach them.

For **local testing**, expose the app through an HTTPS tunnel first:

```bash
ngrok http 8000
php artisan telegram:webhook set --url=https://<tunnel-host>/webhooks/telegram
```

### 4. Run the worker

```bash
php artisan queue:work
```

The scheduler (`php artisan schedule:work`) additionally runs `notifications:dispatch-pending-deliveries` every five minutes, which retries failed sends and recovers updates that were accepted but never queued.

### Verify

```bash
php artisan telegram:webhook info
```

`url` should show your endpoint and `last_error_message` should be empty. Then send `/start` to the bot — it must reply.

If the bot does not reply:

- `telegram:webhook info` shows an empty `url` → the webhook was never registered, run `telegram:webhook set`
- `last_error_message` is set → Telegram cannot reach the URL; check TLS, DNS, and that `POST /webhooks/telegram` is publicly reachable
- `url` is fine but nothing happens → confirm `queue:work` is running, then check the `telegram_updates` table: no rows means the request never arrived, `state = queued` means the worker is not consuming
- `403` in the access log → the stored webhook secret and the one registered with Telegram differ; run `telegram:webhook set` again after changing it
- credentials changed but nothing applied → settings are cached for 5 minutes; run `php artisan cache:clear`

Notes:

- Only `message` and `edited_message` updates are requested, and each update id is processed once.
- On a Windows dev box where the system trust store is unusable, set `TELEGRAM_CA_BUNDLE` (falls back to `CDN_MEDIA_CA_BUNDLE`).
- Notification delivery is opt-in per notification and limited to non-authentication content; auth, password, and verification messages are never sent to Telegram.

## Tests

Run all tests:

```bash
php artisan test
```

Run the focused material test suite:

```bash
php artisan test tests/Unit/WorksheetGeneratorServiceTest.php tests/Unit/MathCrosswordGeneratorServiceTest.php tests/Feature/MaterialBugFixesTest.php tests/Feature/MaterialPagesSmokeTest.php
```

## Material Features Added In This Iteration

- Worksheet supports one or many operations, including `compare`
- Mixed worksheet generation auto-distributes the selected operations evenly in grouped blocks
- Worksheet PDF uses compact top-down packing instead of stretching rows into the middle of the page
- Compare tasks render with tighter visual spacing in preview and PDF
- New `math-crossword` builder supports multi-operation arithmetic puzzles, `1/2/3` digit settings, `15/20/25/30` question counts, `random/all` hide modes, interactive online solving, and PDF export

## NEW

### Realtime / Reverb / Online Game / Support Chat

Required local services:

- MySQL must be running
- Redis must be running on `127.0.0.1:6379`
- `APP_URL` may stay local, but `PUBLIC_APP_URL` should be the real HTTPS domain used in emails
- if the public site runs on `https`, websocket traffic for Reverb should be exposed through the same public domain or a dedicated TLS websocket endpoint; frontend fallbacks alone are not enough without server proxying

Recommended `.env` values:

```env
APP_URL=http://127.0.0.1:8000
PUBLIC_APP_URL=https://your-public-app-domain.example
TRUSTED_PROXIES=127.0.0.1,::1

BROADCAST_CONNECTION=reverb
QUEUE_CONNECTION=database

REVERB_HOST=127.0.0.1
REVERB_PORT=8080
REVERB_SCHEME=http
REVERB_SERVER_HOST=0.0.0.0
REVERB_SERVER_PORT=8080
REVERB_ALLOWED_ORIGINS="${APP_URL},${PUBLIC_APP_URL}"

VITE_REALTIME_ENABLED=true
VITE_REVERB_APP_KEY="${REVERB_APP_KEY}"
VITE_REVERB_HOST="${REVERB_HOST}"
VITE_REVERB_PORT="${REVERB_PORT}"
VITE_REVERB_SCHEME="${REVERB_SCHEME}"

GAME_ONLINE_APP_URL=http://127.0.0.1:8000
GAME_ONLINE_SOCKET_URL=http://127.0.0.1:3100
GAME_ONLINE_SOCKET_PATH=/socket.io
GAME_ONLINE_SOCKET_SCHEME=http
GAME_ONLINE_HOST=127.0.0.1
GAME_ONLINE_PORT=3100
BILLING_ALLOW_FAKE_SEEDING=false
```

Start order:

```bash
php artisan serve --host=127.0.0.1 --port=8000
php artisan queue:work --tries=1
php artisan reverb:start --host=127.0.0.1 --port=8080
npm run game-online:ws
npm run dev
```

Windows PowerShell example with separate terminals:

```powershell
php artisan serve --host=127.0.0.1 --port=8000
php artisan queue:work --tries=1
php artisan reverb:start --host=127.0.0.1 --port=8080
npm run game-online:ws
npm run dev
```

What each process is used for:

- `php artisan serve`: Laravel web app
- `php artisan queue:work`: payment emails, notifications, and other background tasks
- `php artisan reverb:start`: Laravel websocket broadcast server for support chat and realtime notification updates
- `npm run game-online:ws`: separate Socket.IO server for the online game mode
- `npm run dev`: Vite frontend for local JS/CSS updates

Quick verification:

- App: `http://127.0.0.1:8000`
- Reverb websocket port: `127.0.0.1:8080`
- Online game websocket port: `127.0.0.1:3100`
- Support chat page: `http://127.0.0.1:8000/uz/support`
- Online game page: `http://127.0.0.1:8000/uz/games/online`

If support chat is not updating instantly:

- confirm `queue:work` is running
- confirm `php artisan reverb:start` is running
- confirm `VITE_REALTIME_ENABLED=true`
- confirm Redis is reachable on `127.0.0.1:6379`

If online game does not connect:

- confirm `npm run online-quiz:ws` is running
- confirm `GAME_ONLINE_SOCKET_URL` matches port `3100`
- confirm Redis is running because the game websocket server uses the Redis adapter
