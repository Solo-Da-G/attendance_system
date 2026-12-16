package com.tdshitech.attendance

import android.app.NotificationManager
import android.app.PendingIntent
import android.content.Context
import android.content.Intent
import android.graphics.BitmapFactory
import android.net.Uri
import android.os.Build
import androidx.core.app.NotificationCompat

object AlarmNotificationHelper {

    const val NOTIFICATION_ID_ALARM = 7001

    fun showUrgentAlarmNotification(
        ctx: Context,
        alarmType: String,
        title: String,
        body: String,
        isTest: Boolean = false
    ) {
        (ctx.applicationContext as? TdsAlarmApp)?.createUrgentAlarmChannel()

        val nm = ctx.getSystemService(Context.NOTIFICATION_SERVICE) as NotificationManager

        // Cancel any previous attendance alarm so Android fires a brand-new heads-up pop-up & siren
        nm.cancel(NOTIFICATION_ID_ALARM)

        val wakeIntent = Intent(ctx, AlarmWakeActivity::class.java).apply {
            flags = Intent.FLAG_ACTIVITY_NEW_TASK or
                Intent.FLAG_ACTIVITY_CLEAR_TOP or
                Intent.FLAG_ACTIVITY_SINGLE_TOP
            putExtra("alarm_type", alarmType)
            putExtra("alarm_title", title)
            putExtra("alarm_body", body)
            putExtra("is_test", isTest)
        }
        val fullScreenPi = PendingIntent.getActivity(
            ctx,
            7100,
            wakeIntent,
            PendingIntent.FLAG_UPDATE_CURRENT or PendingIntent.FLAG_IMMUTABLE
        )

        val openAppIntent = Intent(ctx, MainLauncherActivity::class.java).apply {
            action = Intent.ACTION_VIEW
            data = Uri.parse("${BuildConfig.BASE_URL}/api/dashboard.php?tds_apk=2&alarm_action=$alarmType")
            flags = Intent.FLAG_ACTIVITY_NEW_TASK or Intent.FLAG_ACTIVITY_CLEAR_TOP
        }
        val contentPi = PendingIntent.getActivity(
            ctx,
            7101,
            openAppIntent,
            PendingIntent.FLAG_UPDATE_CURRENT or PendingIntent.FLAG_IMMUTABLE
        )

        val snoozeIntent = Intent(ctx, AlarmActionReceiver::class.java).apply {
            action = AlarmActionReceiver.ACTION_SNOOZE
            putExtra("alarm_type", alarmType)
            putExtra("minutes", 10)
        }
        val snoozePi = PendingIntent.getBroadcast(
            ctx,
            7102,
            snoozeIntent,
            PendingIntent.FLAG_UPDATE_CURRENT or PendingIntent.FLAG_IMMUTABLE
        )

        val dismissIntent = Intent(ctx, AlarmActionReceiver::class.java).apply {
            action = AlarmActionReceiver.ACTION_DISMISS
        }
        val dismissPi = PendingIntent.getBroadcast(
            ctx,
            7103,
            dismissIntent,
            PendingIntent.FLAG_UPDATE_CURRENT or PendingIntent.FLAG_IMMUTABLE
        )

        val isClockOut = (alarmType == "clock_out")
        val channelId = if (isClockOut) TdsAlarmApp.CHANNEL_CLOCK_OUT else TdsAlarmApp.CHANNEL_CLOCK_IN
        val rawRes = if (isClockOut) R.raw.tds_alarm_clock_out else R.raw.tds_alarm_clock_in
        val soundUri = Uri.parse("android.resource://${ctx.packageName}/$rawRes")
        val largeIcon = BitmapFactory.decodeResource(ctx.resources, R.mipmap.ic_launcher)
        val ctaLabel = if (isClockOut) "Clock Out Now" else "Clock In Now"

        val notif = NotificationCompat.Builder(ctx, channelId)
            .setSmallIcon(R.drawable.ic_notif_bell)
            .setLargeIcon(largeIcon)
            .setContentTitle(title)
            .setContentText(body)
            .setStyle(NotificationCompat.BigTextStyle().bigText(body))
            .setCategory(NotificationCompat.CATEGORY_ALARM)
            .setPriority(NotificationCompat.PRIORITY_MAX)
            .setVisibility(NotificationCompat.VISIBILITY_PUBLIC)
            .setAutoCancel(true)
            .setOngoing(true)
            .setSound(soundUri)
            .setVibrate(TdsAlarmApp.ALARM_VIBRATION_PATTERN)
            .setColor(if (isClockOut) 0xFF1D4ED8.toInt() else 0xFFDC2626.toInt())
            .setContentIntent(contentPi)
            .setFullScreenIntent(fullScreenPi, true)
            .addAction(0, ctaLabel, contentPi)
            .addAction(0, "Snooze 10m", snoozePi)
            .addAction(0, "Dismiss", dismissPi)
            .build()

        if (Build.VERSION.SDK_INT < Build.VERSION_CODES.TIRAMISU || nm.areNotificationsEnabled()) {
            nm.notify(NOTIFICATION_ID_ALARM, notif)
        }
    }

    fun cancelActiveAlarm(ctx: Context) {
        val nm = ctx.getSystemService(Context.NOTIFICATION_SERVICE) as NotificationManager
        nm.cancel(NOTIFICATION_ID_ALARM)
    }
}
