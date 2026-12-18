<?php
/**
 * NATIVE ANDROID ALARM ENGINE API — TDS Attendance System
 *
 * Strictly additive endpoint used ONLY by the native Android APK (com.tdshitech.attendance).
 * Does NOT affect desktop browsers, iPhones (Safari PWA), or Android Chrome Web Push.
 *
 * Actions:
 *  - GET  ?action=issue_token  : Requires logged-in staff session; issues/returns a persistent device token + schedule
 *  - GET  ?action=status       : Token-authenticated (no browser cookies needed); returns live clock-in/out status & alarm schedule
 *  - POST action=register_fcm  : Optional hook to attach a Firebase FCM token to the device record
 *  - POST action=revoke        : Revokes a device token on logout
 */

include(__DIR__ . "/includes/config.php");

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate');

// Auto-create native mobile device registry table
$conn->query("CREATE TABLE IF NOT EXISTS `mobile_alarm_devices` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `staff_id` VARCHAR(50) NOT NULL,
    `device_token` VARCHAR(128) NOT NULL,
    `fcm_token` VARCHAR(255) NULL,
    `device_name` VARCHAR(150) NULL,
    `app_version` VARCHAR(40) NULL,
    `last_seen_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY `uniq_device_token` (`device_token`),
    INDEX `idx_mobile_staff` (`staff_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

function tds_mobile_get_schedule(mysqli $conn): array
{
    $enabled  = get_system_setting($conn, 'reminder_enabled', '1') === '1';
    $weekdays = get_system_setting($conn, 'reminder_weekdays_only', '1') === '1';
    $inRaw    = get_system_setting($conn, 'reminder_clock_in_times', '08:00,08:15,08:30');
    $outRaw   = get_system_setting($conn, 'reminder_clock_out_times', '17:05,17:15,17:30');

    $parse = function (string $s): array {
        return array_values(array_filter(array_map('trim', explode(',', $s)), function ($t) {
            return preg_match('/^\d{1,2}:\d{2}$/', $t) === 1;
        }));
    };

    return [
        'enabled'         => $enabled,
        'weekdays_only'   => $weekdays,
        'clock_in_times'  => $parse($inRaw) ?: ['08:00', '08:15', '08:30'],
        'clock_out_times' => $parse($outRaw) ?: ['17:05', '17:15', '17:30'],
        'server_time'     => date('H:i'),
        'server_date'     => date('Y-m-d'),
        'day_of_week'     => (int)date('N'), // 1=Mon .. 7=Sun
    ];
}

function tds_mobile_extract_token(array $body): string
{
    $authHeader = $_SERVER['HTTP_AUTHORIZATION'] ?? ($_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '');
    if (preg_match('/Bearer\s+([a-zA-Z0-9_\-\.]+)/i', $authHeader, $m)) {
        return trim($m[1]);
    }
    $tok = trim((string)($_GET['token'] ?? ($body['token'] ?? '')));
    return preg_replace('/[^a-zA-Z0-9_\-]/', '', $tok);
}

$raw  = file_get_contents('php://input');
$data = json_decode($raw, true);
if (!is_array($data)) {
    $data = $_POST;
}
$action = trim((string)($_GET['action'] ?? ($data['action'] ?? 'status')));

// ── 1. ISSUE PERSISTENT DEVICE TOKEN (Called once from logged-in dashboard inside Android APK) ──
if ($action === 'issue_token') {
    if (empty($_SESSION['staff_id'])) {
        http_response_code(401);
        echo json_encode(['status' => 'error', 'message' => 'Staff login required to pair native alarm engine.']);
        exit;
    }

    $staffId   = (string)$_SESSION['staff_id'];
    $staffName = (string)($_SESSION['staff_name'] ?? 'Staff Member');
    $ua        = substr((string)($_SERVER['HTTP_USER_AGENT'] ?? 'Android APK'), 0, 140);
    $appVer    = substr(trim((string)($_GET['v'] ?? ($data['app_version'] ?? '2.0.0'))), 0, 35);

    try {
        $token = bin2hex(random_bytes(32));
    } catch (Throwable $e) {
        $token = hash('sha256', uniqid($staffId, true) . mt_rand());
    }

    $stmt = $conn->prepare("INSERT INTO `mobile_alarm_devices` (staff_id, device_token, device_name, app_version) VALUES (?, ?, ?, ?)");
    if (!$stmt) {
        http_response_code(500);
        echo json_encode(['status' => 'error', 'message' => 'Could not create device pairing token.']);
        exit;
    }
    $stmt->bind_param("ssss", $staffId, $token, $ua, $appVer);
    $ok = $stmt->execute();
    $stmt->close();

    if (!$ok) {
        http_response_code(500);
        echo json_encode(['status' => 'error', 'message' => 'Failed to save device token.']);
        exit;
    }

    // Keep at most the 5 most recent tokens per staff member to avoid unbounded growth
    $conn->query("DELETE FROM `mobile_alarm_devices` WHERE staff_id = '" . $conn->real_escape_string($staffId) . "' AND id NOT IN (SELECT id FROM (SELECT id FROM `mobile_alarm_devices` WHERE staff_id = '" . $conn->real_escape_string($staffId) . "' ORDER BY id DESC LIMIT 5) t)");

    echo json_encode([
        'status'     => 'success',
        'token'      => $token,
        'staff_id'   => $staffId,
        'staff_name' => $staffName,
        'schedule'   => tds_mobile_get_schedule($conn),
    ]);
    exit;
}

// ── 2. BACKGROUND ALARM STATUS & SCHEDULE CHECK (Called by Android AlarmManager / WorkManager) ──
if ($action === 'status') {
    $token = tds_mobile_extract_token($data);
    if ($token === '') {
        http_response_code(401);
        echo json_encode(['status' => 'error', 'message' => 'Missing device token.']);
        exit;
    }

    $st = $conn->prepare("SELECT id, staff_id FROM `mobile_alarm_devices` WHERE device_token = ? LIMIT 1");
    if (!$st) {
        http_response_code(500);
        echo json_encode(['status' => 'error', 'message' => 'Database error.']);
        exit;
    }
    $st->bind_param("s", $token);
    $st->execute();
    $dev = $st->get_result()->fetch_assoc();
    $st->close();

    if (!$dev) {
        http_response_code(401);
        echo json_encode(['status' => 'unauthorized', 'message' => 'Device token invalid or revoked.']);
        exit;
    }

    $staffId = (string)$dev['staff_id'];
    $devId   = (int)$dev['id'];
    $conn->query("UPDATE `mobile_alarm_devices` SET last_seen_at = NOW() WHERE id = {$devId}");

    // Verify staff still active
    $staffName = 'Staff Member';
    $sChk = $conn->prepare("SELECT full_name FROM staff WHERE staff_id = ? AND deleted_at IS NULL LIMIT 1");
    if ($sChk) {
        $sChk->bind_param("s", $staffId);
        $sChk->execute();
        $sRow = $sChk->get_result()->fetch_assoc();
        $sChk->close();
        if (!$sRow) {
            echo json_encode(['status' => 'inactive', 'message' => 'Staff account inactive.']);
            exit;
        }
        $staffName = $sRow['full_name'] ?: $staffName;
    }

    $today      = date('Y-m-d');
    $clockedIn  = false;
    $clockedOut = false;
    $clockInStr = null;

    $att = $conn->prepare("SELECT clock_in, clock_out FROM attendance WHERE staff_id = ? AND DATE(clock_in) = ? ORDER BY id DESC LIMIT 1");
    if ($att) {
        $att->bind_param("ss", $staffId, $today);
        $att->execute();
        $rec = $att->get_result()->fetch_assoc();
        $att->close();
        if ($rec) {
            $clockedIn  = true;
            $clockedOut = !empty($rec['clock_out']);
            $clockInStr = date('h:i A', strtotime($rec['clock_in']));
        }
    }

    $sched       = tds_mobile_get_schedule($conn);
    $holidayMode = is_company_holiday_active($conn);
    $leaveStatus = get_staff_leave_status($conn, $staffId);
    if ($holidayMode || !empty($leaveStatus['disabled'])) {
        // Native Android APK v2.1 reads schedule.enabled and stays 100% silent on holidays & leave!
        $sched['enabled'] = false;
    }

    echo json_encode([
        'status'        => 'success',
        'staff_id'      => $staffId,
        'staff_name'    => $staffName,
        'clocked_in'    => $clockedIn,
        'clocked_out'   => $clockedOut,
        'clock_in_time' => $clockInStr,
        'holiday_mode'  => $holidayMode,
        'on_leave'      => !empty($leaveStatus['disabled']),
        'schedule'      => $sched,
    ]);
    exit;
}

// ── 3. OPTIONAL FCM TOKEN REGISTRATION (Ready for future Firebase Cloud Messaging activation) ──
if ($action === 'register_fcm') {
    $token    = tds_mobile_extract_token($data);
    $fcmToken = trim((string)($data['fcm_token'] ?? ''));
    if ($token === '' || $fcmToken === '') {
        http_response_code(400);
        echo json_encode(['status' => 'error', 'message' => 'Missing device token or fcm_token.']);
        exit;
    }
    $upd = $conn->prepare("UPDATE `mobile_alarm_devices` SET fcm_token = ?, last_seen_at = NOW() WHERE device_token = ?");
    if ($upd) {
        $upd->bind_param("ss", $fcmToken, $token);
        $upd->execute();
        $upd->close();
    }
    echo json_encode(['status' => 'success', 'message' => 'FCM token registered.']);
    exit;
}

// ── 4. REVOKE TOKEN ON LOGOUT ──
if ($action === 'revoke') {
    $token = tds_mobile_extract_token($data);
    if ($token !== '') {
        $del = $conn->prepare("DELETE FROM `mobile_alarm_devices` WHERE device_token = ?");
        if ($del) {
            $del->bind_param("s", $token);
            $del->execute();
            $del->close();
        }
    }
    echo json_encode(['status' => 'success', 'message' => 'Device unpaired.']);
    exit;
}

echo json_encode(['status' => 'error', 'message' => 'Unsupported action']);
