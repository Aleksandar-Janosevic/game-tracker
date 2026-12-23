# Game Tracker

Private, multi-user playtime tracker for non-Steam PC games.

* `laravel/`: Laravel 13 backend (Postgres, Sanctum tokens, SteamGridDB artwork, analytics).
* `client/`: `game-tracker.exe`, a single-file Rust tray app that detects running games,
  records sessions in SQLite and uploads them after each game closes.
* `.github/workflows/release.yml`: builds the Windows exe on `v*` tags and attaches it to a release.

```
.
├── .github/workflows/release.yml
├── client/
│   ├── .cargo/config.toml        # +crt-static for x86_64-pc-windows-msvc
│   ├── Cargo.toml / Cargo.lock
│   └── src/
│       ├── main.rs               # windows_subsystem, wiring, single-instance lock
│       ├── app.rs                # egui window: Status / Tracked Games / Settings
│       ├── tray.rs               # tray icon + menu, events forwarded over a channel
│       ├── tracker.rs            # process polling thread, session lifecycle
│       ├── sync.rs               # async uploader with retry/backoff, connection test
│       ├── sign_in.rs            # browser sign-in (loopback redirect + PKCE)
│       ├── db.rs                 # bundled SQLite queue (crash recovery)
│       ├── discovery.rs          # finds installed games (Epic, GOG, Ubisoft, Xbox, folders)
│       ├── config.rs             # %APPDATA%\GameTracker\{config,games}.toml
│       ├── state.rs              # state shared between threads
│       ├── autostart.rs          # "Launch on computer startup"
│       ├── update.rs             # launch check for a newer GitHub release
│       ├── icon_art.rs           # programmatic RGBA icon, shared with build.rs
│       └── icon.rs               # tray and window icons
└── laravel/
    ├── app/Services/{StatsCompilerService,SteamGridDbService,GameCatalogService}.php
    ├── app/Http/Controllers/{ConnectController,DashboardController,GameController,TokenController}.php
    ├── app/Http/Controllers/Api/SessionController.php
    ├── app/Http/Controllers/Auth/AuthController.php
    ├── app/Http/Requests/{StoreGameSessionRequest,ReportFilterRequest}.php
    ├── app/Rules/ValidInviteCode.php
    ├── app/Console/Commands/RefreshGameArtwork.php
    ├── app/Models/{User,Game,GameSession}.php
    ├── database/migrations/…games, game_sessions, users.timezone
    ├── routes/{web,api}.php
    └── tests/Feature/{SessionIngestionTest,StatsCompilerTest,ConnectTest,WebTest}.php
```

## Backend

### Local setup

```bash
cd laravel
composer install
cp .env.example .env && php artisan key:generate
# Postgres is required: the analytics use DATE_TRUNC, generate_series, FILTER and window functions.
php artisan migrate
php artisan serve
```

Tests run against a real Postgres database (`tracker_test`, see `phpunit.xml`): `php artisan test`.

### Environment

