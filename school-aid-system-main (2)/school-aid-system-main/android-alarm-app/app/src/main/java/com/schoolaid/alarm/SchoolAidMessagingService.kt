package com.schoolaid.alarm

import android.util.Log
import com.google.firebase.messaging.FirebaseMessagingService
import com.google.firebase.messaging.RemoteMessage

class SchoolAidMessagingService : FirebaseMessagingService() {
    override fun onMessageReceived(message: RemoteMessage) {
        Log.i("SchoolAidMessagingService", "onMessageReceived: ${message.data}")
        when (message.data["type"]) {
            "school_aid_alarm" -> {
                AlarmNotifier.notifyAlarm(this, message.data)
                AlarmNotifier.openAlarmScreen(this, message.data)
                AlarmService.start(this, message.data)
            }
            "school_aid_alarm_update" -> {
                AlarmNotifier.updateOpenAlarmScreen(this, message.data)
            }
        }
    }

    override fun onNewToken(token: String) {
        Log.i("SchoolAidMessagingService", "onNewToken: $token")
        getSharedPreferences("schoolaid", MODE_PRIVATE)
            .edit()
            .putString("fcm_token", token)
            .apply()

        val prefs = getSharedPreferences("schoolaid", MODE_PRIVATE)
        val apiToken = prefs.getString("api_token", null) ?: return

        Thread {
            runCatching {
                ApiClient(this).registerDevice(apiToken, token)
            }
        }.start()
    }
}
