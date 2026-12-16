package com.tdshitech.attendance

import android.content.Context

object AlarmPrefs {
    private const val PREFS_NAME = "tds_native_alarm_prefs"
    private const val KEY_TOKEN = "device_token"
    private const val KEY_STAFF_ID = "staff_id"
    private const val KEY_STAFF_NAME = "staff_name"
    private const val KEY_ENABLED = "schedule_enabled"
    private const val KEY_WEEKDAYS_ONLY = "weekdays_only"
    private const val KEY_CLOCK_IN_TIMES = "clock_in_times"
    private const val KEY_CLOCK_OUT_TIMES = "clock_out_times"

    private fun prefs(ctx: Context) = ctx.getSharedPreferences(PREFS_NAME, Context.MODE_PRIVATE)

    fun savePairing(ctx: Context, token: String, staffId: String, staffName: String) {
        prefs(ctx).edit()
            .putString(KEY_TOKEN, token)
            .putString(KEY_STAFF_ID, staffId)
            .putString(KEY_STAFF_NAME, staffName)
            .apply()
    }

    fun clearPairing(ctx: Context) {
        prefs(ctx).edit()
            .remove(KEY_TOKEN)
            .remove(KEY_STAFF_ID)
            .remove(KEY_STAFF_NAME)
            .apply()
    }

    fun getToken(ctx: Context): String? = prefs(ctx).getString(KEY_TOKEN, null)?.takeIf { it.isNotBlank() }
    fun getStaffId(ctx: Context): String = prefs(ctx).getString(KEY_STAFF_ID, "") ?: ""
    fun getStaffName(ctx: Context): String = prefs(ctx).getString(KEY_STAFF_NAME, "Staff Member") ?: "Staff Member"
    fun isPaired(ctx: Context): Boolean = getToken(ctx) != null

    fun saveSchedule(
        ctx: Context,
        enabled: Boolean,
        weekdaysOnly: Boolean,
        clockInTimes: List<String>,
        clockOutTimes: List<String>
    ) {
        prefs(ctx).edit()
            .putBoolean(KEY_ENABLED, enabled)
            .putBoolean(KEY_WEEKDAYS_ONLY, weekdaysOnly)
            .putString(KEY_CLOCK_IN_TIMES, clockInTimes.joinToString(","))
            .putString(KEY_CLOCK_OUT_TIMES, clockOutTimes.joinToString(","))
            .apply()
    }

    fun isEnabled(ctx: Context): Boolean = prefs(ctx).getBoolean(KEY_ENABLED, true)
    fun isWeekdaysOnly(ctx: Context): Boolean = prefs(ctx).getBoolean(KEY_WEEKDAYS_ONLY, true)

    fun getClockInTimes(ctx: Context): List<String> {
        val raw = prefs(ctx).getString(KEY_CLOCK_IN_TIMES, "08:00,08:15,08:30") ?: "08:00,08:15,08:30"
        return raw.split(",").map { it.trim() }.filter { it.matches(Regex("^\\d{1,2}:\\d{2}$")) }
            .ifEmpty { listOf("08:00", "08:15", "08:30") }
    }

    fun getClockOutTimes(ctx: Context): List<String> {
        val raw = prefs(ctx).getString(KEY_CLOCK_OUT_TIMES, "17:05,17:15,17:30") ?: "17:05,17:15,17:30"
        return raw.split(",").map { it.trim() }.filter { it.matches(Regex("^\\d{1,2}:\\d{2}$")) }
            .ifEmpty { listOf("17:05", "17:15", "17:30") }
    }
}
