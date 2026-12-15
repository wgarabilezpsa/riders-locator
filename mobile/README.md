# Riders' Locator

The NativePHP mobile app connects to the Laravel prototype API in `../server`. See the [project README](../README.md) for backend setup and the API contract.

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

6. For real GPS on a build with the Android sender, end the synthetic generation, then tap **Start sharing** on the first tablet. Allow precise location and tap **Start sharing** again. Allow notifications to make **Stop sharing** available from the Android notification. With a clear view of the sky, verify a fresh fix appears on the second tablet. Lock the sender and confirm new fixes still appear on the observer. Stop sharing and confirm the fix disappears. Repeat with the tablets swapped.

If the proxy is already running, use `node scripts/local-https.mjs --prepare-only` before building to prepare the debug trust assets for both the PHP client and the native GPS sender.

For signed release builds, set `RIDERS_PROTOTYPE_API_ORIGIN` to a reachable HTTPS origin with a certificate trusted by the standard PHP bundle. The local certificate is packaged only in Android debug builds.

Run the mobile tests with `php artisan test`. The source launcher artwork is [public/icon.png](public/icon.png).
