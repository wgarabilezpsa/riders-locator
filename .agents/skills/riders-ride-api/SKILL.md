---
name: riders-ride-api
description: Implement or review the SDD Riders Locator Laravel ride API and MySQL model for ride membership, invite redemption, permissions, sharing beacons, expiry, member pins, and official checkpoints.
---

# SDD Riders Locator ride API

Work in `server/`. Read the [state and permission matrix](../../../DESIGN.md#ride-states-and-permissions), [data model](../../../DESIGN.md#data-model), [HTTP API](../../../DESIGN.md#authentication-and-http-api), and [retry rules](../../../DESIGN.md#request-and-retry-rules) for the endpoints in scope. Agree any missing client-facing fields or error behavior with the mobile implementation before relying on it across deployables.

## Preserve these invariants

- Derive the actor and owning ride from the authorized account or credential. Resolve child records within that ride. The leader's membership consumes one of the 20 places. Give upload credentials only beacon access for their specific active generation.
- Acquire the MySQL ride row lock before member and sharing rows for mutations that can race. Recheck access, lifecycle, capacity, invite validity, and generation as applicable inside the transaction. In the same transaction, removal revokes that rider's access and the active invite, and clears their location, pin, and sweep assignment if applicable. Preserve the other members' access.
- For join and sharing start, scope the idempotency key and fingerprint the request. A usable replay returns the original result and credential, including a completed join replayed with its original code after invite rotation. Preserve the outcome reference after the encrypted response window. Revocation or generation replacement invalidates the replay. Apply a stop to the requested generation and return `204` for duplicate or older stops without affecting newer sharing.
- Validate beacons using the [location pipeline](../../../DESIGN.md#location-pipeline). A strictly newer eligible capture advances the watermark even when its coordinates repeat. Duplicates and out-of-order fixes return `204` with no location change. Keep the watermark after the visible fix expires. Apply room, membership, session, and fix cutoffs at request time. Cleanup reclaims expired data using the same lock ordering.
- Authorize and assemble snapshots from one consistent database view. Return server time, stable IDs, role and sharing state, capture and receipt times and expiry, and the checkpoint revision per the contract. Set `Cache-Control: no-store` on snapshots and credential responses. Keep precise coordinates, invite codes, retry keys, and credentials out of logs.
- Copy a promoted pin into the checkpoint in the same transaction and increment the revision when the official point changes. A live-sharing stop clears the location independently of the member's fixed pin.

Use MySQL/InnoDB to verify affected concurrency behavior. Exercise the relevant lost-response replay, final-slot join, cross-ride scope, old stop after restart or a new start, beacon versus revocation or closure, and delayed purge cases. Assert the resulting snapshot and credential state as well as the HTTP response.
