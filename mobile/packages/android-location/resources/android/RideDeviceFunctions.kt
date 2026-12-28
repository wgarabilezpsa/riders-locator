package com.riders.location

import android.content.ClipData
import android.content.ClipDescription
import android.content.ClipboardManager
import android.content.Context
import android.os.PersistableBundle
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
            val slot = slot(parameters) ?: return@synchronized mapOf("status" to "error")
            val file = slot.storage(activity)
            try {
                val encrypted = file.readFully()
                val cipher = Cipher.getInstance(TRANSFORMATION)
                require(encrypted.size > IV_BYTES)
                val key = checkNotNull(currentKey(slot.alias))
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
            val slot = slot(parameters) ?: return mapOf("success" to false)

            return synchronized(storageLock) {
                val success = runCatching {
                    val cipher = Cipher.getInstance(TRANSFORMATION)
                    cipher.init(Cipher.ENCRYPT_MODE, currentKey(slot.alias) ?: generateKey(slot.alias))
                    require(cipher.iv.size == IV_BYTES)
                    val encrypted = cipher.iv + cipher.doFinal(value)

                    val file = slot.storage(activity)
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

    class CopyInvite(private val activity: FragmentActivity) : BridgeFunction {
        override fun execute(parameters: Map<String, Any>): Map<String, Any> {
            val code = parameters["code"] as? String ?: return mapOf("success" to false)
            if (!inviteCode.matches(code)) return mapOf("success" to false)

            val copied = runCatching {
                val clip = ClipData.newPlainText("Ride code", code)
                clip.description.extras = PersistableBundle().apply {
                    putBoolean(ClipDescription.EXTRA_IS_SENSITIVE, true)
                }
                activity.getSystemService(ClipboardManager::class.java).setPrimaryClip(clip)
            }.isSuccess
            return mapOf("success" to copied)
        }
    }

    private const val PROVIDER = "AndroidKeyStore"
    private const val TRANSFORMATION = "AES/GCM/NoPadding"
    private const val IV_BYTES = 12
    private val storageLock = Any()
    private val inviteCode = Regex("[0-9]{8}")

    private enum class Slot(val alias: String, val filename: String) {
        MEMBER("riders.private-ride.v1", "private-ride.v1"),
        LEADER("riders.private-ride.leader.v1", "private-ride-leader.v1"),
        PILOT("riders.private-ride.pilot.v1", "private-ride-pilot.v1"),
        SHARING("riders.private-ride.sharing.v1", "private-ride-sharing.v1");

        fun storage(context: Context) = AtomicFile(File(context.noBackupFilesDir, filename))
    }

    private fun slot(parameters: Map<String, Any>): Slot? = when (parameters["slot"]) {
        null, "member" -> Slot.MEMBER
        "leader" -> Slot.LEADER
        "pilot" -> Slot.PILOT
        "sharing" -> Slot.SHARING
        else -> null
    }

    private fun currentKey(alias: String): SecretKey? =
        KeyStore.getInstance(PROVIDER).apply { load(null) }.getKey(alias, null) as? SecretKey

    private fun generateKey(alias: String): SecretKey = KeyGenerator.getInstance(KeyProperties.KEY_ALGORITHM_AES, PROVIDER).run {
        init(
            KeyGenParameterSpec.Builder(alias, KeyProperties.PURPOSE_ENCRYPT or KeyProperties.PURPOSE_DECRYPT)
                .setBlockModes(KeyProperties.BLOCK_MODE_GCM)
                .setEncryptionPaddings(KeyProperties.ENCRYPTION_PADDING_NONE)
                .setKeySize(256)
                .build()
        )
        generateKey()
    }
}
