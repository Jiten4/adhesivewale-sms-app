package com.adhesivewale.smsgateway

import android.Manifest
import android.content.Context
import android.content.pm.PackageManager
import android.telephony.SubscriptionManager

object SimHelper {
    const val ALTERNATE = -2

    data class Sim(val id: Int, val label: String)

    /** Active SIM cards, e.g. "SIM 1 · Jio". Empty if the Phone permission is not granted. */
    fun activeSims(c: Context): List<Sim> {
        if (c.checkSelfPermission(Manifest.permission.READ_PHONE_STATE) != PackageManager.PERMISSION_GRANTED) {
            return emptyList()
        }
        return try {
            val sm = c.getSystemService(SubscriptionManager::class.java)
            val list = sm?.activeSubscriptionInfoList ?: return emptyList()
            list.sortedBy { it.simSlotIndex }.map { info ->
                val name = info.carrierName?.toString()?.takeIf { it.isNotBlank() }
                    ?: info.displayName?.toString() ?: "SIM"
                Sim(info.subscriptionId, "SIM ${info.simSlotIndex + 1} · $name")
            }
        } catch (e: SecurityException) {
            emptyList()
        }
    }
}
