# SDD Riders Locator

Build a NativePHP app for iOS and Android where every member of a private ride room can see the full roster, view the latest location of everyone who shares it, and drop a pin for the group. Each ride has one official regroup point. The sweep is the rider assigned to stay at the back of the group.

The [implementation design](DESIGN.md) keeps the full ride flow inside the app, including leader sign-in, joining, location sharing, pins, regrouping, and turn-by-turn directions. A hosted Laravel API syncs the ride.

## Delivery roadmap

**Next up is Phase 1.** The repository already contains private ride endpoints, enrollment, Android setup and security tests. Treat those as work to verify. All release gates are pending. Follow the [server checklist](DEPLOYMENT.md) first. The phase numbers here supersede older prototype labels in mobile and server instructions.

| Phase | Work in order | Evidence required to move on |
| --- | --- | --- |
| 1. Server foundation | Standardize MySQL 8.4, review access and retention, replace fixed capacity, freeze the API examples. | Fresh install and upgrade pass. MySQL race, isolation and abuse tests pass for independent leaders and rooms above 20. |
| 2. Remote staging | Build from GitHub, deploy over HTTPS, monitor cleanup and rehearse recovery. | A failed check blocks deployment. A passing push reaches two networks. Verify rollback and restore before live location tests. |
| 3. App integration | Prove signed background sharing, then complete enrollment, join, reconnect, consent and revocation against staging. | Android and iOS evidence for supported modes, locked screens, restart and access loss. |
| 4. UI and guidance | Review existing screens with riders, redesign the room and setup flows, then integrate pins and navigation. | Both roles complete the [device scenarios](DESIGN.md#build-order-and-acceptance) on signed builds. |
| 5. Field and release | Load test first, run the baseline ride, then expand in measured steps. | Meet [pilot targets](#pilot-acceptance), document safe capacity and verify production operations separately. |
| 6. Membership and subscriptions | Add clubs and delegated leaders, then billing. | Cross-club isolation and payment lifecycle tests pass before charging anyone. |

For each gate record pass, fail or pending, commit, environment, device/build where applicable, sanitized evidence, blocker and responsible person. Recheck affected gates after changes.

### Recommended implementation order

1. Run [local setup and tests](README.md#local-setup), verify [isolated MySQL CI](.github/workflows/checks.yml) on the proposed change and rehearse migration from a sanitized previous schema. Record the results in the [server checklist](DEPLOYMENT.md).
2. Capture current API examples and close access and retention gaps. Add per-ride capacity, then freeze the updated examples after both clients can parse them.
3. Measure the local load baseline. Prepare signing, phones and iOS build access in parallel. Keep hosted load checks for Phase 2 and field measurements for Phase 5.
4. Deploy to private staging and prove recovery. Use synthetic data for the two-network smoke test. Reserve signed background guidance and real location trials for Phase 3 after recovery passes.
5. Complete room UX and guidance before the 20-person pilot. Expand one variable at a time, then tackle clubs and billing.

Use these phase numbers when older pilot instructions refer to milestones. For routine changes use [riders-test-reuse](.agents/skills/riders-test-reuse/SKILL.md) to identify existing evidence and missing coverage.

## How a ride works

1. **Create the ride.** The leader signs in within the app, names the ride, pins the first regroup point, and adds a recognizable name or address. They generate a ride code for the group and can designate a sweep after riders join.
2. **Join before leaving.** Riders enter or paste the ride code in **Join ride**, choose a display name, and join the room. Reopening the app on the same phone resumes the existing membership. The leader checks the roster and starts the ride. Each rider can then tap **Start sharing** and grant location permission. Riders who decline can still view the roster, shared locations, and pins. Removing a rider also revokes the current code. The leader can issue a new code for late arrivals without making current members rejoin.
3. **Find any rider.** The ride screen shows every joined rider in the roster. Tap any sharing rider's name to center the Google map on their latest location and see when it was captured. Riders who have yet to share appear with a status in the roster.
4. **Share a place or regroup.** Once the ride is active, any member can tap **Drop a pin**, choose a spot on the map or use their current location, and add a label such as **Waiting at the café**. Everyone in the room can see the pin and start in-app directions to it. The leader can set the official regroup point from a member's suggestion or choose a new spot. The **Regroup** button shows the current official point.
5. **End the ride.** Riders can stop sharing or leave the room. The leader can close the room for everyone. Closing or expiring a room clears rider locations, pins, and the official checkpoint. The pilot defaults to a 12-hour limit from ride creation.

**Example.** A rider misses a turn and falls behind. From a stop, they can see where the other riders are and drop a pin at a gas station where they can wait. The group can open directions to that pin, and the leader can make it the official regroup point so riders ahead of the group head to the same place.

## What riders see

- **Ride map and roster.** List every joined rider with their sharing status. Show the current location of each sharing rider with a moving marker, with role labels for the leader and sweep. Keep the selected marker and map zoom in place as updates arrive. The roster and checkpoint details stay usable if the map tiles fail to load.
- **Location freshness.** Show **Live** for a fix up to 20 seconds old and **Last seen** for an older fix. Show its age and label low-accuracy fixes as approximate. At five minutes from capture, remove the marker and show **Location unavailable** in the roster, even when the viewing phone is offline. Show **Sharing off** after the server acknowledges a stop. When the viewing phone loses its connection, show when it last synced and that the room may be out of date.
- **Member pins.** Give each member one active pin they can move, rename, or remove. Show the pin's label and author, and style it as a fixed place. If a rider pins their current location, use that fix as the pin's starting coordinates. The pin stays there as the live rider marker moves. Allow the leader to remove a pin from the room.
- **Regroup point.** Keep its name, address or coordinates, and directions button visible. If the connection drops, show the last synced point and its sync time while the app retains the room in memory. After an offline restart, show that the room could not refresh and offer a retry. Have the leader announce the first checkpoint before departure so everyone has a destination in that case.
- **In-app directions.** Offer only the ride modes that pass on both platforms on the pilot routes. While guidance is visible, show an official checkpoint change and keep the current route until the rider chooses to switch. If guidance or a new route is unavailable, show the destination details and an in-app retry. [Google Navigation SDK coverage](https://developers.google.com/maps/documentation/navigation/android-sdk/coverage-nav-sdk), [Google Navigation SDK connectivity FAQ](https://developers.google.com/maps/documentation/navigation/android-sdk/faq#network-and-connectivity)

## Location sharing and navigation

Keep group sharing active when a rider enters or exits the app's navigation screen. Request location permission for navigation and require a separate **Start sharing** action before publishing to the group. The field pilot requires a rider-initiated sharing session to keep uploading during guidance and screen lock on both platforms. If the app is force-quit or the phone reboots, sharing requires a new **Start sharing** action. Riders who decline location permission or the navigation terms can still see the roster and checkpoint details. [NativePHP Geolocation](https://nativephp.com/plugins/nativephp/mobile-geolocation), [Apple Core Location](https://developer.apple.com/documentation/corelocation/handling-location-updates-in-the-background), [Android background location](https://developer.android.com/develop/sensors-and-location/location/background)

## Technical design

| Component | Proposed implementation |
| --- | --- |
| Backend | Laravel 13 API over HTTPS, with MySQL in Laragon for local development. The API owns rooms, authentication, membership, location, and pin data. |
| Rider and leader app | NativePHP Mobile 4.x and EDGE. All screens and controls run in the app. |
| Google Maps and directions | One NativePHP Swift/Kotlin plugin wraps Google's native map and Navigation SDK. It draws live positions and pins and starts turn-by-turn guidance inside the app. |
| Location capture | Use a native uploader that keeps at most the latest fix in memory. Test the NativePHP Geolocation beacon first and use a Swift/Kotlin uploader if the stock beacon cannot meet the retention or lifecycle requirements. |
| Live room | Poll the ride snapshot about every three seconds while the ride map or guidance is visible. Fetch immediately on return or reconnect, jitter the polling interval, and back off on failure. Support multiple concurrent rooms with independently authorized leaders. Consider WebSockets if measured latency or traffic warrants them. |
| Data | Store one live location and one fixed pin per member. Copy the official regroup point onto the ride and version it so phones can distinguish changes during guidance. See the [data model](DESIGN.md#data-model) for schema details. |

Use a Google Cloud project with billing enabled for production. Restrict native keys to the Android package and signing certificate or the iOS bundle ID, and to the APIs each build needs. Request directions when a rider chooses a fixed destination, and monitor navigation request usage. [Android Navigation SDK setup](https://developers.google.com/maps/documentation/navigation/android-sdk/set-up-project), [iOS Navigation SDK setup](https://developers.google.com/maps/documentation/navigation/ios-sdk/xcode-setup), [Navigation SDK billing](https://developers.google.com/maps/documentation/navigation/android-sdk/pricing)

### Ride API

The app uses the [versioned ride API](DESIGN.md#authentication-and-http-api). The native location uploader uses a dedicated upload-only credential.

| Action | Request |
| --- | --- |
| Sign in as a leader or open a ride | `POST /api/v1/leader/login` or `POST /api/v1/rides` |
| Join with a ride code | `POST /api/v1/ride-invites/redeem` |
| Get the roster, shared locations, pins, and checkpoint | `GET /api/v1/rides/{ride}/snapshot` |
| Start or stop sharing | `POST /api/v1/rides/{ride}/sharing` or `DELETE /api/v1/rides/{ride}/sharing` |
| Upload your latest location | `POST /api/v1/rides/{ride}/location-beacon` |
| Create, update, or remove your own pin | `PUT /api/v1/rides/{ride}/pin` or `DELETE /api/v1/rides/{ride}/pin` |
| Set the official checkpoint from a place or member pin | `PUT /api/v1/rides/{ride}/checkpoint` (leader only) |

Derive rider identity from the authenticated room membership for live uploads and pin updates. Retrying a join or a sharing start after a lost response must reuse the original membership or session. Bind uploads and stop requests to a specific sharing session so delayed requests cannot restore a stopped location or stop a later session. After reconnection, send a fresh fix. See the [request and retry rules](DESIGN.md#request-and-retry-rules) for details.

### Access and retention

- Redeem a high-entropy, revocable ride code in the app for an expiring ride credential. Send codes in the request body, keep them out of logs, and check membership on every ride request. [Laravel rate limiting](https://laravel.com/docs/13.x/rate-limiting), [NativePHP Secure Storage](https://nativephp.com/plugins/nativephp/mobile-secure-storage)
- Store only the latest live position per sharing rider and keep room snapshots out of caches and disk storage. Clear room data on the phone when access is revoked or the room reaches expiry. A manually shared pin stays visible after live sharing stops and disappears when removed, when its author leaves or is removed, or when the room closes. Explain this in the stop-sharing control and keep **Remove pin** available.
- If a rider stops sharing while disconnected, stop the local watcher immediately and retry the server request on reconnect, including after an app restart. Tell the rider their last point may remain visible until the server acknowledges the stop or the point expires.

## Build and pilot

Use 20 participants including the leader as a repeatable field baseline. Increase room size and concurrent rooms separately. Publish only measured limits.

### Pilot acceptance

- During the 20-member test on healthy mobile coverage, the viewing phone shows each accepted fix or a newer one within five seconds in at least 95% of samples. Target at most 15 seconds at the 95th percentile from capture to display for rendered fixes. Track failures separately and verify the [latency and battery targets](DESIGN.md#pilot-measurement) on both platforms.
- During screen lock and guidance, a sharing rider's new fixes continue to reach a second phone. During signal loss or an OS interruption, a last fix ages visibly and disappears after five minutes even for an offline viewer. After reconnecting, a fresh fix restores the marker. Test stationary riders, denied and revoked permissions, low accuracy, duplicate uploads, and out-of-order requests.
- A leader can sign in, create, manage, and end a ride inside the app. A rider can join with a code, share, pin, and start and end turn-by-turn guidance inside the same app on Android and iOS.
- Every joined member, including one who declines sharing, can see the complete roster and the latest available positions of members who share. A rider who gets ahead, falls behind, or takes a wrong turn can select any rider and open directions to the official regroup point. A temporary tile failure still leaves the roster and last synced checkpoint visible.
- A regular member can create, move, or remove their own pin, and every connected member sees the change on the next successful refresh. A promoted pin stays fixed as the official checkpoint if the original pin moves or disappears. A rider in guidance sees a new checkpoint and must accept it before guidance switches. Test route creation without coverage, loss of coverage mid-route, and reopening the app offline.
- A removed rider loses access and cannot rejoin with the revoked code. The client clears the room on confirmed access loss. A regular member cannot edit someone else's pin or replace the official checkpoint. Concurrent joins respect the configured room capacity. Delayed beacons cannot restore a marker after stop, removal, or ride closure, and an offline stop retried after restart leaves a newer sharing session active. Expired coordinates disappear from snapshots even if a purge job is delayed.

## Route progress after the pilot

Optional Phase 5 experiment. This does not block release.

Add optional route import so a rider can see **Ahead of leader by 1.2 km** or **Behind leader by 800 m**. Match each fresh fix to an ordered route and compare the distance traveled along that route. On loops, parallel roads, and intersecting segments, use prior progress and heading when available to resolve ambiguity. Show **Route position uncertain** when the app cannot distinguish plausible segments. Keep the regroup point available throughout.

## Phase 6. Membership and subscriptions

Recommend one subscription per riding club. One owner pays and delegates to several leaders. Members and invited guests ride free. A person can lead one club and ride in another. Start with a free club tier and a paid tier for more active leaders and simultaneous rooms. Set prices and quotas after measuring operating costs. Keep technical room capacity separate from plan limits.

First ship free club membership and role tests. Then trial billing in a sandbox. Only enable charges after reconciliation and recovery tests pass. See the [authorization design](DESIGN.md#club-membership-and-billing).

- Define plans, trial and renewal rules, cancellation, grace periods and what happens to a ride in progress. Start with a subscription check when creating a new ride. Allow current members to finish a ride, stop sharing and leave even if a subscription expires.
- Store provider customer and subscription IDs, entitlement status and expiry separately from device enrollment, sign-in tokens and ride memberships. Resolve access on the server. Verify provider events, deduplicate event IDs, reconcile missed or out-of-order updates and restrict billing records to the account owner.
- Choose a payment provider after reviewing distribution requirements. Test purchases, renewals, cancellation, refunds, duplicate events, service interruptions and recovery in a sandbox before activating paid access. Keep prices and product IDs in configuration or the provider catalog.
