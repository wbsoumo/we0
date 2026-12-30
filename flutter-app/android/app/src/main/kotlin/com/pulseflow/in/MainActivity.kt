package com.pulseflow.`in`

import android.app.Activity
import android.content.Intent
import android.graphics.Bitmap
import android.graphics.BitmapFactory
import android.graphics.Matrix
import android.media.AudioAttributes
import android.media.ExifInterface
import android.media.MediaPlayer
import android.net.Uri
import android.os.Bundle
import android.provider.OpenableColumns
import android.provider.Settings
import androidx.core.content.FileProvider
import io.flutter.embedding.android.FlutterActivity
import io.flutter.embedding.engine.FlutterEngine
import io.flutter.plugin.common.MethodChannel
import java.io.File
import java.io.FileOutputStream

class MainActivity : FlutterActivity() {
    companion object {
        private const val REQ_PICK_DOC = 9411
    }

    private var activePlayer: MediaPlayer? = null
    private var channel: MethodChannel? = null
    private var pendingDeepLink: String? = null
    private var pendingDocResult: MethodChannel.Result? = null

    override fun onCreate(savedInstanceState: Bundle?) {
        super.onCreate(savedInstanceState)
        val link = intent?.getStringExtra(LiveCampaignOverlayService.EXTRA_DEEP_LINK)
        if (!link.isNullOrBlank()) {
            pendingDeepLink = link
        }
        stopService(Intent(this, LiveCampaignOverlayService::class.java))
    }

    override fun onNewIntent(intent: Intent) {
        super.onNewIntent(intent)
        setIntent(intent)
        stopService(Intent(this, LiveCampaignOverlayService::class.java))
        val link = intent.getStringExtra(LiveCampaignOverlayService.EXTRA_DEEP_LINK)
        if (!link.isNullOrBlank()) {
            val ch = channel
            if (ch != null) {
                ch.invokeMethod("onNativeDeepLink", link)
            } else {
                pendingDeepLink = link
            }
        }
    }

    override fun configureFlutterEngine(flutterEngine: FlutterEngine) {
        super.configureFlutterEngine(flutterEngine)
        val ch = MethodChannel(flutterEngine.dartExecutor.binaryMessenger, "com.pulseflow.in/alert_sound")
        channel = ch
        ch.setMethodCallHandler { call, result ->
            when (call.method) {
                "playBell" -> {
                    playLoudBell()
                    result.success(true)
                }
                "canDrawOverlays" -> {
                    result.success(Settings.canDrawOverlays(this))
                }
                "requestOverlayPermission" -> {
                    try {
                        val req = Intent(
                            Settings.ACTION_MANAGE_OVERLAY_PERMISSION,
                            Uri.parse("package:$packageName")
                        )
                        startActivity(req)
                        result.success(true)
                    } catch (_: Exception) {
                        result.success(false)
                    }
                }
                "testOverlay" -> {
                    val title = call.argument<String>("title") ?: "Campaign LIVE Now"
                    val body = call.argument<String>("body") ?: "Tap Accept & Start to fill customer form."
                    val deepLink = call.argument<String>("deep_link") ?: "pulseflow://campaign/1/form"
                    val svc = Intent(this, LiveCampaignOverlayService::class.java).apply {
                        action = LiveCampaignOverlayService.ACTION_SHOW
                        putExtra(LiveCampaignOverlayService.EXTRA_TITLE, title)
                        putExtra(LiveCampaignOverlayService.EXTRA_BODY, body)
                        putExtra(LiveCampaignOverlayService.EXTRA_DEEP_LINK, deepLink)
                    }
                    startService(svc)
                    result.success(true)
                }
                "consumeInitialDeepLink" -> {
                    val link = pendingDeepLink
                    pendingDeepLink = null
                    result.success(link)
                }
                "pickDocument" -> {
                    if (pendingDocResult != null) {
                        result.error("BUSY", "Picker already active", null)
                    } else {
                        pendingDocResult = result
                        val intent = Intent(Intent.ACTION_OPEN_DOCUMENT).apply {
                            addCategory(Intent.CATEGORY_OPENABLE)
                            type = "*/*"
                            putExtra(
                                Intent.EXTRA_MIME_TYPES,
                                arrayOf("application/pdf", "image/jpeg", "image/png", "image/webp", "image/*")
                            )
                        }
                        try {
                            @Suppress("DEPRECATION")
                            startActivityForResult(intent, REQ_PICK_DOC)
                        } catch (e: Exception) {
                            pendingDocResult = null
                            result.error("PICK_UNAVAILABLE", e.message ?: "No document picker available", null)
                        }
                    }
                }
                "openFile" -> {
                    val filePath = call.argument<String>("path") ?: ""
                    val mime = call.argument<String>("mime") ?: "application/pdf"
                    val f = File(filePath)
                    if (!f.exists()) {
                        result.error("NOT_FOUND", "File missing on device", null)
                    } else {
                        try {
                            val uri = FileProvider.getUriForFile(this, "$packageName.fileprovider", f)
                            val viewIntent = Intent(Intent.ACTION_VIEW).apply {
                                setDataAndType(uri, mime)
                                addFlags(Intent.FLAG_GRANT_READ_URI_PERMISSION or Intent.FLAG_ACTIVITY_NEW_TASK)
                            }
                            startActivity(Intent.createChooser(viewIntent, "Open Document"))
                            result.success(true)
                        } catch (e: Exception) {
                            result.error("OPEN_FAILED", e.message ?: "No viewer app available", null)
                        }
                    }
                }
                "compressImage" -> {
                    val srcPath = call.argument<String>("path") ?: ""
                    val maxDim = (call.argument<Number>("maxDim")?.toInt() ?: 1440).coerceIn(600, 2400)
                    val quality = (call.argument<Number>("quality")?.toInt() ?: 78).coerceIn(40, 95)
                    Thread {
                        val outPath = compressImageFile(srcPath, maxDim, quality)
                        runOnUiThread { result.success(outPath) }
                    }.start()
                }
                else -> result.notImplemented()
            }
        }
    }

