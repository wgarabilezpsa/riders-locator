---
name: riders-native-feasibility
description: Build or evaluate the SDD Riders Locator signed two-phone prototype, including NativePHP Geolocation versus a Swift and Kotlin uploader, locked-screen uploads during guidance, and pilot ride-mode feasibility.
---

# SDD Riders Locator native feasibility

Read the [phone prototype milestone](../../../PLAN.md#build-and-pilot), [platform dependencies](../../../DESIGN.md#platform-and-dependencies), and [background feasibility criteria](../../../DESIGN.md#nativephp-background-feasibility). Use the actual [beacon contract](../../../DESIGN.md#location-pipeline) for the prototype.

## Run the prototype

1. Set up the smallest flow that shares a test destination between two phones, starts in-app guidance on the sender, and shows its accepted beacons on the observer. Use staging HTTPS, scoped test credentials, and restricted SDK keys. Record exact SDK and toolchain versions, build identifiers, minimum OS versions, and the device and OS matrix. Verify iOS signing and the Mac or hosted build path early.
2. Check the installed Geolocation plugin for a configuration that meets the retention and restart rules. Its documented `share()` path uses a durable recorder and can rearm after app death or reboot. Treat this as a likely mismatch and keep the stock experiment bounded to verifying whether that behavior can be disabled. Inspect on-device storage after signal loss, stop, and cutoff with the app closed. If the stock path fails a requirement, build the Swift and Kotlin native uploader against the same beacon contract and repeat the device checks. [NativePHP beacon documentation](https://nativephp.com/plugins/nativephp/mobile-geolocation#position-sharing-live-location-beacon)
3. Run each platform as the sender in a signed build. Verify moving and stationary uploads with guidance on and off, including screen lock. Check permission denial and revocation, battery saver, loss and recovery of signal, stop and cutoff while the main screen is closed, terminal upload responses, force-quit, and reboot. A reconnect needs a fresh fix. A force-quit or reboot needs a new explicit start. Stop or cutoff must halt local collection and clear the pending fix independently of the PHP screen.
4. Exercise cycling and motorcycling as applicable on representative pilot routes on both platforms. Confirm the route preview, guidance, and fallback when permission or navigation terms are declined. Inspect the merged Android manifest and iOS location capabilities of the signed builds. [Android coverage](https://developers.google.com/maps/documentation/navigation/android-sdk/coverage-nav-sdk) and [iOS coverage](https://developers.google.com/maps/documentation/navigation/ios-sdk/coverage-nav-sdk) help select routes for device testing.

Record the chosen uploader and supported modes with observed results by platform, build, and scenario. Mark unavailable checks as pending. If neither mode passes on both platforms, surface the pilot scope decision before expanding implementation.
