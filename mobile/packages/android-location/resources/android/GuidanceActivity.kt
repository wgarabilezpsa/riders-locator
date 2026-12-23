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

abstract class GuidanceActivity : FragmentActivity() {
    private lateinit var launch: GuidanceLaunch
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

    protected val targetLatitude: Double get() = launch.destination.latitude
    protected val targetLongitude: Double get() = launch.destination.longitude
    protected val targetLabel: String get() = launch.destination.label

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
        val target = request.destination
        mode = request.mode
        expiryHandler.postDelayed(expire, request.expiresAt - SystemClock.elapsedRealtime())
        setContent {
            MaterialTheme {
                Surface(Modifier.fillMaxSize()) {
                    Column(Modifier.fillMaxSize().systemBarsPadding()) {
                        Column(Modifier.fillMaxWidth().padding(horizontal = 16.dp, vertical = 8.dp)) {
                            Text(target.label, style = MaterialTheme.typography.titleLarge)
                            Text("${target.latitude}, ${target.longitude}")
                            Text(if (mode == "motorcycle") "Motorcycle" else "Motor scooter")
                            if (message.isNotEmpty()) Text(message)
                        }
                        Box(Modifier.weight(1f).fillMaxWidth()) { MapContent() }
                        Row(Modifier.fillMaxWidth().padding(12.dp), horizontalArrangement = Arrangement.SpaceBetween) {
                            TextButton(onClick = { finish() }) {
                                Text(if (stage == Stage.GUIDING) "End navigation" else "Back to test")
                            }
                            when (stage) {
                                Stage.ENTER -> Button(onClick = { requestPreview() }) { Text("Preview route") }
                                Stage.PREVIEW -> Button(onClick = { startGuidance() }) { Text("Start navigation") }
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

    private fun preview() {
        stage = Stage.LOADING
        message = "Finding a route…"
        requestRoute()
    }

    protected fun routeUnavailable(reason: String) {
        stage = Stage.ENTER
        message = reason
    }

    protected abstract fun configured(): Boolean
    protected abstract fun initialMessage(): String
    protected abstract fun requestRoute()
    protected abstract fun startGuidance()

    @Composable
    protected abstract fun MapContent()
}
