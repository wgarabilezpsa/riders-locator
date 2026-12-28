package com.riders.guidance

import android.content.Context
import android.os.SystemClock
import com.riders.location.LocationSharingService
import com.riders.location.LocationTransport
import java.io.IOException
import java.net.URI
import java.util.concurrent.TimeUnit
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.delay
import kotlinx.coroutines.isActive
import kotlinx.coroutines.withContext
import okhttp3.OkHttpClient
import okhttp3.Request
import org.json.JSONException
import org.json.JSONObject
import kotlin.coroutines.coroutineContext
import kotlin.random.Random

internal data class Checkpoint(val revision: Long, val destination: GuidanceDestination)

private sealed interface RoomUpdate {
    data object Closed : RoomUpdate
    data object Unavailable : RoomUpdate
    data class Current(val checkpoint: Checkpoint, val sharing: Boolean) : RoomUpdate
}

/** The navigation activity owns polling while visible. Credentials stay in memory. */
internal class GuidanceRoom private constructor(
    private val context: Context,
    private val rideId: String,
    private val request: Request,
    private val client: OkHttpClient,
    val initialRevision: Long,
    private val localGeneration: String?,
) {
    private var retryAt = 0L
    private var deadline = Long.MAX_VALUE
    private var lastSync = SystemClock.elapsedRealtime()

    suspend fun watch(onUpdate: (Checkpoint?, Boolean, Boolean) -> Unit, onClosed: () -> Unit) {
        active = this
        var failures = 0
        try {
            while (coroutineContext.isActive) {
                val now = SystemClock.elapsedRealtime()
                if (now >= deadline) {
                    onClosed()
                    return
                }
                if (retryAt > now) {
                    delay(minOf(retryAt, deadline) - now)
                    continue
                }
                val result = withContext(Dispatchers.IO) { fetch() }
                if (result == RoomUpdate.Closed || SystemClock.elapsedRealtime() >= deadline) {
                    localGeneration?.let { LocationSharingService.stop(context, it) }
                    onClosed()
                    return
                }
                if (result == RoomUpdate.Unavailable) {
                    failures = minOf(4, failures + 1)
                    onUpdate(null, false, true)
                    delay(minOf(30_000L, 3_000L shl failures))
                } else {
                    val current = result as RoomUpdate.Current
                    failures = 0
                    lastSync = SystemClock.elapsedRealtime()
                    onUpdate(current.checkpoint, current.sharing, false)
                    delay(Random.nextLong(2_500, 3_501))
                }
            }
        } finally {
            if (active === this) active = null
        }
    }

    private fun fetch(): RoomUpdate {
        val sentAt = SystemClock.elapsedRealtime()
        return try {
            client.newCall(request).execute().use { response ->
                if (response.code == 429) {
                    val seconds = response.header("Retry-After")?.toLongOrNull()?.coerceIn(1, 43_200) ?: 30
                    retryAt = SystemClock.elapsedRealtime() + seconds * 1_000
                    return RoomUpdate.Unavailable
                }
                if (response.code == 403 && response.header("Content-Type")?.contains("json") == true &&
                    JSONObject(response.body.string()).optString("code") == "pilot_access_denied") return RoomUpdate.Unavailable
                if (response.code in setOf(401, 403, 404, 410)) return RoomUpdate.Closed
                if (!response.isSuccessful) return RoomUpdate.Unavailable
                val snapshot = JSONObject(response.body.string())
                val ride = snapshot.getJSONObject("ride")
                if (ride.getString("id") != rideId || ride.getString("status") != "active") return RoomUpdate.Closed
                val remaining = ride.getLong("expires_at") - snapshot.getLong("server_time")
                if (remaining !in 1L..43_200_000L) return RoomUpdate.Closed
                deadline = minOf(deadline, sentAt + remaining)
                val checkpoint = snapshot.getJSONObject("checkpoint")
                val destination = GuidanceDestination.from(
                    checkpoint.optString("label"), checkpoint.optDouble("latitude"), checkpoint.optDouble("longitude"),
                ) ?: return RoomUpdate.Unavailable
                val generation = snapshot.optJSONObject("viewer")?.optString("generation")
                val sharing = localGeneration != null && localGeneration == generation &&
                    LocationSharingService.state(localGeneration) == "active"
                RoomUpdate.Current(Checkpoint(checkpoint.getLong("revision"), destination), sharing)
            }
        } catch (_: IOException) {
            RoomUpdate.Unavailable
        } catch (_: JSONException) {
            RoomUpdate.Unavailable
        }
    }

    fun syncAgeSeconds(): Long = (SystemClock.elapsedRealtime() - lastSync) / 1_000

    companion object {
        private val sharedClient = OkHttpClient.Builder().callTimeout(8, TimeUnit.SECONDS)
            .followRedirects(false).followSslRedirects(false).build()
        @Volatile private var active: GuidanceRoom? = null
        fun watching(id: String?): Boolean = id != null && active?.rideId == id

        fun from(context: Context, parameters: Map<String, Any>): GuidanceRoom? {
            val id = parameters["rideId"] as? String ?: return null
            if (!id.matches(Regex("[0-7][0-9A-HJKMNP-TV-Z]{25}"))) return null
            val origin = parameters["origin"] as? String ?: return null
            val uri = runCatching { URI(origin) }.getOrNull() ?: return null
            if (uri.scheme != "https" || uri.host == null || uri.userInfo != null || uri.path.isNotEmpty() ||
                uri.query != null || uri.fragment != null) return null
            val token = parameters["token"] as? String ?: return null
            if (!token.matches(Regex("[a-f0-9]{64}|[0-9]+\\|[A-Za-z0-9_-]{16,128}"))) return null
            val request = Request.Builder().url("$origin/api/v1/rides/$id/snapshot")
                .header("Accept", "application/json").header("Cache-Control", "no-store")
                .header("Authorization", "Bearer $token")
            val pilotKey = parameters["pilotKey"] as? String
            if (pilotKey != null) {
                if (!pilotKey.matches(Regex("[a-f0-9]{64}"))) return null
                request.header("X-Riders-Pilot-Key", pilotKey)
            }
            val revision = (parameters["checkpointRevision"] as? Number)?.toLong() ?: return null
            val client = if (uri.host == "127.0.0.1" && context.isDebugBuild()) {
                val builder = sharedClient.newBuilder()
                try {
                    LocationTransport(context).configureLoopback(builder)
                    builder.build()
                } catch (_: Exception) {
                    return null
                }
            } else sharedClient
            return GuidanceRoom(context.applicationContext, id, request.build(), client, revision, parameters["generation"] as? String)
        }
    }
}
