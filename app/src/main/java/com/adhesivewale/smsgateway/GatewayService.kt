package com.adhesivewale.smsgateway

import android.app.Notification
import android.app.NotificationChannel
import android.app.NotificationManager
import android.app.PendingIntent
import android.app.Service
import android.content.Context
import android.content.Intent
import android.content.pm.ServiceInfo
import android.os.Build
import android.os.IBinder
import android.os.PowerManager
import android.telephony.SmsManager
import java.text.SimpleDateFormat
import java.util.Date
import java.util.Locale
import java.util.concurrent.atomic.AtomicInteger
import kotlin.concurrent.thread

/**
 * Foreground service: every N seconds asks the website for queued SMS,
 * sends them from this phone's SIM, and reports the result back.
 */
class GatewayService : Service() {

    companion object {
        const val CHANNEL = "aw_sms_gateway"
        const val NOTIF_ID = 1
        private val requestCode = AtomicInteger(1)

        fun start(c: Context) {
            c.startForegroundService(Intent(c, GatewayService::class.java))
        }

        fun stop(c: Context) {
            c.stopService(Intent(c, GatewayService::class.java))
        }
    }

    @Volatile
    private var running = false
    private var worker: Thread? = null
    private var wakeLock: PowerManager.WakeLock? = null

    override fun onBind(intent: Intent?): IBinder? = null

    override fun onStartCommand(intent: Intent?, flags: Int, startId: Int): Int {
        createChannel()
        val n = buildNotification("Starting…")
        if (Build.VERSION.SDK_INT >= 34) {
            startForeground(NOTIF_ID, n, ServiceInfo.FOREGROUND_SERVICE_TYPE_SPECIAL_USE)
        } else {
            startForeground(NOTIF_ID, n)
        }

        if (!running) {
            running = true
            val pm = getSystemService(Context.POWER_SERVICE) as PowerManager
            wakeLock = pm.newWakeLock(PowerManager.PARTIAL_WAKE_LOCK, "aw:smsgateway").apply {
                setReferenceCounted(false)
                acquire()
            }
            worker = thread(name = "aw-sms-poller") { loop() }
        }
        return START_STICKY
    }

    override fun onDestroy() {
        running = false
        worker?.interrupt()
        wakeLock?.let { if (it.isHeld) it.release() }
        Prefs.setStatus(this, "Stopped")
        super.onDestroy()
    }

    private fun loop() {
        while (running) {
            try {
                val sent = poll()
                setStatus(if (sent > 0) "Sent $sent SMS · ${now()}" else "Online · checked ${now()}")
            } catch (e: InterruptedException) {
                break
            } catch (e: Exception) {
                setStatus("Error: ${e.message} · ${now()}")
            }
            try {
                Thread.sleep(Prefs.interval(this) * 1000L)
            } catch (e: InterruptedException) {
                break
            }
        }
    }

    /** @return number of messages handed to the SIM */
    private fun poll(): Int {
        val res = Api.call(this, "GET", "/pending", query = "limit=5")
        val arr = res.optJSONArray("messages") ?: return 0
        for (i in 0 until arr.length()) {
            val m = arr.getJSONObject(i)
            sendSms(m.getLong("id"), m.getString("phone"), m.getString("text"))
            Thread.sleep(1500) // small gap so the carrier doesn't flag bursts
        }
        return arr.length()
    }

    private var rotate = 0

    @Suppress("DEPRECATION")
    private fun smsManager(): SmsManager {
        val base: SmsManager =
            if (Build.VERSION.SDK_INT >= 31) getSystemService(SmsManager::class.java)
            else SmsManager.getDefault()
        var subId = Prefs.simChoice(this)
        if (subId == SimHelper.ALTERNATE) {
            val ids = SimHelper.activeSims(this).map { it.id }
            subId = if (ids.isEmpty()) -1 else ids[rotate++ % ids.size]
        }
        if (subId < 0) return base
        return if (Build.VERSION.SDK_INT >= 31) base.createForSubscriptionId(subId)
        else SmsManager.getSmsManagerForSubscriptionId(subId)
    }

    private fun sendSms(id: Long, phone: String, text: String) {
        try {
            val sms = smsManager()
            val parts = sms.divideMessage(text)
            val sentIntents = ArrayList<PendingIntent>()
            val deliveredIntents = ArrayList<PendingIntent>()
            for (p in parts.indices) {
                val last = p == parts.size - 1
                sentIntents.add(resultIntent(SmsResultReceiver.ACTION_SENT, id, last))
                deliveredIntents.add(resultIntent(SmsResultReceiver.ACTION_DELIVERED, id, last))
            }
            sms.sendMultipartTextMessage(phone, null, parts, sentIntents, deliveredIntents)
        } catch (e: Exception) {
            try {
                Api.reportStatus(this, id, "failed", e.message ?: "Could not send")
            } catch (ignored: Exception) {
            }
        }
    }

    private fun resultIntent(action: String, id: Long, last: Boolean): PendingIntent {
        val i = Intent(this, SmsResultReceiver::class.java)
            .setAction(action)
            .putExtra("id", id)
            .putExtra("last", last)
        var flags = PendingIntent.FLAG_UPDATE_CURRENT
        if (Build.VERSION.SDK_INT >= 31) flags = flags or PendingIntent.FLAG_MUTABLE
        return PendingIntent.getBroadcast(this, requestCode.getAndIncrement(), i, flags)
    }

    private fun setStatus(text: String) {
        Prefs.setStatus(this, text)
        val nm = getSystemService(NotificationManager::class.java)
        nm.notify(NOTIF_ID, buildNotification(text))
    }

    private fun createChannel() {
        val nm = getSystemService(NotificationManager::class.java)
        nm.createNotificationChannel(
            NotificationChannel(CHANNEL, "SMS gateway", NotificationManager.IMPORTANCE_LOW)
        )
    }

    private fun buildNotification(text: String): Notification {
        val open = PendingIntent.getActivity(
            this, 0, Intent(this, MainActivity::class.java), PendingIntent.FLAG_IMMUTABLE
        )
        return Notification.Builder(this, CHANNEL)
            .setContentTitle("Adhesivewale SMS gateway")
            .setContentText(text)
            .setSmallIcon(android.R.drawable.sym_action_chat)
            .setOngoing(true)
            .setContentIntent(open)
            .build()
    }

    private fun now(): String = SimpleDateFormat("HH:mm:ss", Locale.getDefault()).format(Date())
}
