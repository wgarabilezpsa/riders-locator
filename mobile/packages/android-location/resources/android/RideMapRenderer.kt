package com.riders.map

import android.graphics.Bitmap
import android.graphics.Canvas
import android.graphics.Paint
import android.graphics.Path
import android.net.ConnectivityManager
import android.net.NetworkCapabilities
import androidx.compose.foundation.background
import androidx.compose.foundation.isSystemInDarkTheme
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.height
import androidx.compose.foundation.layout.padding
import androidx.compose.material3.Button
import androidx.compose.material3.ButtonDefaults
import androidx.compose.material3.FilledTonalButton
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.DisposableEffect
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.key
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.platform.LocalConfiguration
import androidx.compose.ui.unit.dp
import androidx.compose.ui.viewinterop.AndroidView
import androidx.core.view.doOnLayout
import androidx.lifecycle.DefaultLifecycleObserver
import androidx.lifecycle.LifecycleOwner
import androidx.lifecycle.compose.LocalLifecycleOwner
import com.nativephp.mobile.ui.nativerender.NativeUINode
import com.nativephp.plugins.native_ui.NativeUITheme
import com.riders.location.PlaceFunctions
import kotlinx.coroutines.delay
import org.json.JSONArray
import org.maplibre.android.MapLibre
import org.maplibre.android.annotations.Icon
import org.maplibre.android.annotations.IconFactory
import org.maplibre.android.annotations.Marker
import org.maplibre.android.annotations.MarkerOptions
import org.maplibre.android.camera.CameraUpdateFactory
import org.maplibre.android.geometry.LatLng
import org.maplibre.android.geometry.LatLngBounds
import org.maplibre.android.maps.MapLibreMap
import org.maplibre.android.maps.MapLibreMapOptions
import org.maplibre.android.maps.MapView
import org.maplibre.android.maps.Style
import kotlin.math.roundToInt

@Suppress("DEPRECATION")
object RideMapRenderer {
    @Composable
    fun Render(node: NativeUINode, modifier: Modifier) {
        val encoded = node.props.getString("points")
        val points = remember(encoded) { readPoints(encoded) }
        val dark = isSystemInDarkTheme()
        val mapHeight = (LocalConfiguration.current.screenHeightDp * 0.52f).roundToInt().coerceIn(190, 520)
        var attempt by remember { mutableStateOf(0) }

        val picker = points.singleOrNull()?.takeIf { it.kind == "picker" || it.kind == "world" }
        key(dark, attempt, picker?.id) {
            RideMap(points, dark, modifier.height(mapHeight.dp), node.props.getString("focus"), node.props.getString("focusVersion")) { attempt++ }
        }
    }

