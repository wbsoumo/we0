package com.pulseflow.`in`

import android.app.ActivityManager
import android.content.BroadcastReceiver
import android.content.Context
import android.content.Intent
import androidx.core.content.ContextCompat

class PulseFlowLiveOverlayReceiver : BroadcastReceiver() {
    override fun onReceive(context: Context, intent: Intent) {
        val extras = intent.extras ?: return
        val eventType = extras.getString("event_type") ?: return
        if (eventType != "campaign_published" && eventType != "campaign_access_approved") {
            return
        }

        // Foreground UI already displays the in-app Uber bottom banner cleanly
        if (isAppInForeground(context)) {
            return
        }

        val title = extras.getString("title") ?: "Campaign Live Now"
        val body = extras.getString("body") ?: "Tap Accept & Start to fill lead details."
        val deepLink = extras.getString("deep_link") ?: "pulseflow://campaign"

        val svcIntent = Intent(context, LiveCampaignOverlayService::class.java).apply {
            action = LiveCampaignOverlayService.ACTION_SHOW
            putExtra(LiveCampaignOverlayService.EXTRA_TITLE, title)
            putExtra(LiveCampaignOverlayService.EXTRA_BODY, body)
            putExtra(LiveCampaignOverlayService.EXTRA_DEEP_LINK, deepLink)
        }
        try {
            ContextCompat.startForegroundService(context, svcIntent)
        } catch (_: Exception) {
        }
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
