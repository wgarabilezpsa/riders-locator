package com.riders.location

import android.Manifest
import android.content.pm.PackageManager
import android.location.Address
import android.location.Geocoder
import android.location.LocationManager
import android.location.LocationRequest
import android.os.SystemClock
import androidx.fragment.app.FragmentActivity
import com.nativephp.mobile.bridge.BridgeFunction
import org.json.JSONArray
import org.json.JSONObject

object PlaceFunctions {
    private class PinRequest(val id: String) {
        @Volatile var result: Map<String, Any> = mapOf("state" to "pending")
    }

    private var pinRequest: PinRequest? = null

    class PinLocation(private val activity: FragmentActivity) : BridgeFunction {
        override fun execute(parameters: Map<String, Any>): Map<String, Any> {
            val id = parameters["id"] as? String ?: return emptyMap()
            pinRequest?.takeIf { it.id == id }?.let {
                val result = it.result
                if (result["state"] != "pending") pinRequest = null
                return result
            }
            if (activity.checkSelfPermission(Manifest.permission.ACCESS_FINE_LOCATION) != PackageManager.PERMISSION_GRANTED) {
                activity.runOnUiThread {
                    activity.requestPermissions(arrayOf(Manifest.permission.ACCESS_COARSE_LOCATION, Manifest.permission.ACCESS_FINE_LOCATION), 4763)
                }
                return mapOf("state" to "permission_required")
            }
            val manager = activity.getSystemService(LocationManager::class.java)
            val provider = manager.sharingProvider() ?: return emptyMap()
            val request = PinRequest(id)
            pinRequest = request
            val options = LocationRequest.Builder(0L).setDurationMillis(15_000L)
                .setQuality(LocationRequest.QUALITY_HIGH_ACCURACY).build()
            try {
                manager.getCurrentLocation(provider, options, null, activity.mainExecutor) { fix ->
                    val age = fix?.let { SystemClock.elapsedRealtimeNanos() - it.elapsedRealtimeNanos }
                    request.result = if (fix != null && age != null && age in 0L..10_000_000_000L && fix.hasAccuracy()) {
                        mapOf("latitude" to fix.latitude, "longitude" to fix.longitude)
                    } else emptyMap()
                    activity.window.decorView.postDelayed({
                        if (pinRequest === request) pinRequest = null
                    }, 20_000L)
                }
            } catch (_: SecurityException) {
                request.result = emptyMap()
            } catch (_: IllegalArgumentException) {
                request.result = emptyMap()
            }
            return request.result
        }
    }

    private data class SearchRequest(val id: String, @Volatile var result: String? = null)
    private var current: SearchRequest? = null

    class Search(private val activity: FragmentActivity) : BridgeFunction {
        override fun execute(parameters: Map<String, Any>): Map<String, Any> {
            val id = parameters["id"] as? String ?: return emptyMap()
            val query = parameters["query"] as? String ?: return emptyMap()
            if (query.isBlank() || query.length > 160) return emptyMap()
            val search = current?.takeIf { it.id == id } ?: SearchRequest(id).also {
                current = it
                lookup(query, it)
            }
            return search.result?.let { mapOf("results" to it) } ?: mapOf("pending" to true)
        }

        private fun lookup(query: String, request: SearchRequest) {
            if (!Geocoder.isPresent()) {
                request.result = "[]"
                return
            }
            try {
                Geocoder(activity.applicationContext).getFromLocationName(query, 5, object : Geocoder.GeocodeListener {
                    override fun onGeocode(addresses: MutableList<Address>) {
                        val results = JSONArray()
                        for (place in addresses) {
                            if (!place.hasLatitude() || !place.hasLongitude()) continue
                            if (place.latitude !in -90.0..90.0 || place.longitude !in -180.0..180.0) continue
                            val address = place.getAddressLine(0) ?: listOfNotNull(place.locality, place.countryName).joinToString(", ")
                            results.put(JSONObject()
                                .put("label", query.take(120))
                                .put("address", address.take(160))
                                .put("latitude", place.latitude)
                                .put("longitude", place.longitude))
                        }
                        request.result = results.toString()
                    }

                    override fun onError(errorMessage: String?) {
                        request.result = "[]"
                    }
                })
            } catch (_: RuntimeException) {
                request.result = "[]"
            }
        }
    }

    private data class MapPoint(val id: String, val latitude: Double, val longitude: Double)
    @Volatile private var point: MapPoint? = null

    internal fun updateCenter(id: String, latitude: Double, longitude: Double) {
        point = MapPoint(id, latitude, longitude)
    }

    internal fun clearCenter(id: String) {
        if (point?.id == id) point = null
    }

    class Center(@Suppress("UNUSED_PARAMETER") activity: FragmentActivity) : BridgeFunction {
        override fun execute(parameters: Map<String, Any>): Map<String, Any> {
            val selected = point?.takeIf { it.id == parameters["id"] } ?: return emptyMap()
            return mapOf("latitude" to selected.latitude, "longitude" to selected.longitude)
        }
    }
}
