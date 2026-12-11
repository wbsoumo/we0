package com.pulseflow.`in`

import android.media.AudioAttributes
import android.media.MediaPlayer
import android.net.Uri
import io.flutter.embedding.android.FlutterActivity
import io.flutter.embedding.engine.FlutterEngine
import io.flutter.plugin.common.MethodChannel

class MainActivity : FlutterActivity() {
    private var activePlayer: MediaPlayer? = null

    override fun configureFlutterEngine(flutterEngine: FlutterEngine) {
        super.configureFlutterEngine(flutterEngine)
        MethodChannel(flutterEngine.dartExecutor.binaryMessenger, "com.pulseflow.in/alert_sound")
            .setMethodCallHandler { call, result ->
                if (call.method == "playBell") {
                    playLoudBell()
                    result.success(true)
                } else {
                    result.notImplemented()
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