| Variable | Purpose |
| --- | --- |
| `DB_CONNECTION=pgsql` | Laravel Cloud Serverless Postgres |
| `SESSION_DRIVER=database`, `CACHE_STORE=database` | No Redis, so the app can scale to zero |
| `QUEUE_CONNECTION=sync` | No workers; artwork lookups run inline with a short timeout |
| `INVITE_CODE` | Shared code friends enter on `/register`. Empty closes registration |
| `ADMIN_EMAIL` | Email of the registered account that may open `/admin` (comma-separate several). Empty closes the admin panel |
| `NOVA_LICENSE_KEY` | [Laravel Nova](https://nova.laravel.com) license key, used by the admin panel |
| `STEAMGRIDDB_API_KEY` | SteamGridDB API v2 key. Empty skips artwork |
| `STEAMGRIDDB_TIMEOUT`, `STEAMGRIDDB_CONNECT_TIMEOUT` | Seconds, default 6 and 3 |
| `TRACKER_DOWNLOAD_URL` | Link for the "Download Windows Tracker" button |

### Laravel Cloud

1. Create the app from this repository with `laravel/` as the app root.
2. Attach a Serverless Postgres database (Cloud injects the `DB_*` variables).
3. Set the variables above, and add `php artisan migrate --force` as a deploy command.
   The build needs `npm ci && npm run build` (the UI is maryUI + daisyUI, compiled by Vite).
   Nova is a paid package, so put this before `composer install` in the build commands, or the build fails:
   `composer config http-basic.nova.laravel.com YOUR_NOVA_EMAIL YOUR_LICENSE_KEY`
4. No queue cluster, scheduler or object storage is needed. Artwork URLs point at SteamGridDB's CDN.

`php artisan games:refresh-artwork` retries artwork for games that were created while
SteamGridDB was unreachable (`--game=slug`, `--force`).

### Admin panel

`/admin` is [Laravel Nova](https://nova.laravel.com). Log in with the email and password of the account named in
`ADMIN_EMAIL` (register it first; redeploy after changing the variable on Laravel Cloud). It lists each user's name,
email, IP and last login. IP and last login are recorded from the first login after that feature was deployed.

* **Reset password** (the `...` menu) generates a new password, shows it once, and signs the user out of the website. Tracker tokens keep working.
* **Delete** removes the account with its play history and tracker tokens. It cannot be undone. You cannot delete your own account here.

Installing the app needs Nova credentials: run
`composer config --global http-basic.nova.laravel.com YOUR_NOVA_EMAIL YOUR_LICENSE_KEY` once on your machine.
Never commit `auth.json`, `vendor/` or `public/vendor/nova` (all git-ignored): Nova's code must not be redistributed.

### API

All requests except `POST /api/connect/token`: `Authorization: Bearer <token>`, `Accept: application/json`.

`GET /api/user` returns `{id, name, email, timezone}` (used by "Test Connection").

`POST /api/connect/token` with `{code, code_verifier}` is the last step of the tracker's browser
sign-in. Returns `{token, email}`, or `400` if the code is unknown, used, or older than 2 minutes.

`POST /api/sessions` (token ability `sessions:write`, 30 requests/minute):

```json
{
  "session_uuid": "4b0d8a52-6a8f-4c39-9a7e-2f1f7e3c9b11",
  "executable": "Hades.exe",
  "title": "Hades",
  "started_at": "2026-12-10T18:00:00Z",
  "ended_at": "2026-12-10T19:30:00Z",
  "duration_seconds": 5400
}
```

`201` new session, `200` same `session_uuid` already stored (safe to retry), `409` UUID belongs
to another user, `422` validation. `duration_seconds` is capped at the `started_at` to `ended_at` span.

Games are a shared catalog. A session is matched to a game by title slug, then by executable
name when that name is distinctive (generic names such as `game.exe` never merge games).
A new game triggers one SteamGridDB lookup: autocomplete search, then the 600x900 grid and
the hero banner fetched in parallel with `Http::pool`. Any failure leaves the URL null.
Each game also gets a static PNG icon (`icon_url`) for the desktop library grid.

Tracker library endpoints (ability `sessions:write`, 30 requests/minute). Games are named the
way the tracker sends them, `{title, executable}`:

* `POST /api/games/lookup` with `{"games": [{title, executable}, ...]}` (1 to 25). Returns, in
  order, each game's catalog entry (`slug`, `title`, `icon_url`, `cover_url`, `hero_url`) and this
  user's `total_seconds`, `sessions_count`, `last_played_at`. Unknown games are created and looked
  up on SteamGridDB, so the tracker can show artwork before the first session uploads.
* `POST /api/games/rename` with `{title, executable, new_title}`. The shared catalog row is never
  edited (other users may play the same game). Instead this user's sessions move to the catalog
  game for `new_title`, created with its own artwork if needed. If that game already exists in
  the user's history, the two merge. Returns `{moved_sessions, game}`.
* `POST /api/games/forget` with `{title, executable}` deletes only this user's sessions of that
  game. Returns `{deleted_sessions}`.

The SteamGridDB key (`STEAMGRIDDB_API_KEY`) stays on the server. The tracker only receives image
URLs on SteamGridDB's CDN and downloads them from there.

### Analytics (`StatsCompilerService`)

Every query is scoped to one `user_id` and bucketed in the user's timezone (`users.timezone`,
captured from the browser at registration). A session counts toward the local day it started on.

| Method | Returns |
| --- | --- |
| `dashboard($user, $range)` | `kpis`, `series`, `top_games`, `library` |
| `gameOverview($user, $game, $range)` | `game`, `kpis`, `series` |
| `kpis($user, ?$gameId)` | totals, this week vs last week %, last session, last opened, averages |
| `playtimeSeries($user, '7d'|'30d'|'90d'|'1y', ?$gameId)` | zero-filled daily points (weekly for `1y`) |
| `topGames($user, $limit, ?$from, ?$to)` | hours and share % per game |
| `library($user)` | one card per played game |
| `compileReport($user, ?$from, ?$to, ?$gameId)` | summary, per-game, daily, sessions |
| `compileRecap($user, 'week'|'month'|'year'|'all', ?$gameId)` | share %, sessions, longest streak, first-played label, distribution, top 3 games |

Recap share rules: a single game is measured against all of the user's playtime in the same
period. An all-games recap is measured against the current year (week, month) or all time (year).

### Web routes

| Route | Name | Notes |
| --- | --- | --- |
| `GET /` | `dashboard` | view `dashboard`: the game library (covers and titles only) |
| `GET /games/{slug}` | `games.show` | view `games.show`, 404 unless the user has played it |
| `GET /games/{slug}/recap?period=` | `games.recap` | JSON |
| `GET /recap?period=&game_id=` | `recap` | JSON, all games or one played game (the landing page's Export recap card) |
| `GET /stats/series?range=&game_id=` | `stats.series` | JSON |
| `GET/POST /connect`, `GET /connect/done` | `connect*` | "Connect this PC", opened by the tracker's Sign in button |
| `GET/POST /tokens`, `DELETE /tokens/{id}` | `tokens.*` | Sanctum tokens for the tracker |
| `GET/POST /login`, `/register`, `POST /logout` | | invite-code registration |

## Desktop client

Settings and data live in `%APPDATA%\GameTracker` (`~/.config/GameTracker` on Linux):
`config.toml`, `games.toml`, `sessions.db`, `tracker.log`.

* The window is styled like the web app (zinc + emerald, Inter, embedded under the SIL OFL in
  `client/assets/fonts`). The tray, window and .exe file icon is an emerald rounded square with
  the web app's puzzle-piece logo, drawn in code (`icon_art.rs`); `build.rs` embeds it in the exe.
* On launch it asks GitHub in the background for the latest release. If that is newer, a dialog
  offers the download. While a game is running the dialog waits until the game closes.
* The server URL is built in (`config::API_URL`, `https://game-tracker-production-pg7uia.laravel.cloud`).
  Debug builds can point at a local server with
  `GAME_TRACKER_API_URL=http://127.0.0.1:8000`; release builds ignore it. An old `api_url`
  line in `config.toml` is ignored.
* Sign in (Settings) opens `/connect` in the browser. The user logs in or registers if needed and
  clicks Connect this PC. The site redirects the browser to the tracker, which listens on a random
  `127.0.0.1` port, with a single-use code. The tracker swaps the code and its PKCE verifier for a
  Sanctum token and saves it in `config.toml`. Pasting a token still works under "Use an API token
  instead", and trackers that already have a token stay connected.
* The Library tab shows tracked games as 2:3 cover cards like the web library: SteamGridDB
  cover (the square icon if there is no cover, or the first letter until one is found), title
  and total playtime from the Cloud. Star a game to keep it
  first. Images are cached in `art\` next to the config and fetched again only when the server
  reports a different URL. Clicking a card opens an editor:
  * Name: renaming moves your Cloud history to the new name (see `POST /api/games/rename`).
    Sessions not uploaded yet are renamed locally. Offline renames are retried later.
  * Executable: type it or Browse. Games found in an install folder can drop folder matching.
  * Remove game: stops tracking it, deletes cached art, and optionally (checkbox) deletes its
    play history from the Cloud.
* First run (no token) opens the window on Settings. Later runs start hidden in the tray.
  Ctrl+V works in every field, and the token field also has a Paste button.
* Installed games are found automatically at startup (toggle under Library, + Add games):
  Epic Games manifests, GOG and Ubisoft Connect registry entries, uninstall entries from
  game publishers (Blizzard, EA, Riot, Rockstar, ...), the Xbox app's `XboxGames` folders and
  `Games` / `Epic Games` / `GOG Games` / `EA Games` folders on every drive. Steam is skipped.
  Each found game keeps its install folder, and any program running from that folder counts
  as the game (crash reporters and installers excluded), so launchers and Unreal
  `-Shipping.exe` processes are recognised without picking the exact exe. Removing a found
  game stops it from being re-added. Manual add (running process picker or Browse .exe) still works.
* Closing the window hides it. Tray menu: Open Tracker, Sync Now, Pause Tracking, Quit.
* Processes are scanned every 5 s (configurable). When a tracked game starts, a row is written to
  SQLite immediately and its end time is checkpointed every 60 s. A crash or power cut loses at
  most one checkpoint interval; the row is closed and uploaded on next start.
* Nothing is sent while a game runs. A session is uploaded once the game exits, so a
  scale-to-zero backend stays asleep during play. Failed uploads retry with backoff
  (1, 2, 5, 15, then 30 minutes) and are idempotent on `session_uuid`.
* Sleep or hibernate is detected as a clock jump between polls; the session ends at the last
  time the game was seen, and a new one starts if the game is still running after wake-up.
* Sessions under 30 s are discarded. Only one tracker instance runs per user.

Build locally:

```bash
cd client
cargo build --release --target x86_64-pc-windows-msvc   # on Windows
cargo build --release                                   # Linux needs libgtk-3-dev libxdo-dev libayatana-appindicator3-dev
```

## Releasing

```bash
git tag v0.1.0 && git push origin v0.1.0
```

The workflow tests and builds on `windows-latest` and attaches `game-tracker.exe` (plus a SHA-256
file) to the release. The exe takes its version from the tag, so installed copies see the new
release on their next launch. Point `TRACKER_DOWNLOAD_URL` at
`https://github.com/OWNER/REPO/releases/latest/download/game-tracker.exe`.
