# TDS Attendance System — Native Android App (`TDS_Attendance.apk` v2)

This directory hosts the compiled Android Application Package (**TDS_Attendance.apk**) served automatically at `/api/download_app.php`.

## What's Inside v2 (`android-app/`)
- **Full-Screen Chrome TWA (`com.tdshitech.attendance`)**: Opens the live cloud app (`https://attendance-system-delta-five.vercel.app`) with **100% compatibility** for WebAuthn Fingerprint/Biometrics, Face Recognition Camera, GPS Geofencing, and instant cloud updates.
- **Built-In Loud Native Alarm Engine (`AlarmManager` + `IMPORTANCE_HIGH` Channel)**:
  - Automatically creates the **`TDS Urgent Attendance Alarms`** channel (`IMPORTANCE_HIGH`, `USAGE_ALARM`, bundled loud siren `tds_alarm_ringtone.wav`) on install — **zero manual phone settings required!**
  - Wakes the lock screen with a full-screen red/blue alarm screen (**Clock In/Out Now**, **Snooze 10m**, **Dismiss**) and pops heads-up banners over any app if the staff member has not yet clocked in/out.
- **Zero Impact on Other Platforms**: Windows/Mac/Desktop browsers, iPhone/iPad Safari PWA ("Add to Home Screen"), and Android Chrome PWA continue working identically.

## How to Build Automatically in the Cloud (Free via GitHub Actions — 90 Seconds)
1. In your GitHub repository (`Solo-Da-G/attendance_system`), go to **Settings → Secrets and variables → Actions → New repository secret**.
2. Add these secrets using the values from `asset/app/signing-key-info.txt`:
   - `TDS_KEYSTORE_PASSWORD` = your keystore password
   - `TDS_KEY_PASSWORD` = your key password (same if identical)
   - `TDS_KEY_ALIAS` = `tds-attendance-key`
3. Push your changes to `main` (or open **GitHub → Actions → Build TDS Attendance Android APK → Run workflow**).
4. GitHub Actions automatically compiles, signs with your exact production keystore (`CE:EE:76:...`), uploads `TDS_Attendance.apk` as a downloadable artifact, **and commits the signed APK straight to `asset/app/TDS_Attendance.apk`** so Vercel serves it immediately at `/api/download_app.php`!
