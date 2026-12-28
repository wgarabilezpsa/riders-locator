package com.riders.guidance

import android.os.SystemClock
import android.util.Log
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.PaddingValues
import androidx.compose.foundation.layout.padding
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.collectAsState
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.setValue
import androidx.compose.ui.Modifier
import androidx.compose.ui.unit.dp
import androidx.lifecycle.lifecycleScope
import com.stadiamaps.ferrostar.composeui.notification.DefaultForegroundNotificationBuilder
import com.stadiamaps.ferrostar.core.AndroidTtsObserver
import com.stadiamaps.ferrostar.core.FerrostarCore
import com.stadiamaps.ferrostar.core.InvalidStatusCodeException
import com.stadiamaps.ferrostar.core.NavigationUiState
import com.stadiamaps.ferrostar.core.boundingBox
import com.stadiamaps.ferrostar.core.http.OkHttpClientProvider.Companion.toOkHttpClientProvider
import com.stadiamaps.ferrostar.core.location.AndroidLocationProvider
import com.stadiamaps.ferrostar.core.location.toUserLocation
import com.stadiamaps.ferrostar.core.service.FerrostarForegroundServiceManager
import com.stadiamaps.ferrostar.maplibreui.NavigationMapView
import com.stadiamaps.ferrostar.maplibreui.runtime.rememberNavigationMapState
import java.io.IOException
import java.util.concurrent.TimeUnit
import kotlin.time.Duration.Companion.seconds
import kotlinx.coroutines.CancellationException
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.TimeoutCancellationException
import kotlinx.coroutines.flow.first
import kotlinx.coroutines.launch
import kotlinx.coroutines.withContext
import kotlinx.coroutines.withTimeout
import okhttp3.OkHttpClient
import org.maplibre.compose.map.MapOptions
import org.maplibre.compose.style.BaseStyle
import uniffi.ferrostar.CourseFiltering
import uniffi.ferrostar.GeographicCoordinate
import uniffi.ferrostar.NavigationControllerConfig
import uniffi.ferrostar.Route
import uniffi.ferrostar.RouteDeviationTracking
import uniffi.ferrostar.UserLocation
import uniffi.ferrostar.Waypoint
import uniffi.ferrostar.WaypointAdvanceMode
import uniffi.ferrostar.WaypointKind
import uniffi.ferrostar.WellKnownRouteProvider
import uniffi.ferrostar.stepAdvanceDistanceEntryAndExit
import uniffi.ferrostar.stepAdvanceDistanceToEndOfStep

class FerrostarGuidanceActivity : GuidanceActivity() {
    private val locationProvider by lazy { AndroidLocationProvider(applicationContext) }
    private val speech by lazy { AndroidTtsObserver(applicationContext) }
    private val endpoint get() = routingEndpoint
    private val coreDelegate = lazy {
        val client = OkHttpClient.Builder()
            .callTimeout(12, TimeUnit.SECONDS)
            .followRedirects(false)
            .followSslRedirects(false)
            .addInterceptor { chain ->
                val request = chain.request().newBuilder().header("X-Client-Id", "sdd-riders-locator-feasibility").build()
                chain.proceed(request)
            }
            .build()
        FerrostarCore(
            WellKnownRouteProvider.Valhalla(checkNotNull(endpoint).toString(), mode),
            httpClient = client.toOkHttpClientProvider(),
            locationProvider = locationProvider,
            foregroundServiceManager = FerrostarForegroundServiceManager(
                applicationContext,
                DefaultForegroundNotificationBuilder(applicationContext),
            ),
            navigationControllerConfig = NavigationControllerConfig(
                WaypointAdvanceMode.WaypointWithinRange(50.0),
                stepAdvanceDistanceEntryAndExit(30u, 5u, 32u),
                stepAdvanceDistanceToEndOfStep(10u, 32u),
                RouteDeviationTracking.StaticThreshold(15u, 50.0),
                CourseFiltering.SNAP_TO_ROUTE,
            ),
        ).also {
            it.spokenInstructionObserver = speech
            it.minimumTimeBeforeRecalculation = 30.seconds
        }
    }
    private val core by coreDelegate
    private var route by mutableStateOf<Route?>(null)
    private var origin by mutableStateOf<UserLocation?>(null)
    private var mapError by mutableStateOf(false)

