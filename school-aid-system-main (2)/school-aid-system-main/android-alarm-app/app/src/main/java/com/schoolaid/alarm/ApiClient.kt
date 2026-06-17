package com.schoolaid.alarm

import android.content.Context
import android.webkit.CookieManager
import org.json.JSONObject
import java.io.OutputStreamWriter
import java.net.HttpURLConnection
import java.net.URL

class ApiClient(private val context: Context) {
    private val baseUrl: String
        get() {
            val prefsUrl = context.getSharedPreferences("schoolaid", Context.MODE_PRIVATE)
                .getString("server_base_url", null)
                ?.trim()
                ?.trimEnd('/')

            return if (!prefsUrl.isNullOrBlank()) {
                normalizeServerUrl(prefsUrl)
            } else {
                normalizeServerUrl(context.getString(R.string.server_base_url))
            }
        }

    private fun normalizeServerUrl(url: String): String {
        val trimmed = url.trim().trimEnd('/')
        if (trimmed.isBlank()) return trimmed
        return if (trimmed.startsWith("http://", ignoreCase = true) ||
            trimmed.startsWith("https://", ignoreCase = true)
        ) {
            trimmed
        } else {
            "http://$trimmed"
        }
    }

    fun login(username: String, password: String, deviceToken: String): JSONObject {
        return postJson(
            path = "/php/api/mobile_login.php",
            body = JSONObject()
                .put("username", username)
                .put("password", password)
                .put("device_token", deviceToken)
                .put("device_name", android.os.Build.MODEL ?: "Android"),
            bearerToken = null
        )
    }

    fun registerDevice(apiToken: String, deviceToken: String): JSONObject {
        return postJson(
            path = "/php/api/register_device.php",
            body = JSONObject()
                .put("device_token", deviceToken)
                .put("device_name", android.os.Build.MODEL ?: "Android"),
            bearerToken = apiToken
        )
    }

    fun registerDeviceWithSession(deviceToken: String, cookieHeader: String): JSONObject {
        return postJson(
            path = "/php/api/register_device_session.php",
            body = JSONObject()
                .put("device_token", deviceToken)
                .put("device_name", android.os.Build.MODEL ?: "Android WebView"),
            bearerToken = null,
            cookieHeader = cookieHeader
        )
    }


    fun declineAlarm(alarmId: String): org.json.JSONObject {
        return postJson(
            path = "/php/api/decline_alarm.php",
            body = org.json.JSONObject().put("alarm_id", alarmId),
            bearerToken = context.getSharedPreferences("schoolaid", Context.MODE_PRIVATE)
                .getString("api_token", null),
            cookieHeader = sessionCookieHeader()
        )
    }

    fun acknowledgeAlarm(alarmId: String): org.json.JSONObject {
        return postJson(
            path = "/php/api/ack_alarm.php",
            body = org.json.JSONObject().put("alarm_id", alarmId),
            bearerToken = context.getSharedPreferences("schoolaid", Context.MODE_PRIVATE)
                .getString("api_token", null),
            cookieHeader = sessionCookieHeader()
        )
    }

    private fun sessionCookieHeader(): String? {
        val manager = CookieManager.getInstance()
        val root = baseUrl.trimEnd('/')
        return listOf(root, "$root/", "$root/dashboard/", "$root/alarm/")
            .mapNotNull { manager.getCookie(it) }
            .firstOrNull { it.contains("PHPSESSID") }
    }

    private fun postJson(path: String, body: JSONObject, bearerToken: String?, cookieHeader: String? = null): JSONObject {
        val connection = (URL(baseUrl + path).openConnection() as HttpURLConnection).apply {
            requestMethod = "POST"
            connectTimeout = 12000
            readTimeout = 12000
            doOutput = true
            setRequestProperty("Content-Type", "application/json; charset=utf-8")
            if (!bearerToken.isNullOrBlank()) {
                setRequestProperty("Authorization", "Bearer $bearerToken")
            }
            if (!cookieHeader.isNullOrBlank()) {
                setRequestProperty("Cookie", cookieHeader)
            }
        }

        OutputStreamWriter(connection.outputStream, Charsets.UTF_8).use { writer ->
            writer.write(body.toString())
        }

        val stream = if (connection.responseCode in 200..299) connection.inputStream else connection.errorStream
        val response = stream?.bufferedReader(Charsets.UTF_8)?.use { it.readText() }.orEmpty()

        if (connection.responseCode !in 200..299) {
            throw IllegalStateException(response.ifBlank { "HTTP ${connection.responseCode}" })
        }

        return runCatching { JSONObject(response) }.getOrElse {
            val preview = response
                .replace(Regex("\\s+"), " ")
                .take(180)
                .ifBlank { "Leere Antwort" }
            throw IllegalStateException("Ungueltige Serverantwort: $preview")
        }
    }
}
