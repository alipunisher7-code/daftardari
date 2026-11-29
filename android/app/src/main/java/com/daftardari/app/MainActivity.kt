package com.daftardari.app

import android.Manifest
import android.annotation.SuppressLint
import android.content.BroadcastReceiver
import android.content.Context
import android.content.Intent
import android.content.IntentFilter
import android.content.pm.PackageManager
import android.net.Uri
import android.os.Build
import android.os.Bundle
import android.provider.Telephony
import android.webkit.JavascriptInterface
import android.webkit.ValueCallback
import android.webkit.WebChromeClient
import android.webkit.WebSettings
import android.webkit.WebView
import android.webkit.WebViewClient
import androidx.activity.result.contract.ActivityResultContracts
import androidx.appcompat.app.AppCompatActivity
import androidx.core.content.ContextCompat
import org.json.JSONArray
import org.json.JSONObject

class MainActivity : AppCompatActivity() {

    private lateinit var webView: WebView
    private var filePathCallback: ValueCallback<Array<Uri>>? = null

    private val fileChooserLauncher = registerForActivityResult(
        ActivityResultContracts.StartActivityForResult()
    ) { result ->
        val uris = WebChromeClient.FileChooserParams.parseResult(result.resultCode, result.data)
        filePathCallback?.onReceiveValue(uris)
        filePathCallback = null
    }

    private val smsPermissionLauncher = registerForActivityResult(
        ActivityResultContracts.RequestMultiplePermissions()
    ) { grants ->
        val granted = grants[Manifest.permission.READ_SMS] == true &&
                grants[Manifest.permission.RECEIVE_SMS] == true
        runOnUiThread {
            webView.evaluateJavascript(
                "window.onNativeSmsPermissionResult && window.onNativeSmsPermissionResult($granted);",
                null
            )
        }
    }

    private val liveSmsReceiver = object : BroadcastReceiver() {
        override fun onReceive(context: Context, intent: Intent) {
            val smsJson = intent.getStringExtra("sms_json") ?: return
            val escaped = JSONObject.quote(smsJson)
            runOnUiThread {
                webView.evaluateJavascript(
                    "window.onNativeBankSmsReceived && window.onNativeBankSmsReceived($escaped);",
                    null
                )
            }
        }
    }

