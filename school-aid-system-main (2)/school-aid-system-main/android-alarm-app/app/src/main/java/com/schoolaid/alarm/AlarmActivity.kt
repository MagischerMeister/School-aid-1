package com.schoolaid.alarm

import android.app.Activity
import android.app.KeyguardManager
import android.app.NotificationManager
import android.content.Context
import android.content.Intent
import android.graphics.Color
import android.graphics.Typeface
import android.os.Build
import android.os.Bundle
import android.os.Handler
import android.os.Looper
import android.util.Log
import android.view.Gravity
import android.view.WindowManager
import android.widget.Button
import android.widget.LinearLayout
import android.widget.ScrollView
import android.widget.TextView

class AlarmActivity : Activity() {

    private val tag = "AlarmActivity"
    private val uiHandler = Handler(Looper.getMainLooper())
    private lateinit var severityBadge: TextView
    private lateinit var detailText: TextView
    private lateinit var statusText: TextView
    private lateinit var countdownText: TextView
    private lateinit var acknowledgeButton: Button
    private lateinit var declineButton: Button
    private var activeAlarmId: String = ""
    private var currentAlarmHandled = false
    private var autoForwardRunnable: Runnable? = null
    private var countdownRunnable: Runnable? = null
    private var countdownRemainingSeconds = 45

    override fun onCreate(savedInstanceState: Bundle?) {
        super.onCreate(savedInstanceState)

        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.O_MR1) {
            setShowWhenLocked(true)
            setTurnScreenOn(true)
            (getSystemService(Context.KEYGUARD_SERVICE) as KeyguardManager)
                .requestDismissKeyguard(this, null)
        }
        window.addFlags(
            WindowManager.LayoutParams.FLAG_KEEP_SCREEN_ON or
                WindowManager.LayoutParams.FLAG_SHOW_WHEN_LOCKED or
                WindowManager.LayoutParams.FLAG_TURN_SCREEN_ON or
                WindowManager.LayoutParams.FLAG_DISMISS_KEYGUARD
        )

        val dp = resources.displayMetrics.density
        fun dpPx(n: Int) = (n * dp).toInt()

        val scroll = ScrollView(this).apply {
            setBackgroundColor(Color.rgb(255, 235, 233))
        }

        val layout = LinearLayout(this).apply {
            orientation = LinearLayout.VERTICAL
            gravity = Gravity.CENTER_HORIZONTAL
            setPadding(dpPx(24), statusBarInset() + dpPx(24), dpPx(24), dpPx(36))
        }

        val title = TextView(this).apply {
            text = "Unfallmeldung"
            textSize = 30f
            typeface = Typeface.DEFAULT_BOLD
            setTextColor(Color.rgb(180, 35, 24))
            gravity = Gravity.CENTER
        }

        severityBadge = TextView(this).apply {
            textSize = 18f
            typeface = Typeface.DEFAULT_BOLD
            setTextColor(Color.WHITE)
            setBackgroundColor(Color.rgb(180, 35, 24))
            gravity = Gravity.CENTER
            val lp = LinearLayout.LayoutParams(LinearLayout.LayoutParams.WRAP_CONTENT, dpPx(44))
            lp.setMargins(0, dpPx(14), 0, 0)
            layoutParams = lp
            setPadding(dpPx(20), 0, dpPx(20), 0)
        }

        detailText = TextView(this).apply {
            textSize = 21f
            setTextColor(Color.rgb(23, 32, 51))
            gravity = Gravity.CENTER
            val lp = LinearLayout.LayoutParams(
                LinearLayout.LayoutParams.MATCH_PARENT,
                LinearLayout.LayoutParams.WRAP_CONTENT
            )
            lp.setMargins(0, dpPx(20), 0, dpPx(20))
            layoutParams = lp
        }

        statusText = TextView(this).apply {
            text = ""
            textSize = 14f
            setTextColor(Color.rgb(100, 100, 100))
            gravity = Gravity.CENTER
            val lp = LinearLayout.LayoutParams(
                LinearLayout.LayoutParams.MATCH_PARENT,
                LinearLayout.LayoutParams.WRAP_CONTENT
            )
            lp.setMargins(0, dpPx(8), 0, 0)
            layoutParams = lp
        }

        val buttonRow = LinearLayout(this).apply {
            orientation = LinearLayout.HORIZONTAL
            gravity = Gravity.CENTER
            val lp = LinearLayout.LayoutParams(
                LinearLayout.LayoutParams.MATCH_PARENT,
                LinearLayout.LayoutParams.WRAP_CONTENT
            )
            lp.setMargins(0, dpPx(8), 0, 0)
            layoutParams = lp
        }

