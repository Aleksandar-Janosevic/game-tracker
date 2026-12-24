---
title: Self-hosting
description: Run your own Game Tracker server locally or on Laravel Cloud.
order: 4
---

The website is a Laravel app in the repository's `laravel/` folder. It needs PostgreSQL.

The admin panel uses [Laravel Nova](https://nova.laravel.com), a paid package, so you need a Nova license to install the app.

## Run it locally

```bash
cd laravel
composer config --global http-basic.nova.laravel.com YOUR_NOVA_EMAIL YOUR_LICENSE_KEY
composer install
cp .env.example .env
php artisan key:generate
npm ci && npm run build
php artisan migrate
php artisan serve
```

Set your database details in `.env` before running the migrations.

## Settings

| Variable | Purpose |
| --- | --- |
| `INVITE_CODE` | The code people enter to register. Leave it empty to close registration. |
| `ADMIN_EMAIL` | The email of the registered account that can open the admin panel, from the menu under its name or at `/admin`. |
| `NOVA_LICENSE_KEY` | Your Laravel Nova license key. |
| `STEAMGRIDDB_API_KEY` | Fetches game artwork. Leave it empty to skip artwork. |
| `TRACKER_DOWNLOAD_URL` | The link behind the tracker download button. |

## Deploy to Laravel Cloud

1. Create an app from the repository with `laravel/` as the app root.
2. Attach a Serverless Postgres database.
3. Add the variables above.
4. Use these build commands, in this order:

```bash
composer config http-basic.nova.laravel.com YOUR_NOVA_EMAIL YOUR_LICENSE_KEY
composer install --no-dev
npm ci && npm run build
```

5. Add `php artisan migrate --force` as a deploy command.

You don't need a queue worker, scheduler or object storage.

## Point the tracker at your server

The server address is built into the tracker. To use your own server, change `API_URL` in `client/src/config.rs` and build the app yourself.

The [README](https://github.com/Aleksandar-Janosevic/game-tracker#readme) covers building the tracker, releases and the API.
