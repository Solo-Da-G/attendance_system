<?php
/**
 * E-CARD / RFID BADGE CLOCK-IN & CLOCK-OUT API
 * Verifies physical RFID / NFC cards and records attendance with source = 'card'
 * Supports USB card readers, Android Web NFC, and kiosk terminals.
 */
include(__DIR__ . "/includes/config.php");
require_once(__DIR__ . "/lib/HrmisIntegration.php");

header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    echo json_encode(["status" => "error", "message" => "Method not allowed"]);
    exit;
}

$raw_input = file_get_contents('php://input');
$data = json_decode($raw_input, true) ?: $_POST;

$card_uid = trim((string)($data['card_uid'] ?? ''));
$lat      = isset($data['latitude']) && is_numeric($data['latitude']) ? (float)$data['latitude'] : null;
$lng      = isset($data['longitude']) && is_numeric($data['longitude']) ? (float)$data['longitude'] : null;

if (empty($card_uid)) {
    echo json_encode(["status" => "error", "message" => "No card scanned. Please tap your card on the reader."]);
    exit;
}

date_default_timezone_set("Africa/Lagos");
$current_time = date("Y-m-d H:i:s");
$today        = date("Y-m-d");
$current_hour = (int)date('G');

// 0. Enforce Company Holiday Mode
if (is_company_holiday_active($conn)) {
    $holName = get_company_holiday_name($conn);
    echo json_encode([
        "status"  => "error",
        "message" => "🎄 Company Holiday Mode is active ({$holName}). Clock-in and clock-out are paused."
    ]);
    exit;
}

// 1. Cutoff check after 7:00 PM
if ($current_hour >= 19) {
    echo json_encode([
        "status" => "error",
        "message" => "Clock-in and clock-out are disabled after 7:00 PM. The system will reset at 12:00 AM."
    ]);
    exit;
}

