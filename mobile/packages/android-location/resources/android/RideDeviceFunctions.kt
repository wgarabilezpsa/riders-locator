package com.riders.location

import android.content.Context
import android.os.SystemClock
import android.security.keystore.KeyGenParameterSpec
import android.security.keystore.KeyProperties
import android.util.AtomicFile
import androidx.fragment.app.FragmentActivity
import com.nativephp.mobile.bridge.BridgeFunction
import java.io.File
import java.io.FileNotFoundException
import java.security.KeyStore
import javax.crypto.Cipher
import javax.crypto.KeyGenerator
import javax.crypto.SecretKey
import javax.crypto.spec.GCMParameterSpec

object RideDeviceFunctions {
    class ReadRide(private val activity: FragmentActivity) : BridgeFunction {
        override fun execute(parameters: Map<String, Any>): Map<String, Any> = synchronized(storageLock) {
            val file = storage(activity)
            try {
                val encrypted = file.readFully()
                val cipher = Cipher.getInstance(TRANSFORMATION)
                require(encrypted.size > IV_BYTES)
                val key = checkNotNull(currentKey())
                cipher.init(Cipher.DECRYPT_MODE, key, GCMParameterSpec(128, encrypted, 0, IV_BYTES))
                val value = cipher.doFinal(encrypted, IV_BYTES, encrypted.size - IV_BYTES)
                mapOf("value" to value.toString(Charsets.UTF_8))
            } catch (_: FileNotFoundException) {
                mapOf("status" to if (file.baseFile.exists()) "error" else "empty")
            } catch (_: Exception) {
                mapOf("status" to "error")
            }
        }
    }

    class WriteRide(private val activity: FragmentActivity) : BridgeFunction {
        override fun execute(parameters: Map<String, Any>): Map<String, Any> {
            val value = (parameters["value"] as? String)?.toByteArray(Charsets.UTF_8)
            if (value == null || value.size > 4096) return mapOf("success" to false)

            return synchronized(storageLock) {
                val success = runCatching {
                    val cipher = Cipher.getInstance(TRANSFORMATION)
                    cipher.init(Cipher.ENCRYPT_MODE, currentKey() ?: generateKey())
                    require(cipher.iv.size == IV_BYTES)
                    val encrypted = cipher.iv + cipher.doFinal(value)

                    val file = storage(activity)
                    val output = file.startWrite()
                    try {
                        output.write(encrypted)
                        file.finishWrite(output)
                    } catch (exception: Exception) {
                        file.failWrite(output)
                        throw exception
                    }
                    check(file.readFully().contentEquals(encrypted))
                }.isSuccess
                mapOf("success" to success)
            }
        }
    }

    class ElapsedTime(@Suppress("UNUSED_PARAMETER") activity: FragmentActivity) : BridgeFunction {
        override fun execute(parameters: Map<String, Any>): Map<String, Any> =
            mapOf("milliseconds" to SystemClock.elapsedRealtime())
    }

    private const val PROVIDER = "AndroidKeyStore"
    private const val KEY_ALIAS = "riders.private-ride.v1"
    private const val TRANSFORMATION = "AES/GCM/NoPadding"
    private const val IV_BYTES = 12
    private val storageLock = Any()

    private fun storage(context: Context) = AtomicFile(File(context.noBackupFilesDir, "private-ride.v1"))

    private fun currentKey(): SecretKey? =
        KeyStore.getInstance(PROVIDER).apply { load(null) }.getKey(KEY_ALIAS, null) as? SecretKey

    private fun generateKey(): SecretKey = KeyGenerator.getInstance(KeyProperties.KEY_ALGORITHM_AES, PROVIDER).run {
        init(
            KeyGenParameterSpec.Builder(KEY_ALIAS, KeyProperties.PURPOSE_ENCRYPT or KeyProperties.PURPOSE_DECRYPT)
                .setBlockModes(KeyProperties.BLOCK_MODE_GCM)
                .setEncryptionPaddings(KeyProperties.ENCRYPTION_PADDING_NONE)
                .setKeySize(256)
                .build()
        )
        generateKey()
    }
}
