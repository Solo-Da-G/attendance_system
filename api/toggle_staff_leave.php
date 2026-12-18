<?php
/**
 * TOGGLE STAFF ON-LEAVE / CLOCKING DISABLED STATUS (Admin Only)
 * Disables or re-enables a staff member's ability to clock in/out (Office & WFH)
 * and pauses their attendance alarm reminders while on leave.
 */
include(__DIR__ . "/includes/config.php");

header('Content-Type: application/json; charset=utf-8');

if (empty($_SESSION['admin_id']) || !in_array($_SESSION['role'] ?? '', ['admin', 'super_admin'], true)) {
    http_response_code(403);
    echo json_encode(['status' => 'error', 'message' => 'Admin access required.']);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['status' => 'error', 'message' => 'Method not allowed.']);
    exit;
}

ensure_staff_leave_columns($conn);

$raw  = file_get_contents('php://input');
$data = json_decode($raw, true);
if (!is_array($data)) {
    $data = $_POST;
}

$id       = (int)($data['id'] ?? 0);
$disabled = !empty($data['disabled']) ? 1 : 0;
$reason   = trim((string)($data['reason'] ?? ''));
if ($disabled === 1 && $reason === '') {
    $reason = 'On Leave';
}
$reason = mb_substr($reason, 0, 120, 'UTF-8');

if ($id <= 0) {
    http_response_code(400);
    echo json_encode(['status' => 'error', 'message' => 'Invalid employee ID.']);
    exit;
}

$sel = $conn->prepare("SELECT staff_id, full_name FROM `staff` WHERE id = ? AND deleted_at IS NULL LIMIT 1");
if (!$sel) {
    http_response_code(500);
    echo json_encode(['status' => 'error', 'message' => 'Database error.']);
    exit;
}
$sel->bind_param("i", $id);
$sel->execute();
$staff = $sel->get_result()->fetch_assoc();
$sel->close();

if (!$staff) {
    http_response_code(404);
    echo json_encode(['status' => 'error', 'message' => 'Employee not found.']);
    exit;
}

$reasonVal = ($disabled === 1) ? $reason : null;
$upd = $conn->prepare("UPDATE `staff` SET clocking_disabled = ?, leave_reason = ? WHERE id = ?");
if (!$upd) {
    http_response_code(500);
    echo json_encode(['status' => 'error', 'message' => 'Could not update staff status.']);
    exit;
}
$upd->bind_param("isi", $disabled, $reasonVal, $id);
$ok = $upd->execute();
$upd->close();

if (!$ok) {
    http_response_code(500);
    echo json_encode(['status' => 'error', 'message' => 'Failed to save staff leave status.']);
    exit;
}

// Record in audit log
try {
    $adminUser = $_SESSION['admin'] ?? 'Admin';
    $ip        = $_SERVER['REMOTE_ADDR'] ?? '';
    $detail    = $disabled === 1
        ? "Admin ({$adminUser}) set {$staff['full_name']} ({$staff['staff_id']}) clocking DISABLED ({$reason})."
        : "Admin ({$adminUser}) RE-ENABLED clocking for {$staff['full_name']} ({$staff['staff_id']}).";
    $aud = $conn->prepare("INSERT INTO `audit_log` (staff_id, full_name, event_type, event_detail, ip_address) VALUES (?, ?, 'staff_leave_toggle', ?, ?)");
    if ($aud) {
        $aud->bind_param("ssss", $staff['staff_id'], $staff['full_name'], $detail, $ip);
        $aud->execute();
        $aud->close();
    }
} catch (Throwable $t) {}

echo json_encode([
    'status'   => 'success',
    'id'       => $id,
    'staff_id' => $staff['staff_id'],
    'disabled' => $disabled,
    'reason'   => $disabled === 1 ? $reason : '',
    'message'  => $disabled === 1
        ? "🏖️ {$staff['full_name']} is now marked On Leave ({$reason}). Clocking & alarm reminders are paused."
        : "✅ {$staff['full_name']} is now Active again and can clock in/out normally.",
]);
