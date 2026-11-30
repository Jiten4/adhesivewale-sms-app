package com.adhesivewale.smsgateway

import android.app.Activity
import android.content.BroadcastReceiver
import android.content.Context
import android.content.Intent
import android.telephony.SmsManager

/** Receives "sent" and "delivered" callbacks from Android and reports them to the website. */
class SmsResultReceiver : BroadcastReceiver() {

    companion object {
        const val ACTION_SENT = "com.adhesivewale.smsgateway.SMS_SENT"
        const val ACTION_DELIVERED = "com.adhesivewale.smsgateway.SMS_DELIVERED"
    }

    override fun onReceive(context: Context, intent: Intent) {
        val id = intent.getLongExtra("id", -1L)
        if (id < 0) return
        val last = intent.getBooleanExtra("last", true)

        val status: String
        var error: String? = null
        when (intent.action) {
            ACTION_SENT -> {
                if (resultCode == Activity.RESULT_OK) {
                    if (!last) return // wait for the final part of a long SMS
                    status = "sent"
                } else {
                    status = "failed"
                    error = describe(resultCode)
                }
            }
            ACTION_DELIVERED -> {
                if (!last) return
                status = "delivered"
            }
            else -> return
        }
        Api.reportAsync(context.applicationContext, id, status, error, goAsync())
    }

    private fun describe(code: Int): String = when (code) {
        SmsManager.RESULT_ERROR_GENERIC_FAILURE -> "Generic failure (check balance / SMS pack)"
        SmsManager.RESULT_ERROR_NO_SERVICE -> "No mobile network"
        SmsManager.RESULT_ERROR_NULL_PDU -> "Invalid message"
        SmsManager.RESULT_ERROR_RADIO_OFF -> "Airplane mode / radio off"
        else -> "Send error code $code"
    }
}
