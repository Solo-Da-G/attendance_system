package com.tdshitech.attendance

import android.net.Uri
import android.os.Bundle
import com.google.androidbrowserhelper.trusted.LauncherActivity

class MainLauncherActivity : LauncherActivity() {

    override fun onCreate(savedInstanceState: Bundle?) {
        super.onCreate(savedInstanceState)
        if (AlarmPrefs.isPaired(this)) {
            AlarmScheduler.ensurePeriodicScheduleSync(this)
            AlarmScheduler.rescheduleAll(this)
        }
    }

    override fun getLaunchingUrl(): Uri {
        val incoming = intent?.data
        if (incoming != null && incoming.scheme == "https" &&
            incoming.host == "attendance-system-delta-five.vercel.app"
        ) {
            return if (incoming.getQueryParameter("tds_apk") == null) {
                incoming.buildUpon().appendQueryParameter("tds_apk", "2").build()
            } else {
                incoming
            }
        }
        val base = super.getLaunchingUrl()
        return if (AlarmPrefs.isPaired(this)) {
            base.buildUpon().appendQueryParameter("native_paired", "1").build()
        } else {
            base
        }
    }
}
