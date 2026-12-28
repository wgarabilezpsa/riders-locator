package com.riders.location

import android.content.Context
import android.content.pm.ApplicationInfo
import java.io.IOException
import java.net.URI
import java.security.GeneralSecurityException
import java.security.KeyStore
import java.security.cert.CertificateFactory
import java.util.concurrent.atomic.AtomicReference
import javax.net.ssl.HttpsURLConnection
import javax.net.ssl.SSLContext
import javax.net.ssl.TrustManagerFactory

/** Sends a single request. Only Android debug builds can use the loopback test certificate. */
internal class LocationTransport(private val context: Context) {
    private val current = AtomicReference<HttpsURLConnection?>()
    private val loopbackTrust by lazy {
        val certificates = CertificateFactory.getInstance("X.509")
        val store = KeyStore.getInstance(KeyStore.getDefaultType()).apply {
            load(null)
            context.assets.open("riders-local-https.pem").use { setCertificateEntry("riders-local", certificates.generateCertificate(it)) }
        }
        val managers = TrustManagerFactory.getInstance(TrustManagerFactory.getDefaultAlgorithm()).apply { init(store) }
        val trust = managers.trustManagers.filterIsInstance<javax.net.ssl.X509TrustManager>().single()
        SSLContext.getInstance("TLS").apply { init(null, arrayOf(trust), null) }.socketFactory to trust
    }

    fun configureLoopback(builder: okhttp3.OkHttpClient.Builder) {
        if (context.applicationInfo.flags and ApplicationInfo.FLAG_DEBUGGABLE != 0) {
            val (factory, trust) = loopbackTrust
            builder.sslSocketFactory(factory, trust)
        }
    }

    fun send(uri: URI, token: String, method: String, body: String? = null, pilotKey: String? = null): Int? {
        return try {
            val connection = uri.toURL().openConnection() as HttpsURLConnection
            current.set(connection)
            if (uri.host == "127.0.0.1" && context.applicationInfo.flags and ApplicationInfo.FLAG_DEBUGGABLE != 0) {
                connection.sslSocketFactory = loopbackTrust.first
            }
            connection.requestMethod = method
            connection.instanceFollowRedirects = false
            connection.connectTimeout = 5_000
            connection.readTimeout = 8_000
            connection.setRequestProperty("Authorization", "Bearer $token")
            if (pilotKey != null) connection.setRequestProperty("X-Riders-Pilot-Key", pilotKey)
            connection.setRequestProperty("Accept", "application/json")
            if (body != null) {
                connection.doOutput = true
                connection.setRequestProperty("Content-Type", "application/json")
                connection.outputStream.use { it.write(body.toByteArray(Charsets.UTF_8)) }
            }
            connection.responseCode
        } catch (_: IOException) {
            null
        } catch (_: GeneralSecurityException) {
            null
        } finally {
            cancel()
        }
    }

    fun cancel() {
        current.getAndSet(null)?.disconnect()
    }
}
