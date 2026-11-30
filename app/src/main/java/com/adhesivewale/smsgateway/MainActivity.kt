package com.adhesivewale.smsgateway

import android.Manifest
import android.app.Activity
import android.content.Intent
import android.content.pm.PackageManager
import android.net.Uri
import android.os.Build
import android.os.Bundle
import android.provider.Settings
import android.view.View
import android.widget.AdapterView
import android.widget.ArrayAdapter
import android.widget.Button
import android.widget.EditText
import android.widget.Spinner
import android.widget.TextView
import android.widget.Toast
import kotlin.concurrent.thread

class MainActivity : Activity() {

    private lateinit var url: EditText
    private lateinit var key: EditText
    private lateinit var interval: EditText
    private lateinit var status: TextView
    private lateinit var sim: Spinner
    private var simValues: List<Int> = emptyList()

    override fun onCreate(savedInstanceState: Bundle?) {
        super.onCreate(savedInstanceState)
        setContentView(R.layout.activity_main)

        url = findViewById(R.id.url)
        key = findViewById(R.id.key)
        interval = findViewById(R.id.interval)
        status = findViewById(R.id.status)
        sim = findViewById(R.id.sim)
        loadSims()

        url.setText(Prefs.url(this))
        key.setText(Prefs.key(this))
        interval.setText(Prefs.interval(this).toString())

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

    override fun onRequestPermissionsResult(requestCode: Int, permissions: Array<out String>, grantResults: IntArray) {
        super.onRequestPermissionsResult(requestCode, permissions, grantResults)
        loadSims()
    }

    private fun loadSims() {
        val labels = mutableListOf("Phone's default SIM")
        val values = mutableListOf(-1)
        val sims = SimHelper.activeSims(this)
        for (s in sims) {
            labels.add(s.label)
            values.add(s.id)
        }
        if (sims.size > 1) {
            labels.add("Both SIMs (take turns)")
            values.add(SimHelper.ALTERNATE)
        }
        if (sims.isEmpty() && checkSelfPermission(Manifest.permission.READ_PHONE_STATE) != PackageManager.PERMISSION_GRANTED) {
            labels[0] = "Phone's default SIM (allow Phone permission to choose)"
        }
        simValues = values
        sim.adapter = ArrayAdapter(this, android.R.layout.simple_spinner_dropdown_item, labels)
        val idx = values.indexOf(Prefs.simChoice(this))
        sim.setSelection(if (idx >= 0) idx else 0)
        sim.onItemSelectedListener = object : AdapterView.OnItemSelectedListener {
            override fun onItemSelected(parent: AdapterView<*>?, view: View?, position: Int, id: Long) {
                Prefs.setSimChoice(this@MainActivity, simValues[position])
            }

            override fun onNothingSelected(parent: AdapterView<*>?) {}
        }
    }

    override fun onResume() {
        super.onResume()
        status.text = Prefs.status(this)
    }

    private fun save() {
        val secs = interval.text.toString().toIntOrNull() ?: 15
        Prefs.save(this, url.text.toString(), key.text.toString(), secs.coerceIn(5, 600), false)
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
        val wanted = mutableListOf(Manifest.permission.SEND_SMS, Manifest.permission.READ_PHONE_STATE)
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
