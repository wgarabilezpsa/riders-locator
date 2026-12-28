package com.riders.guidance

import android.Manifest
import android.content.pm.PackageManager
import android.os.Bundle
import android.os.Handler
import android.os.Looper
import android.os.SystemClock
import androidx.activity.compose.setContent
import androidx.activity.result.contract.ActivityResultContracts
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.systemBarsPadding
import androidx.compose.material3.Button
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.Surface
import androidx.compose.material3.Text
import androidx.compose.material3.TextButton
import androidx.compose.runtime.Composable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import androidx.compose.ui.Modifier
import androidx.compose.ui.unit.dp
import androidx.fragment.app.FragmentActivity
import androidx.lifecycle.Lifecycle
import androidx.lifecycle.lifecycleScope
import androidx.lifecycle.repeatOnLifecycle
import kotlinx.coroutines.launch

abstract class GuidanceActivity : FragmentActivity() {
    private lateinit var launch: GuidanceLaunch
    private var destination by mutableStateOf<GuidanceDestination?>(null)
    private var checkpoint by mutableStateOf<Checkpoint?>(null)
    private var acceptedRevision = 0L
    private var roomStatus by mutableStateOf("")
    protected var switching by mutableStateOf(false)
        private set
    private var replacement: Checkpoint? = null
    private val expiryHandler = Handler(Looper.getMainLooper())
    private val expire = Runnable { finish() }
    protected var mode = "motor_scooter"
        private set
    protected val routingEndpoint get() = launch.routeUrl
    protected var message by mutableStateOf("")
    protected var stage by mutableStateOf(Stage.ENTER)

    private val permissionRequest = registerForActivityResult(ActivityResultContracts.RequestMultiplePermissions()) { grants ->
        if (grants[Manifest.permission.ACCESS_FINE_LOCATION] == true) {
            preview()
        } else {
            stage = Stage.ENTER
            message = "Precise location is needed for guidance. You can still use the destination details."
        }
    }

    protected enum class Stage { ENTER, LOADING, PREVIEW, GUIDING }

    private val target get() = replacement?.destination ?: checkNotNull(destination)
    protected val targetLatitude: Double get() = target.latitude
    protected val targetLongitude: Double get() = target.longitude
    protected val targetLabel: String get() = target.label

    final override fun onCreate(savedInstanceState: Bundle?) {
        // A restored task must reopen the current destination through the test screen.
        super.onCreate(null)
        val request = GuidanceLaunch.take(intent)
        if (request == null || request.expiresAt <= SystemClock.elapsedRealtime()) {
            finish()
            return
        }
        launch = request
        if (!configured()) {
            finish()
            return
        }
        destination = request.destination
        request.room?.let { room ->
            acceptedRevision = room.initialRevision
            lifecycleScope.launch {
                repeatOnLifecycle(Lifecycle.State.STARTED) {
                    room.watch({ latest, sharing, offline ->
                        roomStatus = when {
                            offline -> "Offline · Last synced ${room.syncAgeSeconds()} s ago"
                            sharing -> "GPS sharing on"
                            else -> "GPS sharing off"
                        }
                        if (!offline) checkpoint = latest?.takeIf { it.revision > acceptedRevision }
                    }, { finish() })
                }
            }
        }
        mode = request.mode
        expiryHandler.postDelayed(expire, request.expiresAt - SystemClock.elapsedRealtime())
        setContent {
            MaterialTheme {
                Surface(Modifier.fillMaxSize()) {
                    Column(Modifier.fillMaxSize().systemBarsPadding()) {
                        Column(Modifier.fillMaxWidth().padding(horizontal = 16.dp, vertical = 8.dp)) {
                            val current = checkNotNull(destination)
                            Text(current.label, style = MaterialTheme.typography.titleLarge)
                            Text("${current.latitude}, ${current.longitude}")
                            Text(if (mode == "motorcycle") "Motorcycle" else "Motor scooter")
                            if (roomStatus.isNotEmpty()) Text(roomStatus)
                            if (message.isNotEmpty()) Text(message)
                            checkpoint?.let { next ->
                                Text("New regroup point · ${next.destination.label}")
                                Button(enabled = !switching && stage != Stage.LOADING, onClick = { switchTo(next) }) {
                                    Text("Switch destination")
                                }
                            }
                        }
                        Box(Modifier.weight(1f).fillMaxWidth()) { MapContent() }
                        Row(Modifier.fillMaxWidth().padding(12.dp), horizontalArrangement = Arrangement.SpaceBetween) {
                            TextButton(onClick = { finish() }) {
                                Text(if (stage == Stage.GUIDING) "End navigation" else if (request.room != null) "Back to ride" else "Back to test")
                            }
                            when (stage) {
                                Stage.ENTER -> Button(onClick = { requestPreview() }) { Text("Preview route") }
                                Stage.PREVIEW -> Button(enabled = !switching, onClick = { startGuidance() }) { Text("Start navigation") }
                                Stage.LOADING, Stage.GUIDING -> Unit
                            }
                        }
                    }
                }
            }
        }
        message = initialMessage()
    }

    override fun onResume() {
        super.onResume()
        if (::launch.isInitialized && launch.expiresAt <= SystemClock.elapsedRealtime()) finish()
    }

    override fun onDestroy() {
        expiryHandler.removeCallbacks(expire)
        super.onDestroy()
    }

    private fun requestPreview() {
        if (checkSelfPermission(Manifest.permission.ACCESS_FINE_LOCATION) == PackageManager.PERMISSION_GRANTED) {
            preview()
        } else {
            permissionRequest.launch(arrayOf(Manifest.permission.ACCESS_COARSE_LOCATION, Manifest.permission.ACCESS_FINE_LOCATION))
        }
    }

    private fun switchTo(next: Checkpoint) {
        if (switching || checkpoint != next || stage == Stage.LOADING) return
        if (stage == Stage.ENTER) {
            destination = next.destination
            acceptedRevision = next.revision
            checkpoint = null
            requestPreview()
            return
        }
        if (checkSelfPermission(Manifest.permission.ACCESS_FINE_LOCATION) != PackageManager.PERMISSION_GRANTED) {
            message = "Allow precise location to switch destinations."
            return
        }
        replacement = next
        switching = true
        message = "Finding a route to ${next.destination.label}…"
        requestRoute()
    }

    protected fun routeReady(preview: String) {
        val resume = switching && stage == Stage.GUIDING
        replacement?.let { next ->
            destination = next.destination
            acceptedRevision = next.revision
            if (checkpoint == next) checkpoint = null
        }
        replacement = null
        switching = false
        stage = Stage.PREVIEW
        message = preview
        if (resume) startGuidance()
    }

    private fun preview() {
        stage = Stage.LOADING
        message = "Finding a route…"
        requestRoute()
    }

    protected fun routeUnavailable(reason: String) {
        if (!switching) stage = Stage.ENTER
        switching = false
        replacement = null
        message = reason
    }

    protected abstract fun configured(): Boolean
    protected abstract fun initialMessage(): String
    protected abstract fun requestRoute()
    protected abstract fun startGuidance()

    @Composable
    protected abstract fun MapContent()
}
