# Riders Locator API

## Local development

Run `composer setup` in this folder to install the locked dependencies and initialize a missing `.env`. Keep the existing application key when upgrading. Configure a dedicated MySQL 8.4 database, run `php artisan migrate`, then `composer dev`. The [root quick start](../README.md#run-a-private-ride-locally) covers the scheduler, enrollment and phone connection. The local test command below works before the development database exists.

## Private ride pilot

Serve the Laravel app from **server/public** using PHP 8.3+ and a dedicated MySQL 8.4 InnoDB database. Use one HTTPS origin for the app and the public Android download. The Android **Wireless setup** screen can connect directly to Laravel. The older Node gateway uses a separate registry and serves local builds only.

### Configure the host

1. Copy .env.example to .env on a fresh host. Supply a unique application key with `php artisan key:generate` after installing dependencies. Preserve that key across deployments so active invite hashes and encrypted retries remain usable. Keep the environment file and storage outside the web root.
2. Set the following variables. Replace the example host with the exact public origin, including a nonstandard port if used. Set DB_HOST, DB_PORT, DB_DATABASE, DB_USERNAME and DB_PASSWORD for a dedicated database account. Use a shared database or Redis cache for request limits across workers.

```dotenv
APP_ENV=production
APP_DEBUG=false
APP_URL=https://rides.example.org
DB_CONNECTION=mysql
CACHE_STORE=database
RIDERS_RIDE_ENABLED=true
RIDERS_PROTOTYPE_ENABLED=false
RIDERS_PILOT_REQUIRED=true
```

3. If a reverse proxy terminates TLS, list only its actual IP addresses in RIDERS_TRUSTED_PROXIES, separated by commas. Have it overwrite X-Forwarded-Proto and X-Forwarded-For, preserve the public Host and block direct access to the upstream. For direct TLS leave the list empty. Enable HTTPS on the proxy and reject plaintext API traffic. Limit request bodies to 16 KiB, disable request body and credential logging and bypass caches for /api/. Only public/index.php should execute PHP. Use encrypted backups with a documented retention period for location data.
4. Install and verify the locked packages before switching traffic. Give PHP write access to storage and bootstrap/cache. Run the first key generation only for a new install.

```sh
composer install --no-dev --prefer-dist --optimize-autoloader --no-interaction
composer audit --locked --no-dev
php artisan migrate --force
php artisan config:cache
php artisan route:cache
php artisan view:cache
php artisan rides:prune
```

If GitHub archive downloads fail, use a clean checkout and `composer install --no-dev --prefer-source --optimize-autoloader --no-interaction`. Reload workers after deployment. Run `php artisan schedule:run` every minute from the server directory and monitor failures. The scheduler clears expired rooms, locations, credentials and encrypted replay responses. Request handlers enforce expiry independently.

### Connect phones

- Run `php artisan rides:leader YOUR_EMAIL` and enter the requested details privately. Use `--revoke` with the email to remove leader access. Use a dedicated account with a unique password.
- Run `php artisan rides:device` once per phone. Keep the device ID for revocation. Send the HTTPS origin and one 12-digit key privately to each tester. Issue fresh keys for this deployment. The old gateway's keys use a different registry.
- On the Android build with RIDERS_RIDE_PILOT_ENROLLMENT enabled, open **Private rides**, choose **Wireless setup**, enter the address and key, and tap **Connect**. To check the saved device, leave the key blank. Use `php artisan rides:device --revoke=DEVICE_ID` to block further requests. Issue a new key when the device expires.
- The defaults are 60 minutes to enroll, 168 hours of device access, 24 hours for leader sign-in and 720 minutes per ride. Set RIDERS_ENROLLMENT_MINUTES, RIDERS_DEVICE_HOURS, RIDERS_LEADER_HOURS and RIDERS_RIDE_MINUTES to positive integers to change them. New rooms default to 20 members including the leader.
- Set `RIDERS_RIDE_CAPACITY` to an integer from 2 to 255 before caching configuration. The migration gives existing rooms 20 places. Changing the setting affects only new rooms. Keep the pilot at 20 until load and device checks support a higher limit. Update phone clients before increasing capacity because older clients reject rosters above 20.
- Test /up over HTTPS, confirm an unenrolled request to /api/v1/rides returns 403, then check leader login, join, snapshot, sharing, stop and removal from two phones on different networks. Confirm the removed phone loses access. Follow the [Android pilot checks](../mobile/README.md#android-phase-2-private-rides).

For an isolated local setup, use APP_ENV=local and RIDERS_PILOT_REQUIRED=false to support legacy direct clients. For the older phone prototype, enable RIDERS_PROTOTYPE_ENABLED and disable RIDERS_RIDE_ENABLED. Hosted environments require enrollment and disable the prototype.

### Publish an Android release

Verify the signed release with Android SDK `apksigner verify --print-certs` and compare the signing certificate with the expected release certificate. Use a build that enables Wireless setup and contains no pilot credentials. Compute the lowercase SHA-256 of the approved APK. Place it at `storage/app/private/releases/<sha256>.apk` with read-only access for PHP. Set RIDERS_ANDROID_SHA256 to the same hash and refresh the config cache. The homepage shows the size and checksum. The download checks the file digest before sending it. Clear the setting and refresh the cache to withdraw the release. The public package requires separate device enrollment to access rides.

### Test

Run these commands from `server/`. Use `php artisan config:clear` first if you have cached Laravel configuration locally. Test tables are reset during the run.

```powershell
composer test
# Or run one case
composer test -- --filter=test_only_one_of_two_concurrent_joins_gets_the_last_slot
```

[The local runner](tests/mysql.php) finds MySQL 8.4 on PATH or beside Laragon PHP. If needed, set `$env:RIDERS_MYSQLD` to the full path of `mysqld.exe` (or export `RIDERS_MYSQLD` on Unix). Run as a regular user. Each invocation creates a temporary data directory, starts a separate loopback server on a free port and generates credentials. It checks that a test using `RefreshDatabase` refuses a decoy schema and leaves its sentinel intact before running the requested tests. The runner shuts down its own instance and deletes the temporary directory.

### Local load check

Run `php tests/mysql.php tests/Load/RideLoadTest.php --no-ansi` from the server directory. This opt-in test uses six processes, the Laravel HTTP kernel, a shared database cache and synthetic credentials on disposable MySQL. Keep it separate from routine CI. The worker receives its credentials over standard input. Only aggregate timings and counts should appear in reports. See [the measured budget and results](../DEPLOYMENT.md#phase-1-reviewable-changes-in-merge-order).

### Existing disposable test instance

For CI or repeated local tests, use **a disposable MySQL 8.4 instance**. Create the database `riders_testing` and a user named `riders_test` with privileges limited to that database. Supply `DB_PASSWORD` and, if needed, `DB_PORT` via the test process environment. Run `php artisan test` or `php artisan test --filter=test_only_one_of_two_concurrent_joins_gets_the_last_slot`. PHPUnit supplies the test environment, MySQL driver, loopback host, database and user defaults. Keep `DB_URL` and `DB_SOCKET` unset.

The [database guard](tests/TestDatabase.php) checks configuration before Laravel resets tables and verifies the selected write database, version and UTC session. A different database name, even one ending in `_testing`, is rejected. A skipped or empty suite fails. Do not use the development database or a shared account.
