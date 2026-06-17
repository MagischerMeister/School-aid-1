package com.schoolaid.alarm

import android.Manifest
import android.app.Activity
import android.app.AlertDialog
import android.content.Intent
import android.content.pm.PackageManager
import android.os.Build
import android.os.Bundle
import android.provider.Settings
import android.view.ViewGroup
import android.webkit.CookieManager
import android.webkit.JsResult
import android.webkit.WebResourceRequest
import android.webkit.WebChromeClient
import android.webkit.WebSettings
import android.webkit.WebView
import android.webkit.WebViewClient
import android.widget.LinearLayout
import android.app.NotificationManager
import androidx.core.app.NotificationManagerCompat
import com.google.firebase.messaging.FirebaseMessaging

class MainActivity : Activity() {
    private lateinit var webView: WebView

    override fun onCreate(savedInstanceState: Bundle?) {
        super.onCreate(savedInstanceState)
        AlarmNotifier.ensureChannel(this)

        val root = LinearLayout(this).apply {
            orientation = LinearLayout.VERTICAL
            setBackgroundColor(0xfff4f8f6.toInt())
        }

        webView = WebView(this).apply {
            settings.apply {
                javaScriptEnabled = true
                domStorageEnabled = true

                // FIX 1: Korrekte Viewport-Behandlung für Mobile
                // useWideViewPort = true würde den viewport meta tag der Seite überschreiben
                // und den Viewport auf 980px setzen → Mobile-CSS greift nie
                loadWithOverviewMode = false
                useWideViewPort = false

                // FIX 2: Zoom deaktivieren (verhindert falsches Layout)
                setSupportZoom(false)
                builtInZoomControls = false
                displayZoomControls = false

                // FIX 3: Mobile User-Agent setzen
                userAgentString = "Mozilla/5.0 (Linux; Android 13; Pixel 7) " +
                    "AppleWebKit/537.36 (KHTML, like Gecko) " +
                    "Chrome/124.0.0.0 Mobile Safari/537.36"

                // FIX 4: Mixed Content erlauben (http+https)
                if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.LOLLIPOP) {
                    mixedContentMode = WebSettings.MIXED_CONTENT_COMPATIBILITY_MODE
                }

                // FIX 5: Cache-Modus
                cacheMode = android.webkit.WebSettings.LOAD_DEFAULT

                // Weitere sinnvolle Einstellungen
                allowContentAccess = true
                allowFileAccess = false
                databaseEnabled = true
                mediaPlaybackRequiresUserGesture = false
            }

            CookieManager.getInstance().setAcceptCookie(true)
            if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.LOLLIPOP) {
                CookieManager.getInstance().setAcceptThirdPartyCookies(this, true)
            }

            webChromeClient = object : WebChromeClient() {
                override fun onJsAlert(
                    view: WebView?,
                    url: String?,
                    message: String?,
                    result: JsResult?
                ): Boolean {
                    AlertDialog.Builder(this@MainActivity)
                        .setMessage(message.orEmpty())
                        .setPositiveButton(android.R.string.ok) { _, _ -> result?.confirm() }
                        .setOnCancelListener { result?.cancel() }
                        .show()
                    return true
                }

                override fun onJsConfirm(
                    view: WebView?,
                    url: String?,
                    message: String?,
                    result: JsResult?
                ): Boolean {
                    AlertDialog.Builder(this@MainActivity)
                        .setMessage(message.orEmpty())
                        .setPositiveButton(android.R.string.ok) { _, _ -> result?.confirm() }
                        .setNegativeButton(android.R.string.cancel) { _, _ -> result?.cancel() }
                        .setOnCancelListener { result?.cancel() }
                        .show()
                    return true
                }
            }

