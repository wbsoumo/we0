package com.pulseflow.`in`

import android.app.NotificationChannel
import android.app.NotificationManager
import android.app.PendingIntent
import android.app.Service
import android.content.Context
import android.content.Intent
import android.content.pm.ServiceInfo
import android.graphics.Color
import android.graphics.PixelFormat
import android.graphics.Typeface
import android.graphics.drawable.GradientDrawable
import android.media.AudioAttributes
import android.media.MediaPlayer
import android.net.Uri
import android.os.Build
import android.os.Handler
import android.os.IBinder
import android.os.Looper
import android.provider.Settings
import android.text.TextUtils
import android.util.TypedValue
import android.view.Gravity
import android.view.View
import android.view.WindowManager
import android.widget.Button
import android.widget.LinearLayout
import android.widget.TextView
import androidx.core.app.NotificationCompat

class LiveCampaignOverlayService : Service() {
    data class OverlayStyle(
        val badgeText: String,
        val accentHex: String,
        val ctaText: String,
        val cardBgHex: String,
        val borderHex: String,
        val isReward: Boolean,
    )

    companion object {
        const val ACTION_SHOW = "com.pulseflow.in.ACTION_SHOW_LIVE_OVERLAY"
        const val ACTION_DISMISS = "com.pulseflow.in.ACTION_DISMISS_LIVE_OVERLAY"
        const val EXTRA_TITLE = "extra_title"
        const val EXTRA_BODY = "extra_body"
        const val EXTRA_DEEP_LINK = "extra_deep_link"
        const val EXTRA_EVENT_TYPE = "extra_event_type"
        private const val FGS_LIVE_CHANNEL_ID = "pulseflow_live_session_v1"
        private const val FGS_REWARD_CHANNEL_ID = "pulseflow_rewards_v1"
        private const val NOTIF_ID = 94102
        private const val NOTIF_FALLBACK_ID = 94103

        fun styleForEvent(eventType: String): OverlayStyle = when (eventType) {
            "processing_started" -> OverlayStyle(
                badgeText = "LIVE DESK",
                accentHex = "#059669",
                ctaText = "Open Live Chat",
                cardBgHex = "#06281E",
                borderHex = "#10B981",
                isReward = false,
            )
            "commission_credited" -> OverlayStyle(
                badgeText = "MONEY CREDITED",
                accentHex = "#10B981",
                ctaText = "Open Wallet",
                cardBgHex = "#062E22",
                borderHex = "#34D399",
                isReward = true,
            )
            "withdrawal_paid", "withdrawal_approved" -> OverlayStyle(
                badgeText = "PAYOUT SENT",
                accentHex = "#10B981",
                ctaText = "Open Wallet",
                cardBgHex = "#062E22",
                borderHex = "#34D399",
                isReward = true,
            )
            "otp_requested" -> OverlayStyle(
                badgeText = "OTP NEEDED",
                accentHex = "#F59E0B",
                ctaText = "Enter OTP",
                cardBgHex = "#1F1706",
                borderHex = "#FBBF24",
                isReward = false,
            )
            "otp_wrong" -> OverlayStyle(
                badgeText = "RETRY OTP",
                accentHex = "#D97706",
                ctaText = "Retry OTP",
                cardBgHex = "#241506",
                borderHex = "#F59E0B",
                isReward = false,
            )
            "documents_required" -> OverlayStyle(
                badgeText = "FIX DOCS",
                accentHex = "#E11D48",
                ctaText = "Re-Upload Docs",
                cardBgHex = "#240B14",
                borderHex = "#FB7185",
                isReward = false,
            )
            "application_verified" -> OverlayStyle(
                badgeText = "VERIFIED",
                accentHex = "#2563EB",
                ctaText = "Rate Session",
                cardBgHex = "#0B1B34",
                borderHex = "#60A5FA",
                isReward = true,
            )
            "application_approved" -> OverlayStyle(
                badgeText = "APPROVED",
                accentHex = "#10B981",
                ctaText = "View Lead",
                cardBgHex = "#062E22",
                borderHex = "#34D399",
                isReward = true,
            )
            "application_assigned", "application_reverify" -> OverlayStyle(
                badgeText = if (eventType == "application_reverify") "RE-VERIFY" else "MATCHED",
                accentHex = "#0284C7",
                ctaText = "Open Queue",
                cardBgHex = "#091E32",
                borderHex = "#38BDF8",
                isReward = false,
            )
            "campaign_published", "campaign_access_approved" -> OverlayStyle(
                badgeText = if (eventType == "campaign_access_approved") "UNLOCKED" else "LIVE OFFER",
                accentHex = "#6366F1",
                ctaText = "Accept & Start",
                cardBgHex = "#111633",
                borderHex = "#818CF8",
                isReward = false,
            )
            else -> OverlayStyle(
                badgeText = "PULSEFLOW ALERT",
                accentHex = "#2563EB",
                ctaText = "Open Now",
                cardBgHex = "#0F172A",
                borderHex = "#334155",
                isReward = false,
            )
        }
    }