    @Suppress("DEPRECATION")
    override fun onActivityResult(requestCode: Int, resultCode: Int, data: Intent?) {
        if (requestCode == REQ_PICK_DOC) {
            val res = pendingDocResult
            pendingDocResult = null
            if (resultCode != Activity.RESULT_OK || data?.data == null) {
                res?.success(null)
                return
            }
            val uri = data.data!!
            try {
                val resolvedMime = (contentResolver.getType(uri) ?: "").lowercase()
                val defaultExt = when {
                    resolvedMime.contains("pdf") -> "pdf"
                    resolvedMime.contains("png") -> "png"
                    resolvedMime.contains("webp") -> "webp"
                    resolvedMime.startsWith("image/") -> "jpg"
                    else -> "pdf"
                }
                var displayName = "document_${System.currentTimeMillis()}.$defaultExt"
                contentResolver.query(uri, arrayOf(OpenableColumns.DISPLAY_NAME), null, null, null)?.use { c ->
                    if (c.moveToFirst()) {
                        val idx = c.getColumnIndex(OpenableColumns.DISPLAY_NAME)
                        if (idx >= 0) {
                            val found = c.getString(idx)
                            if (!found.isNullOrBlank()) displayName = found
                        }
                    }
                }
                if (!displayName.contains('.')) {
                    displayName = "$displayName.$defaultExt"
                }
                val safeName = displayName.replace(Regex("[^A-Za-z0-9._-]"), "_")
                val outFile = File(cacheDir, "${System.currentTimeMillis()}_$safeName")
                val inputStream = contentResolver.openInputStream(uri)
                if (inputStream == null) {
                    res?.error("READ_FAILED", "Could not open selected file.", null)
                    return
                }
                inputStream.use { input ->
                    FileOutputStream(outFile).use { output -> input.copyTo(output) }
                }
                if (!outFile.exists() || outFile.length() <= 0L) {
                    outFile.delete()
                    res?.error("EMPTY_FILE", "Selected file is empty (0 bytes).", null)
                    return
                }
                res?.success(
                    mapOf(
                        "path" to outFile.absolutePath,
                        "name" to displayName,
                        "mime" to resolvedMime,
                        "size" to outFile.length()
                    )
                )
            } catch (e: Exception) {
                res?.error("PICK_FAILED", e.message ?: "Unable to read document", null)
            }
            return
        }
        super.onActivityResult(requestCode, resultCode, data)
    }