    @Composable
    private fun RideMap(points: List<RidePoint>, dark: Boolean, modifier: Modifier, focus: String, focusVersion: String, retry: () -> Unit) {
        val context = LocalContext.current
        val lifecycle = LocalLifecycleOwner.current.lifecycle
        val view = remember(context, lifecycle) {
            MapLibre.getInstance(context)
            MapView(context, MapLibreMapOptions.createFromAttributes(context).textureMode(true)).apply {
                onCreate(null)
            }
        }
        var map by remember(view) { mutableStateOf<MapLibreMap?>(null) }
        var failed by remember(view) { mutableStateOf(false) }
        var offline by remember(view) { mutableStateOf(false) }
        val markers = remember(view) { mutableMapOf<String, Marker>() }
        val icons = remember(view) { mutableMapOf<String, Icon>() }
        val density = context.resources.displayMetrics.density
        val style = if (dark) "dark" else "liberty"
        val theme = if (dark) NativeUITheme.dark else NativeUITheme.light

        // MapLibre can wait indefinitely for connectivity without reporting a load failure.
        LaunchedEffect(view, map) {
            if (map != null) return@LaunchedEffect
            val network = context.getSystemService(ConnectivityManager::class.java)
            repeat(12) {
                delay(1000)
                val capabilities = network.getNetworkCapabilities(network.activeNetwork)
                if (capabilities?.hasCapability(NetworkCapabilities.NET_CAPABILITY_INTERNET) != true) {
                    offline = true
                    return@LaunchedEffect
                }
            }
            failed = true
        }

        DisposableEffect(view, lifecycle) {
            var active = true
            var started = false
            var resumed = false
            val observer = object : DefaultLifecycleObserver {
                override fun onStart(owner: LifecycleOwner) {
                    view.onStart()
                    started = true
                }

                override fun onResume(owner: LifecycleOwner) {
                    view.onResume()
                    resumed = true
                }

                override fun onPause(owner: LifecycleOwner) {
                    view.onPause()
                    resumed = false
                }

                override fun onStop(owner: LifecycleOwner) {
                    view.onStop()
                    started = false
                }
            }
            val onFailure = MapView.OnDidFailLoadingMapListener { failed = true }
            lifecycle.addObserver(observer)
            view.addOnDidFailLoadingMapListener(onFailure)
            view.getMapAsync { ready ->
                if (active) {
                    ready.uiSettings.isAttributionEnabled = true
                    ready.setStyle(Style.Builder().fromUri("https://tiles.openfreemap.org/styles/$style")) {
                        if (active) {
                            failed = false
                            offline = false
                            map = ready
                        }
                    }
                }
            }
            onDispose {
                active = false
                lifecycle.removeObserver(observer)
                view.removeOnDidFailLoadingMapListener(onFailure)
                if (resumed) view.onPause()
                if (started) view.onStop()
                view.onDestroy()
            }
        }

        var framed by remember(view) { mutableStateOf(false) }
        val picker = points.singleOrNull()?.takeIf { it.kind == "picker" || it.kind == "world" }
        DisposableEffect(map, picker) {
            val ready = map
            val listener = MapLibreMap.OnCameraIdleListener {
                if (ready != null && picker != null) {
                    ready.cameraPosition.target?.let { center ->
                        PlaceFunctions.updateCenter(picker.id, center.latitude, center.longitude)
                    }
                }
            }
            if (picker != null) ready?.addOnCameraIdleListener(listener)
            onDispose {
                if (picker != null) {
                    ready?.removeOnCameraIdleListener(listener)
                    PlaceFunctions.clearCenter(picker.id)
                }
            }
        }
        var selected by remember(view) { mutableStateOf<String?>(null) }
        DisposableEffect(map) {
            val ready = map
            ready?.setOnMarkerClickListener { marker ->
                selected = markers.entries.firstOrNull { it.value == marker }?.key
                false
            }
            onDispose { ready?.setOnMarkerClickListener(null) }
        }
        LaunchedEffect(map, points) {
            val ready = map ?: return@LaunchedEffect
            if (picker != null) {
                val zoom = if (picker.kind == "world") 1.5 else 16.0
                view.doOnLayout {
                    ready.moveCamera(CameraUpdateFactory.newLatLngZoom(picker.position, zoom))
                    PlaceFunctions.updateCenter(picker.id, picker.position.latitude, picker.position.longitude)
                }
                return@LaunchedEffect
            }
            val ids = points.mapTo(mutableSetOf()) { it.id }
            if (selected !in ids) selected = null
            (markers.keys - ids).forEach { id -> markers.remove(id)?.let(ready::removeMarker) }
            points.forEach { point ->
                val icon = icons.getOrPut(point.kind) {
                    IconFactory.getInstance(context).fromBitmap(markerBitmap(point.kind, density))
                }
                val marker = markers[point.id]
                if (marker == null) {
                    markers[point.id] = ready.addMarker(
                        MarkerOptions().position(point.position).title(point.label).snippet(point.detail).icon(icon)
                    )
                } else {
                    if (marker.position != point.position) marker.position = point.position
                    if (marker.title != point.label) marker.title = point.label
                    if (marker.snippet != point.detail) marker.snippet = point.detail
                    if (marker.icon != icon) marker.icon = icon
                }
            }
            if (points.isNotEmpty() && !framed) {
                view.doOnLayout { fit(ready, points, (52 * density).roundToInt()) }
                framed = true
            }
        }

        LaunchedEffect(map, focusVersion) {
            val ready = map ?: return@LaunchedEffect
            val marker = markers[focus] ?: return@LaunchedEffect
            selected = focus
            ready.selectMarker(marker)
            ready.easeCamera(CameraUpdateFactory.newLatLngZoom(marker.position, maxOf(ready.cameraPosition.zoom, 15.0)))
        }

        Box(modifier.background(theme.surfaceVariant)) {
            AndroidView(factory = { view }, modifier = Modifier.fillMaxSize())
            if (failed || offline) {
                Column(
                    Modifier.align(Alignment.Center).background(theme.surface).padding(16.dp),
                    horizontalAlignment = Alignment.CenterHorizontally,
                ) {
                    Text(
                        if (offline) "Connect to Wi-Fi to load the map." else "Map unavailable",
                        color = theme.onSurface,
                    )
                    Button(
                        onClick = retry,
                        colors = ButtonDefaults.buttonColors(containerColor = theme.primary, contentColor = theme.onPrimary),
                    ) { Text("Retry map") }
                }
            } else if (map != null && picker != null) {
                Text("✚", color = theme.primary, modifier = Modifier.align(Alignment.Center).background(theme.surface))
            } else if (map != null && points.isNotEmpty()) {
                FilledTonalButton(
                    onClick = {
                        selected = null
                        map?.let { fit(it, points, (52 * density).roundToInt()) }
                    },
                    modifier = Modifier.align(Alignment.TopEnd).padding(12.dp),
                    colors = ButtonDefaults.filledTonalButtonColors(containerColor = theme.surface, contentColor = theme.onSurface),
                ) {
                    Text("Fit group")
                }
            }
        }
    }

