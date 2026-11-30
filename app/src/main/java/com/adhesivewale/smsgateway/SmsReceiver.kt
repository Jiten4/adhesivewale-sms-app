package com.adhesivewale.smsgateway

import android.content.BroadcastReceiver
import android.content.Context
import android.content.Intent
import android.provider.Telephony
import org.json.JSONObject
import kotlin.concurrent.thread

/** Forwards SMS received on this phone to the website (e.g. customer replies). */
class SmsReceiver : BroadcastReceiver() {

    override fun onReceive(context: Context, intent: Intent) {
        if (intent.action != Telephony.Sms.Intents.SMS_RECEIVED_ACTION) return
        if (!Prefs.forward(context) || Prefs.url(context).isBlank()) return

        val messages = Telephony.Sms.Intents.getMessagesFromIntent(intent) ?: return
        val byFrom = LinkedHashMap<String, StringBuilder>()
        for (m in messages) {
            if (m == null) continue
            byFrom.getOrPut(m.originatingAddress ?: "unknown") { StringBuilder() }
                .append(m.messageBody ?: "")
        }
        if (byFrom.isEmpty()) return

        val app = context.applicationContext
        val pending = goAsync()
        thread {
            try {
                for ((from, text) in byFrom) {
                    try {
                        Api.call(
                            app, "POST", "/incoming",
                            body = JSONObject().put("from", from).put("text", text.toString())
                        )
                    } catch (e: Exception) {
                        // Ignore; nothing to retry against.
                    }
                }
            } finally {
                pending.finish()
            }
        }
    }
}
