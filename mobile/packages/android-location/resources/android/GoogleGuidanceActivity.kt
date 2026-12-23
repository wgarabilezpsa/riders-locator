package com.riders.guidance

import android.view.View
import androidx.compose.runtime.Composable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import androidx.compose.ui.viewinterop.AndroidView
import androidx.fragment.app.FragmentContainerView
import com.google.android.gms.maps.GoogleMap
import com.google.android.libraries.navigation.NavigationApi
import com.google.android.libraries.navigation.Navigator
import com.google.android.libraries.navigation.RoutingOptions
import com.google.android.libraries.navigation.SupportNavigationFragment
import com.google.android.libraries.navigation.Waypoint

class GoogleGuidanceActivity : GuidanceActivity() {
    private var navigator: Navigator? = null
    private var map: SupportNavigationFragment? = null
    private var mapVisible by mutableStateOf(false)

    override fun configured(): Boolean = hasGoogleNavigationKey()

    override fun initialMessage(): String = "Google will request your consent before calculating a route."

    override fun requestRoute() {
        navigator?.let {
            setDestination(it)
            return
        }

        NavigationApi.getNavigator(this, object : NavigationApi.NavigatorListener {
            override fun onNavigatorReady(ready: Navigator) {
                if (isFinishing || isDestroyed) return
                navigator = ready
                ready.setTaskRemovedBehavior(Navigator.TaskRemovedBehavior.QUIT_SERVICE)
                mapVisible = true
                setDestination(ready)
            }

            override fun onError(errorCode: Int) {
                if (isFinishing || isDestroyed) return
                routeUnavailable(when (errorCode) {
                    NavigationApi.ErrorCode.TERMS_NOT_ACCEPTED -> "Navigation terms were declined. You can still view the destination."
                    NavigationApi.ErrorCode.NOT_AUTHORIZED -> "Google Navigation is unavailable. Check the configured SDK key."
                    else -> "Google Navigation is unavailable. Check device location and your connection, then retry."
                })
            }
        })
    }

    private fun setDestination(ready: Navigator) {
        val waypoint = Waypoint.builder().setTitle(targetLabel).setLatLng(targetLatitude, targetLongitude).build()
        val routing = RoutingOptions().travelMode(RoutingOptions.TravelMode.TWO_WHEELER)
        ready.setDestination(waypoint, routing).setOnResultListener { result ->
            if (isFinishing || isDestroyed) return@setOnResultListener
            if (result != Navigator.RouteStatus.OK) {
                routeUnavailable("Could not load a two-wheeler route. Check your connection and location, then retry.")
                return@setOnResultListener
            }

            stage = Stage.PREVIEW
            message = "Route preview"
            map?.showRouteOverview()
        }
    }

    override fun startGuidance() {
        val ready = navigator ?: return
        ready.startGuidance()
        stage = Stage.GUIDING
        message = "Guidance active"
        map?.setNavigationUiEnabled(true)
        map?.getMapAsync { it.followMyLocation(GoogleMap.CameraPerspective.TILTED) }
    }

    @Composable
    override fun MapContent() {
        if (!mapVisible) return
        AndroidView(factory = { context ->
            FragmentContainerView(context).apply {
                id = View.generateViewId()
                post {
                    if (!isFinishing && !isDestroyed && !supportFragmentManager.isStateSaved) {
                        val fragment = SupportNavigationFragment.newInstance()
                        supportFragmentManager.beginTransaction().add(id, fragment).commitNow()
                        map = fragment
                        fragment.setNavigationUiEnabled(stage == Stage.GUIDING)
                        fragment.getMapAsync {
                            if (stage == Stage.PREVIEW) fragment.showRouteOverview()
                        }
                    }
                }
            }
        })
    }

    override fun onDestroy() {
        navigator?.let {
            it.stopGuidance()
            it.clearDestinations()
            it.cleanup()
        }
        navigator = null
        map = null
        super.onDestroy()
    }
}
