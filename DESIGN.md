# SDD Riders Locator implementation design

Use **NativePHP Mobile** for every rider and leader screen on iOS and Android. The ride opens on a native Google map. Turn-by-turn directions run on a navigation screen in the same app. A hosted **Laravel API** handles sign-in, ride codes, and live room state.

This design implements the [product plan](PLAN.md). Multiple leaders can operate separate private rooms concurrently. Every joined rider can see the full roster and current shared positions. During an active ride, each member can drop one fixed pin. The leader can set the official regroup point from any member's pin.

## Platform and dependencies

| Part | Use |
| --- | --- |
| Installed app | NativePHP Mobile 4.x with EDGE screens and secure storage for device credentials. Start the location feasibility prototype with the matching 2.x Geolocation plugin. |
| Backend | Laravel 13 and PHP 8.3 or newer. Laravel handles device authentication, validation, policies, rate limits, and scheduled cleanup. |
| Database | MySQL 8.4 with InnoDB. The hosted API owns ride, member, and location data. The device connects over HTTPS. |
| Maps and navigation | A custom NativePHP EDGE plugin in Swift and Kotlin exposes the native Google map and Navigation SDK. It draws group markers and starts turn-by-turn guidance inside the app. |
| Delivery | Laragon and Composer for local backend development. Build Android on Windows and use macOS with Xcode or a hosted build service for iOS. Verify the pilot on signed builds and physical phones. |

