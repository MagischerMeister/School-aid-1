package com.schoolaid.alarm

import android.Manifest
import android.app.NotificationManager
import android.app.Service
import android.content.Context
import android.content.Intent
import android.content.pm.PackageManager
import android.media.AudioAttributes
import android.media.AudioManager
import android.media.MediaPlayer
import android.media.RingtoneManager
import android.media.ToneGenerator
import android.net.Uri
import android.os.Build
import android.os.Handler
import android.os.IBinder
import android.os.Looper
import android.os.VibrationEffect
import android.os.Vibrator
import androidx.core.content.ContextCompat
import android.util.Log

class AlarmService : Service() {
    private var player: MediaPlayer? = null
    private var toneGenerator: ToneGenerator? = null
    private val sirenHandler = Handler(Looper.getMainLooper())
    private var sirenHighTone = true
    private var previousAlarmVolume: Int? = null
    private var previousMusicVolume: Int? = null
    private var previousRingerMode: Int? = null
    private var previousInterruptionFilter: Int? = null
    private var alarmActive = false
    private var currentSeverity: String = "1"

    override fun onBind(intent: Intent?): IBinder? = null

    override fun onStartCommand(intent: Intent?, flags: Int, startId: Int): Int {
        if (intent?.action == ACTION_STOP) {
            stopAlarm()
            stopSelf()
            return START_NOT_STICKY
        }

        val room = intent?.getStringExtra(AlarmNotifier.EXTRA_ROOM).orEmpty()
        val severity = intent?.getStringExtra(AlarmNotifier.EXTRA_SEVERITY).orEmpty()
        val description = intent?.getStringExtra(AlarmNotifier.EXTRA_DESCRIPTION).orEmpty()
        val reportedAt = intent?.getStringExtra(AlarmNotifier.EXTRA_REPORTED_AT).orEmpty()
        val alarmId = intent?.getStringExtra("alarm_id").orEmpty()

        Log.i(TAG, "AlarmService starting alarm: room=$room, severity=$severity")

        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.TIRAMISU &&
            checkSelfPermission(Manifest.permission.POST_NOTIFICATIONS) != PackageManager.PERMISSION_GRANTED
        ) {
            Log.w(TAG, "POST_NOTIFICATIONS not granted")
        }

        AlarmNotifier.ensureChannel(this)
        alarmActive = true
        val notification = AlarmNotifier.buildNotification(this, mapOf(
            AlarmNotifier.EXTRA_ROOM to room,
            AlarmNotifier.EXTRA_SEVERITY to severity,
            AlarmNotifier.EXTRA_DESCRIPTION to description,
            AlarmNotifier.EXTRA_REPORTED_AT to reportedAt,
            "alarm_id" to alarmId
        ))
        startForeground(NOTIFICATION_ID, notification)

        // Launch the popup activity
        val activityIntent = Intent(this, AlarmActivity::class.java).apply {
            putExtra(AlarmNotifier.EXTRA_ROOM, room)
            putExtra(AlarmNotifier.EXTRA_SEVERITY, severity)
            putExtra(AlarmNotifier.EXTRA_DESCRIPTION, description)
            putExtra(AlarmNotifier.EXTRA_REPORTED_AT, reportedAt)
            addFlags(Intent.FLAG_ACTIVITY_NEW_TASK or Intent.FLAG_ACTIVITY_CLEAR_TOP or Intent.FLAG_ACTIVITY_SINGLE_TOP)
            putExtra("alarm_id", alarmId)
        }
        startActivity(activityIntent)

        currentSeverity = if (severity.isNotEmpty()) severity else "1"
        forceAudibleAlarmState()
        raisePlaybackVolumes()
        startAlarmSound(currentSeverity)

