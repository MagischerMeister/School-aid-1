package com.schoolaid.alarm

import android.app.NotificationChannel
import android.app.NotificationManager
import android.app.PendingIntent
import android.content.Context
import android.content.Intent
import android.media.AudioAttributes
import android.net.Uri
import android.os.Build
import android.os.Handler
import android.os.Looper
import android.provider.Settings
import android.util.Log
import androidx.core.app.NotificationCompat
import androidx.core.app.NotificationManagerCompat

object AlarmNotifier {
    const val CHANNEL_ID = "school_aid_critical_alarm_v7"
    const val CHANNEL_ID_BYPASS = "school_aid_critical_alarm_v7_bypass"
    const val EXTRA_ROOM = "room"
    const val EXTRA_SEVERITY = "severity"
    const val EXTRA_DESCRIPTION = "description"
    const val EXTRA_REPORTED_AT = "reported_at"

    fun ensureChannel(context: Context) {
        if (Build.VERSION.SDK_INT < Build.VERSION_CODES.O) return

        val notificationManager = context.getSystemService(NotificationManager::class.java)
        recreateChannelIfRequired(notificationManager, CHANNEL_ID, false)
        createChannel(notificationManager, CHANNEL_ID, false)

        if (notificationManager.isNotificationPolicyAccessGranted) {
            recreateChannelIfRequired(notificationManager, CHANNEL_ID_BYPASS, true)
            createChannel(notificationManager, CHANNEL_ID_BYPASS, true)
        }
    }

    private fun recreateChannelIfRequired(
        notificationManager: NotificationManager,
        channelId: String,
        bypassDnd: Boolean
    ) {
        val existingChannel = notificationManager.getNotificationChannel(channelId) ?: return
        if (existingChannel.importance != NotificationManager.IMPORTANCE_HIGH ||
            existingChannel.canBypassDnd() != bypassDnd
        ) {
            notificationManager.deleteNotificationChannel(channelId)
        }
    }

    fun currentChannelId(context: Context): String {
        if (Build.VERSION.SDK_INT < Build.VERSION_CODES.O) {
            return CHANNEL_ID
        }
        val notificationManager = context.getSystemService(NotificationManager::class.java)
        return if (notificationManager.isNotificationPolicyAccessGranted) CHANNEL_ID_BYPASS else CHANNEL_ID
    }

    fun showAlarm(context: Context, data: Map<String, String>) {
        AlarmService.start(context, data)
    }

    fun buildNotification(context: Context, data: Map<String, String>): android.app.Notification {
        ensureChannel(context)

        val alarmIntent = Intent(context, AlarmActivity::class.java).apply {
            flags = Intent.FLAG_ACTIVITY_NEW_TASK or Intent.FLAG_ACTIVITY_CLEAR_TOP or Intent.FLAG_ACTIVITY_SINGLE_TOP
            putExtra(EXTRA_ROOM, data[EXTRA_ROOM].orEmpty())
            putExtra(EXTRA_SEVERITY, data[EXTRA_SEVERITY].orEmpty())
            putExtra(EXTRA_DESCRIPTION, data[EXTRA_DESCRIPTION].orEmpty())
            putExtra(EXTRA_REPORTED_AT, data[EXTRA_REPORTED_AT].orEmpty())
            putExtra("alarm_id", data["alarm_id"].orEmpty())
        }

        val pendingIntent = PendingIntent.getActivity(
            context,
            1001,
            alarmIntent,
            PendingIntent.FLAG_UPDATE_CURRENT or PendingIntent.FLAG_IMMUTABLE
        )

        val stopIntent = Intent(context, AlarmService::class.java).apply {
            action = AlarmService.ACTION_STOP
        }
        val stopPendingIntent = PendingIntent.getService(
            context,
            1002,
            stopIntent,
            PendingIntent.FLAG_UPDATE_CURRENT or PendingIntent.FLAG_IMMUTABLE
        )

        return NotificationCompat.Builder(context, currentChannelId(context))
            .setSmallIcon(android.R.drawable.stat_sys_warning)
            .setContentTitle("SchoolAid Alarm: Raum ${data[EXTRA_ROOM].orEmpty()}")
            .setContentText("Schweregrad ${data[EXTRA_SEVERITY].orEmpty()}: ${data[EXTRA_DESCRIPTION].orEmpty()}")
            .setPriority(NotificationCompat.PRIORITY_MAX)
            .setCategory(NotificationCompat.CATEGORY_CALL)
            .setSound(Settings.System.DEFAULT_ALARM_ALERT_URI)
            .setVibrate(longArrayOf(0, 500, 250, 500, 250, 900))
            .setVisibility(NotificationCompat.VISIBILITY_PUBLIC)
            .setForegroundServiceBehavior(NotificationCompat.FOREGROUND_SERVICE_IMMEDIATE)
            .setFullScreenIntent(pendingIntent, true)
            .setContentIntent(pendingIntent)
            .setAutoCancel(false)
            .setOngoing(true)
            .addAction(android.R.drawable.ic_menu_close_clear_cancel, "Alarm stoppen", stopPendingIntent)
            .build()
    }