For [local builds](README.md#local-setup), match the host PHP minor version to [nativephp.lock](mobile/nativephp.lock), currently PHP 8.3. The [Android implementation](mobile/README.md#build-android) uses a local Kotlin plugin. Record the exact framework, plugin, SDK and build toolchain versions, minimum OS versions and phones tested with each candidate. [NativePHP installation](https://nativephp.com/docs/mobile/4/getting-started/installation), [Build environment](https://nativephp.com/docs/mobile/4/getting-started/environment-setup), [Bundled PHP runtime](https://nativephp.com/docs/mobile/4/the-basics/overview), [Geolocation plugin](https://nativephp.com/plugins/nativephp/mobile-geolocation), [Laravel release requirements](https://laravel.com/docs/13.x/releases)

## Application structure

```mermaid
flowchart LR
    App[NativePHP rider and leader screens]
    Map[In-app Google map and guidance]
    Tracker[Native location uploader]
    API[Hosted Laravel API]
    DB[(MySQL)]
    Google[Google Navigation SDK]
    App -->|HTTPS and device credential| API
    App -->|Markers and selected destination| Map
    Map --> Google
    App -->|Start and stop| Tracker
    Tracker -->|HTTPS and upload-only credential| API
    API --> DB
```

Use two deployables in the repository. `server/` owns Laravel JSON routes, policies, migrations, and API resources. `mobile/` owns the NativePHP screens, API client, tracker integration, and native map plugin. The app bundle contains public identifiers, the API origin, and platform-restricted Maps keys. Keep database credentials, server application keys, and build signing keys on the server or build system as appropriate. [NativePHP app security](https://nativephp.com/docs/mobile/4/digging-deeper/security)

### Native map and turn-by-turn guidance

- **Ride map.** The PHP screen passes rider positions, member pins, and the regroup point to the native map. The plugin emits marker taps and map presses so the app can show rider details and let members place pins. Update markers by ID and preserve the camera across refreshes. Use the map layer bundled with the Android Navigation SDK and the Google map view with Navigation SDK integration on iOS. [NativePHP custom plugins](https://nativephp.com/docs/mobile/4/plugins/introduction), [Android Navigation SDK overview](https://developers.google.com/maps/documentation/navigation/android-sdk/overview), [iOS Navigation SDK overview](https://developers.google.com/maps/documentation/navigation/ios-sdk/overview)
- **Directions.** Tapping **Directions** selects a fixed member pin or a particular revision of the official checkpoint. Display the destination and route before **Start navigation**. Use the SDK's guidance screen and native terms prompt. **End navigation** returns to the same ride map. Keep the same ride snapshot controller active in both screens. When the official checkpoint changes during a guidance session, show its new name and offer **Switch destination**. Request a replacement route only after the rider accepts the current revision. A change to a member pin leaves the already selected destination fixed for that guidance session. [Android route guidance](https://developers.google.com/maps/documentation/navigation/android-sdk/route), [iOS route guidance](https://developers.google.com/maps/documentation/navigation/ios-sdk/route)
- **Coverage and fallback.** Offer only cycling or motorcycling modes validated on representative pilot routes on both platforms. When the selected mode is unavailable, show the destination details and the routing error. Any retry uses the same ride mode. Keep the roster and checkpoint details usable if map tiles fail, location permission is denied, or navigation terms are declined. Retain required map attribution. [Android travel modes](https://developers.google.com/maps/documentation/navigation/android-sdk/reference/com/google/android/libraries/navigation/RoutingOptions.TravelMode), [iOS travel modes](https://developers.google.com/maps/documentation/navigation/ios-sdk/reference/objc/Enums/GMSNavigationTravelMode), [Navigation SDK coverage](https://developers.google.com/maps/documentation/navigation/ios-sdk/coverage-nav-sdk)
- **Connection loss.** Mark the in-memory snapshot stale and show when it last synced. Keep showing the last synced checkpoint while it is available and the room is open. Allow guidance already loaded by the SDK to continue as coverage permits. If a new route or reroute fails, show destination details and an in-app retry. After a cold offline launch, show that ride data is unavailable and offer a retry. Refresh immediately when the app resumes or regains connectivity. [Android connectivity FAQ](https://developers.google.com/maps/documentation/navigation/android-sdk/faq#network-and-connectivity), [iOS connectivity FAQ](https://developers.google.com/maps/documentation/navigation/ios-sdk/faq#network-and-connectivity)

## Screen design

| Screen | Layout and actions |
| --- | --- |
| Join ride | Enter or paste a ride code and choose a display name. Resume the saved membership on return. Keep **Join ride** separate from **Start sharing** so members can view the ride without supplying location. |
| Leader sign-in and rides | Sign in with email and password. Show the leader's available rides, **Create ride**, and **Sign out**. |
| Ride map | Ride name and connection state above the map. Keep **Start sharing** or **Stop sharing**, the last upload time, **Riders**, **Drop pin**, and the regroup card visible. When an offline stop is pending, show that collection stopped and explain when the last fix will disappear. |
| Rider details | Select anyone from the roster. Show their role and sharing status. Center the map on a usable location with a visible timestamp. **Fit group** fits all available positions and the checkpoint. |
| Drop pin | Pick a map point or use a fresh device fix with permission, add a label, and tap **Share pin**. The owner can move, rename, or remove the pin. Everyone can select the pin and get directions. |
| Navigation | Show the selected destination, route, next maneuver, estimated arrival, and **End navigation**. Keep sharing status and any checkpoint update visible without covering guidance or attribution. |
| Leader controls | Create and start the ride, copy or replace the ride code, assign the sweep, remove members or pins, set the official checkpoint, and end the ride. Explain that removing a rider closes the current code. Confirm ending the room before clearing shared locations. |

### Phone layouts

```text
RIDE MAP                            IN-APP NAVIGATION
┌─────────────────────────────┐     ┌─────────────────────────────┐
│ Sunday loop         Online  │     │ North café         Sharing  │
│ Sharing   [Stop sharing]    │     │ Turn right in 300 m         │
├─────────────────────────────┤     ├─────────────────────────────┤
│                             │     │                             │
│     ○ Ana       ◇ Lee       │     │      ▸────┐                 │
│   ○ You                     │     │           └──────⚑          │
│          ⚑ North café       │     │                             │
│              [Fit group]    │     │                             │
├─────────────────────────────┤     ├─────────────────────────────┤
│ Regroup · North café        │     │ 8 min · 3.2 km              │
│ [Directions]                │     │                             │
│ [Riders 4]      [Drop pin]   │     │ [End navigation]            │
└─────────────────────────────┘     └─────────────────────────────┘
```

Use round markers with initials for live positions, diamonds for fixed member pins, and a flag for the official regroup point. Pair color with shape and text. Use large touch targets, strong contrast, and safe-area spacing. Retain the selected rider and list scroll position as locations update.

## Ride states and permissions

| Action | Who | Room state |
| --- | --- | --- |
| Join with a valid code and an available slot | Invited rider | Lobby, Active |
| View the roster and available checkpoint or navigate to an available fixed point | Joined members | Lobby, Active |
| View shared positions and member pins, manage own pin, or start or stop own live sharing | Joined members | Active |
| Leave the room | Joined riders | Lobby, Active |
| Set the official checkpoint, assign the sweep, replace or revoke the code, or remove a rider | Leader | Lobby, Active |
| Remove any member pin | Leader | Active |
| Start the ride once the first checkpoint is set | Leader | Lobby |
| End the ride | Leader | Lobby, Active |

Creating a ride also creates its leader membership and reserves one place against the configured room capacity. The leader manages the ride with their account and uses that membership for sharing and pinning. A room starts in **Lobby**, can move to **Active**, and becomes **Ended** or **Expired** from either open state. Expiry is 12 hours from creation by default. Late arrivals can join while the code is usable and a slot is free. Leaving frees a rider's slot. The leader can end the room for everyone.

Removing a rider revokes their membership and credentials, clears their location and pin, and revokes the current invite in the same transaction. Joining stays closed until the leader issues a replacement code. Other members retain their access. Clear the sweep assignment when that member leaves or is removed. At room closure, revoke invite and upload access and clear live positions, pins, and checkpoint details. Apply the same cutoff to every request even if cleanup is delayed.

## Data model

| Table | Fields and constraints |
| --- | --- |
| `users` | Laravel user record for leader accounts. Ride ownership grants management access. |
| `personal_access_tokens` | Revocable Laravel Sanctum leader tokens with device label, ability, and expiry. |
| `rides` | ULID, owner user ID, title, ride mode, capacity, status, optional sweep member ID, copied checkpoint label, optional address, coordinates, checkpoint revision, and start/end and expiry timestamps. Increment the checkpoint revision when the official point changes. Index status and expiry. |
| `ride_members` | ULID, ride ID, optional user ID for the leader, display name, and join, leave, or revocation timestamps. Resolve every member lookup within its parent ride. |
| `ride_invites` | Ride ID, unique code hash, expiry, and revocation time. Allow one usable code per ride. Keep prior hashes through room expiry to match retries of completed joins. |
| `ride_credentials` | Member ID, unique token hash, purpose (`member` or `upload`), optional sharing generation, expiry, and revocation time. Use token hashes for authentication. |
| `ride_request_replays` | Ride ID, operation, scope (invite or authenticated member), unique retry-key hash within that scope, request fingerprint, member or generation reference, and a short-lived encrypted credential response. Keep the outcome reference until room expiry and redact it from request logs. |
| `ride_sharing_sessions` | One row per member with the current generation, start and expiry timestamps, stop timestamp, and last accepted fix timestamp. Retain the ordering timestamp when a location expires. |
| `latest_locations` | One row per sharing member with coordinates, accuracy, capture time, server receipt time, and expiry. Index expiry and update the row in place. |
| `ride_pins` | One row per member with coordinates, label, and update timestamp. Update it when a rider moves or renames the pin. |

Use foreign keys, UTC timestamps, and fixed-precision coordinates such as `DECIMAL(9,6)`. Scope member lookups by ride and enforce one current sharing row, one location, and one pin per member with unique keys. Checkpoint promotion copies the selected pin's label and coordinates in the same transaction. Later pin edits or deletion leave the official copy intact.

## Authentication and HTTP API

The [v1 request and response fixtures](fixtures/ride-api-v1.json) use synthetic coordinates, zero-filled sample codes and credential placeholders. Substitute the issued ride ID and generation in paths. Use a 64-character lowercase hex device key generated on the phone. Send it as `X-Riders-Pilot-Key` on every enrolled request, including uploads. Only the enrollment POST also needs the 12-digit code header. GET on the same path checks enrollment. Both return 204 and `X-Riders-Pilot-Access: ok`. In the fixture, `bearer` identifies which issued token to put after `Authorization: Bearer`. All response times use UTC epoch milliseconds. Generations and ride and member IDs are ULIDs. Use 22–128 URL-safe alphanumeric, underscore or hyphen characters for each random retry key. Send JSON bodies and expect no body on 204. The [server flow test](server/tests/Feature/RideContractTest.php) and [mobile room tests](mobile/tests/Feature/PrivateRideTest.php) consume the same fixture.

For hosted pilots, check device enrollment before leader login or invite redemption. The [private ride middleware](server/app/Http/Middleware/PrivateRideApi.php) returns `403 pilot_access_denied` for a denied device when enrollment is required. Both clients should stop automatic retries and offer enrollment recovery. Distinguish this from losing access to one ride. Include both errors in the client fixtures.

The create response includes integer `capacity` and `remaining_places` at the top level. Snapshots include both fields inside `ride`. For example, a new 20-place room returns `{"capacity":20,"remaining_places":19}` alongside the other creation fields. After a rider joins, the snapshot's ride object reports `{"capacity":20,"remaining_places":18}`. Calculate both from the same room view, counting the leader once. Treat availability as advisory until join commits. An existing room keeps its limit when the server default changes.

Leaders sign in on a native screen. The backend validates credentials and issues an expiring Laravel Sanctum token. Apply ride ownership checks on each management endpoint. Riders enter or paste the ride code and receive a separate expiring member credential scoped to that ride. Use high-entropy codes that are easy to copy, redeem them through a POST body, and keep them out of URLs and logs. Store device credentials in NativePHP Secure Storage. Location uploads use a separate credential scoped to the member and active generation. [Laravel Sanctum](https://laravel.com/docs/13.x/sanctum), [NativePHP Secure Storage](https://nativephp.com/plugins/nativephp/mobile-secure-storage)

| Operation | API route |
| --- | --- |
| Pilot access | `GET` or `POST /api/v1/pilot-access` |
| Leader sign-in or sign-out | `POST /api/v1/leader/login` or `POST /api/v1/leader/logout` |
| List or create the leader's rides | `GET /api/v1/rides` or `POST /api/v1/rides` |
| Join with a ride code | `POST /api/v1/ride-invites/redeem` |
| Get ride, roster, shared locations, pins, and checkpoint | `GET /api/v1/rides/{ride}/snapshot` |
| Start or stop the caller's sharing session | `POST /api/v1/rides/{ride}/sharing` or `DELETE /api/v1/rides/{ride}/sharing` |
| Receive a native fix | `POST /api/v1/rides/{ride}/location-beacon` |
| Manage the caller's member pin | `PUT /api/v1/rides/{ride}/pin` or `DELETE /api/v1/rides/{ride}/pin` |
| Set the checkpoint or sweep | `PUT /api/v1/rides/{ride}/checkpoint` or `PUT /api/v1/rides/{ride}/sweep` |
| Replace or revoke the code | `PUT /api/v1/rides/{ride}/invite` or `DELETE /api/v1/rides/{ride}/invite` |
| Remove a rider or a member pin | `DELETE /api/v1/rides/{ride}/members/{member}` or `DELETE /api/v1/rides/{ride}/members/{member}/pin` |
| Start or end a ride | `POST /api/v1/rides/{ride}/start` or `POST /api/v1/rides/{ride}/end` |
| Leave the ride | `DELETE /api/v1/rides/{ride}/membership` |

The snapshot returns server time, ride state and expiry, viewer permissions, every joined member and their role and sharing status, a location or `null` per member, fixed pins, and the official checkpoint with its revision. Each location includes its capture and receipt times, accuracy, and expiry. Use one consistent database snapshot for authorization and the response contents. The sharing-start response returns the generation, upload endpoint and credential, and cutoff time. The upload credential can call only the beacon endpoint and expires by the earliest of the sharing cutoff, room expiry, and the expiry of the credential used to start sharing. Send `Cache-Control: no-store` on snapshots and credential responses.

Use `401` for invalid or expired credentials, `403` for disallowed operations within the caller's ride, `404` for resources outside its scope, `409` for state conflicts such as a full room, `422` for invalid data, and `429` with `Retry-After` for throttling. Return `410` with no room data if the caller can still be identified as an authorized viewer of a closed room. Include stable error codes so the app can distinguish loss of room access, an expired upload session, and an action the viewer lacks permission to perform.

### Request and retry rules

- **Join and start sharing.** Use a new high-entropy `Idempotency-Key` for each deliberate join or sharing start. Persist a pending key and the inputs needed to retry in secure storage. Retry a lost response with the same key and inputs. A successful retry returns the original membership or generation and credential. If a watcher already runs for that generation, reuse it. Return `409` if the key is reused with different inputs or the prior result is no longer usable.
- **Replay window.** Retain credential-bearing replay responses encrypted for up to 15 minutes and only while the resulting credential is valid. Keep the outcome reference through room expiry to suppress duplicates after the response is gone. Allow replay of a completed join with its original code and key after invite rotation while that membership is still valid. A revoked membership or replaced sharing generation invalidates its replay. Remove the encrypted response on revocation. On `replay_expired`, ask for a new sharing start. For a lost join with no stored member credential, ask the leader to clear the abandoned entry and share a usable code. On ordinary restart, open the room with the saved member credential.
- **Stop sharing.** Send the target generation as the `generation` query parameter on `DELETE /api/v1/rides/{ride}/sharing`. Repeating the stop or sending a stop for an older generation succeeds with `204` and leaves newer sessions alone. A new deliberate start replaces the current generation, revokes its upload credential, and clears its old location atomically.
- **Serialize ride changes.** In MySQL, acquire the ride row lock first, then the affected member and sharing rows. Under that lock, recheck room state and expiry, membership, invite validity, remaining capacity, and generation as applicable. Use the same order for join, invite changes, beacon writes, stops, member removal, ride closure, and cleanup that can race with them. This keeps capacity checks, credential revocation, and coordinate deletion in the same transaction as their state change.

## Location pipeline

1. **Consent.** Explain who can see the rider's fix and when sharing ends. Request device permission from the visible app on **Start sharing**, resolve permission, then start the server session and native watcher. If native startup fails, show the error and stop the generation just created. Navigation can request a local device fix independently of publishing. The watcher belongs to the ride session and stays active when the app enters or leaves guidance.
2. **Collect and upload.** Allow only one active uploader on the phone. Authenticate each beacon with the upload-only bearer credential. Send `latitude`, `longitude`, `accuracy` in meters, and `timestamp` as the fix capture time in UTC epoch milliseconds. Measure and tune the cadence in the prototype. Retain at most one pending fix in memory, discard it when connectivity is lost, and request a fresh fix when connectivity returns. A new sample with the same coordinates and a newer capture timestamp is a valid stationary update.
3. **Accept and expire fixes.** Validate scope, current generation, coordinates, finite nonnegative accuracy, capture time, and ride and membership state. For the pilot, reject fixes over 30 seconds old, over five seconds ahead of server receipt, or more than five seconds before the sharing generation started. In the write transaction, advance the last accepted capture timestamp only for a strictly newer fix. Return `204` after accepting a fix or discarding a valid duplicate or out-of-order fix. Set expiry to five minutes after the earlier of capture and receipt, capped at room and session expiry. Retain the ordering timestamp when the visible location expires.
4. **Refresh and display.** Run one snapshot poll about every three seconds, with jitter and at most one request in flight, while the ride map or guidance is visible. Refresh on foreground entry and reconnect. Back off after failures and honor `Retry-After`. Ignore results from an earlier ride or viewer session. After a successful ride change, discard any snapshot already in flight and fetch a fresh one. Estimate current server time from the last snapshot using a monotonic clock that includes time spent suspended. Age each marker from the earlier of its capture and receipt times. Show **Live** up to 20 seconds, **Last seen** after that, and **Location unavailable** once the point expires. Apply expiry locally between polls and while offline. Label low-accuracy fixes as approximate. On confirmed access loss or local room expiry, clear the in-memory room and ride-derived destination.
5. **Stop and reconcile.** On **Stop sharing**, save the generation-specific stop intent in secure storage, immediately cancel collection, and discard the pending fix. Treat a saved stop as authoritative on relaunch. Retry the server stop on reconnect and after app restart until it is acknowledged or the session expires. The server revokes the upload credential and deletes the visible fix atomically. While the stop is pending, explain that the last fix may remain visible until acknowledgement or expiry. Leaving the ride, signing out, permission revocation, terminal upload errors, and the local cutoff also stop local collection for the affected session. Reconcile the saved generation and pending stops on app resume. Require a fresh **Start sharing** after user force-quit or reboot.

### NativePHP background feasibility

In signed builds on physical Android and iOS phones, use the native `share()` beacon to verify the POST payload, upload cadence when moving and stationary, HTTP error handling, and a fresh upload after reconnecting. With guidance active on the sending phone, lock its screen and verify that the watching phone still receives new fixes. Test both platforms as senders. Repeat with navigation off, then verify stop and expiry while the main screen is closed. Test permission denial and revocation, battery saver, force-quit, and reboot. [NativePHP Geolocation](https://nativephp.com/plugins/nativephp/mobile-geolocation), [Apple background location](https://developer.apple.com/documentation/corelocation/handling-location-updates-in-the-background), [Android foreground service restrictions](https://developer.android.com/develop/background-work/services/fgs/restrictions-bg-start)

The documented beacon uses a recorder that writes a durable local trail and can rearm after interruption. Adopt it only if its configuration keeps at most one pending fix in memory, clears it and stops local collection on stop or cutoff, and requires a fresh user start after force-quit or reboot. Inspect on-device storage after stop and expiry with the app still closed. If the stock path fails a requirement, use a NativePHP Swift/Kotlin uploader that keeps the latest fix in memory and uses the same API. Complete the same device checks with the chosen uploader before advancing. [NativePHP Geolocation recorder](https://nativephp.com/plugins/nativephp/mobile-geolocation), [NativePHP custom plugins](https://nativephp.com/docs/mobile/4/plugins/introduction)

## Deployment and privacy

- Serve the Laravel API over HTTPS from the framework's `public/` entry point. Schedule cleanup every minute for expired rides, latest points, pins, credentials, and replay responses. Enforce expiry during authorization, reads, and writes if a cleanup run is delayed. [Laravel deployment](https://laravel.com/docs/13.x/deployment), [Laravel task scheduling](https://laravel.com/docs/13.x/scheduling)
- Enable Google billing, use separate restricted keys for Android and iOS, and monitor route requests. Request a route when a rider explicitly selects or accepts a destination. [Android Navigation SDK setup](https://developers.google.com/maps/documentation/navigation/android-sdk/set-up-project), [iOS Navigation SDK setup](https://developers.google.com/maps/documentation/navigation/ios-sdk/xcode-setup), [Navigation SDK billing](https://developers.google.com/maps/documentation/navigation/android-sdk/pricing)
- Keep ride snapshots in app memory and out of caches. Exclude precise coordinates, ride codes, retry keys, and tokens from application logs, proxy logs, and analytics. Document backup retention for any store containing coordinates. A manual pin stays visible when live sharing stops. Give its owner a visible **Remove pin** action. Clear room pins, checkpoint details, and rider positions when the ride closes.
- Inspect the merged Android manifest and iOS location capabilities for each signed pilot build. The Android Navigation SDK can merge `ACCESS_BACKGROUND_LOCATION` into the final app manifest. Choose the minimum permission scope that passes the user-started locked-screen tests, then prepare the permission disclosures and review materials for the actual build before distribution. [Google Navigation SDK permissions](https://developers.google.com/maps/documentation/navigation/android-sdk/background-location-usage), [Google Play background location review](https://support.google.com/googleplay/android-developer/answer/9799150), [Apple background location](https://developer.apple.com/documentation/corelocation/handling-location-updates-in-the-background)

## Build order and acceptance

Use the [roadmap](PLAN.md#delivery-roadmap) for sequence and the [deployment checklist](DEPLOYMENT.md) for Phases 1 and 2. Resolve differences between the target API here and actual routes before mobile integration. Hosted tests use enrolled private rides with the prototype disabled.

| Phase | Completion check |
| --- | --- |
| 3. Native feasibility | Run a minimal two-phone flow against a staging beacon endpoint. One phone sets a test destination and the other guides to it while sharing. Pass the locked-screen, lifecycle, retention, and permission checks on both platforms and verify the in-app fallback with location or navigation terms declined. Record the chosen uploader and enable only the ride modes that pass on the pilot routes on both platforms. |
| 3. Private rides | Verify leader sign-in and room management, join and restart recovery, invite revocation, roster, access isolation, consent, sharing lifecycle, and local marker expiry. Run transaction and authorization tests against MySQL. |
| 4. Room UX | Test setup, join and recovery on small screens with large text. Keep sharing status, stop, regroup and offline age visible. Verify contrast in sunlight, screen reader labels and a usable roster without map tiles. Require confirmation for removal and ending a ride. |
| 4. Pin and guidance flow | One rider drops a pin, another navigates to it, and the leader makes it official. Verify that the official point stays fixed when the source pin changes. Change the official point while a rider is in guidance and verify the destination changes only on acceptance. Exercise a missing route, tile failure, offline restart, and loss of connectivity mid-route. |
| 5. Field pilot | Complete the signed-device checks before distributing to the pilot group. Run one 20-member room across Android and iOS on a representative route, including a missed turn, mixed coverage, and regrouping. Complete the [pilot acceptance checks](PLAN.md#pilot-acceptance) and the measurements below before expanding the pilot. |

### Pilot measurement

| Measure | Pass criterion |
| --- | --- |
| Server acceptance to display | During the 20-member healthy-coverage test, at least 95% of accepted fixes have that fix or a newer fix from the same sharing generation rendered within five seconds on the observing phone. Use stable mobile coverage and a visible ride or guidance screen. A fix with no qualifying render within five seconds counts as a miss. |
| Capture to display | At most 15 seconds at the 95th percentile for fresh fixes rendered from the sending phone. Correlate capture, server acceptance, and render times using test phones with aligned clocks. Report rejected uploads, interrupted sharing, and samples with no render alongside the percentile. Run separate outage and recovery cases on both platforms. |
| Battery | Initial budget of at most 10 percentage points per hour for locked-screen sharing and 20 points per hour for screen-on guidance plus sharing. Measure one hour per scenario on each selected pilot phone, unplugged, with representative screen brightness and coverage. Revisit the budgets after the prototype and record the final thresholds before field testing. |

Use run-scoped test identifiers and timestamps for measurements. Keep precise coordinates, tokens, and invite codes out of telemetry. Record phone and OS versions, selected ride mode, upload cadence, and coverage conditions with the results.

### Automated and device checks

- **MySQL integration tests.** Cover a join retry after a lost response, concurrent joins competing for the last slot, invite rotation and rider removal, cross-ride access, and pin ownership. Assert that removal revokes the code and credentials together and that remaining members retain access. Cover a sharing-start retry, a delayed stop for an older generation, expired and future-dated fixes, stationary updates, and duplicate and out-of-order beacons.
- **Concurrency tests.** Race a beacon against stop, leave, removal, ride closure, and expiration cleanup. After each transaction completes, verify the resulting snapshot and that an obsolete generation cannot restore a marker. Hold back the purge job and verify that expired coordinates never appear in a new snapshot.
- **Signed-device checks.** Test an offline stop followed by app restart and reconnection, local marker expiry while the viewer is offline, and room-data clearing on confirmed access loss or local room expiry. Verify the guidance change prompt, the roster fallback, the route-error paths, and the approved ride modes on both platforms.

## Club membership and billing

Phase 6 adds clubs, club_memberships (unique club and user, role, status), and a nullable club_id on rides. Preserve existing independent rides. Keep one accountable ride owner. Grant additional managers explicitly per ride through ride_managers. Check active club leadership and the ride grant on each delegated action. Removing a grant must invalidate access immediately. Require ownership transfer before the last owner leaves.

Only the club owner manages billing and leadership. Leaders create rooms for their own club. Club membership alone never grants the roster or locations. Each viewer still joins a ride and sharing remains opt-in. A guest code grants no club privileges.

Key subscriptions by club and provider subscription ID. Derive entitlements from verified provider state. Serialize quota checks and ride creation under a club lock before taking ride locks. Test concurrent creates for the last allowance, demotion during management, cross-club IDs and ownership transfer. After grace, block new paid capacity while preserving active rides and privacy controls.