        return START_STICKY
    }

    override fun onDestroy() {
        stopAlarm()
        super.onDestroy()
    }

    private fun startAlarmSound(severity: String) {
        val soundRes = when (severity) {
            "1" -> R.raw.type_1
            "2" -> R.raw.type_2
            "3" -> R.raw.type_3
            else -> R.raw.type_1
        }

        val alarmSound = Uri.parse("android.resource://$packageName/$soundRes")
        val fallbackSound: Uri = RingtoneManager.getDefaultUri(RingtoneManager.TYPE_RINGTONE)
            ?: RingtoneManager.getDefaultUri(RingtoneManager.TYPE_NOTIFICATION)

        if (!startPlayer(alarmSound)) {
            if (!startPlayer(fallbackSound)) {
                playFallbackSirenStep()
            }
        }

        val vibrator = getSystemService(Context.VIBRATOR_SERVICE) as Vibrator
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.O) {
            vibrator.vibrate(VibrationEffect.createWaveform(
                longArrayOf(0, 650, 180, 650, 180, 1200), 0
            ))
        } else {
            @Suppress("DEPRECATION")
            vibrator.vibrate(longArrayOf(0, 650, 180, 650, 180, 1200), 0)
        }
    }

    private fun startPlayer(sound: Uri): Boolean {
        return runCatching {
            player?.release()
            player = MediaPlayer().apply {
                setDataSource(this@AlarmService, sound)
                setAudioAttributes(
                    AudioAttributes.Builder()
                        .setUsage(AudioAttributes.USAGE_ALARM)
                        .setContentType(AudioAttributes.CONTENT_TYPE_SONIFICATION)
                        .build()
                )
                isLooping = true
                prepare()
                setVolume(1f, 1f)
                start()
            }
        }.isSuccess
    }

    private fun playFallbackSirenStep() {
        if (!alarmActive) return

        if (toneGenerator == null) {
            toneGenerator = ToneGenerator(AudioManager.STREAM_ALARM, 100)
        }

        val tone = if (sirenHighTone) {
            ToneGenerator.TONE_CDMA_EMERGENCY_RINGBACK
        } else {
            ToneGenerator.TONE_CDMA_ALERT_CALL_GUARD
        }

        toneGenerator?.startTone(tone, 900)
        sirenHighTone = !sirenHighTone
        sirenHandler.postDelayed({ playFallbackSirenStep() }, 900L)
    }

    private fun raisePlaybackVolumes() {
        val audioManager = getSystemService(Context.AUDIO_SERVICE) as AudioManager
        runCatching {
            previousAlarmVolume = audioManager.getStreamVolume(AudioManager.STREAM_ALARM)
            previousMusicVolume = audioManager.getStreamVolume(AudioManager.STREAM_MUSIC)

            audioManager.setStreamVolume(
                AudioManager.STREAM_ALARM,
                audioManager.getStreamMaxVolume(AudioManager.STREAM_ALARM),
                0
            )
            audioManager.setStreamVolume(
                AudioManager.STREAM_MUSIC,
                audioManager.getStreamMaxVolume(AudioManager.STREAM_MUSIC),
                0
            )
        }
    }

    private fun forceAudibleAlarmState() {
        val audioManager = getSystemService(Context.AUDIO_SERVICE) as AudioManager
        runCatching {
            previousRingerMode = audioManager.ringerMode
            audioManager.ringerMode = AudioManager.RINGER_MODE_NORMAL
        }

        val notificationManager = getSystemService(Context.NOTIFICATION_SERVICE) as NotificationManager
        if (notificationManager.isNotificationPolicyAccessGranted) {
            runCatching {
                previousInterruptionFilter = notificationManager.currentInterruptionFilter
                notificationManager.setInterruptionFilter(NotificationManager.INTERRUPTION_FILTER_ALL)
            }
        }
    }

    private fun restorePlaybackVolumes() {
        val audioManager = getSystemService(Context.AUDIO_SERVICE) as AudioManager
        runCatching {
            previousAlarmVolume?.let { audioManager.setStreamVolume(AudioManager.STREAM_ALARM, it, 0) }
            previousMusicVolume?.let { audioManager.setStreamVolume(AudioManager.STREAM_MUSIC, it, 0) }
            previousRingerMode?.let { audioManager.ringerMode = it }
        }
        previousAlarmVolume = null
        previousMusicVolume = null
        previousRingerMode = null

        val notificationManager = getSystemService(Context.NOTIFICATION_SERVICE) as NotificationManager
        if (notificationManager.isNotificationPolicyAccessGranted) {
            runCatching {
                previousInterruptionFilter?.let { notificationManager.setInterruptionFilter(it) }
            }
        }
        previousInterruptionFilter = null
    }

    private fun stopAlarm() {
        alarmActive = false
        sirenHandler.removeCallbacksAndMessages(null)
        toneGenerator?.stopTone()
        toneGenerator?.release()
        toneGenerator = null
        player?.stop()
        player?.release()
        player = null
        restorePlaybackVolumes()
        (getSystemService(Context.VIBRATOR_SERVICE) as Vibrator).cancel()
        try {
            stopForeground(true)
        } catch (_: Exception) {
        }
        (getSystemService(Context.NOTIFICATION_SERVICE) as NotificationManager).cancel(NOTIFICATION_ID)
    }

    companion object {
        private const val TAG = "AlarmService"
        const val ACTION_STOP = "com.schoolaid.alarm.STOP_ALARM"
        const val NOTIFICATION_ID = 1001

        fun start(context: Context, data: Map<String, String>) {
            val intent = Intent(context, AlarmService::class.java).apply {
                putExtra(AlarmNotifier.EXTRA_ROOM, data[AlarmNotifier.EXTRA_ROOM].orEmpty())
                putExtra(AlarmNotifier.EXTRA_SEVERITY, data[AlarmNotifier.EXTRA_SEVERITY].orEmpty())
                putExtra(AlarmNotifier.EXTRA_DESCRIPTION, data[AlarmNotifier.EXTRA_DESCRIPTION].orEmpty())
                putExtra(AlarmNotifier.EXTRA_REPORTED_AT, data[AlarmNotifier.EXTRA_REPORTED_AT].orEmpty())
                putExtra("alarm_id", data["alarm_id"].orEmpty())
            }
            ContextCompat.startForegroundService(context, intent)
        }

        fun stop(context: Context) {
            val intent = Intent(context, AlarmService::class.java).apply {
                action = ACTION_STOP
            }
            ContextCompat.startForegroundService(context, intent)
        }
    }
}
