package com.adhesivewale.smsgateway

import android.content.Context
import android.content.SharedPreferences

object Prefs {
    private fun sp(c: Context): SharedPreferences =
        c.getSharedPreferences("aw_sms", Context.MODE_PRIVATE)

    fun url(c: Context): String = sp(c).getString("url", "") ?: ""
    fun key(c: Context): String = sp(c).getString("key", "") ?: ""
    fun interval(c: Context): Int = sp(c).getInt("interval", 15).coerceIn(5, 600)
    fun forward(c: Context): Boolean = sp(c).getBoolean("forward", true)
    fun running(c: Context): Boolean = sp(c).getBoolean("running", false)
    fun status(c: Context): String = sp(c).getString("status", "Stopped") ?: "Stopped"

    fun save(c: Context, url: String, key: String, interval: Int, forward: Boolean) {
        sp(c).edit()
            .putString("url", url.trim())
            .putString("key", key.trim())
            .putInt("interval", interval)
            .putBoolean("forward", forward)
            .apply()
    }

    /** -1 = phone's default SIM, -2 = alternate between all SIMs, else a subscription id. */
    fun simChoice(c: Context): Int = sp(c).getInt("sim", -1)
    fun setSimChoice(c: Context, v: Int) {
        sp(c).edit().putInt("sim", v).apply()
    }

    fun setRunning(c: Context, running: Boolean) {
        sp(c).edit().putBoolean("running", running).apply()
    }

    fun setStatus(c: Context, status: String) {
        sp(c).edit().putString("status", status).apply()
    }
}
