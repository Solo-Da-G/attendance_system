<?php
/**
 * HRMIS INTEGRATION MANAGEMENT AJAX ENDPOINT (Admin Only)
 * Used by api/settings.php to manage API keys, Webhooks, and Delivery Logs.
 */

include(__DIR__ . "/includes/config.php");
require_once(__DIR__ . "/lib/HrmisIntegration.php");

header('Content-Type: application/json; charset=utf-8');

if (!isset($_SESSION['admin_id']) || !isset($_SESSION['role']) || !in_array($_SESSION['role'], ['admin', 'super_admin'], true)) {
    http_response_code(403);
    echo json_encode(['status' => 'error', 'message' => 'Admin authorization required.']);
    exit;
}

hrmis_ensure_schema($conn);

$raw   = file_get_contents('php://input');
$input = json_decode($raw, true);
if (!is_array($input)) {
    $input = $_POST;
}

$action = trim((string)($input['action'] ?? ($_GET['action'] ?? '')));
$adminName = $_SESSION['admin'] ?? 'Admin';

// ── 1. CREATE API KEY ──────────────────────────────────────────────────
if ($action === 'create_key') {
    $label      = trim((string)($input['label'] ?? ''));
    $scopesArr  = $input['scopes'] ?? ['attendance:read', 'summary:read', 'staff:read'];
    $scopesStr  = is_array($scopesArr) ? implode(',', $scopesArr) : (string)$scopesArr;
    $allowedIps = trim((string)($input['allowed_ips'] ?? ''));

    $res = hrmis_generate_api_key($conn, $label, $scopesStr, $allowedIps, $adminName);
    if ($res['success']) {
        echo json_encode(['status' => 'success', 'data' => $res]);
    } else {
        echo json_encode(['status' => 'error', 'message' => $res['message']]);
    }
    exit;
}

// ── 2. TOGGLE API KEY ACTIVE/DISABLED ──────────────────────────────────
if ($action === 'toggle_key') {
    $id = (int)($input['id'] ?? 0);
    if ($id <= 0) {
        echo json_encode(['status' => 'error', 'message' => 'Invalid key ID.']);
        exit;
    }
    $stmt = $conn->prepare("UPDATE `api_keys` SET is_active = IF(is_active = 1, 0, 1) WHERE id = ?");
    if ($stmt) {
        $stmt->bind_param("i", $id);
        $stmt->execute();
        $stmt->close();
        echo json_encode(['status' => 'success', 'message' => 'API key status updated.']);
    } else {
        echo json_encode(['status' => 'error', 'message' => 'Failed to update API key.']);
    }
    exit;
}

// ── 3. DELETE / REVOKE API KEY ─────────────────────────────────────────
if ($action === 'delete_key') {
    $id = (int)($input['id'] ?? 0);
    if ($id <= 0) {
        echo json_encode(['status' => 'error', 'message' => 'Invalid key ID.']);
        exit;
    }
    $stmt = $conn->prepare("DELETE FROM `api_keys` WHERE id = ?");
    if ($stmt) {
        $stmt->bind_param("i", $id);
        $stmt->execute();
        $stmt->close();
        echo json_encode(['status' => 'success', 'message' => 'API key permanently revoked.']);
    } else {
        echo json_encode(['status' => 'error', 'message' => 'Failed to revoke API key.']);
    }
    exit;
}

