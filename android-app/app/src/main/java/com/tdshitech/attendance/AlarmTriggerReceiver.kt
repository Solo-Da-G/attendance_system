package com.tdshitech.attendance

import android.content.BroadcastReceiver
import android.content.Context
import android.content.Intent
import android.os.PowerManager
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.launch
import java.text.SimpleDateFormat
import java.util.Date
import java.util.Locale

class AlarmTriggerReceiver : BroadcastReceiver() {

    override fun onReceive(context: Context, intent: Intent) {
        val pendingResult = goAsync()
        val appCtx = context.applicationContext
        val alarmType = if (intent.getStringExtra("alarm_type") == "clock_out") "clock_out" else "clock_in"
        val isTest = intent.getBooleanExtra("is_test", false)
        val isSnooze = intent.getBooleanExtra("is_snooze", false)

        val pm = appCtx.getSystemService(Context.POWER_SERVICE) as PowerManager
        val wakeLock = pm.newWakeLock(PowerManager.PARTIAL_WAKE_LOCK, "tds:alarm_check")
        try {
            wakeLock.acquire(15_000L)
        } catch (_: Exception) {}

        CoroutineScope(Dispatchers.IO).launch {
            try {
                if (isTest) {
                    val timeNow = SimpleDateFormat("hh:mm a", Locale.getDefault()).format(Date())
                    val title = if (alarmType == "clock_out") {
                        "🚨 ALARM: You Have Not Clocked Out Today!"
                    } else {
                        "🚨 ALARM: You Have Not Clocked In Today!"
                    }
                    val body = "Native Loud Alarm Test ($timeNow) — working even in the background & lock screen!"
                    AlarmNotificationHelper.showUrgentAlarmNotification(appCtx, alarmType, title, body, isTest = true)
                    return@launch
                }

                val token = AlarmPrefs.getToken(appCtx) ?: return@launch
                val status = AlarmApiClient.fetchStatus(token)

                if (status != null && status.unauthorized) {
                    AlarmPrefs.clearPairing(appCtx)
                    AlarmScheduler.cancelScheduledSlots(appCtx)
                    return@launch
                }

                if (status != null && status.ok) {
                    AlarmPrefs.saveSchedule(
                        appCtx,
                        status.enabled,
                        status.weekdaysOnly,
                        status.clockInTimes,
                        status.clockOutTimes
                    )
                    if (!status.enabled) {
                        AlarmScheduler.cancelScheduledSlots(appCtx)
                        return@launch
                    }

                    val shouldRing = if (alarmType == "clock_out") {
                        status.clockedIn && !status.clockedOut
                    } else {
                        !status.clockedIn
                    }

                    if (!shouldRing) {
                        AlarmNotificationHelper.cancelActiveAlarm(appCtx)
                        if (!isSnooze) AlarmScheduler.rescheduleAll(appCtx)
                        return@launch
                    }
                }

                val timeNow = SimpleDateFormat("hh:mm a", Locale.getDefault()).format(Date())
                val title = if (alarmType == "clock_out") {
                    "🚨 ALARM: You Have Not Clocked Out Today!"
                } else {
                    "🚨 ALARM: You Have Not Clocked In Today!"
                }
                val body = if (alarmType == "clock_out") {
                    "It is $timeNow (close of work). Tap immediately to clock out before 7:00 PM!"
                } else {
                    "It is $timeNow and you have not clocked in yet. Tap immediately to punch your attendance!"
                }

                AlarmNotificationHelper.showUrgentAlarmNotification(appCtx, alarmType, title, body, isTest = false)
                if (!isSnooze) {
                    AlarmScheduler.rescheduleAll(appCtx)
                }
            } finally {
                try {
                    if (wakeLock.isHeld) wakeLock.release()
                } catch (_: Exception) {}
                pendingResult.finish()
            }
        }
    }
}
