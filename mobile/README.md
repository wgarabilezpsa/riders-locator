# Riders' Locator

The NativePHP Android app connects to the Laravel ride API in `../server`. See the [server setup](../server/README.md#private-ride-pilot) and [private ride flow](#android-phase-2-private-rides).

## Build Android

This checkout includes the Android location plugin. The [project roadmap](../PLAN.md#delivery-roadmap) tracks iOS and the signed-device gates separately. The Android milestone numbers below refer to earlier prototype builds.

The NativePHP 4.9 manifest validator requires both minimum versions. The [location plugin](packages/android-location/nativephp.json) uses the same iOS minimum as the bundled UI and browser plugins for validation. Its platform list enables Android only.

1. Run [local setup](../README.md#local-setup). Use PHP 8.3, JDK 17 and Android SDK 36 with `adb` on PATH. Use an Android 13 or newer device with USB debugging enabled. In `mobile/.env`, set `NATIVEPHP_APP_ID` to your test package ID and `RIDERS_RIDE_PILOT_ENROLLMENT=true` for private rides. Leave `RIDERS_RIDE_API_ORIGIN` empty for wireless setup.
2. From `mobile/`, run `php artisan native:install android` once on a new checkout. This generates `nativephp/android`, which is excluded from Git. See the [NativePHP build environment](https://nativephp.com/docs/mobile/4/getting-started/environment-setup) for platform tools.
3. For USB testing, start the [local private ride server](../README.md#run-a-private-ride-locally). In `mobile/`, run `node scripts/local-https.mjs` and leave it running. In a second terminal, use `adb devices` to find the serial and `adb -s SERIAL reverse tcp:8443 tcp:8443` to forward HTTPS. For staging, use the deployed HTTPS origin and skip the USB proxy and port forwarding.
4. From the repository root, run `composer android -- SERIAL`. This refreshes the local plugin in `vendor/`, builds a debug APK and starts it on the selected device. Rebuild after changing the plugin, API settings or local certificate.
5. [Issue a device key](../server/README.md#connect-phones). Open **Private rides → Wireless setup** and enter the key and `https://127.0.0.1:8443` for USB, or the staging origin. Repeat for each phone and follow the [room checks](#android-phase-2-private-rides).

## Android milestones

| Phase | Status and next check |
| --- | --- |
| 1. Phone prototype | The Kotlin foreground uploader passed locked-screen checks on Android 14 and 16. Collect feedback on moving uploads, audible instructions and cutoff behavior during live rides. |
| 2. Private rides | Implemented leader and rider flows, sharing, recovery and ordered stops. Use the [room checks](#android-phase-2-private-rides) during live use. |
| 3. Pins and guidance | Implemented fixed pins, regroup promotion and in-app directions. Verify the [guidance flow](#pins-and-guidance) during live use, including changes to the regroup point and loss of coverage. |
| 4. Field pilot | After the signed core flows pass, run one 20-member Android room including the leader. Measure display latency and battery use against the [pilot targets](../DESIGN.md#pilot-measurement) before expanding the pilot. |

## Test on one or two USB-connected Android tablets

Use the Android SDK with `adb` on your PATH, PHP, Node.js, and OpenSSL. The setup script also finds OpenSSL bundled with Git for Windows. Enable USB debugging and approve the PC on the tablet.

1. For this separate prototype, first complete the Android install above. Set `RIDERS_RIDE_PILOT_ENROLLMENT=false` and clear `RIDERS_RIDE_API_ORIGIN` in `mobile/.env`. In `server/.env`, enable `RIDERS_PROTOTYPE_ENABLED=true` and disable `RIDERS_RIDE_ENABLED=false`. Run `php artisan migrate` in `server/` if the local database is new, and start Laravel.

   ```powershell
   php artisan serve --host=127.0.0.1 --port=8000
   ```

2. In a separate PowerShell window in `mobile`, run the local HTTPS proxy and leave it running.

   ```powershell
   node scripts/local-https.mjs
   ```

   This creates a certificate for `127.0.0.1` and adds it to the Android debug build's PHP trust bundle. If Laravel uses another port, pass it as the first argument. The HTTPS endpoint still uses port 8443.

3. Set `RIDERS_PROTOTYPE_API_ORIGIN=https://127.0.0.1:8443` in `mobile/.env`. From `mobile`, list the connected tablets, replace `SERIAL` with the first tablet's serial, and build the debug APK.

   ```powershell
   adb devices
   adb -s SERIAL reverse tcp:8443 tcp:8443
   composer android -- SERIAL
   ```

   For a second tablet, replace `SECOND_SERIAL` with its serial, forward the same port, and install the same APK.

   ```powershell
   adb -s SECOND_SERIAL reverse tcp:8443 tcp:8443
   adb -s SECOND_SERIAL install -r nativephp/android/app/build/outputs/apk/debug/app-debug.apk
   ```

   After reconnecting a tablet, check its forwarding with `adb -s SERIAL reverse --list` and restore the mapping if needed. Rebuild and reinstall the APK on each tablet if the setup script generates a new certificate. [ADB device selection](https://developer.android.com/tools/adb#directingcommands)

4. In `server`, run `php artisan prototype:create --minutes=60`. Open **Riders' Locator** on each tablet and connect with the same run ID and participant token. Verify **Last synced** on each screen. Share a destination on one tablet and confirm it appears on the other.

5. [Start a sharing generation and send a synthetic fix through the API](../README.md#prototype-api). Confirm each tablet displays the fix. Stop that generation through the API and verify that each tablet shows **Sharing off** and still displays the destination.

   To check recovery, interrupt USB forwarding on one tablet before stopping the generation. Restore forwarding and verify that it clears the fix on its next successful sync and keeps the destination.

6. For real GPS on a build with the Android sender, end the synthetic generation, then tap **Start sharing** on the first tablet. Allow precise location and accept the notification prompt to make **Stop sharing** available from the Android notification. Tap **Start sharing** again after each prompt. With a clear view of the sky, verify a fresh fix appears on the second tablet. Lock the sender and confirm new fixes still appear on the observer. Stop sharing and confirm the fix disappears. Repeat with the tablets swapped.

If the proxy is already running, use `node scripts/local-https.mjs --prepare-only` before building to prepare the debug trust assets for both the PHP client and the native GPS sender.

For signed release builds, set `RIDERS_PROTOTYPE_API_ORIGIN` to a reachable HTTPS origin with a certificate trusted by the standard PHP bundle. The local certificate is packaged only in Android debug builds.

## Verify a changed API origin

Set `RIDERS_PROTOTYPE_API_ORIGIN` in `mobile/.env` to the HTTPS scheme and host, with a port if needed. Open `/up` at that origin and verify HTTP 200 before rebuilding. For a Cloudflare Quick Tunnel, use the hostname printed by the running `cloudflared` process. A new Quick Tunnel gets a new hostname. HTTP 530 with Cloudflare error 1033 means Cloudflare could not reach a healthy connector for that hostname. [Cloudflare Quick Tunnels](https://developers.cloudflare.com/tunnel/get-started/quick-tunnels/) · [Cloudflare error 1033](https://developers.cloudflare.com/support/troubleshooting/http-status-codes/cloudflare-1xxx-errors/error-1033/)

NativePHP packages `.env` into the APK. Rebuild and reinstall on each tablet after editing the origin. For a versioned build, increment `NATIVEPHP_APP_VERSION_CODE` so an existing installation extracts the updated bundle. Then connect with a temporary test run and verify **Last synced** and the shared checkpoint.

## Android Phase 1 guidance

Debug builds default to Ferrostar 0.59.0 with OpenFreeMap and the public Valhalla demo. This Ferrostar release supports the project's Android API 36 build toolchain. Use public test destinations and keep demo traffic to short feasibility runs. For repeated testing, set `RIDERS_PROTOTYPE_VALHALLA_URL` to your staging Valhalla HTTPS `/route` endpoint. The default profile is `motor_scooter`. Set `RIDERS_PROTOTYPE_GUIDANCE_MODE=motorcycle` to test motorcycles. [Ferrostar Android](https://stadiamaps.github.io/ferrostar/android-getting-started.html) · [Valhalla demo policy](https://valhalla.github.io/valhalla/start/introduction/)

Use `composer android -- SERIAL` after updating this prototype. On Windows, the plugin disables Gradle's configuration cache for this generated project to prevent stale checkout paths. Gradle still caches task outputs.

To switch providers, set `RIDERS_PROTOTYPE_GUIDANCE_PROVIDER=google` and `RIDERS_GOOGLE_NAVIGATION_API_KEY` in your local `.env`, then rebuild. Enable the Android Navigation SDK on the key's Cloud project and restrict the key to that SDK, the Android package name, and the signing certificate. Google uses its motorized two-wheeler mode. Set the provider to `off` to hide Directions. [Google Android SDK key setup](https://developers.google.com/maps/documentation/navigation/android-sdk/get-api-key)

### Two-phone acceptance

Run these checks on signed Android debug APKs against staging HTTPS. Record the APK build, phone models, OS versions, routing mode, and result for each scenario. Swap the sender and observer and repeat on both phones.

| Check | Pass condition |
| --- | --- |
| Shared destination and guidance | Set a public test destination on one phone. On the other, tap **Directions**, preview the route, and start guidance. Confirm visual and voice instructions on a representative route for each mode you intend to enable. |
| Consent and fallback | Decline location permission. For Google, also decline the navigation terms. Confirm the destination remains visible and guidance does not start. Check route request failure and recovery while the internet connection is interrupted. |
| Sharing across screens and screen lock | Start sharing separately. Confirm fresh moving and stationary fixes reach the observer during guidance and with the sender locked. Repeat with guidance ended and under battery saver. |
| Stop, cutoff, and retention | Stop from the sharing notification with the main screen closed. Test run expiry while locked. Confirm collection stops, the observer clears the fix, and no location history is written to storage. |
| Recovery and terminal events | Interrupt connectivity and confirm only a fresh fix is accepted after reconnect. Revoke location permission, expire or revoke the upload credential, force-stop the app, and reboot. Confirm sharing stops and a fresh start requires rider action. |

### Android device evidence

The December 22, 2026 run used one Samsung Galaxy Tab A9+ (SM-X210) on Android 14 (API 34), a signed `com.riders.locator` debug APK (version code 1, min SDK 33, target SDK 36), and an isolated HTTPS API over USB. The toolchain was NativePHP 4.9.0, PHP 8.3.37, JDK 17, Android Gradle Plugin 8.13.2, and Kotlin 2.3.20. Guidance uses Ferrostar 0.59.0 for the debug test and Google Navigation SDK 7.9.1 when configured.

The USB test APK SHA-256 was `b1c71f36e859932040c10ab1beb7cf96953bff5151c477b70a7e9f78e98a3bf6`. The candidate uploader is the Kotlin foreground location service. It requests high-accuracy Android fused location where available and falls back to GPS.

- The tablet displayed the shared checkpoint. Declining precise location kept the checkpoint visible and prevented guidance from starting. **Stop sharing**, both in the app and from the notification with the app backgrounded, stopped the service and cleared server sharing while preserving the checkpoint. In a shortened run, the service stopped by cutoff with the app backgrounded and the server returned HTTP 410. Force-stopping the app stopped the service and relaunch did not rearm it.
- A public-location probe on the tablet used Ferrostar's route adapter and HTTP client. Valhalla returned both `motor_scooter` and `motorcycle` routes with visual and spoken instruction data. On the final APK, a live scooter preview and navigation session started successfully for a nearby public checkpoint. The local HTTPS API accepted fresh fixes before and during screen lock, with guidance active. The tablet also sent a new fix during screen lock with guidance off. Stopping cleared the live location and preserved the checkpoint.
- Uploads paused when USB forwarding was interrupted. When forwarding resumed, the API received a fix captured after the link was restored. Revoking the upload credential cleared the server's live location and stopped the native service. Revoking Android precise location during sharing also stopped the service.
- In a follow-up run, the original tablet sent a new fix with the screen asleep and Battery Saver enabled. Sharing stopped and the original Battery Saver setting was restored after the check.

### Android two-tablet device run

Two Samsung Galaxy Tab A9+ tablets (SM-X210), one on Android 14 (API 34) and one on Android 16 (API 36), ran the same signed debug APK against the isolated USB HTTPS API.

- A checkpoint update submitted from the Android 14 app replaced the previous checkpoint on the Android 16 observer. **Directions** stayed available on the updated checkpoint.
- Each tablet previewed the scooter route and started Ferrostar guidance while sharing. With the sender locked for at least 25 seconds, the other tablet still displayed a live fix and the API received a new capture during the lock. Stopping sharing on either sender cleared the observer's location and preserved the checkpoint.
- Both role swaps also passed with guidance off and full Battery Saver active. Both tablets returned to their original Battery Saver settings after testing.
- At a shortened room cutoff, the Android 14 sender's service stopped while its screen remained asleep. The Android 16 observer cleared the location and checkpoint, returned to the connection screen, and the API returned HTTP 410.

### Public HTTPS origin check

The Android 14 and Android 16 tablets connected over Wi-Fi to the configured Cloudflare Quick Tunnel using a signed debug APK. Both displayed the shared checkpoint and a synthetic beacon as **Live**, then showed **Sharing off** and kept the checkpoint after stop. After force-stopping each app, a targeted scan found no matching synthetic coordinates or test credential in the app's private files or process logs. The observer check used APK SHA-256 `1a5e9fb315447a905da73b169595b0f81c82d07f33503082824335ac47bcb084`.

The follow-up APK increased the HTTPS connect and request timeouts to five and eight seconds. Its signature and embedded API origin were verified, and it was installed on both tablets. Its SHA-256 is `4d45374415b79335695ba4cc1700e55878d10da80708641d98abccd279dfc9ca`. The tunnel and the local Laravel endpoint both returned HTTP 410 after the temporary room expired.

### Android reboot and cutoff bench

The Android 14 Galaxy Tab A9+ ran the same app code against an isolated USB-only HTTPS API with Android mock GPS. The bench APK used the loopback API and disabled guidance. Its SHA-256 was `d176b236d0129c5d9a1f04df269912a698fa022e815b2b6b4d1e5fa587eb89fc`.

- A new fix reached the API with the screen asleep and the Kotlin foreground service active. After reboot, USB HTTPS worked again. Android showed no sender service, the app reopened at the connection screen, and the API received no new capture after a fresh mock fix.
- At cutoff, the service stopped while the tablet was asleep, the API returned HTTP 410, and the app showed the expired-room message on wake. The app-private file scan found no matching coordinates or participant credential. NativePHP's debug JNI bridge logged the temporary credentials, so the Android build hook now removes raw request and result payload traces. Both signed APKs contain the fix.

The December 23 configured build contains the current API origin and has SHA-256 `32828007836bdb19bdd8e9590ef93d4684018063f601c222f2cf6f350b8455d4`. The configured origin returned HTTP 200 on `/up`.

During live use, record moving uploads over staging HTTPS, audible guidance and the signed cutoff log recheck. Google's live routing check requires a restricted SDK key.

## Android Phase 2 private rides

**Private rides** is the default start screen when the build sets `RIDERS_RIDE_API_ORIGIN` to an HTTPS origin or enables `RIDERS_RIDE_PILOT_ENROLLMENT`. For direct access, set `RIDERS_RIDE_ENABLED=true` on the server. For wireless enrollment, open **Wireless setup** from **Private rides**. [Private-ride API setup](../server/README.md#private-ride-pilot)

Use the [Laravel device registry](../server/README.md#connect-phones) for enrolled builds. The legacy local Node gateway maintains a separate registry and its keys cannot enroll phones on Laravel. **Wireless setup** exchanges a single-use key for a credential saved in Android secure storage. To reconnect an enrolled device, enter the current address and leave the key blank.

1. On the leader's device, open **Private rides**, tap **Lead a ride**, and sign in. Create a ride with a title, display name, and regroup point. Tap **Copy ride code** to send the invite to the test rider.
2. On the second device, open **Private rides**, enter the eight-digit code and a display name, and tap **Join ride**. Verify that both devices show the roster and regroup point. Close and reopen the rider app, then open **Private rides** to resume membership.
3. Reorder two stops in the lobby, start the ride and advance the regroup point. Check the order and current marker on both tablets. Assign a sweep and verify the role on the rider screen.
4. Decline location permission and verify that the roster and regroup point remain available. Then start sharing and lock the sender. Check for a fresh fix on the other tablet. Repeat with the leader and rider as sender.
5. Disconnect the sender, tap **Stop sharing** and reopen the app offline. Verify that GPS stays off. Reconnect and confirm the observer clears the location. Repeat with the notification stop. For an offline observer, verify that the marker disappears five minutes after capture and the roster remains visible.
6. Remove the rider and verify that the next sync clears the room and the old code fails. Issue a new code and rejoin. End the ride and verify that both screens clear.

The leader adds up to 20 stops before departure. Search by name or address, select a result, then move the map under the crosshair and tap **Add stop**. If search returns no results, enter a label and use **Choose on map**. The leader can reorder stops in the lobby. Everyone can see the itinerary and the leader can advance the regroup point during the ride.

The mobile contract uses these fields for private rides.

| Request | Contract |
| --- | --- |
| POST /api/v1/ride-invites/redeem | Accepts code and display_name plus an Idempotency-Key header. Returns ride_id and member_token. |
| GET /api/v1/rides/{ride}/snapshot | Accepts the member bearer token. Returns server_time, ride, members, and a nullable checkpoint. The ride has id, title, status, and expires_at. Each member has id, display_name, role, sharing, and a nullable location. Times use UTC epoch milliseconds. |
| DELETE /api/v1/rides/{ride}/membership | Accepts the member bearer token and acknowledges leaving the room. |
| POST /api/v1/rides | Accepts an ordered stops list or a legacy single checkpoint. Each stop has a label, optional address, latitude and longitude. |
| PUT /api/v1/rides/{ride}/itinerary | Replaces the ordered list in the lobby using the leader token and current checkpoint revision. |
| PUT or DELETE /api/v1/rides/{ride}/pin | Saves or removes the caller's single fixed pin. Send label, latitude and longitude to save. |
| DELETE /api/v1/rides/{ride}/members/{member}/pin | Allows the leader to remove a member's pin. |
| PUT /api/v1/rides/{ride}/checkpoint | Send the current checkpoint revision and either a zero-based index or pin_id and pin_revision. A promoted pin has a null current_stop and leaves the ordered stops intact. |

In an active private ride, each participant can tap **Start sharing**, allow precise location and notifications, then tap **Start sharing** again after each prompt. Everyone in the ride can see the latest fix, including while the sender's screen is locked. **Stop sharing** in the app or notification removes that position. An offline stop cancels collection immediately and retries on reconnect. The last fix expires within five minutes. Leaving, removal and ride closure clear the affected positions.

The mobile app starts a session with `POST /api/v1/rides/{ride}/sharing` and an Idempotency-Key. Android sends fixes to `POST /api/v1/rides/{ride}/location-beacon` with the upload-only token. The app or notification stops the session with `DELETE /api/v1/rides/{ride}/sharing?generation={generation}` using the original ride credential. [Private ride design](../DESIGN.md#authentication-and-http-api)

## Pins and guidance

1. In an active ride, tap **Drop a pin**. Add a label and choose a point on the map or tap **Use my location**. Tap **Share pin**. A one-time location fix works independently of live sharing. Use **Edit my pin** to rename or move the pin.
2. On another device, tap **Directions** on the pin or the regroup card. Tap **Preview route**, then **Start navigation**. The ride's selected mode controls routing. The debug build uses Ferrostar. Google guidance requires the configured key.
3. On the leader's device, tap **Set regroup point** on the pin. Check that editing or removing the original pin leaves the official point in place. The rider in guidance can keep the current route or tap **Switch destination** to accept the new regroup point.
4. Check that **End navigation** returns to the room and that live sharing continues. During a coverage interruption, check the destination details and retry. Record the build, mode, OS version and observed behavior with the feedback.

### Build and verification

The local MySQL 8.4.3 run passed all ten private-ride and concurrency tests, including the final-slot race and fixed checkpoint promotion. Separate checks raced a beacon against stop, leave, removal, closure and expiry. Each cleared the affected session and location.

Run `php artisan migrate` in the server project. The pin migration adds `ride_pins` and permits an official checkpoint outside the itinerary. [Build the updated Android APK](#build-android) before checking guidance. The December 23 prototype APK predates private-ride guidance.

Run the mobile tests with `php artisan test` and the gateway test with `node --test tests/pilot-gateway.test.mjs`. The Android launcher and in-app brand use the [Riders Locator icon](public/images/riders-locator.png).
