package com.tdshitech.attendance

import android.app.AlarmManager
import android.app.PendingIntent
import android.content.Context
import android.content.Intent
import android.os.Build
import androidx.work.Constraints
import androidx.work.ExistingPeriodicWorkPolicy
import androidx.work.NetworkType
import androidx.work.PeriodicWorkRequestBuilder
import androidx.work.WorkManager
import java.util.Calendar
import java.util.concurrent.TimeUnit

object AlarmScheduler {

    private const val REQ_CODE_IN_BASE = 2100
    private const val REQ_CODE_OUT_BASE = 2200
    private const val REQ_CODE_SNOOZE = 2300
    private const val REQ_CODE_TEST = 2400
    private const val SYNC_WORK_NAME = "tds_alarm_schedule_sync"

    fun ensurePeriodicScheduleSync(ctx: Context) {
        val constraints = Constraints.Builder()
            .setRequiredNetworkType(NetworkType.CONNECTED)
            .build()

        val req = PeriodicWorkRequestBuilder<ScheduleSyncWorker>(6, TimeUnit.HOURS)
            .setConstraints(constraints)
            .build()

        WorkManager.getInstance(ctx).enqueueUniquePeriodicWork(
            SYNC_WORK_NAME,
            ExistingPeriodicWorkPolicy.KEEP,
            req
        )
    }

    fun rescheduleAll(ctx: Context) {
        cancelScheduledSlots(ctx)
        if (!AlarmPrefs.isPaired(ctx) || !AlarmPrefs.isEnabled(ctx)) return

        val weekdaysOnly = AlarmPrefs.isWeekdaysOnly(ctx)
        val inTimes = AlarmPrefs.getClockInTimes(ctx)
        val outTimes = AlarmPrefs.getClockOutTimes(ctx)

        inTimes.take(10).forEachIndexed { idx, hhmm ->
            scheduleDailySlot(ctx, REQ_CODE_IN_BASE + idx, "clock_in", hhmm, weekdaysOnly)
        }
        outTimes.take(10).forEachIndexed { idx, hhmm ->
            scheduleDailySlot(ctx, REQ_CODE_OUT_BASE + idx, "clock_out", hhmm, weekdaysOnly)
        }
    }

    fun cancelScheduledSlots(ctx: Context) {
        val am = ctx.getSystemService(Context.ALARM_SERVICE) as AlarmManager
        for (i in 0 until 10) {
            cancelRequest(ctx, am, REQ_CODE_IN_BASE + i)
            cancelRequest(ctx, am, REQ_CODE_OUT_BASE + i)
        }
    }

    private fun cancelRequest(ctx: Context, am: AlarmManager, reqCode: Int) {
        val intent = Intent(ctx, AlarmTriggerReceiver::class.java)
        val pi = PendingIntent.getBroadcast(
            ctx,
            reqCode,
            intent,
            PendingIntent.FLAG_NO_CREATE or PendingIntent.FLAG_IMMUTABLE
        )
        if (pi != null) {
            am.cancel(pi)
            pi.cancel()
        }
    }

    private fun scheduleDailySlot(
        ctx: Context,
        reqCode: Int,
        alarmType: String,
        hhmm: String,
        weekdaysOnly: Boolean
    ) {
        val parts = hhmm.split(":")
        if (parts.size != 2) return
        val hour = parts[0].toIntOrNull() ?: return
        val minute = parts[1].toIntOrNull() ?: return

        val cal = Calendar.getInstance().apply {
            set(Calendar.HOUR_OF_DAY, hour)
            set(Calendar.MINUTE, minute)
            set(Calendar.SECOND, 0)
            set(Calendar.MILLISECOND, 0)
        }
        if (cal.timeInMillis <= System.currentTimeMillis() + 5_000L) {
            cal.add(Calendar.DAY_OF_YEAR, 1)
        }
        if (weekdaysOnly) {
            while (cal.get(Calendar.DAY_OF_WEEK) == Calendar.SATURDAY ||
                cal.get(Calendar.DAY_OF_WEEK) == Calendar.SUNDAY
            ) {
                cal.add(Calendar.DAY_OF_YEAR, 1)
            }
        }

        val intent = Intent(ctx, AlarmTriggerReceiver::class.java).apply {
            putExtra("alarm_type", alarmType)
            putExtra("slot_time", hhmm)
            putExtra("is_snooze", false)
            putExtra("is_test", false)
        }
        val pi = PendingIntent.getBroadcast(
            ctx,
            reqCode,
            intent,
            PendingIntent.FLAG_UPDATE_CURRENT or PendingIntent.FLAG_IMMUTABLE
        )
        scheduleExactAt(ctx, cal.timeInMillis, pi)
    }

    fun scheduleSnooze(ctx: Context, alarmType: String, minutes: Int = 10) {
        val triggerAt = System.currentTimeMillis() + (minutes.coerceIn(1, 60) * 60_000L)
        val intent = Intent(ctx, AlarmTriggerReceiver::class.java).apply {
            putExtra("alarm_type", alarmType)
            putExtra("slot_time", "snooze")
            putExtra("is_snooze", true)
            putExtra("is_test", false)
        }
        val pi = PendingIntent.getBroadcast(
            ctx,
            REQ_CODE_SNOOZE,
            intent,
            PendingIntent.FLAG_UPDATE_CURRENT or PendingIntent.FLAG_IMMUTABLE
        )
        scheduleExactAt(ctx, triggerAt, pi)
    }

    fun scheduleTestAlarm(ctx: Context, alarmType: String, delaySeconds: Int = 6) {
        val triggerAt = System.currentTimeMillis() + (delaySeconds.coerceIn(2, 30) * 1000L)
        val intent = Intent(ctx, AlarmTriggerReceiver::class.java).apply {
            putExtra("alarm_type", alarmType)
            putExtra("slot_time", "test")
            putExtra("is_snooze", false)
            putExtra("is_test", true)
        }
        val pi = PendingIntent.getBroadcast(
            ctx,
            REQ_CODE_TEST,
            intent,
            PendingIntent.FLAG_UPDATE_CURRENT or PendingIntent.FLAG_IMMUTABLE
        )
        scheduleExactAt(ctx, triggerAt, pi)
    }

    private fun scheduleExactAt(ctx: Context, triggerAtMillis: Long, operation: PendingIntent) {
        val am = ctx.getSystemService(Context.ALARM_SERVICE) as AlarmManager
        val showIntent = PendingIntent.getActivity(
            ctx,
            7000,
            Intent(ctx, MainLauncherActivity::class.java),
            PendingIntent.FLAG_UPDATE_CURRENT or PendingIntent.FLAG_IMMUTABLE
        )

        try {
            if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.S) {
                if (am.canScheduleExactAlarms()) {
                    am.setAlarmClock(AlarmManager.AlarmClockInfo(triggerAtMillis, showIntent), operation)
                    return
                }
            } else {
                am.setAlarmClock(AlarmManager.AlarmClockInfo(triggerAtMillis, showIntent), operation)
                return
            }
        } catch (_: SecurityException) {
            // Fall through to setAndAllowWhileIdle below
        } catch (_: Exception) {
            // Fall through
        }

        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.M) {
            am.setAndAllowWhileIdle(AlarmManager.RTC_WAKEUP, triggerAtMillis, operation)
        } else {
            am.set(AlarmManager.RTC_WAKEUP, triggerAtMillis, operation)
        }
    }
}
