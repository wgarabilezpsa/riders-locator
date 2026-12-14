# SDD Riders Locator

The [product plan](PLAN.md) and [implementation design](DESIGN.md) start with a signed two-phone feasibility test. `server/` is the Laravel 13 API and `mobile/` is the NativePHP Mobile 4 EDGE app. The first development slice provides the test-run API and an observer screen that can set a destination and display the latest accepted location.

## Local setup

In `server/`, with PHP 8.3 or later and Composer installed, run the following on a fresh checkout. The example configuration uses SQLite for local development. For staging, configure the `DB_*` settings for MySQL 8.4 and serve `server/public` over HTTPS.

```powershell
composer install
Copy-Item .env.example .env
php artisan key:generate
New-Item -ItemType File -Path database/database.sqlite
php artisan migrate
php artisan test
```

Enable `RIDERS_PROTOTYPE_ENABLED=true` on the test backend. Use `php artisan prototype:create --minutes=60` to create a run and issue a participant token. Enter the same run ID and participant token on two trusted test phones. Keep the token out of source control, build settings, command transcripts, and support logs. Run the Laravel scheduler every minute on staging so expired fixes and runs are physically deleted. `php artisan prototype:purge` runs that cleanup directly.

In `mobile/`, run `composer install`, copy `.env.example` to `.env`, and run `php artisan key:generate`. Set `RIDERS_PROTOTYPE_API_ORIGIN` to the staging HTTPS origin and `NATIVEPHP_APP_ID` to the test build's package or bundle ID. `php artisan test` exercises the EDGE screen without a phone. Follow the platform setup to install and run a native build. [NativePHP installation](https://nativephp.com/docs/mobile/4/getting-started/installation), [NativePHP build environment](https://nativephp.com/docs/mobile/4/getting-started/environment-setup)

## Prototype API

Send bearer credentials in the `Authorization` header. All times are UTC epoch milliseconds. The observer polls the snapshot about every three seconds and holds the token and displayed data in memory for the duration of the app session.

| Method and path | Credential | Result |
| --- | --- | --- |
| `GET /api/v1/prototype/runs/{run}/snapshot` | Participant | Current destination, sharing status, latest usable fix, server time, and run expiry |
| `PUT /api/v1/prototype/runs/{run}/destination` | Participant | Sets the test destination from `label`, `latitude`, and `longitude` |
| `POST /api/v1/prototype/runs/{run}/sharing` | Participant | Replaces the active sharing generation and returns `generation`, `upload_endpoint`, `upload_token`, and `expires_at` |
| `POST /api/v1/rides/{run}/location-beacon` | Upload | Accepts JSON with `latitude`, `longitude`, `accuracy` in meters, and `timestamp`. Returns `204` for an accepted fix or a valid duplicate or out-of-order fix. |
| `DELETE /api/v1/prototype/runs/{run}/sharing?generation={generation}` | Participant | Stops that generation and clears its live fix. An older or repeated stop returns `204`. |

For a smoke test, set a destination from the observer or API, start sharing through the API, and send a synthetic fix with a current capture timestamp to the returned upload path. The next snapshot should display the fix. Stop the generation and confirm the fix disappears while the destination remains visible.

## Signed-device milestone

The observer and beacon contract are ready for the native sender and in-app Google guidance. The stock Geolocation documentation describes a durable recorder and recovery after process death and reboot. Verify whether the installed plugin can disable both behaviors before adopting it. The design calls for a Swift and Kotlin uploader if the stock path fails these checks. [NativePHP Geolocation beacon](https://nativephp.com/plugins/nativephp/mobile-geolocation#position-sharing-live-location-beacon)

Completing the milestone requires staging HTTPS, restricted Google SDK keys, an Android build toolchain, an iOS signing and build path, and physical phones. The uploader choice, riding modes, and screen-lock behavior remain pending signed-device evidence. [Feasibility checks](DESIGN.md#nativephp-background-feasibility)