        acknowledgeButton = Button(this).apply {
            text = "Gesehen"
            setTextColor(Color.WHITE)
            setBackgroundColor(Color.rgb(22, 120, 80))
            val lp = LinearLayout.LayoutParams(0, dpPx(56), 1f)
            lp.setMargins(0, 0, dpPx(8), 0)
            layoutParams = lp
            setOnClickListener {
                currentAlarmHandled = true
                cancelAutoForward()
                cancelCountdown()
                disableActionButtons()
                acknowledgeAlarm(activeAlarmId)
            }
        }

        declineButton = Button(this).apply {
            text = "Ablehnen"
            setTextColor(Color.WHITE)
            setBackgroundColor(Color.rgb(180, 35, 24))
            val lp = LinearLayout.LayoutParams(0, dpPx(56), 1f)
            layoutParams = lp
            setOnClickListener {
                currentAlarmHandled = true
                cancelAutoForward()
                cancelCountdown()
                forwardToBackup(activeAlarmId, "Wird an Backup weitergeleitet...")
            }
        }

        buttonRow.addView(acknowledgeButton)
        buttonRow.addView(declineButton)

        layout.addView(title)
        layout.addView(severityBadge)
        layout.addView(detailText)
        layout.addView(buttonRow)
        layout.addView(statusText)

        countdownText = TextView(this).apply {
            text = countdownRemainingSeconds.toString()
            textSize = 72f
            typeface = Typeface.DEFAULT_BOLD
            setTextColor(Color.rgb(180, 35, 24))
            gravity = Gravity.CENTER
            val lp = LinearLayout.LayoutParams(
                LinearLayout.LayoutParams.MATCH_PARENT,
                LinearLayout.LayoutParams.WRAP_CONTENT
            )
            lp.setMargins(0, dpPx(24), 0, 0)
            layoutParams = lp
        }
        layout.addView(countdownText)

