package com.tdshitech.attendance

import android.app.KeyguardManager
import android.content.Context
import android.content.Intent
import android.media.AudioAttributes
import android.media.MediaPlayer
import android.net.Uri
import android.os.Build
import android.os.Bundle
import android.os.Handler
import android.os.Looper
import android.os.VibrationEffect
import android.os.Vibrator
import android.os.VibratorManager
import android.view.WindowManager
import android.widget.Button
import android.widget.LinearLayout
import android.widget.TextView
import androidx.appcompat.app.AppCompatActivity
import java.text.SimpleDateFormat
import java.util.Date
import java.util.Locale

class AlarmWakeActivity : AppCompatActivity() {

    private var mediaPlayer: MediaPlayer? = null
    private var vibrator: Vibrator? = null
    private val handler = Handler(Looper.getMainLooper())
    private var alarmType: String = "clock_in"

    private val autoStopRunnable = Runnable {
        stopSirenAndVibration()
    }

    private val clockTicker = object : Runnable {
        override fun run() {
            findViewById<TextView>(R.id.tvAlarmClock)?.text =
                SimpleDateFormat("hh:mm:ss a", Locale.getDefault()).format(Date())
            handler.postDelayed(this, 1000L)
        }
    }

    override fun onCreate(savedInstanceState: Bundle?) {
        super.onCreate(savedInstanceState)

        // Wake screen and display cleanly over lock screen
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.O_MR1) {
            setShowWhenLocked(true)
            setTurnScreenOn(true)
            val km = getSystemService(Context.KEYGUARD_SERVICE) as? KeyguardManager
            km?.requestDismissKeyguard(this, null)
        } else {
            @Suppress("DEPRECATION")
            window.addFlags(
                WindowManager.LayoutParams.FLAG_SHOW_WHEN_LOCKED or
                    WindowManager.LayoutParams.FLAG_TURN_SCREEN_ON or
                    WindowManager.LayoutParams.FLAG_KEEP_SCREEN_ON or
                    WindowManager.LayoutParams.FLAG_DISMISS_KEYGUARD
            )
        }
        window.addFlags(WindowManager.LayoutParams.FLAG_KEEP_SCREEN_ON)

        setContentView(R.layout.activity_alarm_wake)

        alarmType = if (intent.getStringExtra("alarm_type") == "clock_out") "clock_out" else "clock_in"
        val title = intent.getStringExtra("alarm_title") ?: if (alarmType == "clock_out") {
            "You Have Not Clocked Out Today!"
        } else {
            "You Have Not Clocked In Today!"
        }
        val body = intent.getStringExtra("alarm_body") ?: if (alarmType == "clock_out") {
            "Shift has ended. Tap below to clock out before the 7:00 PM cutoff."
        } else {
            "You have not recorded your attendance yet today. Tap below to clock in now."
        }

        val root = findViewById<LinearLayout>(R.id.alarmWakeRoot)
        val badge = findViewById<TextView>(R.id.tvAlarmBadge)
        val tvTitle = findViewById<TextView>(R.id.tvAlarmTitle)
        val tvBody = findViewById<TextView>(R.id.tvAlarmBody)
        val btnPrimary = findViewById<Button>(R.id.btnAlarmPrimary)
        val btnSnooze = findViewById<Button>(R.id.btnAlarmSnooze)
        val btnDismiss = findViewById<Button>(R.id.btnAlarmDismiss)

        if (alarmType == "clock_out") {
            root.setBackgroundColor(0xFF0C2D6B.toInt())
            badge.text = "⏰ CLOSE OF WORK ALARM"
            btnPrimary.text = "👆 CLOCK OUT NOW"
            btnPrimary.setTextColor(0xFF0C2D6B.toInt())
        } else {
            root.setBackgroundColor(0xFF7F1D1D.toInt())
            badge.text = "🚨 CLOCK-IN ALARM RINGING"
            btnPrimary.text = "👆 CLOCK IN NOW"
            btnPrimary.setTextColor(0xFF991B1B.toInt())
        }

        tvTitle.text = title
        tvBody.text = body

        btnPrimary.setOnClickListener {
            stopSirenAndVibration()
            AlarmNotificationHelper.cancelActiveAlarm(this)
            val openApp = Intent(this, MainLauncherActivity::class.java).apply {
                action = Intent.ACTION_VIEW
                data = Uri.parse("${BuildConfig.BASE_URL}/api/dashboard.php?tds_apk=2&alarm_action=$alarmType")
                flags = Intent.FLAG_ACTIVITY_NEW_TASK or Intent.FLAG_ACTIVITY_CLEAR_TOP
            }
            startActivity(openApp)
            finish()
        }

        btnSnooze.setOnClickListener {
            stopSirenAndVibration()
            AlarmNotificationHelper.cancelActiveAlarm(this)
            AlarmScheduler.scheduleSnooze(this, alarmType, 10)
            finish()
        }

        btnDismiss.setOnClickListener {
            stopSirenAndVibration()
            AlarmNotificationHelper.cancelActiveAlarm(this)
            finish()
        }

        handler.post(clockTicker)
        startSirenAndVibration()
        // Auto-stop siren after 60 seconds to protect battery
        handler.postDelayed(autoStopRunnable, 60_000L)
    }

    private val repeatPlaybackRunnable = Runnable {
        try {
            mediaPlayer?.let { mp ->
                if (!mp.isPlaying) {
                    mp.seekTo(0)
                    mp.start()
                }
            }
        } catch (_: Exception) {}
    }

    private fun startSirenAndVibration() {
        try {
            val rawRes = if (alarmType == "clock_out") R.raw.tds_alarm_clock_out else R.raw.tds_alarm_clock_in
            val afd = resources.openRawResourceFd(rawRes)
            mediaPlayer = MediaPlayer().apply {
                setAudioAttributes(
                    AudioAttributes.Builder()
                        .setUsage(AudioAttributes.USAGE_ALARM)
                        .setContentType(AudioAttributes.CONTENT_TYPE_SPEECH)
                        .build()
                )
                setDataSource(afd.fileDescriptor, afd.startOffset, afd.length)
                afd.close()
                isLooping = false
                setVolume(1.0f, 1.0f)
                setOnCompletionListener {
                    // Brief polite 2-second breath before repeating the spoken voice reminder
                    handler.postDelayed(repeatPlaybackRunnable, 2000L)
                }
                prepare()
                start()
            }
        } catch (_: Exception) {}

        try {
            vibrator = if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.S) {
                val vm = getSystemService(Context.VIBRATOR_MANAGER_SERVICE) as VibratorManager
                vm.defaultVibrator
            } else {
                @Suppress("DEPRECATION")
                getSystemService(Context.VIBRATOR_SERVICE) as Vibrator
            }
            val pattern = longArrayOf(0, 450, 250, 450, 1400)
            if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.O) {
                vibrator?.vibrate(VibrationEffect.createWaveform(pattern, 0))
            } else {
                @Suppress("DEPRECATION")
                vibrator?.vibrate(pattern, 0)
            }
        } catch (_: Exception) {}
    }

    private fun stopSirenAndVibration() {
        handler.removeCallbacks(autoStopRunnable)
        handler.removeCallbacks(repeatPlaybackRunnable)
        try {
            mediaPlayer?.stop()
            mediaPlayer?.release()
        } catch (_: Exception) {}
        mediaPlayer = null
        try {
            vibrator?.cancel()
        } catch (_: Exception) {}
    }

    override fun onDestroy() {
        handler.removeCallbacks(clockTicker)
        stopSirenAndVibration()
        super.onDestroy()
    }
}
