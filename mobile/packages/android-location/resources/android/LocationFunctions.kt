package com.riders.location

import android.Manifest
import android.content.pm.PackageManager
import android.location.LocationManager
import androidx.fragment.app.FragmentActivity
import com.nativephp.mobile.bridge.BridgeFunction
import java.net.URI

internal fun LocationManager.sharingProvider(): String? = when {
    isProviderEnabled(LocationManager.FUSED_PROVIDER) -> LocationManager.FUSED_PROVIDER
    isProviderEnabled(LocationManager.GPS_PROVIDER) -> LocationManager.GPS_PROVIDER
    else -> null
}

object LocationFunctions {
    class Prepare(private val activity: FragmentActivity) : BridgeFunction {
        override fun execute(parameters: Map<String, Any>): Map<String, Any> {
            if (activity.checkSelfPermission(Manifest.permission.ACCESS_FINE_LOCATION) != PackageManager.PERMISSION_GRANTED) {
                activity.runOnUiThread {
                    activity.requestPermissions(
                        arrayOf(
                            Manifest.permission.ACCESS_COARSE_LOCATION,
                            Manifest.permission.ACCESS_FINE_LOCATION,
                        ),
                        4761,
                    )
                }
                return mapOf("state" to "permission_required")
            }

            if (activity.checkSelfPermission(Manifest.permission.POST_NOTIFICATIONS) != PackageManager.PERMISSION_GRANTED
                && !notificationPermissionRequested
            ) {
                notificationPermissionRequested = true
                activity.runOnUiThread {
                    activity.requestPermissions(arrayOf(Manifest.permission.POST_NOTIFICATIONS), 4762)
                }
                return mapOf("state" to "notification_requested")
            }

            val manager = activity.getSystemService(LocationManager::class.java)
            return mapOf("state" to if (manager.sharingProvider() != null) "ready" else "gps_disabled")
        }
    }

    class Start(private val activity: FragmentActivity) : BridgeFunction {
        override fun execute(parameters: Map<String, Any>): Map<String, Any> {
            val generation = parameters["generation"] as? String ?: return failure()
            val uploadToken = parameters["uploadToken"] as? String ?: return failure()
            val revokeToken = parameters["revokeToken"] as? String ?: return failure()
            val duration = (parameters["durationMs"] as? Number)?.toLong() ?: return failure()
            val serverTime = (parameters["serverTimeMs"] as? Number)?.toLong() ?: return failure()
            val upload = httpsUri(parameters["uploadUrl"]) ?: return failure()
            val revoke = httpsUri(parameters["revokeUrl"]) ?: return failure()
            val pilotKey = parameters["pilotKey"] as? String
            val privateRide = upload.path.endsWith("/location-beacon") && RIDE_PATH.matches(upload.path)
            if (!TOKEN.matches(uploadToken) || !GENERATION.matches(generation)
                || (!TOKEN.matches(revokeToken) && !(privateRide && LEADER_TOKEN.matches(revokeToken)))
                || (pilotKey != null && (!privateRide || !TOKEN.matches(pilotKey)))
                || (privateRide && (upload.rawQuery != null || revoke.rawPath != upload.rawPath.removeSuffix("location-beacon") + "sharing"
                    || revoke.rawQuery != "generation=$generation"))
                || serverTime <= 0 || duration !in 1L..43_200_000L || upload.host != revoke.host || upload.port != revoke.port
                || activity.checkSelfPermission(Manifest.permission.ACCESS_FINE_LOCATION) != PackageManager.PERMISSION_GRANTED
            ) {
                return failure()
            }

            val session = LocationSession(generation, upload, uploadToken, revoke, revokeToken, duration, serverTime, pilotKey)
            return mapOf("success" to LocationSharingService.start(activity, session))
        }

        private fun httpsUri(value: Any?): URI? = runCatching { URI(value as String) }.getOrNull()
            ?.takeIf { it.scheme == "https" && it.host != null && it.userInfo == null && it.fragment == null }

        private fun failure() = mapOf("success" to false)
    }

    class Stop(private val activity: FragmentActivity) : BridgeFunction {
        override fun execute(parameters: Map<String, Any>): Map<String, Any> {
            val generation = parameters["generation"] as? String ?: return mapOf("success" to false)
            LocationSharingService.stop(activity, generation)
            return mapOf("success" to true)
        }
    }

    class Status(@Suppress("UNUSED_PARAMETER") activity: FragmentActivity) : BridgeFunction {
        override fun execute(parameters: Map<String, Any>): Map<String, Any> {
            val generation = parameters["generation"] as? String
            return mapOf("state" to LocationSharingService.state(generation))
        }
    }

    private val TOKEN = Regex("[a-f0-9]{64}")
    private val LEADER_TOKEN = Regex("[0-9]+\\|[A-Za-z0-9_-]{16,128}")
    private val RIDE_PATH = Regex("/api/v1/rides/[0-7][0-9A-HJKMNP-TV-Z]{25}/location-beacon")
    private val GENERATION = Regex("[0-7][0-9A-HJKMNP-TV-Z]{25}", RegexOption.IGNORE_CASE)
    @Volatile private var notificationPermissionRequested = false
}
