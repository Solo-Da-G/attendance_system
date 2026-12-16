package com.tdshitech.attendance

import android.app.Application
import android.app.Notification
import android.app.NotificationChannel
import android.app.NotificationManager
import android.graphics.Color
import android.media.AudioAttributes
import android.net.Uri
import android.os.Build

class TdsAlarmApp : Application() {

    companion object {
        const val ALARM_CHANNEL_ID = "tds_urgent_alarm_v1"
        val ALARM_VIBRATION_PATTERN = longArrayOf(0, 700, 180, 700, 180, 1000, 220, 700, 180, 700, 180, 1000)
    }

    override fun onCreate() {
        super.onCreate()
        createUrgentAlarmChannel()
    }

    fun createUrgentAlarmChannel() {
        if (Build.VERSION.SDK_INT < Build.VERSION_CODES.O) return
        val nm = getSystemService(NotificationManager::class.java) ?: return

        val soundUri = Uri.parse("android.resource://$packageName/${R.raw.tds_alarm_ringtone}")
        val audioAttrs = AudioAttributes.Builder()
            .setUsage(AudioAttributes.USAGE_ALARM)
            .setContentType(AudioAttributes.CONTENT_TYPE_SONIFICATION)
            .build()

        val channel = NotificationChannel(
            ALARM_CHANNEL_ID,
            "TDS Urgent Attendance Alarms",
            NotificationManager.IMPORTANCE_HIGH
        ).apply {
            description = "Loud heads-up and full-screen alarms for clock-in and clock-out reminders"
            setSound(soundUri, audioAttrs)
            enableVibration(true)
            vibrationPattern = ALARM_VIBRATION_PATTERN
            enableLights(true)
            lightColor = Color.RED
            lockscreenVisibility = Notification.VISIBILITY_PUBLIC
            setBypassDnd(true)
            setShowBadge(true)
        }

        nm.createNotificationChannel(channel)
    }
}
