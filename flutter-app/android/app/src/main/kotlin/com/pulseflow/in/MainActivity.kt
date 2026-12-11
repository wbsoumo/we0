package com.pulseflow.`in`

import android.content.Intent
import android.media.AudioAttributes
import android.media.MediaPlayer
import android.net.Uri
import android.os.Bundle
import android.provider.Settings
import io.flutter.embedding.android.FlutterActivity
import io.flutter.embedding.engine.FlutterEngine
import io.flutter.plugin.common.MethodChannel

class MainActivity : FlutterActivity() {
    private var activePlayer: MediaPlayer? = null
    private var channel: MethodChannel? = null
    private var pendingDeepLink: String? = null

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
                else -> result.notImplemented()
            }
        }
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

    override fun onDestroy() {
        activePlayer?.release()
        activePlayer = null
        super.onDestroy()
    }
}