    fun notifyAlarm(context: Context, data: Map<String, String>) {
        runCatching {
            NotificationManagerCompat.from(context).notify(AlarmService.NOTIFICATION_ID, buildNotification(context, data))
        }
    }

    fun openAlarmScreen(context: Context, data: Map<String, String>) {
        val alarmIntent = Intent(context, AlarmActivity::class.java).apply {
            flags = Intent.FLAG_ACTIVITY_NEW_TASK or Intent.FLAG_ACTIVITY_CLEAR_TOP or Intent.FLAG_ACTIVITY_SINGLE_TOP
            putExtra(EXTRA_ROOM, data[EXTRA_ROOM].orEmpty())
            putExtra(EXTRA_SEVERITY, data[EXTRA_SEVERITY].orEmpty())
            putExtra(EXTRA_DESCRIPTION, data[EXTRA_DESCRIPTION].orEmpty())
            putExtra(EXTRA_REPORTED_AT, data[EXTRA_REPORTED_AT].orEmpty())
            putExtra("alarm_id", data["alarm_id"].orEmpty())
        }
        Handler(Looper.getMainLooper()).post {
            runCatching {
                context.startActivity(alarmIntent)
            }.onFailure {
                Log.e(TAG, "Failed to start AlarmActivity", it)
            }
        }
    }

    fun updateOpenAlarmScreen(context: Context, data: Map<String, String>) {
        val alarmIntent = Intent(context, AlarmActivity::class.java).apply {
            flags = Intent.FLAG_ACTIVITY_NEW_TASK or Intent.FLAG_ACTIVITY_CLEAR_TOP or Intent.FLAG_ACTIVITY_SINGLE_TOP
            putExtra(EXTRA_ROOM, data[EXTRA_ROOM].orEmpty())
            putExtra(EXTRA_SEVERITY, data[EXTRA_SEVERITY].orEmpty())
            putExtra(EXTRA_DESCRIPTION, data[EXTRA_DESCRIPTION].orEmpty())
            putExtra(EXTRA_REPORTED_AT, data[EXTRA_REPORTED_AT].orEmpty())
            putExtra("alarm_id", data["alarm_id"].orEmpty())
        }
        Handler(Looper.getMainLooper()).post {
            runCatching {
                context.startActivity(alarmIntent)
            }.onFailure {
                Log.e(TAG, "Failed to update AlarmActivity", it)
            }
        }
    }

    private const val TAG = "AlarmNotifier"

    private fun createChannel(notificationManager: NotificationManager, channelId: String, bypassDnd: Boolean) {
        val sound = Settings.System.DEFAULT_ALARM_ALERT_URI
        val attributes = AudioAttributes.Builder()
            .setUsage(AudioAttributes.USAGE_ALARM)
            .setContentType(AudioAttributes.CONTENT_TYPE_SONIFICATION)
            .build()
        val channel = NotificationChannel(
            channelId,
            "Kritische Alarme",
            NotificationManager.IMPORTANCE_HIGH
        ).apply {
            description = if (bypassDnd) "Alarme aus SchoolAid mit DND-Bypass" else "Alarme aus SchoolAid"
            enableVibration(true)
            vibrationPattern = longArrayOf(0, 500, 250, 500, 250, 900)
            setSound(sound, attributes)
            setBypassDnd(bypassDnd)
            lockscreenVisibility = NotificationCompat.VISIBILITY_PUBLIC
        }
        notificationManager.createNotificationChannel(channel)
    }
}