// ── 4. SAVE HRMIS API & WEBHOOK SETTINGS ───────────────────────────────
if ($action === 'save_settings') {
    $apiEnabled     = !empty($input['hrmis_api_enabled']) ? '1' : '0';
    $webhookEnabled = !empty($input['hrmis_webhook_enabled']) ? '1' : '0';
    $webhookUrl     = trim((string)($input['hrmis_webhook_url'] ?? ''));
    $companyCode    = trim((string)($input['hrmis_company_code'] ?? ''));
    $workStart      = trim((string)($input['hrmis_work_start_time'] ?? '08:00'));
    $graceMins      = (string)max(0, min(180, (int)($input['hrmis_grace_minutes'] ?? 15)));
    $stdHours       = (string)max(1, min(24, (float)($input['hrmis_standard_hours'] ?? 8)));

    if ($webhookUrl !== '' && !preg_match('#^https?://#i', $webhookUrl)) {
        echo json_encode(['status' => 'error', 'message' => 'Webhook URL must begin with https:// or http://']);
        exit;
    }
    if (!preg_match('/^\d{2}:\d{2}$/', $workStart)) {
        $workStart = '08:00';
    }

    set_system_setting($conn, 'hrmis_api_enabled', $apiEnabled);
    set_system_setting($conn, 'hrmis_webhook_enabled', $webhookEnabled);
    set_system_setting($conn, 'hrmis_webhook_url', $webhookUrl);
    set_system_setting($conn, 'hrmis_company_code', $companyCode);
    set_system_setting($conn, 'hrmis_work_start_time', $workStart);
    set_system_setting($conn, 'hrmis_grace_minutes', $graceMins);
    set_system_setting($conn, 'hrmis_standard_hours', $stdHours);

    echo json_encode(['status' => 'success', 'message' => 'HRMIS API & Webhook settings saved!']);
    exit;
}

// ── 5. ROTATE WEBHOOK SIGNING SECRET ───────────────────────────────────
if ($action === 'rotate_secret') {
    $newSecret = 'whsec_' . bin2hex(random_bytes(24));
    set_system_setting($conn, 'hrmis_webhook_secret', $newSecret);
    echo json_encode(['status' => 'success', 'secret' => $newSecret, 'message' => 'Webhook signing secret rotated. Update your HRMIS receiver with the new secret.']);
    exit;
}

// ── 6. SEND TEST WEBHOOK ───────────────────────────────────────────────
if ($action === 'test_webhook') {
    $testUrl = trim((string)($input['url'] ?? get_system_setting($conn, 'hrmis_webhook_url', '')));
    if ($testUrl === '') {
        echo json_encode(['status' => 'error', 'message' => 'Enter a Webhook URL first before testing.']);
        exit;
    }

    $samplePayload = [
        'message'           => 'Test event from TDS Attendance System HRMIS Hub',
        'attendance_id'     => 0,
        'staff_id'          => 'TEST-001',
        'hrmis_employee_id' => 'HRMIS-TEST-001',
        'full_name'         => 'Sample Staff Member',
        'email'             => 'staff@company.com',
        'date'              => date('Y-m-d'),
        'clock_in'          => date('Y-m-d 08:02:15'),
        'clock_out'         => null,
        'status'            => 'in',
        'work_mode'         => 'office',
        'source'            => 'test',
        'branch_in'         => 'Head Office',
        'total_hours'       => 0.0,
    ];

    $res = hrmis_dispatch_webhook($conn, 'webhook.test', $samplePayload, 'TEST-001', 0, $testUrl);
    echo json_encode([
        'status'      => !empty($res['success']) ? 'success' : 'error',
        'http_status' => $res['http_status'] ?? 0,
        'duration_ms' => $res['duration_ms'] ?? 0,
        'response'    => $res['response_body'] ?? '',
        'message'     => !empty($res['success'])
            ? "✅ Webhook delivered! HTTP {$res['http_status']} in {$res['duration_ms']}ms"
            : "❌ Delivery failed ({$res['error']}). Check URL & receiver logs.",
    ]);
    exit;
}