    private fun fit(map: MapLibreMap, points: List<RidePoint>, inset: Int) {
        val positions = points.map { it.position }.distinct()
        val update = if (positions.size == 1) {
            CameraUpdateFactory.newLatLngZoom(positions.first(), 15.0)
        } else {
            CameraUpdateFactory.newLatLngBounds(LatLngBounds.Builder().includes(positions).build(), inset)
        }
        map.easeCamera(update)
    }

    private data class RidePoint(val id: String, val kind: String, val label: String, val detail: String, val position: LatLng)

    private fun readPoints(encoded: String): List<RidePoint> {
        val data = runCatching { JSONArray(encoded) }.getOrNull() ?: return emptyList()
        return (0 until data.length()).mapNotNull { index ->
            val point = data.optJSONObject(index) ?: return@mapNotNull null
            val lat = point.optDouble("latitude")
            val lng = point.optDouble("longitude")
            if (lat !in -90.0..90.0 || lng !in -180.0..180.0) return@mapNotNull null
            RidePoint(
                point.optString("id"), point.optString("kind"), point.optString("label"), point.optString("detail"),
                LatLng(lat.coerceIn(-85.0, 85.0), lng),
            )
        }
    }

    private fun markerBitmap(kind: String, density: Float): Bitmap {
        val size = (40 * density).roundToInt()
        val bitmap = Bitmap.createBitmap(size, size, Bitmap.Config.ARGB_8888).apply {
            this.density = (160 * density).roundToInt()
        }
        val canvas = Canvas(bitmap).apply { scale(size / 40f, size / 40f) }
        val paint = Paint(Paint.ANTI_ALIAS_FLAG)
        val shape = Path()
        when {
            kind == "checkpoint" -> {
                shape.moveTo(8f, 5f)
                shape.lineTo(33f, 5f)
                shape.lineTo(28f, 15f)
                shape.lineTo(33f, 25f)
                shape.lineTo(13f, 25f)
                shape.lineTo(13f, 36f)
                shape.lineTo(8f, 36f)
                shape.close()
            }
            kind == "pin" || kind.startsWith("stop-") -> {
                shape.moveTo(20f, 4f)
                shape.lineTo(36f, 20f)
                shape.lineTo(20f, 36f)
                shape.lineTo(4f, 20f)
                shape.close()
            }
            else -> shape.addCircle(20f, 20f, 15f, Path.Direction.CW)
        }
        paint.color = when (kind) {
            "checkpoint" -> 0xFFDEF66D.toInt()
            "pin" -> 0xFFFFBA73.toInt()
            "leader" -> 0xFF236344.toInt()
            "sweep" -> 0xFF3F527B.toInt()
            "stale" -> 0xFF5C6865.toInt()
            else -> if (kind.startsWith("stop-")) 0xFF3F527B.toInt() else 0xFF257659.toInt()
        }
        canvas.drawPath(shape, paint)
        paint.color = 0xFF152820.toInt()
        paint.style = Paint.Style.STROKE
        paint.strokeWidth = 2f
        paint.strokeJoin = Paint.Join.ROUND
        canvas.drawPath(shape, paint)
        paint.style = Paint.Style.FILL
        paint.color = android.graphics.Color.WHITE
        paint.textAlign = Paint.Align.CENTER
        paint.textSize = 15f
        paint.isFakeBoldText = true
        when (kind) {
            "leader" -> canvas.drawText("L", 20f, 25f, paint)
            "sweep" -> canvas.drawText("S", 20f, 25f, paint)
            "rider" -> canvas.drawCircle(20f, 20f, 4f, paint)
            "stale" -> canvas.drawRect(15f, 19f, 25f, 21f, paint)
            else -> if (kind.startsWith("stop-")) canvas.drawText(kind.removePrefix("stop-"), 20f, 25f, paint)
        }
        return bitmap
    }
}
