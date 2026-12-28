package com.riders.location

import android.app.Notification
import android.app.NotificationChannel
import android.app.NotificationManager
import android.app.PendingIntent
import android.app.Service
import android.content.Context
import android.content.Intent
import android.content.pm.ServiceInfo
import android.location.Location
import android.location.LocationListener
import android.location.LocationManager
import android.location.LocationRequest
import android.net.ConnectivityManager
import android.net.Network
import android.net.NetworkCapabilities
import android.os.Handler
import android.os.IBinder
import android.os.Looper
import android.os.SystemClock
import org.json.JSONObject
import java.net.URI
import java.util.concurrent.Executors
import java.util.concurrent.TimeUnit
import java.util.concurrent.atomic.AtomicBoolean
import java.util.concurrent.atomic.AtomicReference

internal class LocationSession(
    val generation: String,
    val upload: URI,
    val uploadToken: String,
    val revoke: URI,
    val revokeToken: String,
    val durationMs: Long,
    private val serverTimeMs: Long,
    val pilotKey: String?,
) {
    private val startedAtNanos = SystemClock.elapsedRealtimeNanos()
    val deadlineMillis = TimeUnit.NANOSECONDS.toMillis(startedAtNanos) + durationMs

    fun captureTime(fix: Location): Long? {
        val elapsed = fix.elapsedRealtimeNanos - startedAtNanos
        return if (elapsed < 0) null else serverTimeMs + TimeUnit.NANOSECONDS.toMillis(elapsed)
    }
}

class LocationSharingService : Service(), LocationListener {
    private val main = Handler(Looper.getMainLooper())
    private val worker = Executors.newSingleThreadExecutor()
    private val uploading = AtomicBoolean()
    private val transport by lazy { LocationTransport(this) }
    private val manager by lazy { getSystemService(LocationManager::class.java) }
    private val connectivity by lazy { getSystemService(ConnectivityManager::class.java) }
    private var session: LocationSession? = null
    private var generation: String? = null
    private var deadline = 0L
    private val expire = Runnable { finish(revoke = false) }
    private data class Connection(val network: Network, val availableSinceNanos: Long)
    private val connection = AtomicReference<Connection?>()
    private var watchingNetwork = false
    private val networkCallback = object : ConnectivityManager.NetworkCallback() {
        override fun onCapabilitiesChanged(network: Network, capabilities: NetworkCapabilities) {
            if (capabilities.hasCapability(NetworkCapabilities.NET_CAPABILITY_VALIDATED)) {
                connection.updateAndGet { previous ->
                    if (previous?.network == network) previous else Connection(network, SystemClock.elapsedRealtimeNanos())
                }
            } else {
                onLost(network)
            }
        }

        override fun onLost(network: Network) {
            connection.updateAndGet { previous -> if (previous?.network == network) null else previous }
        }
    }

    override fun onBind(intent: Intent?): IBinder? = null

    override fun onStartCommand(intent: Intent?, flags: Int, startId: Int): Int {
        when (intent?.action) {
            START -> takePending()?.let(::begin) ?: stopSelf(startId)
            STOP -> {
                val target = intent.getStringExtra(GENERATION)
                if (session?.generation == target && target != null) finish(revoke = true)
                if (generation == null) stopSelf(startId)
            }
            else -> stopSelf(startId)
        }
        return START_NOT_STICKY
    }

    private fun begin(start: LocationSession) {
        session = start
        generation = start.generation
        deadline = start.deadlineMillis
        try {
            startForeground(NOTIFICATION, notification(start.generation), ServiceInfo.FOREGROUND_SERVICE_TYPE_LOCATION)
            val remaining = deadline - SystemClock.elapsedRealtime()
            if (remaining <= 0) {
                finish(revoke = false)
                return
            }
            val provider = manager.sharingProvider()
            if (provider == null) {
                finish(revoke = true)
                return
            }
            if (start.upload.host != "127.0.0.1") {
                connectivity.registerDefaultNetworkCallback(networkCallback, main)
                watchingNetwork = true
            }
            val request = LocationRequest.Builder(5_000L)
                .setQuality(LocationRequest.QUALITY_HIGH_ACCURACY)
                .setMinUpdateIntervalMillis(5_000L)
                .setDurationMillis(remaining)
                .build()
            manager.requestLocationUpdates(provider, request, mainExecutor, this)
            main.postDelayed(expire, remaining)
            mark(start.generation, "active")
        } catch (_: SecurityException) {
            finish(revoke = true)
        } catch (_: IllegalArgumentException) {
            finish(revoke = true)
        }
    }

