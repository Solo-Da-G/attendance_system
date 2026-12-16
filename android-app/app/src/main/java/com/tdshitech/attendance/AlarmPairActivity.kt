package com.tdshitech.attendance

import android.Manifest
import android.content.Intent
import android.content.pm.PackageManager
import android.net.Uri
import android.os.Build
import android.os.Bundle
import android.widget.Toast
import androidx.appcompat.app.AppCompatActivity
import androidx.core.app.ActivityCompat
import androidx.core.content.ContextCompat
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.launch

class AlarmPairActivity : AppCompatActivity() {

    private var pendingUri: Uri? = null

    override fun onCreate(savedInstanceState: Bundle?) {
        super.onCreate(savedInstanceState)
        pendingUri = intent?.data

        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.TIRAMISU &&
            ContextCompat.checkSelfPermission(this, Manifest.permission.POST_NOTIFICATIONS)
            != PackageManager.PERMISSION_GRANTED
        ) {
            ActivityCompat.requestPermissions(
                this,
                arrayOf(Manifest.permission.POST_NOTIFICATIONS),
                901
            )
        } else {
            processIntentUri(pendingUri)
        }
    }

    override fun onRequestPermissionsResult(
        requestCode: Int,
        permissions: Array<out String>,
        grantResults: IntArray
    ) {
        super.onRequestPermissionsResult(requestCode, permissions, grantResults)
        processIntentUri(pendingUri)
    }

    private fun processIntentUri(uri: Uri?) {
        val host = uri?.host?.lowercase() ?: ""
        when (host) {
            "pair" -> {
                val token = uri?.getQueryParameter("token")?.trim().orEmpty()
                val staffId = uri?.getQueryParameter("staff")?.trim().orEmpty()
                val staffName = uri?.getQueryParameter("name")?.trim().orEmpty().ifBlank { "Staff Member" }
                if (token.isNotBlank()) {
                    AlarmPrefs.savePairing(this, token, staffId, staffName)
                    (applicationContext as? TdsAlarmApp)?.createUrgentAlarmChannel()
                    AlarmScheduler.ensurePeriodicScheduleSync(this)

                    // Sync live schedule from server & schedule all exact alarms immediately
                    CoroutineScope(Dispatchers.IO).launch {
                        val status = AlarmApiClient.fetchStatus(token)
                        if (status != null && status.ok) {
                            AlarmPrefs.saveSchedule(
                                this@AlarmPairActivity,
                                status.enabled,
                                status.weekdaysOnly,
                                status.clockInTimes,
                                status.clockOutTimes
                            )
                        }
                        AlarmScheduler.rescheduleAll(this@AlarmPairActivity)
                    }

                    Toast.makeText(
                        this,
                        "🔔 Loud Native Alarm Engine Activated!",
                        Toast.LENGTH_LONG
                    ).show()
                }
                reopenDashboard(paired = true)
            }

            "test-alarm" -> {
                val delay = uri?.getQueryParameter("delay")?.toIntOrNull() ?: 6
                val type = if (uri?.getQueryParameter("type") == "clock_out") "clock_out" else "clock_in"
                (applicationContext as? TdsAlarmApp)?.createUrgentAlarmChannel()
                AlarmScheduler.scheduleTestAlarm(this, type, delay)
                Toast.makeText(
                    this,
                    "⏳ Press HOME or LOCK your screen now — loud native alarm in ${delay}s!",
                    Toast.LENGTH_LONG
                ).show()
                finish()
            }

            "unpair" -> {
                AlarmPrefs.clearPairing(this)
                AlarmScheduler.cancelScheduledSlots(this)
                AlarmNotificationHelper.cancelActiveAlarm(this)
                Toast.makeText(this, "Native alarms paused on logout.", Toast.LENGTH_SHORT).show()
                finish()
            }

            else -> finish()
        }
    }

    private fun reopenDashboard(paired: Boolean) {
        val target = Uri.parse(
            "${BuildConfig.BASE_URL}/api/dashboard.php?tds_apk=2" +
                if (paired) "&native_paired=1" else ""
        )
        val i = Intent(this, MainLauncherActivity::class.java).apply {
            action = Intent.ACTION_VIEW
            data = target
            flags = Intent.FLAG_ACTIVITY_NEW_TASK or Intent.FLAG_ACTIVITY_CLEAR_TOP
        }
        startActivity(i)
        finish()
    }
}
