package com.adhesivewale.smsgateway

import android.Manifest
import android.app.Activity
import android.content.Intent
import android.content.pm.PackageManager
import android.net.Uri
import android.os.Build
import android.os.Bundle
import android.provider.Settings
import android.widget.Button
import android.widget.CheckBox
import android.widget.EditText
import android.widget.TextView
import android.widget.Toast
import kotlin.concurrent.thread

class MainActivity : Activity() {

    private lateinit var url: EditText
    private lateinit var key: EditText
    private lateinit var interval: EditText
    private lateinit var forward: CheckBox
    private lateinit var status: TextView

    override fun onCreate(savedInstanceState: Bundle?) {
        super.onCreate(savedInstanceState)
        setContentView(R.layout.activity_main)

        url = findViewById(R.id.url)
        key = findViewById(R.id.key)
        interval = findViewById(R.id.interval)
        forward = findViewById(R.id.forward)
        status = findViewById(R.id.status)

        url.setText(Prefs.url(this))
        key.setText(Prefs.key(this))
        interval.setText(Prefs.interval(this).toString())
        forward.isChecked = Prefs.forward(this)

        findViewById<Button>(R.id.test).setOnClickListener { save(); testConnection() }
        findViewById<Button>(R.id.start).setOnClickListener { save(); startGateway() }
        findViewById<Button>(R.id.stop).setOnClickListener {
            Prefs.setRunning(this, false)
            GatewayService.stop(this)
            status.text = "Stopped"
        }
        findViewById<Button>(R.id.battery).setOnClickListener { openBatterySettings() }

        requestMissingPermissions()
    }

    override fun onResume() {
        super.onResume()
        status.text = Prefs.status(this)
    }

    private fun save() {
        val secs = interval.text.toString().toIntOrNull() ?: 15
        Prefs.save(this, url.text.toString(), key.text.toString(), secs.coerceIn(5, 600), forward.isChecked)
    }

    private fun testConnection() {
        status.text = "Testing…"
        thread {
            val msg = try {
                val r = Api.call(this, "GET", "/ping")
                "Connected to ${r.optString("site", "website")} ✔"
            } catch (e: Exception) {
                "Connection failed: ${e.message}"
            }
            runOnUiThread { status.text = msg }
        }
    }

    private fun startGateway() {
        if (Prefs.url(this).isBlank() || Prefs.key(this).isBlank()) {
            Toast.makeText(this, "Enter the server URL and API key first", Toast.LENGTH_LONG).show()
            return
        }
        if (checkSelfPermission(Manifest.permission.SEND_SMS) != PackageManager.PERMISSION_GRANTED) {
            Toast.makeText(this, "Allow SMS permission first", Toast.LENGTH_LONG).show()
            requestMissingPermissions()
            return
        }
        Prefs.setRunning(this, true)
        GatewayService.start(this)
        status.text = "Running…"
    }

    private fun requestMissingPermissions() {
        val wanted = mutableListOf(Manifest.permission.SEND_SMS, Manifest.permission.RECEIVE_SMS)
        if (Build.VERSION.SDK_INT >= 33) wanted.add(Manifest.permission.POST_NOTIFICATIONS)
        val missing = wanted.filter { checkSelfPermission(it) != PackageManager.PERMISSION_GRANTED }
        if (missing.isNotEmpty()) requestPermissions(missing.toTypedArray(), 1)
    }

    private fun openBatterySettings() {
        try {
            startActivity(
                Intent(Settings.ACTION_REQUEST_IGNORE_BATTERY_OPTIMIZATIONS, Uri.parse("package:$packageName"))
            )
        } catch (e: Exception) {
            startActivity(Intent(Settings.ACTION_IGNORE_BATTERY_OPTIMIZATION_SETTINGS))
        }
    }
}