// ── 7. RETRY FAILED WEBHOOK LOG ────────────────────────────────────────
if ($action === 'retry_webhook') {
    $logId = (int)($input['log_id'] ?? 0);
    if ($logId <= 0) {
        echo json_encode(['status' => 'error', 'message' => 'Invalid log ID.']);
        exit;
    }
    $stmt = $conn->prepare("SELECT id, event_type, staff_id, attendance_id, target_url, payload FROM `hrmis_webhook_logs` WHERE id = ? LIMIT 1");
    $row = null;
    if ($stmt) {
        $stmt->bind_param("i", $logId);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
    }
    if (!$row) {
        echo json_encode(['status' => 'error', 'message' => 'Webhook log not found.']);
        exit;
    }
    $decoded = json_decode((string)$row['payload'], true);
    $data = is_array($decoded) && isset($decoded['data']) ? $decoded['data'] : [];
    $url = trim(get_system_setting($conn, 'hrmis_webhook_url', '')) ?: $row['target_url'];

    $res = hrmis_dispatch_webhook(
        $conn,
        (string)$row['event_type'],
        $data,
        $row['staff_id'],
        $row['attendance_id'] ? (int)$row['attendance_id'] : null,
        $url,
        (int)$row['id']
    );

    echo json_encode([
        'status'      => !empty($res['success']) ? 'success' : 'error',
        'http_status' => $res['http_status'] ?? 0,
        'duration_ms' => $res['duration_ms'] ?? 0,
        'message'     => !empty($res['success'])
            ? "✅ Retry succeeded! HTTP {$res['http_status']} ({$res['duration_ms']}ms)"
            : "❌ Retry failed ({$res['error']}).",
    ]);
    exit;
}

// ── 8. CLEAR WEBHOOK LOGS ──────────────────────────────────────────────
if ($action === 'clear_logs') {
    $conn->query("DELETE FROM `hrmis_webhook_logs`");
    echo json_encode(['status' => 'success', 'message' => 'Webhook logs cleared.']);
    exit;
}

// ── 9. SAVE REMINDER ALARM SCHEDULE SETTINGS ───────────────────────────
if ($action === 'save_reminder_settings') {
    $enabled     = !empty($input['reminder_enabled']) ? '1' : '0';
    $weekdays    = !empty($input['reminder_weekdays_only']) ? '1' : '0';
    $emailFallb  = !empty($input['reminder_email_fallback']) ? '1' : '0';
    $onboardPop  = !empty($input['reminder_prompt_onboard']) ? '1' : '0';
    $inTimesRaw  = trim((string)($input['reminder_clock_in_times'] ?? '08:00,08:15,08:30'));
    $outTimesRaw = trim((string)($input['reminder_clock_out_times'] ?? '17:05,17:15,17:30'));

    // Sanitize HH:MM comma list
    $sanitizeTimes = function (string $raw, string $default): string {
        $parts = array_filter(array_map('trim', explode(',', $raw)));
        $valid = [];
        foreach ($parts as $p) {
            if (preg_match('/^([01]?\d|2[0-3]):([0-5]\d)$/', $p, $m)) {
                $valid[] = sprintf('%02d:%02d', (int)$m[1], (int)$m[2]);
            }
        }
        $valid = array_values(array_unique($valid));
        sort($valid);
        return empty($valid) ? $default : implode(',', $valid);
    };

    $cleanIn  = $sanitizeTimes($inTimesRaw, '08:00,08:15,08:30');
    $cleanOut = $sanitizeTimes($outTimesRaw, '17:05,17:15,17:30');

    set_system_setting($conn, 'reminder_enabled', $enabled);
    set_system_setting($conn, 'reminder_weekdays_only', $weekdays);
    set_system_setting($conn, 'reminder_email_fallback', $emailFallb);
    set_system_setting($conn, 'reminder_prompt_onboard', $onboardPop);
    set_system_setting($conn, 'reminder_clock_in_times', $cleanIn);
    set_system_setting($conn, 'reminder_clock_out_times', $cleanOut);

    echo json_encode([
        'status'          => 'success',
        'clock_in_times'  => $cleanIn,
        'clock_out_times' => $cleanOut,
        'message'         => 'Alarm notification schedule saved!',
    ]);
    exit;
}

echo json_encode(['status' => 'error', 'message' => 'Unknown action.']);