    override fun onLocationChanged(fix: Location) {
        val current = session ?: return
        if (SystemClock.elapsedRealtime() >= deadline) {
            finish(revoke = false)
            return
        }

        val age = SystemClock.elapsedRealtimeNanos() - fix.elapsedRealtimeNanos
        val captureTime = current.captureTime(fix) ?: return
        val internet = current.upload.host != "127.0.0.1"
        val connectionAtCapture = connection.get()
        if (internet && (connectionAtCapture == null || fix.elapsedRealtimeNanos < connectionAtCapture.availableSinceNanos)) return
        if (!fix.hasAccuracy() || age !in 0..TimeUnit.SECONDS.toNanos(10) || !uploading.compareAndSet(false, true)) return

        val cutoff = deadline
        worker.execute {
            try {
                if (state(current.generation) != "active" || SystemClock.elapsedRealtime() >= cutoff) return@execute
                if (internet && connection.get() !== connectionAtCapture) return@execute
                val payload = JSONObject()
                    .put("latitude", fix.latitude)
                    .put("longitude", fix.longitude)
                    .put("accuracy", fix.accuracy)
                    .put("timestamp", captureTime)
                val status = transport.send(current.upload, current.uploadToken, "POST", payload.toString(), current.pilotKey)
                if (status in TERMINAL) main.post {
                    if (session?.generation == current.generation) finish(revoke = true)
                }
            } finally {
                uploading.set(false)
            }
        }
    }

    override fun onProviderDisabled(provider: String) {
        finish(revoke = true)
    }

    override fun onTaskRemoved(rootIntent: Intent?) {
        finish(revoke = true)
    }

    private fun finish(revoke: Boolean) {
        val finished = session ?: return
        session = null
        main.removeCallbacks(expire)
        manager.removeUpdates(this)
        stopWatchingNetwork()
        mark(finished.generation, "stopping")
        if (!revoke) {
            mark(finished.generation, "stopped")
            stopSelf()
            return
        }

        // This is queued behind any existing POST. No location is retained or retried.
        worker.execute {
            val status = transport.send(finished.revoke, finished.revokeToken, "DELETE", pilotKey = finished.pilotKey)
            main.post {
                val state = if (status == 204 || status in TERMINAL) "stopped" else "stop_unconfirmed"
                mark(finished.generation, state)
                stopSelf()
            }
        }
    }

    override fun onDestroy() {
        main.removeCallbacksAndMessages(null)
        manager.removeUpdates(this)
        stopWatchingNetwork()
        session = null
        worker.shutdownNow()
        transport.cancel()
        generation?.let { id ->
            if (state(id) == "active" || state(id) == "stopping") mark(id, "stop_unconfirmed")
        }
        super.onDestroy()
    }

    private fun stopWatchingNetwork() {
        if (!watchingNetwork) return
        connectivity.unregisterNetworkCallback(networkCallback)
        watchingNetwork = false
        connection.set(null)
    }

    private fun notification(generation: String): Notification {
        getSystemService(NotificationManager::class.java).createNotificationChannel(
            NotificationChannel(CHANNEL, "Location sharing", NotificationManager.IMPORTANCE_LOW),
        )
        val stop = PendingIntent.getService(this, 4730, Intent(this, LocationSharingService::class.java).apply {
            action = STOP
            putExtra(GENERATION, generation)
        }, PendingIntent.FLAG_UPDATE_CURRENT or PendingIntent.FLAG_IMMUTABLE)

        return Notification.Builder(this, CHANNEL)
            .setSmallIcon(android.R.drawable.ic_menu_mylocation)
            .setContentTitle("Riders’ Locator is sharing")
            .setContentText("Your location is visible to the ride group")
            .setOngoing(true)
            .addAction(Notification.Action.Builder(null, "Stop sharing", stop).build())
            .build()
    }

    companion object {
        private const val START = "com.riders.location.START"
        internal const val STOP = "com.riders.location.STOP"
        internal const val GENERATION = "generation"
        private const val CHANNEL = "riders-test-location"
        private const val NOTIFICATION = 4730
        private val TERMINAL = setOf(401, 403, 404, 410)

        private data class Status(val generation: String, val phase: String)
        @Volatile private var status: Status? = null
        private var pending: LocationSession? = null

        @Synchronized
        internal fun start(context: Context, next: LocationSession): Boolean {
            if (status?.phase in setOf("starting", "active", "stopping")) return false
            pending = next
            status = Status(next.generation, "starting")
            return try {
                context.startForegroundService(Intent(context, LocationSharingService::class.java).setAction(START))
                true
            } catch (_: IllegalStateException) {
                pending = null
                mark(next.generation, "stop_unconfirmed")
                false
            } catch (_: SecurityException) {
                pending = null
                mark(next.generation, "stop_unconfirmed")
                false
            }
        }

        @Synchronized
        private fun takePending(): LocationSession? = pending.also { pending = null }

        @Synchronized
        private fun mark(generation: String, phase: String) {
            if (status?.generation == generation) status = Status(generation, phase)
        }

        internal fun state(generation: String?): String = status?.takeIf { it.generation == generation }?.phase ?: "idle"

        internal fun canStop(generation: String): Boolean = state(generation) in setOf("starting", "active")

        internal fun stop(context: Context, generation: String) {
            if (!canStop(generation)) return
            context.startService(Intent(context, LocationSharingService::class.java).apply {
                action = STOP
                putExtra(GENERATION, generation)
            })
        }
    }
}
