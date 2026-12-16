package com.tdshitech.attendance

import android.content.Context
import androidx.work.Worker
import androidx.work.WorkerParameters

class ScheduleSyncWorker(
    appContext: Context,
    workerParams: WorkerParameters
) : Worker(appContext, workerParams) {

    override fun doWork(): Result {
        val token = AlarmPrefs.getToken(applicationContext) ?: return Result.success()
        val status = AlarmApiClient.fetchStatus(token) ?: return Result.retry()

        if (status.unauthorized) {
            AlarmPrefs.clearPairing(applicationContext)
            AlarmScheduler.cancelScheduledSlots(applicationContext)
            return Result.success()
        }

        if (status.ok) {
            AlarmPrefs.saveSchedule(
                applicationContext,
                status.enabled,
                status.weekdaysOnly,
                status.clockInTimes,
                status.clockOutTimes
            )
            AlarmScheduler.rescheduleAll(applicationContext)
        }
        return Result.success()
    }
}
