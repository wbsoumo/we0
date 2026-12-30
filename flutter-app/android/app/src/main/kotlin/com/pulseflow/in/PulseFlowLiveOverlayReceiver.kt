package com.pulseflow.`in`

import android.app.ActivityManager
import android.app.NotificationChannel
import android.app.NotificationManager
import android.app.PendingIntent
import android.content.BroadcastReceiver
import android.content.Context
import android.content.Intent
import android.media.AudioAttributes
import android.net.Uri
import android.os.Build
import android.provider.Settings
import androidx.core.app.NotificationCompat
import androidx.core.content.ContextCompat

class PulseFlowLiveOverlayReceiver : BroadcastReceiver() {
    companion object {
        private var lastFingerprint: String = ""
        private var lastHandledAtMs: Long = 0L
        private const val POPUP_CHANNEL_ID = "pulseflow_uber_live_v1"
        private const val FALLBACK_POPUP_NOTIF_ID = 94105
    }

    override fun onReceive(context: Context, intent: Intent) {
        val extras = intent.extras ?: return
        val eventType = (extras.getString("event_type") ?: "").trim()
        val title = (
            extras.getString("title")
                ?: extras.getString("gcm.notification.title")
                ?: ""
        ).trim()
        val body = (
            extras.getString("body")
                ?: extras.getString("gcm.notification.body")
                ?: ""
        ).trim()
        val deepLink = (
            extras.getString("deep_link")
                ?: extras.getString("click_action")
                ?: ""
        ).trim()

        // Ignore empty internal sync messages without user-facing content
        if (title.isEmpty() && body.isEmpty()) {
            return
        }

        // Foreground Dart handler handles live UI banner + local notification cleanly
        if (isAppInForeground(context)) {
            return
        }

        val resolvedTitle = title.ifEmpty { "PulseFlow Alert" }
        val resolvedBody = body.ifEmpty { "Tap to open details in PulseFlow." }
        val resolvedLink = deepLink.ifEmpty { "pulseflow://notifications" }

        val fp = "$eventType|$resolvedTitle|$resolvedBody|$resolvedLink"
        val now = System.currentTimeMillis()
        if (fp == lastFingerprint && (now - lastHandledAtMs) < 3000L) {
            return
        }
        lastFingerprint = fp
        lastHandledAtMs = now

        val svcIntent = Intent(context, LiveCampaignOverlayService::class.java).apply {
            action = LiveCampaignOverlayService.ACTION_SHOW
            putExtra(LiveCampaignOverlayService.EXTRA_TITLE, resolvedTitle)
            putExtra(LiveCampaignOverlayService.EXTRA_BODY, resolvedBody)
            putExtra(LiveCampaignOverlayService.EXTRA_DEEP_LINK, resolvedLink)
            putExtra(LiveCampaignOverlayService.EXTRA_EVENT_TYPE, eventType)
        }

        if (Settings.canDrawOverlays(context)) {
            try {
                ContextCompat.startForegroundService(context, svcIntent)
                return
            } catch (_: Exception) {
                // Fall back to heads-up full-screen intent notification if FGS restricted
            }
        }

        showHeadsUpFallbackNotification(context, eventType, resolvedTitle, resolvedBody, resolvedLink)
    }

    private fun showHeadsUpFallbackNotification(
        context: Context,
        eventType: String,
        title: String,
        body: String,
        deepLink: String
    ) {
        val mgr = context.getSystemService(Context.NOTIFICATION_SERVICE) as? NotificationManager ?: return
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.O && mgr.getNotificationChannel(POPUP_CHANNEL_ID) == null) {
            val bellUri = Uri.parse("android.resource://${context.packageName}/${R.raw.pulse_bell}")
            val ch = NotificationChannel(
                POPUP_CHANNEL_ID,
                "PulseFlow Live Campaign Alerts",
                NotificationManager.IMPORTANCE_HIGH
            ).apply {
                description = "High-priority pop-up alerts even when PulseFlow is closed."
                enableVibration(true)
                vibrationPattern = longArrayOf(0, 450, 180, 450, 180, 500)
                setSound(
                    bellUri,
                    AudioAttributes.Builder()
                        .setUsage(AudioAttributes.USAGE_ALARM)
                        .setContentType(AudioAttributes.CONTENT_TYPE_SONIFICATION)
                        .build()
                )
            }
            mgr.createNotificationChannel(ch)
        }

        val openIntent = Intent(context, MainActivity::class.java).apply {
            flags = Intent.FLAG_ACTIVITY_NEW_TASK or Intent.FLAG_ACTIVITY_SINGLE_TOP or Intent.FLAG_ACTIVITY_CLEAR_TOP
            putExtra(LiveCampaignOverlayService.EXTRA_DEEP_LINK, deepLink)
        }
        val openPi = PendingIntent.getActivity(
            context,
            FALLBACK_POPUP_NOTIF_ID,
            openIntent,
            PendingIntent.FLAG_UPDATE_CURRENT or PendingIntent.FLAG_IMMUTABLE
        )

        val ctaLabel = when (eventType) {
            "otp_requested" -> "Enter OTP"
            "documents_required" -> "Re-Upload Docs"
            "commission_credited" -> "Open Wallet"
            "campaign_published", "campaign_access_approved" -> "Accept & Start"
            else -> "Open"
        }

        val notif = NotificationCompat.Builder(context, POPUP_CHANNEL_ID)
            .setSmallIcon(R.mipmap.ic_launcher)
            .setContentTitle(title)
            .setContentText(body)
            .setStyle(NotificationCompat.BigTextStyle().bigText(body))
            .setPriority(NotificationCompat.PRIORITY_MAX)
            .setCategory(NotificationCompat.CATEGORY_CALL)
            .setDefaults(NotificationCompat.DEFAULT_VIBRATE)
            .setAutoCancel(true)
            .setContentIntent(openPi)
            .setFullScreenIntent(openPi, true)
            .addAction(0, ctaLabel, openPi)
            .build()

        mgr.notify(FALLBACK_POPUP_NOTIF_ID, notif)
    }

    private fun isAppInForeground(context: Context): Boolean {
        val am = context.getSystemService(Context.ACTIVITY_SERVICE) as? ActivityManager ?: return false
        val procs = am.runningAppProcesses ?: return false
        val pkg = context.packageName
        for (p in procs) {
            if (p.processName == pkg && p.importance == ActivityManager.RunningAppProcessInfo.IMPORTANCE_FOREGROUND) {
                return true
            }
        }
        return false
    }
}
