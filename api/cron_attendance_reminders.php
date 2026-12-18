<?php
/**
 * CRON ATTENDANCE ALARM REMINDERS — TDS Attendance System
 *
 * Sends REAL background Web Push alarm notifications (RFC 8291/8292 VAPID)
 * and optional Brevo email reminders to staff who have NOT clocked in or clocked out
 * at the configured reminder times — even when the app is completely closed!
 *
 * Trigger methods:
 *  - Scheduled Cron (every 5–10 mins): GET /api/cron_attendance_reminders.php?key=<API_SECRET>
 *  - Vercel Cron Header: Authorization: Bearer <CRON_SECRET>
 *  - Admin Manual Broadcast (from Settings): ?force=1&slot=clock_in  or  ?force=1&slot=clock_out
 */

include(__DIR__ . "/includes/config.php");
require_once(__DIR__ . "/lib/WebPush.php");

header('Content-Type: application/json; charset=utf-8');

$is_cli = (php_sapi_name() === 'cli');
$auth_key = trim((string)($_GET['key'] ?? ''));
$configured_secret = defined('API_SECRET') ? API_SECRET : 'tds_cron_secret_2026';

// Also allow Vercel Cron Bearer secret
$cronHeader = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
$cronSecret = getenv('CRON_SECRET') ?: '';
$isVercelCron = ($cronSecret !== '' && $cronHeader === 'Bearer ' . $cronSecret);
$isAdmin = isset($_SESSION['role']) && in_array($_SESSION['role'], ['admin', 'super_admin'], true);

if (!$is_cli && !$isVercelCron && !$isAdmin && ($auth_key === '' || $auth_key !== $configured_secret)) {
    http_response_code(403);
    echo json_encode(['status' => 'error', 'message' => 'Forbidden']);
    exit;
}

