---
name: riders-mobile-room
description: Build or review SDD Riders Locator NativePHP room screens and client state for leader management, joining, roster and snapshot polling, location consent, sharing controls, and offline recovery.
---

# SDD Riders Locator mobile room

Work in `mobile/`. Read the [screen design](../../../DESIGN.md#screen-design), [state and permissions matrix](../../../DESIGN.md#ride-states-and-permissions), [HTTP API](../../../DESIGN.md#authentication-and-http-api), [retry rules](../../../DESIGN.md#request-and-retry-rules), and [location pipeline](../../../DESIGN.md#location-pipeline). Use the [product plan](../../../PLAN.md#what-riders-see) for rider-facing status and fallback behavior.

## Membership and sharing

- Keep leader sign-in, ride creation, code management, sweep assignment, removal, and closure inside the app. Use viewer permissions and room state to enable actions. Explain invite revocation with member removal, and confirm room closure before submitting it.
- Keep joining and publishing locations separate. Restore membership from Secure Storage. Keep the snapshot in memory. Store device credentials, the pending join or sharing-start key and retry inputs, and generation-specific stop intents in Secure Storage. Retire pending inputs when their operation is resolved. Retry a lost response with its original key and inputs.
- Start publishing only after the rider deliberately taps **Start sharing** and grants the required permission. Reuse a watcher already running for the returned generation. If native startup fails, stop that generation. The uploader belongs to the ride session so entering and leaving guidance preserves sharing. After force-quit or reboot, require a fresh start.
- Carry forward the uploader proven on signed devices. Keep at most the latest pending fix in native memory, discard it on signal loss, and request a fresh fix on reconnect. Enforce the generation cutoff in the native layer so it applies with the PHP screen closed.
- Persist the stop intent for the current generation, stop native collection immediately, and discard the pending fix. Reconcile a saved stop on relaunch and retry on reconnect until acknowledged or expired. Display the pending state and explain that viewers may still see the last fix. Keep **Remove pin** available because stopping live sharing leaves the manually shared pin in place. Apply terminal sharing events to the affected generation.

## Refresh and display

- Keep one polling controller across the map and guidance. Poll about every three seconds while visible, with jitter and one request in flight. Fetch on resume and reconnect, back off after failures, and honor `Retry-After`. Drop results from an obsolete ride or viewer context and discard any pre-mutation request after a successful ride change.
- Estimate server time from a snapshot with a monotonic clock that includes suspended time. Age locations from the earlier of capture and receipt. Show **Live** through 20 seconds, then **Last seen**, and hide the marker at its supplied expiry while retaining the rider in the roster. Run expiry locally while offline and re-evaluate immediately on resume. Show the last sync time and retain the checkpoint in memory while offline. After a cold offline launch, offer retry with an unavailable room state.
- Clear room-derived data and guidance on confirmed access loss or room expiry. Handle terminal upload errors separately from terminal room access. Keep roster and checkpoint details accessible during tile failures and when the rider declines location permission or navigation terms.

Verify with controlled time and request ordering, including a snapshot arriving after room change, offline marker expiry through suspension, and an offline stop replayed after restart while a newer generation exists. Check real resume, permission revocation, and secure storage behavior in signed builds when the change depends on them.
