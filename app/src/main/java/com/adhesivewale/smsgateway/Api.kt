package com.adhesivewale.smsgateway

import android.content.BroadcastReceiver
import android.content.Context
import org.json.JSONObject
import java.io.IOException
import java.net.HttpURLConnection
import java.net.URL
import kotlin.concurrent.thread

/** Talks to the Adhesivewale WordPress plugin (REST namespace aw-sms/v1). */
object Api {

    fun call(
        c: Context,
        method: String,
        path: String,
        query: String? = null,
        body: JSONObject? = null
    ): JSONObject {
        val base = Prefs.url(c).trim().trimEnd('/')
        if (base.isEmpty()) throw IOException("Server URL not set")

        // Works with both pretty permalinks (/wp-json/aw-sms/v1) and plain ones (?rest_route=/aw-sms/v1)
        var u = base + path
        if (query != null) u += (if (u.contains("?")) "&" else "?") + query

        val conn = URL(u).openConnection() as HttpURLConnection
        try {
            conn.requestMethod = method
            conn.connectTimeout = 15000
            conn.readTimeout = 20000
            conn.setRequestProperty("X-API-Key", Prefs.key(c))
            conn.setRequestProperty("Accept", "application/json")
            if (body != null) {
                conn.doOutput = true
                conn.setRequestProperty("Content-Type", "application/json; charset=utf-8")
                conn.outputStream.use { it.write(body.toString().toByteArray(Charsets.UTF_8)) }
            }
            val code = conn.responseCode
            val stream = if (code in 200..299) conn.inputStream else conn.errorStream
            val text = stream?.bufferedReader()?.use { it.readText() } ?: ""
            if (code !in 200..299) throw IOException("HTTP $code: ${text.take(200)}")
            return if (text.isBlank()) JSONObject() else JSONObject(text)
        } finally {
            conn.disconnect()
        }
    }

    fun reportStatus(c: Context, id: Long, status: String, error: String?) {
        val body = JSONObject()
            .put("id", id)
            .put("status", status)
            .put("error", error ?: "")
        call(c, "POST", "/status", body = body)
    }

    /** Report from a BroadcastReceiver without blocking the main thread. */
    fun reportAsync(
        c: Context,
        id: Long,
        status: String,
        error: String?,
        pending: BroadcastReceiver.PendingResult?
    ) {
        thread {
            try {
                reportStatus(c, id, status, error)
            } catch (e: Exception) {
                // Website unreachable: the message stays "sending" in the admin list.
            } finally {
                pending?.finish()
            }
        }
    }
}
