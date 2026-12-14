---
name: riders-map-guidance
description: Implement or review SDD Riders Locator in-app Google maps and turn-by-turn guidance, including the NativePHP EDGE Swift and Kotlin bridge, marker updates, member pin selection, and checkpoint destination switching.
---

# SDD Riders Locator map and guidance

Read the [native map and guidance design](../../../DESIGN.md#native-map-and-turn-by-turn-guidance) and [phone layouts](../../../DESIGN.md#phone-layouts). Use the SDK versions and modes demonstrated in the signed prototype. For SDK-specific calls or permission changes, check the official docs for the installed versions.

- Have the native bridge accept markers with stable IDs and emit marker taps and map presses. Reconcile markers in place and preserve camera, zoom, and selection across refreshes. Use distinct shapes and text for riders, member pins, and the checkpoint. The roster and checkpoint card must remain usable when map tiles fail.
- Treat a member pin as a fixed place. If placed from a device fix, keep its initial coordinates as the rider moves. For directions, hold the selected coordinates and label, and the revision for an official checkpoint. Preview the route before starting guidance. Edits or deletion of a source member pin leave the selected destination fixed for that guidance session.
- When the official checkpoint changes during guidance, show the new revision and offer **Switch destination**. Continue the current route while awaiting explicit acceptance. Fetch a replacement only for the accepted revision, and keep async results scoped to the current guidance session. Polling refreshes the room without requesting routes.
- Keep publishing and the room polling controller independent of screen transitions. End SDK guidance and release its screen resources on exit, then return to the existing ride map. Clear the ride-derived destination on confirmed access loss or room expiry.
- Use the validated mode for routing and retry. On missing routes, declined terms, or unavailable location, keep destination details and permitted retry accessible. Preserve attribution and keep guidance controls clear of maneuver information. Exercise route creation without coverage and loss of coverage mid-route on both platforms.

For a feature check, have one rider place a pin and another navigate to it. Promote it, then edit or remove the source pin and verify the official copy. Change the official point during guidance, verify that the existing route stays active while the prompt is pending, and accept the update to switch.
