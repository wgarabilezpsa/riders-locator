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
import androidx.compose.foundation.layout.widthIn
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.foundation.layout.systemBarsPadding
import androidx.compose.material3.AlertDialog
import androidx.compose.material3.Button
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.Surface
import androidx.compose.material3.Text
import androidx.compose.material3.TextButton
import androidx.compose.runtime.Composable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.text.style.TextOverflow
import androidx.compose.ui.unit.dp
import androidx.core.view.WindowCompat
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
        // A restored task must reopen its destination through the originating screen.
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
                        if (!offline && latest != null) updateCheckpoint(latest)
                    }, { finish() })
                }
            }
        }
        mode = request.mode
        WindowCompat.setDecorFitsSystemWindows(window, false)
        expiryHandler.postDelayed(expire, request.expiresAt - SystemClock.elapsedRealtime())
        setContent {
            MaterialTheme {
                Surface(Modifier.fillMaxSize()) {
                    Box(Modifier.fillMaxSize()) {
                        Box(Modifier.fillMaxSize()) { MapContent() }
                        if (stage == Stage.GUIDING) {
                            NavigationControls()
                        } else {
                            Column(Modifier.fillMaxSize().systemBarsPadding(), verticalArrangement = Arrangement.SpaceBetween) {
                                Surface(Modifier.fillMaxWidth(), tonalElevation = 4.dp) {
                                    Column(Modifier.padding(horizontal = 16.dp, vertical = 8.dp)) {
                                        val current = checkNotNull(destination)
                                        Text(current.label, style = MaterialTheme.typography.titleLarge, maxLines = 2, overflow = TextOverflow.Ellipsis)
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
                                }
                                Surface(Modifier.fillMaxWidth(), tonalElevation = 4.dp) {
                                    Row(Modifier.fillMaxWidth().padding(12.dp), horizontalArrangement = Arrangement.SpaceBetween) {
                                        TextButton(onClick = { finish() }) {
                                            Text(if (request.room != null) "Back to ride" else "Back to test")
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
                }
            }
        }
        message = initialMessage()
    }

    @Composable
    private fun NavigationControls() {
        var details by remember { mutableStateOf(false) }
        val current = checkNotNull(destination)
        Column(
            Modifier.fillMaxSize().systemBarsPadding().padding(horizontal = 12.dp, vertical = 12.dp),
            verticalArrangement = Arrangement.Bottom,
            horizontalAlignment = Alignment.CenterHorizontally,
        ) {
            Surface(
                modifier = Modifier.widthIn(max = 540.dp).padding(bottom = 28.dp),
                shape = RoundedCornerShape(20.dp),
                shadowElevation = 6.dp,
            ) {
                Column(Modifier.padding(horizontal = 12.dp, vertical = 4.dp)) {
                    if (message.isNotEmpty()) Text(message, style = MaterialTheme.typography.bodyMedium)
                    checkpoint?.let { next ->
                        Row(verticalAlignment = Alignment.CenterVertically) {
                            Text("New regroup point · ${next.destination.label}", Modifier.weight(1f), maxLines = 2, overflow = TextOverflow.Ellipsis)
                            Button(enabled = !switching, onClick = { switchTo(next) }) { Text("Switch destination") }
                        }
                    }
                    Row(verticalAlignment = Alignment.CenterVertically) {
                        TextButton(onClick = { details = true }, modifier = Modifier.weight(1f)) {
                            Column {
                                Text(current.label, maxLines = 1, overflow = TextOverflow.Ellipsis)
                                if (roomStatus.isNotEmpty()) Text(roomStatus, style = MaterialTheme.typography.labelSmall)
                            }
                        }
                        Button(onClick = { finish() }, colors = androidx.compose.material3.ButtonDefaults.buttonColors(
                            containerColor = MaterialTheme.colorScheme.error,
                            contentColor = MaterialTheme.colorScheme.onError,
                        )) { Text("End navigation") }
                    }
                }
            }
        }
        if (details) {
            AlertDialog(
                onDismissRequest = { details = false },
                title = { Text(current.label) },
                text = { Text("${current.latitude}, ${current.longitude}") },
                confirmButton = { TextButton(onClick = { details = false }) { Text("Back to map") } },
            )
        }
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

    private fun updateCheckpoint(latest: Checkpoint) {
        if (latest.revision <= acceptedRevision) return
        // The leader can promote the pin already being previewed or followed.
        if (!switching && latest.destination == destination) {
            acceptedRevision = latest.revision
            checkpoint = null
            return
        }
        checkpoint = latest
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