        scroll.addView(layout)
        setContentView(scroll)
        applyAlarmIntent(intent)
    }

    override fun onNewIntent(intent: Intent) {
        super.onNewIntent(intent)
        setIntent(intent)
        if (::severityBadge.isInitialized && ::detailText.isInitialized) {
            applyAlarmIntent(intent)
        }
    }

    override fun onDestroy() {
        cancelAutoForward()
        super.onDestroy()
    }

    private fun applyAlarmIntent(intent: Intent) {
        activeAlarmId = intent.getStringExtra("alarm_id").orEmpty()
        currentAlarmHandled = false
        enableActionButtons()
        statusText.text = "Bitte innerhalb von 45 Sekunden reagieren."

        val room = intent.getStringExtra(AlarmNotifier.EXTRA_ROOM).orEmpty()
        val severity = intent.getStringExtra(AlarmNotifier.EXTRA_SEVERITY).orEmpty()
        val description = intent.getStringExtra(AlarmNotifier.EXTRA_DESCRIPTION).orEmpty()
        val reportedAt = intent.getStringExtra(AlarmNotifier.EXTRA_REPORTED_AT).orEmpty()

        severityBadge.text = when (severity) {
            "1" -> {
                severityBadge.setBackgroundColor(Color.rgb(34, 153, 84))
                "Stufe 1 - Leicht"
            }
            "2" -> {
                severityBadge.setBackgroundColor(Color.rgb(241, 196, 15))
                "Stufe 2 - Mittel"
            }
            "3" -> {
                severityBadge.setBackgroundColor(Color.rgb(192, 57, 43))
                "Stufe 3 - Schwer"
            }
            else -> {
                severityBadge.setBackgroundColor(Color.rgb(180, 35, 24))
                "Stufe $severity"
            }
        }

        val lines = mutableListOf<String>()
        if (room.isNotBlank()) lines.add("Ort: $room")
        if (description.isNotBlank()) lines.add("Verletzung: $description")
        if (reportedAt.isNotBlank()) lines.add("Gemeldet: $reportedAt")
        detailText.text = if (lines.isEmpty()) {
            "Weitere Angaben werden nachgetragen."
        } else {
            lines.joinToString("\n\n")
        }

        scheduleAutoForward()
        scheduleCountdown()
    }

    private fun scheduleCountdown() {
        cancelCountdown()
        countdownRemainingSeconds = 45
        countdownText.text = countdownRemainingSeconds.toString()

        countdownRunnable = object : Runnable {
            override fun run() {
                if (currentAlarmHandled) return
                countdownRemainingSeconds = maxOf(0, countdownRemainingSeconds - 1)
                countdownText.text = countdownRemainingSeconds.toString()

                if (countdownRemainingSeconds > 0) {
                    uiHandler.postDelayed(this, 1000L)
                }
            }
        }
        uiHandler.postDelayed(countdownRunnable!!, 1000L)
    }

    private fun cancelCountdown() {
        countdownRunnable?.let(uiHandler::removeCallbacks)
        countdownRunnable = null
    }

    private fun scheduleAutoForward() {
        cancelAutoForward()
        if (activeAlarmId.isBlank()) return

        autoForwardRunnable = Runnable {
            if (currentAlarmHandled) return@Runnable
            currentAlarmHandled = true
            forwardToBackup(activeAlarmId, "Keine Reaktion. Leite automatisch weiter...")
        }
        uiHandler.postDelayed(autoForwardRunnable!!, AUTO_FORWARD_DELAY_MS)
    }

    private fun cancelAutoForward() {
        autoForwardRunnable?.let(uiHandler::removeCallbacks)
        autoForwardRunnable = null
    }

    private fun acknowledgeAlarm(alarmId: String) {
        if (alarmId.isBlank()) {
            statusText.text = "Fehler: Alarm-ID fehlt."
            currentAlarmHandled = false
            enableActionButtons()
            scheduleAutoForward()
            return
        }
        statusText.text = "Bestaetige..."
        Thread {
            val result = runCatching { ApiClient(this).acknowledgeAlarm(alarmId) }
            uiHandler.post {
                result.onSuccess { json ->
                    if (json.optBoolean("success", false)) {
                        statusText.text = "Bestaetigt."
                        stopAlarmAndFinish()
                    } else {
                        currentAlarmHandled = false
                        enableActionButtons()
                        scheduleAutoForward()
                        statusText.text = "Fehler: ${json.optString("message", json.optString("error", "unbekannt"))}"
                    }
                }.onFailure { e ->
                    Log.e(tag, "acknowledgeAlarm failed", e)
                    currentAlarmHandled = false
                    enableActionButtons()
                    scheduleAutoForward()
                    statusText.text = "Netzwerkfehler: ${e.message}"
                }
            }
        }.start()
    }

    private fun forwardToBackup(alarmId: String, pendingText: String) {
        disableActionButtons()
        statusText.text = pendingText
        Thread {
            val result = runCatching { ApiClient(this).declineAlarm(alarmId) }
            uiHandler.post {
                result.onSuccess { json ->
                    if (json.optBoolean("success", false)) {
                        statusText.text = "Weitergeleitet an Backup."
                        uiHandler.postDelayed({ stopAlarmAndFinish() }, 1200)
                    } else {
                        currentAlarmHandled = false
                        enableActionButtons()
                        scheduleAutoForward()
                        statusText.text = "Fehler: ${json.optString("message", json.optString("error", "unbekannt"))}"
                    }
                }.onFailure { e ->
                    Log.e(tag, "declineAlarm failed", e)
                    currentAlarmHandled = false
                    enableActionButtons()
                    scheduleAutoForward()
                    statusText.text = "Netzwerkfehler: ${e.message}"
                }
            }
        }.start()
    }

    private fun disableActionButtons() {
        acknowledgeButton.isEnabled = false
        declineButton.isEnabled = false
    }

    private fun enableActionButtons() {
        acknowledgeButton.isEnabled = true
        declineButton.isEnabled = true
    }

    private fun stopAlarmAndFinish() {
        cancelAutoForward()
        AlarmService.stop(this)
        (getSystemService(Context.NOTIFICATION_SERVICE) as NotificationManager)
            .cancel(AlarmService.NOTIFICATION_ID)
        finish()
    }

    private fun statusBarInset(): Int {
        val resourceId = resources.getIdentifier("status_bar_height", "dimen", "android")
        val resourceInset = if (resourceId > 0) resources.getDimensionPixelSize(resourceId) else 0
        return if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.M) {
            val windowInset = window.decorView.rootWindowInsets?.stableInsetTop ?: 0
            maxOf(windowInset, resourceInset)
        } else {
            resourceInset
        }
    }

    private companion object {
        private const val AUTO_FORWARD_DELAY_MS = 45_000L
    }
}
