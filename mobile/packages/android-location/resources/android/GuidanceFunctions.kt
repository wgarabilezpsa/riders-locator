package com.riders.guidance

import android.content.Context
import android.content.Intent
import android.content.pm.ApplicationInfo
import android.content.pm.PackageManager
import android.os.SystemClock
import androidx.fragment.app.FragmentActivity
import com.nativephp.mobile.bridge.BridgeFunction
import java.net.URI
import java.util.UUID
import java.util.concurrent.atomic.AtomicReference

internal const val GOOGLE_KEY_METADATA = "com.google.android.geo.API_KEY"

internal data class GuidanceDestination(val label: String, val latitude: Double, val longitude: Double) {
    companion object {
        fun from(label: String?, latitude: Double, longitude: Double): GuidanceDestination? {
            val name = label?.trim()?.takeIf { it.isNotEmpty() && it.length <= 160 } ?: return null
            if (latitude !in -90.0..90.0 || longitude !in -180.0..180.0) return null
            return GuidanceDestination(name, latitude, longitude)
        }

    }
}

internal fun Context.isDebugBuild(): Boolean = applicationInfo.flags and ApplicationInfo.FLAG_DEBUGGABLE != 0

internal fun Context.hasGoogleNavigationKey(): Boolean {
    val app = packageManager.getApplicationInfo(packageName, PackageManager.ApplicationInfoFlags.of(PackageManager.GET_META_DATA.toLong()))
    return !app.metaData?.getString(GOOGLE_KEY_METADATA).isNullOrBlank()
}

internal fun valhallaEndpoint(value: String?): URI? = runCatching { URI(value.orEmpty()) }.getOrNull()
    ?.takeIf { it.scheme == "https" && it.host != null && it.userInfo == null && it.fragment == null && it.query == null }

internal fun validMode(mode: String?): Boolean = mode == "motorcycle" || mode == "motor_scooter"

internal data class GuidanceLaunch(
    val destination: GuidanceDestination,
    val mode: String,
    val routeUrl: URI?,
    val expiresAt: Long,
    val room: GuidanceRoom? = null,
    val id: String = UUID.randomUUID().toString(),
) {
    companion object {
        private val pending = AtomicReference<GuidanceLaunch?>()

        fun attach(intent: Intent, launch: GuidanceLaunch) {
            pending.set(launch)
            intent.putExtra("launchId", launch.id)
        }

        fun take(intent: Intent): GuidanceLaunch? {
            val request = pending.get()?.takeIf { it.id == intent.getStringExtra("launchId") } ?: return null
            return if (pending.compareAndSet(request, null)) request else null
        }
    }
}

object GuidanceFunctions {
    class Watching(@Suppress("UNUSED_PARAMETER") activity: FragmentActivity) : BridgeFunction {
        override fun execute(parameters: Map<String, Any>): Map<String, Any> =
            result(GuidanceRoom.watching(parameters["rideId"] as? String))
    }

    class Available(private val activity: FragmentActivity) : BridgeFunction {
        override fun execute(parameters: Map<String, Any>): Map<String, Any> =
            result(guidanceIntent(activity, parameters) != null)
    }

    class Open(private val activity: FragmentActivity) : BridgeFunction {
        override fun execute(parameters: Map<String, Any>): Map<String, Any> {
            val intent = guidanceIntent(activity, parameters) ?: return result(false)
            val mode = parameters["mode"] as? String ?: return result(false)
            val remaining = (parameters["remainingMs"] as? Number)?.toLong() ?: return result(false)
            if (remaining !in 1L..43_200_000L) return result(false)
            val room = if (parameters.containsKey("rideId")) {
                GuidanceRoom.from(activity, parameters) ?: return result(false)
            } else null
            val destination = GuidanceDestination.from(
                parameters["label"] as? String,
                (parameters["latitude"] as? Number)?.toDouble() ?: Double.NaN,
                (parameters["longitude"] as? Number)?.toDouble() ?: Double.NaN,
            ) ?: return result(false)
            activity.runOnUiThread {
                if (!activity.isFinishing && !activity.isDestroyed) {
                    GuidanceLaunch.attach(intent, GuidanceLaunch(
                        destination, mode, valhallaEndpoint(parameters["routeUrl"] as? String),
                        SystemClock.elapsedRealtime() + remaining,
                        room,
                    ))
                    activity.startActivity(intent)
                }
            }
            return result(true)
        }
    }

    private fun guidanceIntent(activity: FragmentActivity, parameters: Map<String, Any>): Intent? {
        val mode = parameters["mode"] as? String
        if (!validMode(mode)) return null

        return when (parameters["provider"]) {
            "ferrostar" -> {
                if (!activity.isDebugBuild()) return null
                if (valhallaEndpoint(parameters["routeUrl"] as? String) == null) return null
                Intent(activity, FerrostarGuidanceActivity::class.java)
            }
            "google" -> {
                if (!activity.hasGoogleNavigationKey()) return null
                Intent(activity, GoogleGuidanceActivity::class.java)
            }
            else -> return null
        }
    }

    private fun result(success: Boolean): Map<String, Any> = mapOf("success" to success)
}
