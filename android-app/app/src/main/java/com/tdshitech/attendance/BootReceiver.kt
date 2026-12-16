package com.tdshitech.attendance

import android.content.BroadcastReceiver
import android.content.Context
import android.content.Intent

class BootReceiver : BroadcastReceiver() {
    override fun onReceive(context: Context, intent: Intent) {
        if (AlarmPrefs.isPaired(context)) {
            (context.applicationContext as? TdsAlarmApp)?.createUrgentAlarmChannel()
            AlarmScheduler.ensurePeriodicScheduleSync(context)
            AlarmScheduler.rescheduleAll(context)
        }
    }
}