    private var windowManager: WindowManager? = null
    private var overlayView: View? = null
    private var mediaPlayer: MediaPlayer? = null
    private val handler = Handler(Looper.getMainLooper())
    private val autoDismissRunnable = Runnable { stopAndCleanup() }

    override fun onBind(intent: Intent?): IBinder? = null

    override fun onStartCommand(intent: Intent?, flags: Int, startId: Int): Int {
        if (intent?.action == ACTION_DISMISS) {
            stopAndCleanup()
            return START_NOT_STICKY
        }

        val title = intent?.getStringExtra(EXTRA_TITLE) ?: "Campaign Live Now"
        val body = intent?.getStringExtra(EXTRA_BODY) ?: "Tap Accept & Start to open customer form."
        val deepLink = intent?.getStringExtra(EXTRA_DEEP_LINK) ?: ""
        val eventType = intent?.getStringExtra(EXTRA_EVENT_TYPE) ?: ""
        val style = styleForEvent(eventType)

        ensureChannel(style)
        val notif = buildForegroundNotification(title, body, deepLink, style)
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.Q) {
            val type = if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.UPSIDE_DOWN_CAKE) {
                ServiceInfo.FOREGROUND_SERVICE_TYPE_SHORT_SERVICE
            } else {
                0
            }
            startForeground(NOTIF_ID, notif, type)
        } else {
            startForeground(NOTIF_ID, notif)
        }

        if (style.isReward) {
            playRewardChime()
        } else {
            playLoudBell()
        }

        if (Settings.canDrawOverlays(this)) {
            showBottomOverlay(title, body, deepLink, style)
            handler.removeCallbacks(autoDismissRunnable)
            handler.postDelayed(autoDismissRunnable, 45_000L)
        } else {
            // Post a persistent tray alert so stopping short FGS does not erase notification when overlay permission isn't granted
            val mgr = getSystemService(Context.NOTIFICATION_SERVICE) as NotificationManager
            mgr.notify(NOTIF_FALLBACK_ID, notif)
            handler.removeCallbacks(autoDismissRunnable)
            handler.postDelayed(autoDismissRunnable, 3_500L)
        }
        return START_NOT_STICKY
    }

    private fun ensureChannel(style: OverlayStyle) {
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.O) {
            val mgr = getSystemService(Context.NOTIFICATION_SERVICE) as NotificationManager
            val targetChannelId = if (style.isReward) FGS_REWARD_CHANNEL_ID else FGS_LIVE_CHANNEL_ID
            if (mgr.getNotificationChannel(targetChannelId) == null) {
                val bellUri = if (style.isReward) {
                    android.media.RingtoneManager.getDefaultUri(android.media.RingtoneManager.TYPE_NOTIFICATION)
                } else {
                    Uri.parse("android.resource://$packageName/${R.raw.pulse_bell}")
                }
                val ch = NotificationChannel(
                    targetChannelId,
                    if (style.isReward) "PulseFlow Rewards & Payouts" else "PulseFlow Live Sessions & OTP",
                    NotificationManager.IMPORTANCE_HIGH
                ).apply {
                    description = if (style.isReward) {
                        "Celebratory payout and wallet credit notifications."
                    } else {
                        "High-priority alerts when manager starts a session or requests OTP."
                    }
                    enableVibration(true)
                    vibrationPattern = if (style.isReward) longArrayOf(0, 120, 70, 220) else longArrayOf(0, 450, 180, 450, 180, 500)
                    setSound(
                        bellUri,
                        AudioAttributes.Builder()
                            .setUsage(if (style.isReward) AudioAttributes.USAGE_NOTIFICATION_EVENT else AudioAttributes.USAGE_ALARM)
                            .setContentType(AudioAttributes.CONTENT_TYPE_SONIFICATION)
                            .build()
                    )
                }
                mgr.createNotificationChannel(ch)
            }
        }
    }

    private fun buildForegroundNotification(title: String, body: String, deepLink: String, style: OverlayStyle): android.app.Notification {
        val acceptIntent = Intent(this, MainActivity::class.java).apply {
            flags = Intent.FLAG_ACTIVITY_NEW_TASK or Intent.FLAG_ACTIVITY_SINGLE_TOP or Intent.FLAG_ACTIVITY_CLEAR_TOP
            putExtra(EXTRA_DEEP_LINK, deepLink)
        }
        val acceptPi = PendingIntent.getActivity(
            this,
            101,
            acceptIntent,
            PendingIntent.FLAG_UPDATE_CURRENT or PendingIntent.FLAG_IMMUTABLE
        )

        val skipIntent = Intent(this, LiveCampaignOverlayService::class.java).apply {
            action = ACTION_DISMISS
        }
        val skipPi = PendingIntent.getService(
            this,
            102,
            skipIntent,
            PendingIntent.FLAG_UPDATE_CURRENT or PendingIntent.FLAG_IMMUTABLE
        )

        val targetChannelId = if (style.isReward) FGS_REWARD_CHANNEL_ID else FGS_LIVE_CHANNEL_ID
        return NotificationCompat.Builder(this, targetChannelId)
            .setSmallIcon(R.mipmap.ic_launcher)
            .setColor(Color.parseColor(style.accentHex))
            .setContentTitle(title)
            .setContentText(body)
            .setStyle(NotificationCompat.BigTextStyle().bigText(body))
            .setPriority(NotificationCompat.PRIORITY_MAX)
            .setCategory(if (style.isReward) NotificationCompat.CATEGORY_STATUS else NotificationCompat.CATEGORY_CALL)
            .setAutoCancel(true)
            .setContentIntent(acceptPi)
            .setFullScreenIntent(acceptPi, !style.isReward)
            .addAction(0, style.ctaText, acceptPi)
            .addAction(0, "Dismiss", skipPi)
            .build()
    }

    private fun showBottomOverlay(title: String, body: String, deepLink: String, style: OverlayStyle) {
        removeOverlayView()
        val wm = getSystemService(Context.WINDOW_SERVICE) as WindowManager
        windowManager = wm

        val density = resources.displayMetrics.density
        fun dp(v: Int): Int = (v * density).toInt()

        val badgeText = style.badgeText
        val accentHex = style.accentHex
        val ctaText = style.ctaText

        val root = LinearLayout(this).apply {
            orientation = LinearLayout.VERTICAL
            setPadding(dp(16), dp(14), dp(16), dp(14))
            background = GradientDrawable().apply {
                setColor(Color.parseColor(style.cardBgHex))
                cornerRadius = dp(20).toFloat()
                setStroke(dp(2), Color.parseColor(style.borderHex))
            }
            elevation = dp(12).toFloat()
        }

        val headerRow = LinearLayout(this).apply {
            orientation = LinearLayout.HORIZONTAL
            gravity = Gravity.CENTER_VERTICAL
        }

        val liveBadge = TextView(this).apply {
            text = badgeText
            setTextColor(Color.WHITE)
            setTextSize(TypedValue.COMPLEX_UNIT_SP, 11f)
            typeface = Typeface.DEFAULT_BOLD
            setPadding(dp(9), dp(4), dp(9), dp(4))
            background = GradientDrawable().apply {
                setColor(Color.parseColor(accentHex))
                cornerRadius = dp(99).toFloat()
            }
        }

        val titleView = TextView(this).apply {
            text = title
            setTextColor(Color.WHITE)
            setTextSize(TypedValue.COMPLEX_UNIT_SP, 15f)
            typeface = Typeface.DEFAULT_BOLD
            maxLines = 1
            ellipsize = TextUtils.TruncateAt.END
            setPadding(dp(10), 0, 0, 0)
            layoutParams = LinearLayout.LayoutParams(0, LinearLayout.LayoutParams.WRAP_CONTENT, 1f)
        }

        headerRow.addView(liveBadge)
        headerRow.addView(titleView)
        root.addView(headerRow)

        if (body.isNotBlank()) {
            val bodyView = TextView(this).apply {
                text = body
                setTextColor(Color.parseColor("#CBD5E1"))
                setTextSize(TypedValue.COMPLEX_UNIT_SP, 13f)
                maxLines = 3
                ellipsize = TextUtils.TruncateAt.END
                setPadding(0, dp(6), 0, 0)
            }
            root.addView(bodyView)
        }

        val btnRow = LinearLayout(this).apply {
            orientation = LinearLayout.HORIZONTAL
            setPadding(0, dp(12), 0, 0)
        }

        val skipBtn = Button(this).apply {
            text = "Dismiss"
            isAllCaps = false
            setTextColor(Color.parseColor("#E2E8F0"))
            setTextSize(TypedValue.COMPLEX_UNIT_SP, 13.5f)
            background = GradientDrawable().apply {
                setColor(Color.parseColor("#1E293B"))
                cornerRadius = dp(12).toFloat()
                setStroke(dp(1), Color.parseColor("#475569"))
            }
            layoutParams = LinearLayout.LayoutParams(0, dp(44), 1f).apply {
                marginEnd = dp(10)
            }
            setOnClickListener { stopAndCleanup() }
        }

        val acceptBtn = Button(this).apply {
            text = ctaText
            isAllCaps = false
            setTextColor(Color.WHITE)
            typeface = Typeface.DEFAULT_BOLD
            setTextSize(TypedValue.COMPLEX_UNIT_SP, 14f)
            background = GradientDrawable().apply {
                setColor(Color.parseColor(accentHex))
                cornerRadius = dp(12).toFloat()
            }
            layoutParams = LinearLayout.LayoutParams(0, dp(44), 2f)
            setOnClickListener {
                val launch = Intent(this@LiveCampaignOverlayService, MainActivity::class.java).apply {
                    flags = Intent.FLAG_ACTIVITY_NEW_TASK or Intent.FLAG_ACTIVITY_SINGLE_TOP or Intent.FLAG_ACTIVITY_CLEAR_TOP
                    putExtra(EXTRA_DEEP_LINK, deepLink)
                }
                startActivity(launch)
                stopAndCleanup()
            }
        }

        btnRow.addView(skipBtn)
        btnRow.addView(acceptBtn)
        root.addView(btnRow)

        val container = LinearLayout(this).apply {
            setPadding(dp(12), dp(8), dp(12), dp(58))
            addView(
                root,
                LinearLayout.LayoutParams(
                    LinearLayout.LayoutParams.MATCH_PARENT,
                    LinearLayout.LayoutParams.WRAP_CONTENT
                )
            )
        }

        val layoutType = if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.O) {
            WindowManager.LayoutParams.TYPE_APPLICATION_OVERLAY
        } else {
            @Suppress("DEPRECATION")
            WindowManager.LayoutParams.TYPE_PHONE
        }

        val params = WindowManager.LayoutParams(
            WindowManager.LayoutParams.MATCH_PARENT,
            WindowManager.LayoutParams.WRAP_CONTENT,
            layoutType,
            WindowManager.LayoutParams.FLAG_NOT_FOCUSABLE or
                WindowManager.LayoutParams.FLAG_LAYOUT_IN_SCREEN or
                WindowManager.LayoutParams.FLAG_SHOW_WHEN_LOCKED,
            PixelFormat.TRANSLUCENT
        ).apply {
            gravity = Gravity.BOTTOM or Gravity.FILL_HORIZONTAL
        }

        try {
            wm.addView(container, params)
            overlayView = container
        } catch (_: Exception) {
        }
    }

    private fun playRewardChime() {
        try {
            val uri = android.media.RingtoneManager.getDefaultUri(android.media.RingtoneManager.TYPE_NOTIFICATION)
            android.media.RingtoneManager.getRingtone(applicationContext, uri)?.play()
        } catch (_: Exception) {
        }
    }

    private fun playLoudBell() {
        try {
            mediaPlayer?.release()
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
            mediaPlayer = player
        } catch (_: Exception) {
        }
    }

    private fun removeOverlayView() {
        val v = overlayView ?: return
        try {
            windowManager?.removeView(v)
        } catch (_: Exception) {
        }
        overlayView = null
    }

    private fun stopAndCleanup() {
        handler.removeCallbacks(autoDismissRunnable)
        removeOverlayView()
        try {
            mediaPlayer?.stop()
        } catch (_: Exception) {
        }
        mediaPlayer?.release()
        mediaPlayer = null
        stopForeground(STOP_FOREGROUND_REMOVE)
        stopSelf()
    }

    override fun onDestroy() {
        handler.removeCallbacks(autoDismissRunnable)
        removeOverlayView()
        mediaPlayer?.release()
        mediaPlayer = null
        super.onDestroy()
    }
}