    override fun configured(): Boolean = isDebugBuild() && endpoint != null

    override fun initialMessage(): String =
        "Route requests send your location and destination to ${endpoint?.host}."

    override fun requestRoute() {
        lifecycleScope.launch {
            try {
                val fix = withTimeout(15_000) {
                    locationProvider.locationUpdates().first { candidate ->
                        candidate.hasAccuracy() && SystemClock.elapsedRealtimeNanos() - candidate.elapsedRealtimeNanos in
                            0..TimeUnit.SECONDS.toNanos(10)
                    }
                }.toUserLocation()
                val waypoint = Waypoint(GeographicCoordinate(targetLatitude, targetLongitude), WaypointKind.BREAK, null)
                // Ferrostar reads the complete HTTP response body before parsing the route.
                val preview = withContext(Dispatchers.IO) {
                    core.getRoutes(fix, listOf(waypoint)).firstOrNull { it.geometry.size >= 2 }
                }
                if (preview == null) {
                    routeUnavailable("No route was found for this riding mode. Check the destination and retry.")
                    return@launch
                }

                if (switching && stage == Stage.GUIDING) core.stopNavigation()
                origin = fix
                route = preview
                routeReady("Route preview · %.1f km".format(preview.distance / 1000))
            } catch (_: TimeoutCancellationException) {
                routeUnavailable("A fresh GPS fix is unavailable. Check device location and retry.")
            } catch (cancelled: CancellationException) {
                throw cancelled
            } catch (failure: InvalidStatusCodeException) {
                Log.w("RidersGuidance", "Valhalla route request returned HTTP ${failure.statusCode}")
                routeUnavailable(when (failure.statusCode) {
                    400 -> "The routing service rejected this route. Try a nearby checkpoint or retry."
                    429 -> "The routing service is busy. Wait a moment and retry."
                    else -> "The routing service could not provide a route. Try again shortly."
                })
            } catch (failure: IOException) {
                Log.w("RidersGuidance", "Route connection failed: ${failure.javaClass.simpleName}")
                routeUnavailable("Could not reach the routing service. Check your connection and retry.")
            } catch (failure: Exception) {
                Log.w("RidersGuidance", "Route preview failed: ${failure.javaClass.simpleName}")
                routeUnavailable("Could not prepare the route. Check the destination and retry.")
            }
        }
    }

    override fun startGuidance() {
        val preview = route ?: return
        try {
            if (!speechStarted) {
                speech.start()
                speechStarted = true
            }
            core.startNavigation(preview)
            stage = Stage.GUIDING
            message = "Guidance active"
        } catch (_: Exception) {
            core.stopNavigation()
            speech.shutdown()
            speechStarted = false
            routeUnavailable("Guidance could not start. Check device location and retry.")
        }
    }

    private var speechStarted = false

    @Composable
    override fun MapContent() {
        val preview = route ?: return
        val state by core.state.collectAsState()
        val active = stage == Stage.GUIDING
        val display = if (active) NavigationUiState.fromFerrostar(state, false) else NavigationUiState.empty().copy(
            location = origin,
            routeGeometry = preview.geometry,
        )
        val mapState = rememberNavigationMapState()
        val style = remember { BaseStyle.Uri("https://tiles.openfreemap.org/styles/liberty") }
        Column {
            if (active) {
                val instruction = display.visualInstruction?.primaryContent?.text
                Text(instruction ?: if (display.isCalculatingNewRoute == true) "Finding a new route…" else "Follow the highlighted route", Modifier.padding(16.dp))
            }
            if (mapError) Text("Map tiles unavailable. Destination details are shown above.", Modifier.padding(16.dp))
            NavigationMapView(
                baseStyle = style,
                navigationMapState = mapState,
                uiState = display,
                mapOptions = MapOptions(),
                onMapLoadFinished = {
                    mapError = false
                    if (stage == Stage.PREVIEW) preview.geometry.boundingBox()?.let { bounds ->
                        mapState.showRouteOverview(bounds, PaddingValues(36.dp))
                    }
                },
                onMapLoadFailed = { mapError = true },
            )
        }
    }

    override fun onDestroy() {
        if (coreDelegate.isInitialized()) {
            core.stopNavigation()
            speech.shutdown()
        }
        super.onDestroy()
    }
}
