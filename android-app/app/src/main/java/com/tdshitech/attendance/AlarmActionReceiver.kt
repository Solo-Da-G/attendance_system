package com.tdshitech.attendance

import android.content.BroadcastReceiver
import android.content.Context
import android.content.Intent
import android.widget.Toast

class AlarmActionReceiver : BroadcastReceiver() {

    companion object {
        const val ACTION_SNOOZE = "com.tdshitech.attendance.ACTION_SNOOZE"
        const val ACTION_DISMISS = "com.tdshitech.attendance.ACTION_DISMISS"
    }

    override fun onReceive(context: Context, intent: Intent) {
        when (intent.action) {
            ACTION_SNOOZE -> {
                val alarmType = if (intent.getStringExtra("alarm_type") == "clock_out") "clock_out" else "clock_in"
                val minutes = intent.getIntExtra("minutes", 10)
                AlarmNotificationHelper.cancelActiveAlarm(context)
                AlarmScheduler.scheduleSnooze(context, alarmType, minutes)
                Toast.makeText(context, "⏰ TDS Alarm snoozed for $minutes minutes", Toast.LENGTH_SHORT).show()
            }
            ACTION_DISMISS -> {
                AlarmNotificationHelper.cancelActiveAlarm(context)
            }
        }
    }
}
