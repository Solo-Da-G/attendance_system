<?php
/**
 * WEB CLOCK API (Geofenced)
 *
 * Handles clock-in/out from the web/mobile dashboard with location verification.
 *
 * RULES:
 * - 7 PM CUTOFF: Rejects clock-in/out after 19:00 server time
 * - ONE SESSION PER DAY: Only one clock-in and one clock-out are allowed each day
 * - MIDNIGHT RESET: Any unclosed previous-day record is auto-closed at 12:00 AM
 * - AUDIT LOGGING: Every clock event is logged to audit_log table
 */
error_reporting(E_ALL);
ini_set('display_errors', 0);
ini_set('log_errors', 1);
@ob_start();

header('Content-Type: application/json');

function json_response($arr, $code = 200) {
    if (function_exists('ob_get_length') && ob_get_length()) {
        @ob_clean();
    }
    http_response_code($code);
    header('Content-Type: application/json');
    echo json_encode($arr);
    exit;
}

register_shutdown_function(function () {
    $e = error_get_last();
    if ($e && in_array($e['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) {
        json_response([
            'status'  => 'error',
            'message' => 'Server error. Please try again.',
            'debug'   => ['type' => $e['type'], 'file' => basename($e['file']), 'line' => $e['line']]
        ], 500);
    }
});

function dbg_log($msg) { @error_log('[web_clock] ' . $msg); }
include(__DIR__ . "/includes/config.php");
include(__DIR__ . "/lib/Geolocation.php");
require_once(__DIR__ . "/lib/HrmisIntegration.php");

// ──────────────────────────────────────────────────────────────────
// AUDIT HELPER
// ──────────────────────────────────────────────────────────────────
function audit_clock_event($conn, $staff_id, $full_name, $event_type, $detail) {
    // audit_log table verified in schema
    $ip = $_SERVER['REMOTE_ADDR'] ?? '';
    $s = $conn->prepare("INSERT INTO audit_log (staff_id, full_name, event_type, event_detail, ip_address) VALUES (?,?,?,?,?)");
    if ($s) {
        $s->bind_param("sssss", $staff_id, $full_name, $event_type, $detail, $ip);
        $s->execute();
        $s->close();
    }
}

// ──────────────────────────────────────────────────────────────────
// SESSION & INPUT VALIDATION
// ──────────────────────────────────────────────────────────────────
$staff_id     = $_SESSION['staff_id'] ?? null;
$face_verified = ($_POST['face_verified'] ?? '0') === '1';
$photo        = trim((string)($_POST['photo'] ?? ''));

// Enforce Company Holiday Mode (blocks all clocking)
if (is_company_holiday_active($conn)) {
    $holName = get_company_holiday_name($conn);
    json_response(["status" => "error", "message" => "🎄 Company Holiday Mode is active ({$holName}). Clock-in and clock-out are paused."], 403);
}

// Enforce Staff On-Leave / Clocking Disabled (blocks Office & WFH clocking)
if ($staff_id) {
    $leaveStatus = get_staff_leave_status($conn, (string)$staff_id);
    if (!empty($leaveStatus['disabled'])) {
        json_response(["status" => "error", "message" => "🏖️ Your attendance clocking is currently disabled ({$leaveStatus['reason']}). Please contact HR/Admin when you resume."], 403);
    }
}
$gps_accuracy = isset($_POST['gps_accuracy']) ? (float)$_POST['gps_accuracy'] : null;

if (!$staff_id) {
    dbg_log('staff_id missing. cookies auth_token=' . (isset($_COOKIE['auth_token']) ? 'yes' : 'no'));
    json_response(["status" => "error", "message" => "Unauthorized: staff session missing.", "debug" => ["hasCookie" => isset($_COOKIE['auth_token']), "keys" => array_keys($_SESSION), "postKeys" => array_keys($_POST)]], 401);
}

$lat    = isset($_POST['lat']) ? (float)$_POST['lat'] : null;
$lng    = isset($_POST['lng']) ? (float)$_POST['lng'] : null;
$action = $_POST['action'] ?? ''; // 'clock_in' or 'clock_out'

if ($lat === null || $lng === null) {
    json_response(["status" => "error", "message" => "Location data missing. Please enable GPS."], 400);
}
if ($action !== 'clock_in' && $action !== 'clock_out') {
    json_response(["status" => "error", "message" => "Invalid action."], 400);
}
if (!$face_verified) {
    json_response(["status" => "error", "message" => "Face verification is required before clocking."], 400);
}
if ($photo !== '' && !str_starts_with($photo, 'data:image/')) {
    json_response(["status" => "error", "message" => "Invalid selfie data received."], 400);
}

// ──────────────────────────────────────────────────────────────────
// 7 PM CUTOFF CHECK (server-side enforcement)
// ──────────────────────────────────────────────────────────────────
$current_hour = (int)date('G'); // 0-23
if ($current_hour >= 19) {
    $full_name_for_log = '';
    $sRow = $conn->prepare("SELECT full_name FROM staff WHERE staff_id = ? LIMIT 1");
    if ($sRow) { $sRow->bind_param("s", $staff_id); $sRow->execute(); $r = $sRow->get_result()->fetch_assoc(); $full_name_for_log = $r['full_name'] ?? ''; $sRow->close(); }
    audit_clock_event($conn, $staff_id, $full_name_for_log, 'blocked_after_7pm', "Attempted $action at " . date('H:i:s'));
    json_response([
        "status"  => "error",
        "message" => "⏰ Clock-in and clock-out are disabled after 7:00 PM. Please contact your admin if you need assistance."
    ], 400);
}

// ──────────────────────────────────────────────────────────────────
// FETCH STAFF DETAILS (for audit log)
// ──────────────────────────────────────────────────────────────────
$staff_full_name = '';
$staff_branch    = '';
$staffInfo = $conn->prepare("SELECT full_name, branch FROM staff WHERE staff_id = ? LIMIT 1");
if ($staffInfo) {
    $staffInfo->bind_param("s", $staff_id);
    $staffInfo->execute();
    $si = $staffInfo->get_result()->fetch_assoc();
    $staff_full_name = $si['full_name'] ?? '';
    $staff_branch    = $si['branch'] ?? '';
    $staffInfo->close();
}

// ──────────────────────────────────────────────────────────────────
// AUTO-CLOSE MISSED CLOCK-OUTS (previous day)
// ──────────────────────────────────────────────────────────────────
try {
    $stmtMiss = $conn->prepare("SELECT id, clock_in FROM attendance WHERE staff_id = ? AND clock_out IS NULL ORDER BY id DESC LIMIT 1");
    if ($stmtMiss) {
        $stmtMiss->bind_param("s", $staff_id);
        $stmtMiss->execute();
        $miss = $stmtMiss->get_result()->fetch_assoc();
        $stmtMiss->close();
        if ($miss) {
            $clock_in_date = date("Y-m-d", strtotime($miss['clock_in']));
            $today_date    = date("Y-m-d");
            if ($clock_in_date < $today_date) {
                $midnight = date("Y-m-d 00:00:00", strtotime($clock_in_date . " +1 day"));
                $upd = $conn->prepare("UPDATE attendance SET clock_out = ?, status = 'missed_out', total_hours = 0 WHERE id = ? AND clock_out IS NULL");
                if ($upd) { $upd->bind_param("si", $midnight, $miss['id']); $upd->execute(); $upd->close(); }
            }
        }
    }
} catch (Throwable $t) { /* ignore */ }

// Columns branch_in and branch_out already verified in schema

// ──────────────────────────────────────────────────────────────────
// GEOFENCE VALIDATION, WFH SCHEDULE & BRANCH DETECTION
// ──────────────────────────────────────────────────────────────────
$wfh_task      = trim((string)($_POST['task'] ?? $_POST['wfh_task'] ?? ''));
if (!empty($wfh_task)) {
    $wfh_task = mb_substr($wfh_task, 0, 50, 'UTF-8');
}
$selected_mode = trim((string)($_POST['selected_mode'] ?? ''));

// Check if today is a company-approved Work From Home day for this staff's branch
$is_wfh_day = is_wfh_day_today($conn, $staff_branch);

// ── UNIVERSAL GPS BRANCH AUTO-DETECTION & GEOFENCE ENFORCEMENT ──
$geo = auto_detect_gps_branch($conn, $lat, $lng, $staff_id);

$work_mode    = 'office';
$clock_branch = '';
$is_geofenced = 1;

if ($selected_mode === 'wfh' && $is_wfh_day) {
    // Explicitly selected Work From Home on an approved WFH day
    $work_mode    = 'wfh';
    $clock_branch = 'Remote / WFH';
    $is_geofenced = 0;
} elseif ($geo['success']) {
    // Physical presence inside an authorized office branch (ALWAYS active 24/7!)
    $work_mode    = 'office';
    $clock_branch = $geo['branch_name'];
    $is_geofenced = 1;
} else {
    // Outside branch perimeter: Check WFH eligibility
    if (!$is_wfh_day) {
        $is_general_wfh = is_wfh_day_today($conn);
        $err_msg = $geo['error'];
        if ($is_general_wfh && !empty($staff_branch) && !is_branch_wfh_allowed($conn, $staff_branch)) {
            $err_msg = "🔒 Work From Home is not active for your branch ($staff_branch) today. You must report to an office branch to clock in.";
        }
        // Non-WFH day or WFH master-disabled: STRICTLY REJECT!
        audit_clock_event($conn, $staff_id, $staff_full_name, 'location_rejected', "Attempted $action outside geofence on non-WFH day/branch — " . $err_msg);
        json_response([
            "status"  => "error",
            "message" => $err_msg,
            "debug"   => ["dist" => $geo['distance'], "limit" => $geo['radius'], "gps_accuracy" => $gps_accuracy]
        ], 400);
    }

    // Today IS a permitted WFH day: Remote punch accepted
    $work_mode    = 'wfh';
    $clock_branch = 'Remote / WFH';
    $is_geofenced = 0;
}

if ($work_mode === 'wfh') {
    // Check if task summary is mandatory
    $task_required = get_system_setting($conn, 'wfh_task_required', '0') === '1';
    if ($task_required && empty($wfh_task) && $action === 'clock_in') {
        json_response([
            "status"  => "error",
            "message" => "📝 Daily Task Summary Required: Please enter a brief summary of what you will be working on today."
        ], 400);
    }
}

// ──────────────────────────────────────────────────────────────────
// PROCESS CLOCKING (one session per day)
// ──────────────────────────────────────────────────────────────────
$now  = date("Y-m-d H:i:s");
$date = date("Y-m-d");

if ($action === 'clock_in') {
    // Only one attendance record is allowed per day
    $dayStmt = $conn->prepare("SELECT id, clock_out FROM attendance WHERE staff_id = ? AND DATE(clock_in) = ? ORDER BY id DESC LIMIT 1");
    if ($dayStmt) {
        $dayStmt->bind_param("ss", $staff_id, $date);
        $dayStmt->execute();
        $todayRec = $dayStmt->get_result()->fetch_assoc();
        $dayStmt->close();
        if ($todayRec) {
            if ($todayRec['clock_out'] === null) {
                json_response([
                    "status"  => "error",
                    "message" => "You are already clocked in for today. Please clock out before 7:00 PM."
                ], 400);
            }
            json_response([
                "status"  => "error",
                "message" => "You have already completed your clock-in and clock-out for today. The system will reset at 12:00 AM."
            ], 400);
        }
    }

    $attendanceColumns = function_exists('db_table_columns') ? db_table_columns($conn, 'attendance') : [];

    $insertColumns = ['staff_id', 'clock_in', 'status'];
    $insertValues  = ['?', '?', "'in'"];
    $insertTypes   = 'ss';
    $insertParams  = [$staff_id, $now];

    if (in_array('source', $attendanceColumns, true)) { $insertColumns[] = 'source'; $insertValues[] = "'mobile'"; }
    if (in_array('work_mode', $attendanceColumns, true)) { $insertColumns[] = 'work_mode'; $insertValues[] = '?'; $insertTypes .= 's'; $insertParams[] = $work_mode; }
    if (in_array('wfh_task', $attendanceColumns, true) && !empty($wfh_task)) { $insertColumns[] = 'wfh_task'; $insertValues[] = '?'; $insertTypes .= 's'; $insertParams[] = $wfh_task; }
    if (in_array('photo_in', $attendanceColumns, true)) { $insertColumns[] = 'photo_in'; $insertValues[] = '?'; $insertTypes .= 's'; $insertParams[] = $photo; }
    if (in_array('lat_in', $attendanceColumns, true))  { $insertColumns[] = 'lat_in';  $insertValues[] = '?'; $insertTypes .= 'd'; $insertParams[] = $lat; }
    if (in_array('lng_in', $attendanceColumns, true))  { $insertColumns[] = 'lng_in';  $insertValues[] = '?'; $insertTypes .= 'd'; $insertParams[] = $lng; }
    if (in_array('is_geofenced', $attendanceColumns, true)) { $insertColumns[] = 'is_geofenced'; $insertValues[] = $is_geofenced ? "'1'" : "'0'"; }
    if (in_array('branch_in', $attendanceColumns, true)) { $insertColumns[] = 'branch_in'; $insertValues[] = '?'; $insertTypes .= 's'; $insertParams[] = $clock_branch; }

    $sql  = "INSERT INTO attendance (" . implode(', ', $insertColumns) . ") VALUES (" . implode(', ', $insertValues) . ")";
    $stmt = $conn->prepare($sql);
    if (!$stmt) {
        json_response(["status" => "error", "message" => "Database schema issue. Please run api/fix_database.php on your cloud database."], 500);
    }
    $stmt->bind_param($insertTypes, ...$insertParams);
    if ($stmt->execute()) {
        $newAttId = (int)$stmt->insert_id;
        $auditDetail = ($work_mode === 'wfh') 
            ? "Remote clock-in (Work From Home). Lat: $lat, Lng: $lng" 
            : "Daily clock-in at branch: $clock_branch";
        audit_clock_event($conn, $staff_id, $staff_full_name, 'clock_in', $auditDetail);
        hrmis_emit_attendance_event($conn, 'attendance.clock_in', $staff_id, $newAttId);

        $successMsg = ($work_mode === 'wfh')
            ? "✅ Clocked in successfully from home! (Remote WFH Mode)"
            : "✅ Clocked in successfully at $clock_branch.";

        json_response([
            "status"    => "success",
            "work_mode" => $work_mode,
            "branch"    => $clock_branch,
            "message"   => $successMsg
        ]);
    } else {
        json_response(["status" => "error", "message" => "Database error. Please try again."], 500);
    }
    $stmt->close();

} else if ($action === 'clock_out') {
    // Find the latest open clock-in for today (no clock_out set)
    $stmt = $conn->prepare("SELECT id, clock_in, work_mode, branch_in, wfh_task FROM attendance WHERE staff_id = ? AND DATE(clock_in) = ? AND clock_out IS NULL ORDER BY id DESC LIMIT 1");
    $stmt->bind_param("ss", $staff_id, $date);
    $stmt->execute();
    $record = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if ($record) {
        $clock_in_time = strtotime($record['clock_in']);
        $diff_seconds  = max(0, time() - $clock_in_time);

        // ── 5-MINUTE COOLDOWN PROTECTION (Anti-Double-Tap / Network Lag Shield) ──
        if ($diff_seconds < 300) {
            $unlock_time = date('h:i A', $clock_in_time + 300);
            $in_time_str = date('h:i A', $clock_in_time);
            json_response([
                "status"  => "warning",
                "action"  => "cooldown_active",
                "message" => "⏱️ You already clocked in today at {$in_time_str}. To prevent accidental double clock-out, clock-out is locked for 5 minutes (available at {$unlock_time})."
            ], 200);
        }

        $total_hours   = round($diff_seconds / 3600, 2);

        // ── HYBRID DAY-SHIFT RESOLUTION ──
        $prev_mode   = $record['work_mode'] ?? 'office';
        $prev_branch = $record['branch_in'] ?? 'Office';
        $final_mode  = $prev_mode;

        if ($prev_mode === 'wfh' && $geo['success']) {
            // Started shift from home, reported to office for emergency/rotation -> HYBRID!
            $final_mode = 'hybrid';
        } elseif ($prev_mode === 'office' && !$geo['success'] && $is_wfh_day) {
            // Started shift at office, finished at home on WFH day -> HYBRID!
            $final_mode = 'hybrid';
        } elseif ($prev_mode === 'wfh' && !$geo['success']) {
            $final_mode = 'wfh';
        } else {
            $final_mode = 'office';
        }

        $attendanceColumns = function_exists('db_table_columns') ? db_table_columns($conn, 'attendance') : [];
        $updateParts  = ['clock_out = ?', "status = 'out'", 'total_hours = ?'];
        $updateTypes  = 'sd';
        $updateParams = [$now, $total_hours];

        if (in_array('source', $attendanceColumns, true)) { $updateParts[] = "source = 'mobile'"; }
        if (in_array('work_mode', $attendanceColumns, true)) { $updateParts[] = 'work_mode = ?'; $updateTypes .= 's'; $updateParams[] = $final_mode; }
        if (in_array('wfh_task', $attendanceColumns, true) && !empty($wfh_task)) {
            $combinedTask = !empty($record['wfh_task']) ? $record['wfh_task'] . " | Evening: " . $wfh_task : $wfh_task;
            $updateParts[] = 'wfh_task = ?'; $updateTypes .= 's'; $updateParams[] = $combinedTask;
        }
        if (in_array('photo_out', $attendanceColumns, true)) { $updateParts[] = 'photo_out = ?'; $updateTypes .= 's'; $updateParams[] = $photo; }
        if (in_array('lat_out', $attendanceColumns, true))  { $updateParts[] = 'lat_out = ?';  $updateTypes .= 'd'; $updateParams[] = $lat; }
        if (in_array('lng_out', $attendanceColumns, true))  { $updateParts[] = 'lng_out = ?';  $updateTypes .= 'd'; $updateParams[] = $lng; }
        if (in_array('branch_out', $attendanceColumns, true)) { $updateParts[] = 'branch_out = ?'; $updateTypes .= 's'; $updateParams[] = $clock_branch; }

        $updateTypes   .= 'i';
        $updateParams[] = (int)$record['id'];
        $stmt = $conn->prepare("UPDATE attendance SET " . implode(', ', $updateParts) . " WHERE id = ?");
        if (!$stmt) {
            json_response(["status" => "error", "message" => "Database schema issue. Please run api/fix_database.php on your cloud database."], 500);
        }
        $stmt->bind_param($updateTypes, ...$updateParams);
        if ($stmt->execute()) {
            $auditDetail = "Session closed. Duration: {$total_hours}h. Mode: {$final_mode}. In: {$prev_branch}, Out: {$clock_branch}";
            audit_clock_event($conn, $staff_id, $staff_full_name, 'clock_out', $auditDetail);
            hrmis_emit_attendance_event($conn, 'attendance.clock_out', $staff_id, (int)$record['id']);

            $modeTag = ($final_mode === 'hybrid') 
                ? '🔄 Hybrid Shift (Home ➔ Office)' 
                : (($final_mode === 'wfh') ? '🏠 Remote WFH' : "🏢 {$clock_branch}");

            json_response([
                "status"    => "success",
                "work_mode" => $final_mode,
                "branch"    => $clock_branch,
                "message"   => "✅ Clocked out successfully! ({$modeTag}) Duration: {$total_hours} hrs. Today's attendance is complete."
            ]);
        } else {
            json_response(["status" => "error", "message" => "Database error. Please try again."], 500);
        }
        $stmt->close();
    } else {
        json_response(["status" => "error", "message" => "No active clock-in found for today. Please clock in first."], 400);
    }
}

json_response(["status" => "error", "message" => "Unexpected server flow."], 500);