            webViewClient = object : WebViewClient() {
                override fun shouldOverrideUrlLoading(
                    view: WebView,
                    request: WebResourceRequest
                ): Boolean {
                    return false
                }

                override fun onPageFinished(view: WebView, url: String) {
                    super.onPageFinished(view, url)

                    registerDeviceForCurrentSession(url)
                }

                override fun onReceivedError(
                    view: WebView,
                    errorCode: Int,
                    description: String?,
                    failingUrl: String?
                ) {
                    super.onReceivedError(view, errorCode, description, failingUrl)
                    android.util.Log.e("WebView", "Fehler $errorCode: $description bei $failingUrl")
                }
            }
        }

        root.addView(
            webView,
            LinearLayout.LayoutParams(
                ViewGroup.LayoutParams.MATCH_PARENT,
                0
            ).apply { weight = 1f }
        )
        setContentView(root)
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.M) {
            root.setOnApplyWindowInsetsListener { view, insets ->
                val topInset = insets.systemWindowInsetTop
                view.setPadding(0, topInset, 0, 0)
                insets
            }
            root.requestApplyInsets()
        }

        ensureNotificationPermission()
        ensureFullScreenIntentPermission()

        openConfiguredServer()
    }

    private fun openConfiguredServer() {
        val prefs = getSharedPreferences("schoolaid", MODE_PRIVATE)
        val url = ensureProjectRootUrl(
            prefs
                .getString("server_base_url", getString(R.string.server_base_url))
                .orEmpty()
        )

        prefs.edit().putString("server_base_url", url).apply()
        webView.loadUrl(url)
    }

    private fun ensureProjectRootUrl(url: String): String {
        val normalized = normalizeServerUrl(url)
        val uri = android.net.Uri.parse(normalized)
        val path = uri.path ?: ""

        if (path.contains("/school-aid-system")) {
            return normalized.trimEnd('/')
        }

        if (uri.host?.contains("school-aid-system.jmf-gym.org", ignoreCase = true) == true) {
            return normalized.trimEnd('/') + "/school-aid-system"
        }

        return normalized.trimEnd('/')
    }

    private fun registerDeviceForCurrentSession(currentUrl: String) {
        val baseUrl = ensureProjectRootUrl(
            getSharedPreferences("schoolaid", MODE_PRIVATE)
                .getString("server_base_url", getString(R.string.server_base_url))
                .orEmpty()
        )

        val cookieHeader = listOf(
            baseUrl,
            currentUrl,
            baseUrl.trimEnd('/'),
            currentUrl.substringBefore("?"),
            currentUrl.substringBeforeLast('/', "")
        )
            .mapNotNull { CookieManager.getInstance().getCookie(it) }
            .firstOrNull { it.contains("PHPSESSID") }
            ?: return

        FirebaseMessaging.getInstance().token.addOnSuccessListener { fcmToken ->
            Thread {
                runCatching {
                    ApiClient(this).registerDeviceWithSession(fcmToken, cookieHeader)
                }.onFailure { e ->
                    android.util.Log.e("FCM", "Registrierung fehlgeschlagen: ${e.message}")
                }
            }.start()
        }
    }

    override fun onBackPressed() {
        if (::webView.isInitialized && webView.canGoBack()) {
            webView.goBack()
        } else {
            super.onBackPressed()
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

    override fun onResume() {
        super.onResume()
        if (::webView.isInitialized) {
            webView.onResume()
            CookieManager.getInstance().flush()
        }
    }

    override fun onRequestPermissionsResult(
        requestCode: Int,
        permissions: Array<out String>,
        grantResults: IntArray
    ) {
        super.onRequestPermissionsResult(requestCode, permissions, grantResults)
        if (requestCode != REQUEST_CODE_NOTIFICATION_PERMISSION) return
        if (grantResults.isEmpty() || grantResults[0] != PackageManager.PERMISSION_GRANTED) {
            showNotificationSettingsWarning()
        }
    }

    private fun ensureNotificationPermission() {
        if (Build.VERSION.SDK_INT < Build.VERSION_CODES.TIRAMISU) return
        if (checkSelfPermission(Manifest.permission.POST_NOTIFICATIONS) != PackageManager.PERMISSION_GRANTED) {
            requestPermissions(
                arrayOf(Manifest.permission.POST_NOTIFICATIONS),
                REQUEST_CODE_NOTIFICATION_PERMISSION
            )
            return
        }

        if (!NotificationManagerCompat.from(this).areNotificationsEnabled()) {
            showNotificationSettingsWarning()
        }
    }

    private fun showNotificationSettingsWarning() {
        AlertDialog.Builder(this)
            .setTitle("Benachrichtigungen aktivieren")
            .setMessage(
                "Damit SchoolAid-Alarmmeldungen angezeigt werden, müssen Benachrichtigungen für diese App aktiviert sein. " +
                    "Bitte öffne die App-Einstellungen und erlaube Benachrichtigungen."
            )
            .setPositiveButton("Einstellungen öffnen") { _, _ -> openNotificationSettings() }
            .setNegativeButton("Später") { dialog, _ -> dialog.dismiss() }
            .show()
    }

    private fun ensureFullScreenIntentPermission() {
        if (Build.VERSION.SDK_INT < 34) return
        val notificationManager = getSystemService(NotificationManager::class.java)
        if (notificationManager.canUseFullScreenIntent()) return

        AlertDialog.Builder(this)
            .setTitle("Vollbild-Alarm erlauben")
            .setMessage(
                "Damit die Unfallmeldung sofort im Vollbild aufpoppt, muss Android Vollbild-Alarme für diese App erlauben."
            )
            .setPositiveButton("Einstellungen öffnen") { _, _ -> openFullScreenIntentSettings() }
            .setNegativeButton("Später") { dialog, _ -> dialog.dismiss() }
            .show()
    }

    private fun openNotificationSettings() {
        val intent = Intent(Settings.ACTION_APP_NOTIFICATION_SETTINGS).apply {
            putExtra(Settings.EXTRA_APP_PACKAGE, packageName)
        }
        startActivity(intent)
    }

    private fun openFullScreenIntentSettings() {
        if (Build.VERSION.SDK_INT < 34) return
        val intent = Intent(Settings.ACTION_MANAGE_APP_USE_FULL_SCREEN_INTENT).apply {
            data = android.net.Uri.parse("package:$packageName")
        }
        startActivity(intent)
    }

    private companion object {
        private const val REQUEST_CODE_NOTIFICATION_PERMISSION = 10
    }

    override fun onPause() {
        super.onPause()
        if (::webView.isInitialized) {
            webView.onPause()
            CookieManager.getInstance().flush()
        }
    }

    override fun onDestroy() {
        if (::webView.isInitialized) {
            webView.stopLoading()
            webView.destroy()
        }
        super.onDestroy()
    }
}
