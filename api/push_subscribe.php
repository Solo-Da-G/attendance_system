<?php
/**
 * PUSH SUBSCRIBE & VAPID CONFIG — TDS Attendance System
 *
 * Handles:
 *  - GET  ?action=vapid_public_key : Returns the real P-256 VAPID public key + configured reminder schedule
 *  - GET  ?action=check_status     : Returns current staff clock-in/out status & active alarm schedule (used by SW & Dashboard)
 *  - POST action=subscribe         : Saves browser/PWA Web Push subscription to push_subscriptions
 *  - POST action=unsubscribe       : Removes subscription
 *  - POST action=test_self         : Sends an immediate real Web Push alarm to the current user's registered devices
 */

include(__DIR__ . "/includes/config.php");
require_once(__DIR__ . "/lib/WebPush.php");

header('Content-Type: application/json; charset=utf-8');

// Auto-create push_subscriptions table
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

$raw  = file_get_contents('php://input');
$data = json_decode($raw, true);
if (!is_array($data)) {
    $data = $_POST;
}

$action = trim((string)($_GET['action'] ?? ($data['action'] ?? 'subscribe')));

// Helper: load configured alarm schedule
function tds_get_reminder_schedule(mysqli $conn): array
{
    $enabled     = get_system_setting($conn, 'reminder_enabled', '1') === '1';
    $weekdays    = get_system_setting($conn, 'reminder_weekdays_only', '1') === '1';
    $inRaw       = get_system_setting($conn, 'reminder_clock_in_times', '08:00,08:15,08:30');
    $outRaw      = get_system_setting($conn, 'reminder_clock_out_times', '17:05,17:15,17:30');

    $parse = function (string $s): array {
        return array_values(array_filter(array_map('trim', explode(',', $s)), function ($t) {
            return preg_match('/^\d{2}:\d{2}$/', $t) === 1;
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

// ── GET VAPID PUBLIC KEY (available to authenticated staff & admin) ────
if ($action === 'vapid_public_key') {
    if (!isset($_SESSION['staff_id']) && !isset($_SESSION['admin_id'])) {
        http_response_code(401);
        echo json_encode(['status' => 'error', 'message' => 'Not authenticated']);
        exit;
    }

    try {
        $vapid = TDSWebPush::getVapidKeys($conn);
        $user_id = $_SESSION['staff_id'] ?? ('admin_' . ($_SESSION['admin_id'] ?? '1'));
        $subCount = 0;
        $st = $conn->prepare("SELECT COUNT(*) AS c FROM `push_subscriptions` WHERE staff_id = ?");
        if ($st) {
            $st->bind_param("s", $user_id);
            $st->execute();
            $subCount = (int)($st->get_result()->fetch_assoc()['c'] ?? 0);
            $st->close();
        }
        echo json_encode([
            'status'          => 'success',
            'public_key'      => $vapid['public_key'],
            'subscribed_count'=> $subCount,
            'schedule'        => tds_get_reminder_schedule($conn),
        ]);
    } catch (Throwable $e) {
        http_response_code(500);
        echo json_encode(['status' => 'error', 'message' => 'VAPID setup error: ' . $e->getMessage()]);
    }
    exit;
}

if (!isset($_SESSION['staff_id']) && !isset($_SESSION['admin_id'])) {
    http_response_code(401);
    echo json_encode(['status' => 'error', 'message' => 'Not authenticated']);
    exit;
}

$user_id = $_SESSION['staff_id'] ?? ('admin_' . ($_SESSION['admin_id'] ?? '1'));

// ── CHECK LIVE CLOCK STATUS (Used by Service Worker & Dashboard) ───────
if ($action === 'check_status') {
    $isStaff      = !empty($_SESSION['staff_id']);
    $clockedIn    = false;
    $clockedOut   = false;
    $clockInStr   = null;
    $holidayMode  = is_company_holiday_active($conn);
    $holidayName  = get_company_holiday_name($conn);
    $leaveStatus  = $isStaff ? get_staff_leave_status($conn, (string)$_SESSION['staff_id']) : ['disabled' => false, 'reason' => ''];

    if ($isStaff) {
        $today = date('Y-m-d');
        $st = $conn->prepare("SELECT clock_in, clock_out FROM attendance WHERE staff_id = ? AND DATE(clock_in) = ? ORDER BY id DESC LIMIT 1");
        if ($st) {
            $st->bind_param("ss", $_SESSION['staff_id'], $today);
            $st->execute();
            $rec = $st->get_result()->fetch_assoc();
            $st->close();
            if ($rec) {
                $clockedIn  = true;
                $clockedOut = !empty($rec['clock_out']);
                $clockInStr = date('h:i A', strtotime($rec['clock_in']));
            }
        }
    }

    $sched = tds_get_reminder_schedule($conn);
    if ($holidayMode || !empty($leaveStatus['disabled'])) {
        $sched['enabled'] = false;
    }

    echo json_encode([
        'status'        => 'success',
        'is_staff'      => $isStaff,
        'clocked_in'    => $clockedIn,
        'clocked_out'   => $clockedOut,
        'clock_in_time' => $clockInStr,
        'holiday_mode'  => $holidayMode,
        'holiday_name'  => $holidayName,
        'on_leave'      => !empty($leaveStatus['disabled']),
        'leave_reason'  => $leaveStatus['reason'] ?? '',
        'schedule'      => $sched,
    ]);
    exit;
}

// ── SUBSCRIBE DEVICE TO WEB PUSH ───────────────────────────────────────
if ($action === 'subscribe') {
    $sub      = $data['subscription'] ?? [];
    $endpoint = trim((string)($sub['endpoint'] ?? ''));
    $keys     = $sub['keys'] ?? [];
    $p256dh   = trim((string)($keys['p256dh'] ?? ''));
    $auth     = trim((string)($keys['auth'] ?? ''));
    $ua       = substr($_SERVER['HTTP_USER_AGENT'] ?? '', 0, 250);

    if ($endpoint === '' || $p256dh === '' || $auth === '') {
        echo json_encode(['status' => 'error', 'message' => 'Invalid push subscription payload (missing endpoint/p256dh/auth).']);
        exit;
    }

    // Bind this browser/device endpoint exclusively to the currently logged-in user
    $clean = $conn->prepare("DELETE FROM `push_subscriptions` WHERE endpoint = ? AND staff_id <> ?");
    if ($clean) {
        $clean->bind_param("ss", $endpoint, $user_id);
        $clean->execute();
        $clean->close();
    }

    // If pushsubscriptionchange rotated the endpoint, remove the stale old endpoint too
    $oldEndpoint = trim((string)($data['old_endpoint'] ?? ''));
    if ($oldEndpoint !== '' && $oldEndpoint !== $endpoint) {
        $rmOld = $conn->prepare("DELETE FROM `push_subscriptions` WHERE endpoint = ? AND staff_id = ?");
        if ($rmOld) {
            $rmOld->bind_param("ss", $oldEndpoint, $user_id);
            $rmOld->execute();
            $rmOld->close();
        }
    }

    $stmt = $conn->prepare("INSERT INTO `push_subscriptions` (staff_id, endpoint, p256dh, auth, user_agent) VALUES (?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE p256dh = VALUES(p256dh), auth = VALUES(auth), user_agent = VALUES(user_agent), updated_at = NOW()");
    if ($stmt) {
        $stmt->bind_param("sssss", $user_id, $endpoint, $p256dh, $auth, $ua);
        $ok = $stmt->execute();
        $stmt->close();
        if ($ok) {
            echo json_encode(['status' => 'success', 'message' => '🔔 Alarm reminders registered on this device! You will now be alerted even when the app is closed.']);
            exit;
        }
    }

    echo json_encode(['status' => 'error', 'message' => 'Failed to save subscription: ' . $conn->error]);
    exit;
}

// ── UNSUBSCRIBE DEVICE ─────────────────────────────────────────────────
if ($action === 'unsubscribe') {
    $endpoint = trim((string)($data['endpoint'] ?? ''));
    if ($endpoint !== '') {
        $stmt = $conn->prepare("DELETE FROM `push_subscriptions` WHERE staff_id = ? AND endpoint = ?");
        if ($stmt) {
            $stmt->bind_param("ss", $user_id, $endpoint);
            $stmt->execute();
            $stmt->close();
        }
    }
    echo json_encode(['status' => 'success', 'message' => 'Reminders disabled on this device.']);
    exit;
}

// ── SERVER-SIDE BACKGROUND SNOOZE (works even when app is closed) ──────
if ($action === 'snooze') {
    $type    = ($data['type'] ?? 'clock_in') === 'clock_out' ? 'clock_out' : 'clock_in';
    $minutes = max(1, min(60, (int)($data['minutes'] ?? 10)));
    $wakeAt  = date('Y-m-d H:i:s', time() + ($minutes * 60));

    $conn->query("CREATE TABLE IF NOT EXISTS `reminder_snoozes` (
        `id` INT AUTO_INCREMENT PRIMARY KEY,
        `staff_id` VARCHAR(50) NOT NULL,
        `alarm_type` VARCHAR(20) NOT NULL DEFAULT 'clock_in',
        `wake_at` DATETIME NOT NULL,
        `sent` TINYINT(1) NOT NULL DEFAULT 0,
        `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        INDEX `idx_snooze_due` (`sent`, `wake_at`),
        INDEX `idx_snooze_staff` (`staff_id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    // Replace any pending snooze of the same type for this staff member
    $del = $conn->prepare("DELETE FROM `reminder_snoozes` WHERE staff_id = ? AND alarm_type = ? AND sent = 0");
    if ($del) {
        $del->bind_param("ss", $user_id, $type);
        $del->execute();
        $del->close();
    }
    $ins = $conn->prepare("INSERT INTO `reminder_snoozes` (staff_id, alarm_type, wake_at, sent) VALUES (?, ?, ?, 0)");
    if ($ins) {
        $ins->bind_param("sss", $user_id, $type, $wakeAt);
        $ins->execute();
        $ins->close();
    }

    echo json_encode([
        'status'  => 'success',
        'message' => "⏰ Alarm snoozed for {$minutes} minutes.",
        'wake_at' => $wakeAt,
    ]);
    exit;
}

// ── SEND IMMEDIATE OR BACKGROUND-DELAYED TEST ALARM PUSH ───────────────
if ($action === 'test_self') {
    $type  = ($data['type'] ?? 'clock_in') === 'clock_out' ? 'clock_out' : 'clock_in';
    $delay = max(0, min(7, (int)($data['delay'] ?? 0)));

    // Release PHP session lock before waiting so background test doesn't block navigation
    if ($delay > 0) {
        if (session_status() === PHP_SESSION_ACTIVE) {
            @session_write_close();
        }
        sleep($delay);
    }

    $bannerImage = $type === 'clock_out'
        ? '/asset/img/alarm-banner-out.png'
        : '/asset/img/alarm-banner-in.png';

    $payload = [
        'type'      => $type,
        'slot'      => 'test_' . time(),
        'alarm'     => true,
        'title'     => $type === 'clock_out'
            ? '🚨 ALARM: You Have Not Clocked Out Today!'
            : '🚨 ALARM: You Have Not Clocked In Today!',
        'body'      => $type === 'clock_out'
            ? ($delay > 0 ? 'Background Pop-Up Test (' : 'Test Alert (') . date('h:i A') . '): Shift ended — tap now to clock out before 7:00 PM.'
            : ($delay > 0 ? 'Background Pop-Up Test (' : 'Test Alert (') . date('h:i A') . '): You have not clocked in yet today. Tap now to verify!',
        'icon'      => '/asset/img/icon-192.png',
        'badge'     => '/asset/img/notif-badge-96.png',
        'image'     => $bannerImage,
        'url'       => '/api/dashboard.php?alarm_action=' . $type,
        'timestamp' => time(),
    ];

    $res = TDSWebPush::sendToStaff($conn, $user_id, $payload, [
        'urgency' => 'high',
        'ttl'     => 300,
    ]);

    if ($res['devices'] === 0) {
        echo json_encode([
            'status'  => 'error',
            'message' => 'No push subscription saved for this device yet. Click "Turn On Alarm Alerts" first.',
        ]);
    } elseif ($res['sent'] > 0) {
        echo json_encode([
            'status'  => 'success',
            'message' => "✅ Alarm push sent to {$res['sent']} device(s)! Check your phone/desktop notification tray.",
            'result'  => $res,
        ]);
    } else {
        echo json_encode([
            'status'  => 'error',
            'message' => 'Push delivery failed: ' . implode('; ', $res['errors'] ?? ['Unknown error']),
            'result'  => $res,
        ]);
    }
    exit;
}

echo json_encode(['status' => 'error', 'message' => 'Unsupported action']);
