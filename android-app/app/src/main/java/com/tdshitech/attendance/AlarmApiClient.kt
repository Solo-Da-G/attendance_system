package com.tdshitech.attendance

import org.json.JSONArray
import org.json.JSONObject
import java.io.BufferedReader
import java.io.InputStreamReader
import java.net.HttpURLConnection
import java.net.URL
import java.net.URLEncoder

data class MobileAlarmStatus(
    val ok: Boolean,
    val unauthorized: Boolean = false,
    val staffName: String = "Staff Member",
    val clockedIn: Boolean = false,
    val clockedOut: Boolean = false,
    val enabled: Boolean = true,
    val weekdaysOnly: Boolean = true,
    val clockInTimes: List<String> = listOf("08:00", "08:15", "08:30"),
    val clockOutTimes: List<String> = listOf("17:05", "17:15", "17:30"),
    val serverTime: String = ""
)

object AlarmApiClient {

    private fun parseTimeArray(arr: JSONArray?, fallback: List<String>): List<String> {
        if (arr == null || arr.length() == 0) return fallback
        val list = mutableListOf<String>()
        for (i in 0 until arr.length()) {
            val s = arr.optString(i, "").trim()
            if (s.matches(Regex("^\\d{1,2}:\\d{2}$"))) list.add(s)
        }
        return if (list.isEmpty()) fallback else list
    }

    fun fetchStatus(token: String): MobileAlarmStatus? {
        var conn: HttpURLConnection? = null
        return try {
            val encoded = URLEncoder.encode(token, "UTF-8")
            val url = URL("${BuildConfig.BASE_URL}/api/mobile_alarm_api.php?action=status&token=$encoded")
            conn = (url.openConnection() as HttpURLConnection).apply {
                requestMethod = "GET"
                connectTimeout = 8000
                readTimeout = 8000
                setRequestProperty("Accept", "application/json")
                setRequestProperty("Authorization", "Bearer $token")
            }

            val code = conn.responseCode
            if (code == 401) {
                return MobileAlarmStatus(ok = false, unauthorized = true)
            }
            if (code !in 200..299) return null

            val body = BufferedReader(InputStreamReader(conn.inputStream)).use { it.readText() }
            val json = JSONObject(body)
            if (json.optString("status") != "success") {
                return MobileAlarmStatus(ok = false, unauthorized = json.optString("status") == "unauthorized")
            }

            val sched = json.optJSONObject("schedule")
            MobileAlarmStatus(
                ok = true,
                staffName = json.optString("staff_name", "Staff Member"),
                clockedIn = json.optBoolean("clocked_in", false),
                clockedOut = json.optBoolean("clocked_out", false),
                enabled = sched?.optBoolean("enabled", true) ?: true,
                weekdaysOnly = sched?.optBoolean("weekdays_only", true) ?: true,
                clockInTimes = parseTimeArray(sched?.optJSONArray("clock_in_times"), listOf("08:00", "08:15", "08:30")),
                clockOutTimes = parseTimeArray(sched?.optJSONArray("clock_out_times"), listOf("17:05", "17:15", "17:30")),
                serverTime = sched?.optString("server_time", "") ?: ""
            )
        } catch (_: Exception) {
            null
        } finally {
            conn?.disconnect()
        }
    }
}
