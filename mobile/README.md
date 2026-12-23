# Riders' Locator

The NativePHP mobile app connects to the Laravel prototype API in `../server`. See the [project README](../README.md) for backend setup and the API contract.

## Platform scope

Android is the sole platform in scope for the remaining Phase 1 checks and for Phase 2 onward. iOS development and validation are deferred.

## Test on one or two USB-connected Android tablets

Use the Android SDK with `adb` on your PATH, PHP, Node.js, and OpenSSL. The setup script also finds OpenSSL bundled with Git for Windows. Enable USB debugging and approve the PC on the tablet.

1. In `server`, enable `RIDERS_PROTOTYPE_ENABLED=true`, run `php artisan migrate` if the test database is new, and start Laravel.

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
   php artisan native:run android SERIAL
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

After updating this prototype, run `composer reinstall riders/android-location` before `php artisan native:run android SERIAL`. This refreshes the local plugin copy Composer installed in `vendor/`. On Windows, the plugin disables Gradle's configuration cache for this generated project to prevent stale checkout paths. Gradle still caches task outputs.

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

Android Phase 1 sign-off is pending the signed cutoff log recheck, moving field runs over staging HTTPS, and audible guidance. Google's live routing check requires a restricted SDK key.

## Android Phase 2 private rides

**Private rides** appears on the Android home screen when the build sets `RIDERS_RIDE_API_ORIGIN` to the HTTPS origin of a server with `RIDERS_RIDE_ENABLED=true`. See the server setup and leader provisioning instructions. [Private-ride API setup](../server/README.md#private-ride-pilot)

For a wireless pilot build, enable `RIDERS_RIDE_PILOT_ENROLLMENT`. Start `node scripts/pilot-gateway.mjs path-to-device-key-hashes.json` on the staging host and point Cloudflare at the gateway's loopback port 8121. The gateway expects the ride API on loopback port 8120 and a JSON array of SHA-256 hashes of the issued device keys. Each tablet enters the gateway HTTPS address and its own key in **Wireless setup**. The APK uses Android secure storage for that key.

1. On the leader's device, open **Private rides**, tap **Lead a ride**, and sign in. Create a ride with a title, display name, and regroup point. Tap **Copy ride code** to send the invite to the test rider.
2. On the second device, open **Private rides**, enter the eight-digit code and a display name, and tap **Join ride**. Verify that both devices show the roster and regroup point. Close and reopen the rider app, then open **Private rides** to resume membership.
3. On the leader's device, start the ride, assign a sweep, and remove the test rider. The rider screen clears when the next sync confirms access loss. The original code becomes unusable. Issue a new code and verify that the rider can rejoin.
4. End the ride on the leader's device and verify that the rider screen clears. Try reconnecting after a brief loss of signal to check recovery.

The mobile contract uses these fields for the first integration.

| Request | Contract |
| --- | --- |
| POST /api/v1/ride-invites/redeem | Accepts code and display_name plus an Idempotency-Key header. Returns ride_id and member_token. |
| GET /api/v1/rides/{ride}/snapshot | Accepts the member bearer token. Returns server_time, ride, members, and a nullable checkpoint. The ride has id, title, status, and expires_at. Each member has id, display_name, role, sharing, and a nullable location. Times use UTC epoch milliseconds. |
| DELETE /api/v1/rides/{ride}/membership | Accepts the member bearer token and acknowledges leaving the room. |

The private-ride pilot covers membership, roster, reconnect, and leader management. Private-ride GPS publishing, member pins, and guidance remain later milestones. [Private ride design](../DESIGN.md#authentication-and-http-api)

Run the mobile tests with `php artisan test`. The Android launcher and in-app brand use the [Riders Locator icon](public/images/riders-locator.png).