// 2. Lookup employee by card_uid OR staff_id (allowing staff ID barcodes or card tags)
$stmt = $conn->prepare("
    SELECT 
        s.id,
        s.staff_id,
        s.full_name,
        s.branch,
        s.clock_lat,
        s.clock_lng,
        s.clock_radius,
        br.latitude AS branch_lat,
        br.longitude AS branch_lng,
        br.radius_meters AS branch_radius
    FROM staff s
    LEFT JOIN branches br ON LOWER(TRIM(s.branch)) = LOWER(TRIM(br.branch_name))
    WHERE (s.card_uid = ? OR s.staff_id = ? OR s.fingerprint_id = ?) 
      AND s.deleted_at IS NULL
    LIMIT 1
");

if (!$stmt) {
    echo json_encode(["status" => "error", "message" => "Database query error."]);
    exit;
}

$stmt->bind_param("sss", $card_uid, $card_uid, $card_uid);
$stmt->execute();
$staff = $stmt->get_result()->fetch_assoc();
$stmt->close();

if (!$staff) {
    echo json_encode([
        "status" => "error",
        "message" => "Unrecognized E-Card UID (" . htmlspecialchars($card_uid) . "). Please assign this card to an employee in Employee Management."
    ]);
    exit;
}

$staff_id   = $staff['staff_id'];
$full_name  = $staff['full_name'];
$branch_name = $staff['branch'] ?? '';

// 2b. Enforce Staff On-Leave / Clocking Disabled
$leaveStatus = get_staff_leave_status($conn, (string)$staff_id);
if (!empty($leaveStatus['disabled'])) {
    echo json_encode([
        "status"  => "error",
        "message" => "🏖️ Clocking is currently disabled for {$full_name} ({$leaveStatus['reason']}). Please contact HR/Admin."
    ]);
    exit;
}

// 3. Universal GPS Branch Auto-Detection & Geofence Enforcement
$geo = auto_detect_gps_branch($conn, $lat, $lng, $staff_id);
if (!$geo['success']) {
    echo json_encode([
        "status"  => "error",
        "message" => $geo['error']
    ]);
    exit;
}
$branch_name  = $geo['branch_name'];
$is_geofenced = 1;

// 4. Auto-close previous day missed clock-outs
try {
    $stale = $conn->prepare("SELECT id, clock_in FROM attendance WHERE staff_id = ? AND clock_out IS NULL AND DATE(clock_in) < CURDATE() ORDER BY id DESC LIMIT 1");
    if ($stale) {
        $stale->bind_param("s", $staff_id);
        $stale->execute();
        $sr = $stale->get_result()->fetch_assoc();
        if ($sr) {
            $clock_in_date = date("Y-m-d", strtotime($sr['clock_in']));
            $midnight = date("Y-m-d 00:00:00", strtotime($clock_in_date . " +1 day"));
            $upd = $conn->prepare("UPDATE attendance SET clock_out = ?, status = 'missed_out', total_hours = 0 WHERE id = ? AND clock_out IS NULL");
            if ($upd) {
                $upd->bind_param("si", $midnight, $sr['id']);
                $upd->execute();
                $upd->close();
            }
        }
        $stale->close();
    }
} catch (Throwable $t) {}

// 5. Check today's attendance record
$stmt = $conn->prepare("SELECT id, clock_in, clock_out, work_mode, branch_in FROM attendance WHERE staff_id = ? AND DATE(clock_in) = ? ORDER BY id DESC LIMIT 1");
$stmt->bind_param("ss", $staff_id, $today);
$stmt->execute();
$check = $stmt->get_result();
$record = $check->fetch_assoc();
$stmt->close();

$ip = $_SERVER['REMOTE_ADDR'] ?? '';

if (!$record) {
    // ── CLOCK IN ──
    $stmt2 = $conn->prepare("INSERT INTO attendance (staff_id, clock_in, status, source, lat_in, lng_in, is_geofenced, branch_in, work_mode) VALUES (?, ?, 'in', 'card', ?, ?, ?, ?, 'office')");
    $stmt2->bind_param("ssddis", $staff_id, $current_time, $lat, $lng, $is_geofenced, $branch_name);
    $stmt2->execute();
    $newAttId = (int)$stmt2->insert_id;
    $stmt2->close();
    hrmis_emit_attendance_event($conn, 'attendance.clock_in', $staff_id, $newAttId);

    // Log in audit trail
    try {
        $audit = $conn->prepare("INSERT INTO `audit_log` (staff_id, full_name, event_type, event_detail, ip_address) VALUES (?, ?, 'clock_in_card', ?, ?)");
        if ($audit) {
            $detail = "Clocked in via E-Card ({$card_uid}) at " . date('h:i A');
            $audit->bind_param("ssss", $staff_id, $full_name, $detail, $ip);
            $audit->execute();
            $audit->close();
        }
    } catch (Throwable $t) {}

    echo json_encode([
        "status"     => "success",
        "action"     => "in",
        "staff_id"   => $staff_id,
        "staff_name" => $full_name,
        "time"       => date('h:i A', strtotime($current_time)),
        "branch"     => $branch_name,
        "message"    => "✅ Clock-In Verified! Welcome, {$full_name}. Recorded at " . date('h:i A', strtotime($current_time))
    ]);
    exit;

} elseif ($record['clock_out'] === null) {
    // ── CLOCK OUT ──
    $clock_in_time = strtotime($record['clock_in']);
    $clock_out_time = strtotime($current_time);
    $diff_seconds = max(0, $clock_out_time - $clock_in_time);
    $total_hours = round($diff_seconds / 3600, 2);

    $prev_mode  = $record['work_mode'] ?? 'office';
    $final_mode = ($prev_mode === 'wfh') ? 'hybrid' : 'office';

    $stmt3 = $conn->prepare("UPDATE attendance SET clock_out = ?, status = 'out', source = 'card', total_hours = ?, lat_out = ?, lng_out = ?, branch_out = ?, work_mode = ? WHERE id = ?");
    $stmt3->bind_param("sdddssi", $current_time, $total_hours, $lat, $lng, $branch_name, $final_mode, $record['id']);
    $stmt3->execute();
    $stmt3->close();
    hrmis_emit_attendance_event($conn, 'attendance.clock_out', $staff_id, (int)$record['id']);

    // Log in audit trail
    try {
        $audit = $conn->prepare("INSERT INTO `audit_log` (staff_id, full_name, event_type, event_detail, ip_address) VALUES (?, ?, 'clock_out_card', ?, ?)");
        if ($audit) {
            $detail = "Clocked out via E-Card ({$card_uid}) at " . date('h:i A') . " (Total: {$total_hours} hrs)";
            $audit->bind_param("ssss", $staff_id, $full_name, $detail, $ip);
            $audit->execute();
            $audit->close();
        }
    } catch (Throwable $t) {}

    echo json_encode([
        "status"      => "success",
        "action"      => "out",
        "staff_id"    => $staff_id,
        "staff_name"  => $full_name,
        "time"        => date('h:i A', strtotime($current_time)),
        "total_hours" => $total_hours,
        "branch"      => $branch_name,
        "message"     => "✅ Clock-Out Verified! Goodbye, {$full_name}. Recorded at " . date('h:i A', strtotime($current_time)) . " (Total: {$total_hours} hrs)"
    ]);
    exit;

} else {
    // Already clocked in and out today
    $inTime  = date('h:i A', strtotime($record['clock_in']));
    $outTime = date('h:i A', strtotime($record['clock_out']));
    echo json_encode([
        "status"     => "info",
        "action"     => "already_completed",
        "staff_id"   => $staff_id,
        "staff_name" => $full_name,
        "message"    => "ℹ️ {$full_name} has already completed attendance today (In: {$inTime}, Out: {$outTime}). Next clock-in starts tomorrow at 12:00 AM."
    ]);
    exit;
}
