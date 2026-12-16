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
        const val OLD_BUZZER_CHANNEL_ID = "tds_urgent_alarm_v1"
        const val CHANNEL_CLOCK_IN = "tds_clock_in_voice_v2"
        const val CHANNEL_CLOCK_OUT = "tds_clock_out_voice_v2"
        val ALARM_VIBRATION_PATTERN = longArrayOf(0, 450, 220, 450, 220, 700)
    }

    override fun onCreate() {
        super.onCreate()
        createUrgentAlarmChannel()
    }

    fun createUrgentAlarmChannel() {
        if (Build.VERSION.SDK_INT < Build.VERSION_CODES.O) return
        val nm = getSystemService(NotificationManager::class.java) ?: return

        // Remove legacy v1 harsh buzzer channel if upgrading from v2.0
        try { nm.deleteNotificationChannel(OLD_BUZZER_CHANNEL_ID) } catch (_: Exception) {}

        val audioAttrs = AudioAttributes.Builder()
            .setUsage(AudioAttributes.USAGE_ALARM)
            .setContentType(AudioAttributes.CONTENT_TYPE_SPEECH)
            .build()

        val clockInChannel = NotificationChannel(
            CHANNEL_CLOCK_IN,
            "TDS Clock-In Voice Alerts",
            NotificationManager.IMPORTANCE_HIGH
        ).apply {
            description = "Pleasant chime and voice alert reminding you to clock in"
            setSound(Uri.parse("android.resource://$packageName/${R.raw.tds_alarm_clock_in}"), audioAttrs)
            enableVibration(true)
            vibrationPattern = ALARM_VIBRATION_PATTERN
            enableLights(true)
            lightColor = Color.RED
            lockscreenVisibility = Notification.VISIBILITY_PUBLIC
            setBypassDnd(true)
            setShowBadge(true)
        }

        val clockOutChannel = NotificationChannel(
            CHANNEL_CLOCK_OUT,
            "TDS Clock-Out Voice Alerts",
            NotificationManager.IMPORTANCE_HIGH
        ).apply {
            description = "Pleasant chime and voice alert reminding you to clock out"
            setSound(Uri.parse("android.resource://$packageName/${R.raw.tds_alarm_clock_out}"), audioAttrs)
            enableVibration(true)
            vibrationPattern = ALARM_VIBRATION_PATTERN
            enableLights(true)
            lightColor = Color.BLUE
            lockscreenVisibility = Notification.VISIBILITY_PUBLIC
            setBypassDnd(true)
            setShowBadge(true)
        }

        nm.createNotificationChannel(clockInChannel)
        nm.createNotificationChannel(clockOutChannel)
    }
}