    @SuppressLint("SetJavaScriptEnabled")
    override fun onCreate(savedInstanceState: Bundle?) {
        super.onCreate(savedInstanceState)

        webView = WebView(this)
        setContentView(webView)

        val settings = webView.settings
        settings.javaScriptEnabled = true
        settings.domStorageEnabled = true
        settings.databaseEnabled = true
        settings.allowFileAccess = true
        @Suppress("DEPRECATION")
        settings.allowFileAccessFromFileURLs = true
        @Suppress("DEPRECATION")
        settings.allowUniversalAccessFromFileURLs = true
        settings.mixedContentMode = WebSettings.MIXED_CONTENT_COMPATIBILITY_MODE
        settings.cacheMode = WebSettings.LOAD_DEFAULT

        webView.addJavascriptInterface(DaftardariBridge(), "DaftardariNative")

        webView.webViewClient = object : WebViewClient() {
            override fun onPageFinished(view: WebView?, url: String?) {
                super.onPageFinished(view, url)
                if (intent?.getBooleanExtra("open_sms_tab", false) == true) {
                    view?.evaluateJavascript("window.onNativeOpenSmsTab && window.onNativeOpenSmsTab();", null)
                }
            }
        }

        webView.webChromeClient = object : WebChromeClient() {
            override fun onShowFileChooser(
                webView: WebView?,
                callback: ValueCallback<Array<Uri>>?,
                fileChooserParams: FileChooserParams?
            ): Boolean {
                filePathCallback?.onReceiveValue(null)
                filePathCallback = callback
                val intent = fileChooserParams?.createIntent() ?: return false
                return try {
                    fileChooserLauncher.launch(intent)
                    true
                } catch (e: Exception) {
                    filePathCallback = null
                    false
                }
            }
        }

        webView.loadUrl("file:///android_asset/www/index.html")

        val filter = IntentFilter(SmsBroadcastReceiver.ACTION_SMS_EVENT)
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.TIRAMISU) {
            registerReceiver(liveSmsReceiver, filter, Context.RECEIVER_NOT_EXPORTED)
        } else {
            @Suppress("UnspecifiedRegisterReceiverFlag")
            registerReceiver(liveSmsReceiver, filter)
        }
    }

    override fun onNewIntent(intent: Intent) {
        super.onNewIntent(intent)
        setIntent(intent)
        if (intent.getBooleanExtra("open_sms_tab", false)) {
            webView.evaluateJavascript("window.onNativeOpenSmsTab && window.onNativeOpenSmsTab();", null)
        }
    }

    override fun onResume() {
        super.onResume()
        webView.evaluateJavascript("window.onNativeAppResume && window.onNativeAppResume();", null)
    }

    override fun onDestroy() {
        try { unregisterReceiver(liveSmsReceiver) } catch (_: Exception) {}
        super.onDestroy()
    }

    @Deprecated("Deprecated in Java")
    override fun onBackPressed() {
        if (webView.canGoBack()) {
            webView.goBack()
        } else {
            @Suppress("DEPRECATION")
            super.onBackPressed()
        }
    }

    inner class DaftardariBridge {
        @JavascriptInterface
        fun isNativeApp(): Boolean = true

        @JavascriptInterface
        fun hasSmsPermission(): Boolean {
            val readOk = ContextCompat.checkSelfPermission(this@MainActivity, Manifest.permission.READ_SMS) == PackageManager.PERMISSION_GRANTED
            val recvOk = ContextCompat.checkSelfPermission(this@MainActivity, Manifest.permission.RECEIVE_SMS) == PackageManager.PERMISSION_GRANTED
            return readOk && recvOk
        }

        @JavascriptInterface
        fun requestSmsPermission() {
            val perms = mutableListOf(
                Manifest.permission.READ_SMS,
                Manifest.permission.RECEIVE_SMS
            )
            if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.TIRAMISU) {
                perms.add(Manifest.permission.POST_NOTIFICATIONS)
            }
            runOnUiThread {
                smsPermissionLauncher.launch(perms.toTypedArray())
            }
        }

        @JavascriptInterface
        fun setAutoSmsMode(mode: String) {
            val valid = if (mode in listOf("off", "queue", "instant")) mode else "queue"
            getSharedPreferences(SmsBroadcastReceiver.PREFS_NAME, Context.MODE_PRIVATE)
                .edit()
                .putString(SmsBroadcastReceiver.KEY_MODE, valid)
                .apply()
        }

        @JavascriptInterface
        fun getAutoSmsMode(): String {
            return getSharedPreferences(SmsBroadcastReceiver.PREFS_NAME, Context.MODE_PRIVATE)
                .getString(SmsBroadcastReceiver.KEY_MODE, "queue") ?: "queue"
        }

        @JavascriptInterface
        fun getPendingSmsQueue(): String {
            return getSharedPreferences(SmsBroadcastReceiver.PREFS_NAME, Context.MODE_PRIVATE)
                .getString(SmsBroadcastReceiver.KEY_QUEUE, "[]") ?: "[]"
        }

        @JavascriptInterface
        fun clearPendingSmsQueue() {
            getSharedPreferences(SmsBroadcastReceiver.PREFS_NAME, Context.MODE_PRIVATE)
                .edit()
                .putString(SmsBroadcastReceiver.KEY_QUEUE, "[]")
                .apply()
        }

        @JavascriptInterface
        fun readRecentBankSms(days: Int): String {
            if (!hasSmsPermission()) return "[]"
            val safeDays = days.coerceIn(1, 30)
            val cutoff = System.currentTimeMillis() - safeDays * 24L * 60L * 60L * 1000L
            val result = JSONArray()

            try {
                val cursor = contentResolver.query(
                    Telephony.Sms.Inbox.CONTENT_URI,
                    arrayOf(Telephony.Sms._ID, Telephony.Sms.ADDRESS, Telephony.Sms.BODY, Telephony.Sms.DATE),
                    "${Telephony.Sms.DATE} >= ?",
                    arrayOf(cutoff.toString()),
                    "${Telephony.Sms.DATE} DESC"
                )
                cursor?.use {
                    val idxId = it.getColumnIndex(Telephony.Sms._ID)
                    val idxAddr = it.getColumnIndex(Telephony.Sms.ADDRESS)
                    val idxBody = it.getColumnIndex(Telephony.Sms.BODY)
                    val idxDate = it.getColumnIndex(Telephony.Sms.DATE)

                    while (it.moveToNext() && result.length() < 100) {
                        val body = if (idxBody >= 0) it.getString(idxBody) ?: "" else ""
                        if (body.isBlank() || !SmsBroadcastReceiver.isLikelyBankSms(body)) continue
                        val ts = if (idxDate >= 0) it.getLong(idxDate) else 0L
                        val sender = if (idxAddr >= 0) it.getString(idxAddr) ?: "" else ""
                        val id = if (idxId >= 0) it.getString(idxId) ?: "${ts}_${body.hashCode()}" else "${ts}_${body.hashCode()}"

                        result.put(JSONObject().apply {
                            put("id", id)
                            put("sender", sender)
                            put("body", body)
                            put("timestamp", ts)
                        })
                    }
                }
            } catch (_: Exception) {
                return "[]"
            }
            return result.toString()
        }
    }
}