// Auto-create tables needed for push & dedup tracking
$conn->query("CREATE TABLE IF NOT EXISTS `push_subscriptions` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `staff_id` VARCHAR(50) NOT NULL,
    `endpoint` TEXT NOT NULL,
    `p256dh` VARCHAR(255) NOT NULL,
    `auth` VARCHAR(255) NOT NULL,
    `user_agent` VARCHAR(255) NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY `uniq_staff_endpoint` (`staff_id`, `endpoint`(191))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

$conn->query("CREATE TABLE IF NOT EXISTS `reminder_dispatch_log` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `reminder_date` DATE NOT NULL,
    `slot` VARCHAR(50) NOT NULL,
    `staff_id` VARCHAR(50) NOT NULL,
    `channel` VARCHAR(30) NOT NULL DEFAULT 'push',
    `sent_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY `uniq_rem_dispatch` (`reminder_date`, `slot`, `staff_id`, `channel`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

$force        = isset($_GET['force']) && ($_GET['force'] === '1' || $_GET['force'] === 'true');
$requestedSlot= trim((string)($_GET['slot'] ?? ''));
$today        = date('Y-m-d');
$dayOfWeek    = (int)date('N'); // 1=Mon .. 7=Sun
$nowMinutes   = ((int)date('H')) * 60 + (int)date('i');

$reminderEnabled = get_system_setting($conn, 'reminder_enabled', '1') === '1';
$weekdaysOnly    = get_system_setting($conn, 'reminder_weekdays_only', '1') === '1';
$emailFallback   = get_system_setting($conn, 'reminder_email_fallback', '0') === '1';
$isHolidayMode   = is_company_holiday_active($conn);

if (!$force && $isHolidayMode) {
    $holName = get_company_holiday_name($conn);
    echo json_encode(['status' => 'skipped', 'message' => "Company Holiday Mode is active ({$holName}). All attendance alarms are paused."]);
    exit;
}

if (!$force && !$reminderEnabled) {
    echo json_encode(['status' => 'skipped', 'message' => 'Attendance reminders are disabled in Admin Settings.']);
    exit;
}

if (!$force && $weekdaysOnly && $dayOfWeek >= 6) {
    echo json_encode(['status' => 'skipped', 'message' => 'Weekend skipped (Weekdays-only mode active).']);
    exit;
}

// Parse configured HH:MM times
$parseTimes = function (string $raw, array $fallback): array {
    $out = [];
    foreach (explode(',', $raw) as $part) {
        $p = trim($part);
        if (preg_match('/^(\d{1,2}):(\d{2})$/', $p, $m)) {
            $out[] = sprintf('%02d:%02d', (int)$m[1], (int)$m[2]);
        }
    }
    return empty($out) ? $fallback : array_values(array_unique($out));
};

$clockInTimes  = $parseTimes(get_system_setting($conn, 'reminder_clock_in_times', '08:00,08:15,08:30'), ['08:00', '08:15', '08:30']);
$clockOutTimes = $parseTimes(get_system_setting($conn, 'reminder_clock_out_times', '17:05,17:15,17:30'), ['17:05', '17:15', '17:30']);

// Determine which slot(s) should fire right now
$slot = '';
$type = '';
$isFinalSlot = false;

if ($requestedSlot !== '') {
    $slot = $requestedSlot;
    $type = (stripos($requestedSlot, 'out') !== false || stripos($requestedSlot, 'evening') !== false) ? 'clock_out' : 'clock_in';
    $isFinalSlot = true;
} else {
    // Match the most recent configured slot within [target, target + 9 min] so closely spaced slots (e.g. 17:05 & 17:15) never shadow each other
    for ($idx = count($clockInTimes) - 1; $idx >= 0; $idx--) {
        $t = $clockInTimes[$idx];
        [$hh, $mm] = array_map('intval', explode(':', $t));
        $targetMin = $hh * 60 + $mm;
        if ($nowMinutes >= $targetMin && $nowMinutes <= $targetMin + 9) {
            $slot = 'clock_in_' . str_replace(':', '', $t);
            $type = 'clock_in';
            $isFinalSlot = ($idx === count($clockInTimes) - 1);
            break;
        }
    }
    if ($slot === '') {
        for ($idx = count($clockOutTimes) - 1; $idx >= 0; $idx--) {
            $t = $clockOutTimes[$idx];
            [$hh, $mm] = array_map('intval', explode(':', $t));
            $targetMin = $hh * 60 + $mm;
            if ($nowMinutes >= $targetMin && $nowMinutes <= $targetMin + 9) {
                $slot = 'clock_out_' . str_replace(':', '', $t);
                $type = 'clock_out';
                $isFinalSlot = ($idx === count($clockOutTimes) - 1);
                break;
            }
        }
    }
}

// 0. Process any due background-snoozed alarms (tapped "Snooze 10m" from phone notification tray)
$snoozeSentCount = 0;
try {
    $hasSnoozeTbl = $conn->query("SHOW TABLES LIKE 'reminder_snoozes'");
    if ($hasSnoozeTbl && $hasSnoozeTbl->num_rows > 0) {
        $dueRes = $conn->query("SELECT id, staff_id, alarm_type FROM `reminder_snoozes` WHERE sent = 0 AND wake_at <= NOW() ORDER BY id ASC LIMIT 50");
        if ($dueRes && $dueRes->num_rows > 0) {
            $snoozeRows = [];
            while ($sr = $dueRes->fetch_assoc()) $snoozeRows[] = $sr;
            foreach ($snoozeRows as $sr) {
                $sid = $sr['staff_id'];
                $sType = ($sr['alarm_type'] === 'clock_out') ? 'clock_out' : 'clock_in';
                // Skip snoozed alarm if staff is currently marked On Leave
                $lv = get_staff_leave_status($conn, (string)$sid);
                $stillPending = false;
                if (empty($lv['disabled'])) {
                    $attChk = $conn->prepare("SELECT clock_in, clock_out FROM attendance WHERE staff_id = ? AND DATE(clock_in) = ? ORDER BY id DESC LIMIT 1");
                    if ($attChk) {
                        $attChk->bind_param("ss", $sid, $today);
                        $attChk->execute();
                        $aRec = $attChk->get_result()->fetch_assoc();
                        $attChk->close();
                        $stillPending = ($sType === 'clock_in') ? empty($aRec) : (!empty($aRec) && empty($aRec['clock_out']));
                    }
                }
                if ($stillPending) {
                    $sPayload = [
                        'type'      => $sType,
                        'slot'      => 'snooze_' . $sr['id'],
                        'alarm'     => true,
                        'title'     => $sType === 'clock_out'
                            ? '🚨 SNOOZE ALARM: You Still Have Not Clocked Out!'
                            : '🚨 SNOOZE ALARM: You Still Have Not Clocked In!',
                        'body'      => $sType === 'clock_out'
                            ? 'It is ' . date('h:i A') . ' — your 10-minute snooze is up. Tap now to clock out!'
                            : 'It is ' . date('h:i A') . ' — your 10-minute snooze is up. Tap now to clock in!',
                        'icon'      => '/asset/img/icon-192.png',
                        'badge'     => '/asset/img/notif-badge-96.png',
                        'image'     => $sType === 'clock_out' ? '/asset/img/alarm-banner-out.png' : '/asset/img/alarm-banner-in.png',
                        'url'       => '/api/dashboard.php?alarm_action=' . $sType,
                        'timestamp' => time(),
                    ];
                    $sRes = TDSWebPush::sendToStaff($conn, $sid, $sPayload, ['urgency' => 'high', 'ttl' => 1800]);
                    if (($sRes['sent'] ?? 0) > 0) $snoozeSentCount++;
                }
                $mark = $conn->prepare("UPDATE `reminder_snoozes` SET sent = 1 WHERE id = ?");
                if ($mark) { $rid = (int)$sr['id']; $mark->bind_param("i", $rid); $mark->execute(); $mark->close(); }
            }
        }
    }
} catch (Throwable $t) {}

if ($slot === '') {
    echo json_encode([
        'status'          => $snoozeSentCount > 0 ? 'snooze_dispatched' : 'idle',
        'server_time'     => date('H:i'),
        'snooze_sent'     => $snoozeSentCount,
        'clock_in_times'  => $clockInTimes,
        'clock_out_times' => $clockOutTimes,
        'message'         => $snoozeSentCount > 0
            ? "Dispatched {$snoozeSentCount} snoozed alarm reminder(s) at " . date('H:i') . '.'
            : 'No scheduled reminder window active at ' . date('H:i') . '.',
    ]);
    exit;
}

// Helper: Optional Brevo Email reminder
function sendReminderEmail(string $toEmail, string $fullName, string $type, string $appUrl): bool
{
    $apiKey = getenv('BREVO_API_KEY') ?: ($_ENV['BREVO_API_KEY'] ?? ($_SERVER['BREVO_API_KEY'] ?? ''));
    if ($apiKey === '' || !filter_var($toEmail, FILTER_VALIDATE_EMAIL)) {
        return false;
    }
    $fromEmail = getenv('BREVO_FROM_EMAIL') ?: ($_ENV['BREVO_FROM_EMAIL'] ?? 'no-reply@attendance.system');
    $fromName  = getenv('BREVO_FROM_NAME') ?: ($_ENV['BREVO_FROM_NAME'] ?? 'TDS Attendance Alarm');
    $timeNow   = date('h:i A');

    if ($type === 'clock_out') {
        $subject = "🚨 Clock-Out Alarm Reminder — Please Clock Out Today ({$timeNow})";
        $heading = "You Have Not Clocked Out Yet Today!";
        $bodyTxt = "Hi {$fullName}, it is currently <strong>{$timeNow}</strong> and our records show you clocked in today but have not yet clocked out. Please clock out before 7:00 PM so your work hours are recorded accurately.";
        $btnTxt  = "Clock Out Now";
        $color   = "#2563eb";
    } else {
        $subject = "🚨 Clock-In Alarm Reminder — You Have Not Clocked In Today ({$timeNow})";
        $heading = "You Have Not Clocked In Today!";
        $bodyTxt = "Hi {$fullName}, it is currently <strong>{$timeNow}</strong> and you have not clocked in yet today. Tap the button below to record your attendance immediately.";
        $btnTxt  = "Clock In Now";
        $color   = "#dc2626";
    }

    $html = "<div style='font-family:Arial,sans-serif;max-width:520px;margin:0 auto;padding:24px;border:2px solid {$color};border-radius:14px;'>
        <h2 style='color:{$color};margin-top:0;'>⏰ {$heading}</h2>
        <p style='color:#334155;font-size:15px;line-height:1.6;'>{$bodyTxt}</p>
        <p style='text-align:center;margin:24px 0;'>
            <a href='{$appUrl}' style='display:inline-block;background:{$color};color:#fff;text-decoration:none;padding:12px 24px;border-radius:10px;font-weight:bold;font-size:15px;'>👆 {$btnTxt}</a>
        </p>
        <p style='color:#94a3b8;font-size:12px;margin-bottom:0;'>TDS Attendance System — Automated Attendance Alarm</p>
    </div>";

    $ch = curl_init('https://api.brevo.com/v3/smtp/email');
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 4,
        CURLOPT_TIMEOUT        => 8,
        CURLOPT_POSTFIELDS     => json_encode([
            'sender'      => ['email' => $fromEmail, 'name' => $fromName],
            'to'          => [['email' => $toEmail, 'name' => $fullName]],
            'subject'     => $subject,
            'htmlContent' => $html,
        ]),
        CURLOPT_HTTPHEADER     => [
            'accept: application/json',
            'api-key: ' . $apiKey,
            'content-type: application/json',
        ],
    ]);
    curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return ($code >= 200 && $code < 300);
}

// Fetch target staff list (automatically excludes staff marked On Leave / clocking_disabled = 1)
$hasLeaveCol = function_exists('db_has_column') && db_has_column($conn, 'staff', 'clocking_disabled');
$leaveFilterSql = $hasLeaveCol ? " AND COALESCE(s.clocking_disabled, 0) = 0 " : "";

$targets = [];
if ($type === 'clock_in') {
    $sql = "SELECT s.id, s.staff_id, s.full_name, s.email, s.branch
            FROM staff s
            WHERE s.deleted_at IS NULL {$leaveFilterSql}
              AND s.staff_id NOT IN (
                  SELECT DISTINCT a.staff_id
                  FROM attendance a
                  WHERE DATE(a.clock_in) = ?
              )";
    $st = $conn->prepare($sql);
    if ($st) {
        $st->bind_param("s", $today);
        $st->execute();
        $res = $st->get_result();
        while ($r = $res->fetch_assoc()) $targets[] = $r;
        $st->close();
    }
    $title = "🚨 ALARM: You Have Not Clocked In Today!";
    $body  = "It is " . date('h:i A') . " and you haven't clocked in yet. Tap immediately to punch your attendance!";
} else {
    $sql = "SELECT DISTINCT s.id, s.staff_id, s.full_name, s.email, s.branch
            FROM staff s
            JOIN attendance a ON s.staff_id = a.staff_id
            WHERE s.deleted_at IS NULL {$leaveFilterSql}
              AND DATE(a.clock_in) = ?
              AND a.clock_out IS NULL";
    $st = $conn->prepare($sql);
    if ($st) {
        $st->bind_param("s", $today);
        $st->execute();
        $res = $st->get_result();
        while ($r = $res->fetch_assoc()) $targets[] = $r;
        $st->close();
    }
    $title = "🚨 ALARM: You Have Not Clocked Out Today!";
    $body  = "It is " . date('h:i A') . " (close of work). Please clock out now before the 7:00 PM cutoff!";
}

$scheme  = (function_exists('is_https_request') && is_https_request()) ? 'https' : 'http';
$rawHost = (string)($_SERVER['HTTP_HOST'] ?? 'localhost');
$host    = preg_replace('/[^a-zA-Z0-9.\-:]/', '', $rawHost) ?: 'localhost';
$appUrl  = $scheme . '://' . $host . '/api/dashboard.php?alarm_action=' . $type;

$results = [
    'slot'              => $slot,
    'type'              => $type,
    'force'             => $force,
    'target_count'      => count($targets),
    'push_sent_devices' => 0,
    'push_sent_staff'   => 0,
    'push_failed'       => 0,
    'email_sent'        => 0,
    'already_notified'  => 0,
    'no_device_count'   => 0,
    'push_errors'       => [],
];

// 1. Filter out staff already notified for this push slot today (unless force=1) in ONE query
$alreadyPushMap = [];
if (!$force && !empty($targets)) {
    $chk = $conn->prepare("SELECT staff_id FROM `reminder_dispatch_log` WHERE reminder_date = ? AND slot = ? AND channel = 'push'");
    if ($chk) {
        $chk->bind_param("ss", $today, $slot);
        $chk->execute();
        $rChk = $chk->get_result();
        while ($row = $rChk->fetch_assoc()) {
            $alreadyPushMap[$row['staff_id']] = true;
        }
        $chk->close();
    }
}

$pendingStaffIds = [];
$pendingTargets  = [];
foreach ($targets as $staff) {
    $sid = $staff['staff_id'];
    if (!$force && isset($alreadyPushMap[$sid])) {
        $results['already_notified']++;
        continue;
    }
    $pendingStaffIds[] = $sid;
    $pendingTargets[]  = $staff;
}

// 2. Fire ALL Web Push notifications simultaneously in parallel (~0.5s total for 30+ devices!)
$bannerImage = ($type === 'clock_out') ? '/asset/img/alarm-banner-out.png' : '/asset/img/alarm-banner-in.png';
$pushPayload = [
    'type'      => $type,
    'slot'      => $slot,
    'alarm'     => true,
    'title'     => $title,
    'body'      => $body,
    'icon'      => '/asset/img/icon-192.png',
    'badge'     => '/asset/img/notif-badge-96.png',
    'image'     => $bannerImage,
    'url'       => '/api/dashboard.php?alarm_action=' . $type,
    'timestamp' => time(),
];

$slotTopic = 'tds-' . substr(preg_replace('/[^a-zA-Z0-9_-]/', '', $slot), 0, 24);
$batchPushResults = !empty($pendingStaffIds)
    ? TDSWebPush::sendBatchToStaffIds($conn, $pendingStaffIds, $pushPayload, [
        'urgency' => 'high',
        'ttl'     => 3600,
        'topic'   => $slotTopic,
    ])
    : [];

foreach ($pendingTargets as $staff) {
    $sid = $staff['staff_id'];
    $pushRes = $batchPushResults[$sid] ?? ['devices' => 0, 'sent' => 0, 'failed' => 0, 'errors' => []];

    if ($pushRes['devices'] === 0) {
        $results['no_device_count']++;
    }
    if ($pushRes['sent'] > 0) {
        $results['push_sent_staff']++;
        $results['push_sent_devices'] += $pushRes['sent'];
        if (!$force) {
            $ins = $conn->prepare("INSERT IGNORE INTO `reminder_dispatch_log` (reminder_date, slot, staff_id, channel) VALUES (?, ?, ?, 'push')");
            if ($ins) { $ins->bind_param("sss", $today, $slot, $sid); $ins->execute(); $ins->close(); }
        }
    } else {
        $results['push_failed'] += $pushRes['failed'];
        if (!empty($pushRes['errors'])) {
            foreach ($pushRes['errors'] as $errStr) {
                $results['push_errors'][] = $sid . ': ' . $errStr;
            }
        }
    }

    // Optional Brevo Email fallback: send at most ONCE per type (clock_in/clock_out) per day to avoid spam
    if ($emailFallback && !empty($staff['email']) && ($pushRes['sent'] === 0 || $isFinalSlot)) {
        $emailSlotKey = $type . '_email_daily';
        $canEmail = true;
        if (!$force) {
            $chkE = $conn->prepare("SELECT id FROM `reminder_dispatch_log` WHERE reminder_date = ? AND slot = ? AND staff_id = ? AND channel = 'email' LIMIT 1");
            if ($chkE) {
                $chkE->bind_param("sss", $today, $emailSlotKey, $sid);
                $chkE->execute();
                $canEmail = ($chkE->get_result()->num_rows === 0);
                $chkE->close();
            }
        }
        if ($canEmail && sendReminderEmail($staff['email'], $staff['full_name'] ?: $sid, $type, $appUrl)) {
            $results['email_sent']++;
            if (!$force) {
                $insE = $conn->prepare("INSERT IGNORE INTO `reminder_dispatch_log` (reminder_date, slot, staff_id, channel) VALUES (?, ?, ?, 'email')");
                if ($insE) { $insE->bind_param("sss", $today, $emailSlotKey, $sid); $insE->execute(); $insE->close(); }
            }
        }
    }
}

// Log reminder execution in audit log
try {
    $detail = "Attendance alarm ({$slot}) executed. Unclocked: {$results['target_count']}, Push sent: {$results['push_sent_staff']} staff ({$results['push_sent_devices']} devices), Email sent: {$results['email_sent']}.";
    $audit = $conn->prepare("INSERT INTO `audit_log` (staff_id, full_name, event_type, event_detail, ip_address) VALUES ('system', 'System Cron', 'attendance_reminder', ?, '127.0.0.1')");
    if ($audit) {
        $audit->bind_param("s", $detail);
        $audit->execute();
        $audit->close();
    }
} catch (Throwable $t) {}

echo json_encode([
    'status'    => 'success',
    'timestamp' => date('Y-m-d H:i:s'),
    'title'     => $title,
    'body'      => $body,
    'data'      => $results,
], JSON_PRETTY_PRINT);
