# Riders' Locator

The Laravel 13 API lives in [server/](server/README.md). The [NativePHP app](mobile/README.md) contains the Android ride screens, guidance and location plugin. Start with the commands below. For release planning, see the [roadmap](PLAN.md#delivery-roadmap), [server checklist](DEPLOYMENT.md) and [design](DESIGN.md).

## Local setup

From the repository root, use **PHP 8.3** with `pdo_mysql`, `pdo_sqlite` and `zip`, Composer 2.8+ and MySQL 8.4. The Android runtime in [nativephp.lock](mobile/nativephp.lock) requires a matching host PHP minor version. Laragon users can run these commands in the Laragon terminal.

```powershell
composer setup
composer test
```

`setup` installs the dependencies pinned in both lockfiles, creates missing local environments with separate keys and prepares mobile SQLite. It preserves existing environments and leaves server migrations to you. The API serves its stylesheet directly from `server/public`. No Node or Android SDK is needed for these commands.

`test` starts a temporary MySQL instance, checks database isolation, runs the API suite including concurrent joins, validates the location plugin and runs the mobile PHP tests. It looks for `mysqld` on PATH and under Laragon. See [test options](server/README.md#test) for other installations and focused tests.

| Task | Run from the repository root |
| --- | --- |
| Work on one app | `composer --working-dir=server setup` or `composer --working-dir=mobile setup` |
| Test one app | `composer --working-dir=server test` or `composer --working-dir=mobile test` |
| Start the local API | `composer dev` after the database steps below |
| Build and launch Android | `composer android -- SERIAL` after [Android setup](mobile/README.md#build-android) |

### Run a private ride locally

1. Create a local MySQL database (the example uses `riders_db`) and a user limited to it. In `server/.env`, replace the example `root` login with that user's `DB_USERNAME` and `DB_PASSWORD` and check the host, port and database name. If upgrading a SQLite checkout, [plan the data transfer](DEPLOYMENT.md#phase-1-reviewable-changes-in-merge-order) before changing connections.
2. Set `RIDERS_RIDE_ENABLED=true`, `RIDERS_PILOT_REQUIRED=true` and `RIDERS_PROTOTYPE_ENABLED=false` in `server/.env`. Run `php server/artisan migrate`, then `composer dev`. Check [the local health endpoint](http://127.0.0.1:8000/up). Run `php server/artisan schedule:work` in a second terminal while testing rides.
3. Follow [Android setup](mobile/README.md#build-android) for USB HTTPS or an enrolled staging device. Use [Laravel enrollment](server/README.md#connect-phones) for each phone. Keep server credentials out of `mobile/.env` because the app bundles it.

### Local prototype only

For a separate USB prototype, set `RIDERS_PROTOTYPE_ENABLED=true` and `RIDERS_RIDE_ENABLED=false` on a local test backend. From `server/`, use `php artisan prototype:create --minutes=60` to create a run and issue a participant token. Enter the same run ID and participant token on two trusted test phones. Keep the token out of source control, build settings, command transcripts, and support logs. Run the Laravel scheduler every minute locally so expired fixes and runs are physically deleted. `php artisan prototype:purge` runs that cleanup directly.

Use the [USB prototype procedure](mobile/README.md#test-on-one-or-two-usb-connected-android-tablets) to connect the observer and sender.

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

The Android app includes a Kotlin foreground uploader and in-app guidance. See [prior Android evidence](mobile/README.md#android-device-evidence) for the tested builds. Repeat the required checks on the release candidate.

Completing the milestone requires staging HTTPS, restricted Google SDK keys, an Android build toolchain, an iOS signing and build path, and physical phones. The uploader choice, riding modes, and screen-lock behavior remain pending signed-device evidence. [Feasibility checks](DESIGN.md#nativephp-background-feasibility)