    private fun playLoudBell() {
        try {
            activePlayer?.release()
            val uri = Uri.parse("android.resource://$packageName/${R.raw.pulse_bell}")
            val player = MediaPlayer().apply {
                setAudioAttributes(
                    AudioAttributes.Builder()
                        .setUsage(AudioAttributes.USAGE_ALARM)
                        .setContentType(AudioAttributes.CONTENT_TYPE_SONIFICATION)
                        .build()
                )
                setDataSource(applicationContext, uri)
                setVolume(1.0f, 1.0f)
                setOnCompletionListener { mp -> mp.release() }
                prepare()
                start()
            }
            activePlayer = player
        } catch (_: Exception) {
        }
    }

    private fun compressImageFile(srcPath: String, maxDim: Int, quality: Int): String? {
        if (srcPath.isBlank()) return null
        val srcFile = File(srcPath)
        if (!srcFile.exists() || srcFile.length() <= 0L) return null
        var decoded: Bitmap? = null
        var rotated: Bitmap? = null
        var scaled: Bitmap? = null
        return try {
            val bounds = BitmapFactory.Options().apply { inJustDecodeBounds = true }
            BitmapFactory.decodeFile(srcPath, bounds)
            val srcW = bounds.outWidth
            val srcH = bounds.outHeight
            if (srcW <= 0 || srcH <= 0) return null

            var inSample = 1
            while ((srcW / inSample) > maxDim * 2 || (srcH / inSample) > maxDim * 2) {
                inSample *= 2
            }
            val opts = BitmapFactory.Options().apply {
                inSampleSize = inSample
                inPreferredConfig = Bitmap.Config.ARGB_8888
            }
            decoded = BitmapFactory.decodeFile(srcPath, opts) ?: return null

            val exifDeg = try {
                when (ExifInterface(srcPath).getAttributeInt(ExifInterface.TAG_ORIENTATION, ExifInterface.ORIENTATION_NORMAL)) {
                    ExifInterface.ORIENTATION_ROTATE_90 -> 90f
                    ExifInterface.ORIENTATION_ROTATE_180 -> 180f
                    ExifInterface.ORIENTATION_ROTATE_270 -> 270f
                    else -> 0f
                }
            } catch (_: Exception) {
                0f
            }

            val oriented = if (exifDeg != 0f) {
                val m = Matrix().apply { postRotate(exifDeg) }
                Bitmap.createBitmap(decoded, 0, 0, decoded.width, decoded.height, m, true).also {
                    rotated = it
                }
            } else {
                decoded
            }

            val maxSide = maxOf(oriented.width, oriented.height)
            val finalBmp = if (maxSide > maxDim) {
                val ratio = maxDim.toFloat() / maxSide.toFloat()
                val nw = (oriented.width * ratio).toInt().coerceAtLeast(1)
                val nh = (oriented.height * ratio).toInt().coerceAtLeast(1)
                Bitmap.createScaledBitmap(oriented, nw, nh, true).also { scaled = it }
            } else {
                oriented
            }

            val outFile = File(cacheDir, "pf_cmp_${System.currentTimeMillis()}_${(1000..9999).random()}.jpg")
            FileOutputStream(outFile).use { fos ->
                finalBmp.compress(Bitmap.CompressFormat.JPEG, quality, fos)
                fos.flush()
            }
            if (outFile.exists() && outFile.length() > 0L) outFile.absolutePath else null
        } catch (_: Exception) {
            null
        } finally {
            if (scaled != null && scaled !== rotated && scaled !== decoded) scaled?.recycle()
            if (rotated != null && rotated !== decoded) rotated?.recycle()
            decoded?.recycle()
        }
    }

    override fun onDestroy() {
        activePlayer?.release()
        activePlayer = null
        super.onDestroy()
    }
}
