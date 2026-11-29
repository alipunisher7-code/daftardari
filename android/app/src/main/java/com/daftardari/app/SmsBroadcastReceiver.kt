package com.daftardari.app

import android.app.NotificationChannel
import android.app.NotificationManager
import android.app.PendingIntent
import android.content.BroadcastReceiver
import android.content.Context
import android.content.Intent
import android.os.Build
import android.provider.Telephony
import androidx.core.app.NotificationCompat
import org.json.JSONArray
import org.json.JSONObject

class SmsBroadcastReceiver : BroadcastReceiver() {

    companion object {
        const val PREFS_NAME = "daftardari_prefs"
        const val KEY_MODE = "auto_sms_mode" // "off" | "queue" | "instant"
        const val KEY_QUEUE = "pending_sms_queue"
        const val ACTION_SMS_EVENT = "com.daftardari.app.SMS_EVENT"
        private const val CHANNEL_ID = "daftardari_bank_sms"

        fun isLikelyBankSms(text: String): Boolean {
            val normalized = text
                .replace('ي', 'ی')
                .replace('ك', 'ک')
            val keywords = listOf(
                "واریز", "برداشت", "خرید", "مانده", "موجودی",
                "انتقال", "کارت", "حساب", "بانک", "ریال", "تومان",
                "بدهکار", "بستانکار", "سود", "پایانه"
            )
            val hasKeyword = keywords.any { normalized.contains(it) }
            val hasDigits = normalized.any { it.isDigit() || it in '۰'..'۹' }
            return hasKeyword && hasDigits
        }
    }

    override fun onReceive(context: Context, intent: Intent) {
        if (intent.action != Telephony.Sms.Intents.SMS_RECEIVED_ACTION) return

        val prefs = context.getSharedPreferences(PREFS_NAME, Context.MODE_PRIVATE)
        val mode = prefs.getString(KEY_MODE, "queue") ?: "queue"
        if (mode == "off") return

        val messages = Telephony.Sms.Intents.getMessagesFromIntent(intent)
        if (messages.isNullOrEmpty()) return

        val fullBody = StringBuilder()
        var sender = ""
        var timestamp = System.currentTimeMillis()
        for (msg in messages) {
            if (sender.isEmpty()) sender = msg.displayOriginatingAddress ?: ""
            fullBody.append(msg.displayMessageBody ?: "")
            if (msg.timestampMillis > 0) timestamp = msg.timestampMillis
        }

        val bodyText = fullBody.toString().trim()
        if (bodyText.isEmpty() || !isLikelyBankSms(bodyText)) return

        val smsObj = JSONObject().apply {
            put("id", "${timestamp}_${bodyText.hashCode()}")
            put("sender", sender)
            put("body", bodyText)
            put("timestamp", timestamp)
        }

        // Save into SharedPreferences queue so even if app is closed, it processes on next open
        val existingRaw = prefs.getString(KEY_QUEUE, "[]") ?: "[]"
        val queue = try { JSONArray(existingRaw) } catch (e: Exception) { JSONArray() }
        queue.put(smsObj)
        // Keep last 100 items max
        val trimmed = JSONArray()
        val start = maxOf(0, queue.length() - 100)
        for (i in start until queue.length()) {
            trimmed.put(queue.get(i))
        }
        prefs.edit().putString(KEY_QUEUE, trimmed.toString()).apply()

        // Notify live MainActivity if foregrounded
        val liveIntent = Intent(ACTION_SMS_EVENT).apply {
            setPackage(context.packageName)
            putExtra("sms_json", smsObj.toString())
        }
        context.sendBroadcast(liveIntent)

        // Show notification
        showNotification(context, mode, sender, bodyText)
    }

    private fun showNotification(context: Context, mode: String, sender: String, body: String) {
        val nm = context.getSystemService(Context.NOTIFICATION_SERVICE) as NotificationManager
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.O) {
            val ch = NotificationChannel(
                CHANNEL_ID,
                "پیامک‌های بانکی دفترداری",
                NotificationManager.IMPORTANCE_DEFAULT
            )
            nm.createNotificationChannel(ch)
        }

        val openIntent = Intent(context, MainActivity::class.java).apply {
            flags = Intent.FLAG_ACTIVITY_NEW_TASK or Intent.FLAG_ACTIVITY_SINGLE_TOP
            putExtra("open_sms_tab", true)
        }
        val pi = PendingIntent.getActivity(
            context,
            (System.currentTimeMillis() % Int.MAX_VALUE).toInt(),
            openIntent,
            PendingIntent.FLAG_UPDATE_CURRENT or PendingIntent.FLAG_IMMUTABLE
        )

        val title = if (mode == "instant") {
            "تراکنش بانکی آماده ثبت خودکار"
        } else {
            "پیامک بانکی جدید ($sender)"
        }
        val preview = if (body.length > 90) body.take(90) + "…" else body

        val notif = NotificationCompat.Builder(context, CHANNEL_ID)
            .setSmallIcon(R.drawable.ic_launcher)
            .setContentTitle(title)
            .setContentText(preview)
            .setStyle(NotificationCompat.BigTextStyle().bigText(body))
            .setAutoCancel(true)
            .setContentIntent(pi)
            .build()

        nm.notify((System.currentTimeMillis() % 100000).toInt(), notif)
    }
}
