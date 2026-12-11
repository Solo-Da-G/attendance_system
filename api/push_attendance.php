<?php
/**
 * CLOUD API — Receive Attendance Data
 * 
 * This endpoint runs on your CLOUD server.
 * The local hybrid_sync.php script pushes attendance data here.
 * 
 * Endpoint: POST /api/push_attendance.php
 * Auth: API_SECRET header
 */

include(__DIR__ . "/includes/config.php");
require_once(__DIR__ . "/lib/HrmisIntegration.php");

header('Content-Type: application/json');

// Only accept POST
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(["status" => "error", "message" => "Method not allowed"]);
    exit;
}

// Validate API secret
$headers = getallheaders();
$auth_key = $headers['X-Api-Key'] ?? $headers['x-api-key'] ?? '';

if (empty($auth_key) || $auth_key !== API_SECRET) {
    http_response_code(403);
    echo json_encode(["status" => "error", "message" => "Invalid API key"]);
    exit;
}

// Get JSON payload
$input = json_decode(file_get_contents('php://input'), true);

if (!$input || !isset($input['action'])) {
    http_response_code(400);
    echo json_encode(["status" => "error", "message" => "Invalid request body"]);
    exit;
}

$action = $input['action'];

// ================================================================
// ACTION: push_attendance — Receive attendance records from local sync
// ================================================================
if ($action === 'push_attendance') {
    $records = $input['records'] ?? [];

    if (empty($records)) {
        echo json_encode(["status" => "success", "message" => "No records to push", "inserted" => 0]);
        exit;
    }

    $inserted = 0;
    $skipped  = 0;

    foreach ($records as $rec) {
        $staff_id    = $rec['staff_id'] ?? '';
        $clock_in    = $rec['clock_in'] ?? null;
        $clock_out   = $rec['clock_out'] ?? null;
        $status      = $rec['status'] ?? 'in';
        $total_hours = $rec['total_hours'] ?? 0;

        if (empty($staff_id) || empty($clock_in)) {
            $skipped++;
            continue;
        }

        // Check for duplicate
        $stmt = $conn->prepare("SELECT id FROM attendance WHERE staff_id = ? AND clock_in = ?");
        $stmt->bind_param("ss", $staff_id, $clock_in);
        $stmt->execute();
        $dup = $stmt->get_result();
        $stmt->close();

        if ($dup->num_rows > 0) {
            // Update clock_out if it was missing
            if ($clock_out) {
                $stmt = $conn->prepare("UPDATE attendance SET clock_out = ?, status = ?, total_hours = ? WHERE staff_id = ? AND clock_in = ? AND clock_out IS NULL");
                $stmt->bind_param("ssdss", $clock_out, $status, $total_hours, $staff_id, $clock_in);
                $stmt->execute();
                $stmt->close();
                if ($conn->affected_rows > 0) $inserted++;
                else $skipped++;
            } else {
                $skipped++;
            }
            continue;
        }

        // Insert new record
        $stmt = $conn->prepare("INSERT INTO attendance (staff_id, clock_in, clock_out, status, total_hours) VALUES (?, ?, ?, ?, ?)");
        $stmt->bind_param("ssssd", $staff_id, $clock_in, $clock_out, $status, $total_hours);

        if ($stmt->execute()) {
            $inserted++;
        } else {
            $skipped++;
        }
        $stmt->close();
    }

    echo json_encode([
        "status"   => "success",
        "message"  => "Pushed $inserted records ($skipped skipped)",
        "inserted" => $inserted,
        "skipped"  => $skipped
    ]);
    exit;
}

// ================================================================
// ACTION: push_device_logs — Direct bridge from local ZKTeco reader
// No local database or XAMPP MySQL required on the office PC!
// ================================================================
if ($action === 'push_device_logs') {
    $logs = $input['logs'] ?? [];
    $device_name = $input['device_name'] ?? 'ZKTeco Device';

    if (empty($logs)) {
        echo json_encode(["status" => "success", "message" => "No logs received", "inserted" => 0, "skipped" => 0, "unmatched" => 0]);
        exit;
    }

    $inserted  = 0;
    $skipped   = 0;
    $unmatched = 0;

    foreach ($logs as $log) {
        $finger_id = trim((string)($log['id'] ?? ($log['fingerprint_id'] ?? '')));
        $timestamp = trim($log['timestamp'] ?? '');
        $state     = isset($log['state']) ? (int)$log['state'] : 0; // 0=in, 1=out

        if ($finger_id === '' || empty($timestamp)) {
            $skipped++;
            continue;
        }

        // Match staff member in cloud database
        $stmt = $conn->prepare("SELECT staff_id FROM staff WHERE fingerprint_id = ? AND deleted_at IS NULL LIMIT 1");
        $stmt->bind_param("s", $finger_id);
        $stmt->execute();
        $staff = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if (!$staff) {
            $unmatched++;
            continue;
        }

        $staff_id = $staff['staff_id'];
        $date     = date("Y-m-d", strtotime($timestamp));

        // Skip exact duplicate timestamp
        $stmt = $conn->prepare("SELECT id FROM attendance WHERE staff_id = ? AND (clock_in = ? OR clock_out = ?)");
        $stmt->bind_param("sss", $staff_id, $timestamp, $timestamp);
        $stmt->execute();
        if ($stmt->get_result()->num_rows > 0) {
            $stmt->close();
            $skipped++;
            continue;
        }
        $stmt->close();

        if ($state == 0) {
            // Clock-In
            $stmt = $conn->prepare("INSERT INTO attendance (staff_id, clock_in, status, source) VALUES (?, ?, 'in', 'device')");
            $stmt->bind_param("ss", $staff_id, $timestamp);
            if ($stmt->execute()) {
                $newAttId = (int)$stmt->insert_id;
                $inserted++;
                hrmis_emit_attendance_event($conn, 'attendance.clock_in', $staff_id, $newAttId, ['device_name' => $device_name]);
            } else {
                $skipped++;
            }
            $stmt->close();
        } else {
            // Clock-Out: match latest open clock_in for today
            $stmt = $conn->prepare("SELECT id, clock_in FROM attendance WHERE staff_id = ? AND DATE(clock_in) = ? AND clock_out IS NULL ORDER BY id DESC LIMIT 1");
            $stmt->bind_param("ss", $staff_id, $date);
            $stmt->execute();
            $open = $stmt->get_result()->fetch_assoc();
            $stmt->close();

            if ($open) {
                $clock_in_time  = strtotime($open['clock_in']);
                $clock_out_time = strtotime($timestamp);
                $total_hours    = round(($clock_out_time - $clock_in_time) / 3600, 2);

                $stmt = $conn->prepare("UPDATE attendance SET clock_out = ?, status = 'out', total_hours = ?, source = 'device' WHERE id = ?");
                $stmt->bind_param("sdi", $timestamp, $total_hours, $open['id']);
                if ($stmt->execute()) {
                    $inserted++;
                    hrmis_emit_attendance_event($conn, 'attendance.clock_out', $staff_id, (int)$open['id'], ['device_name' => $device_name]);
                } else {
                    $skipped++;
                }
                $stmt->close();
            } else {
                // Standalone clock out
                $stmt = $conn->prepare("INSERT INTO attendance (staff_id, clock_in, clock_out, status, total_hours, source) VALUES (?, ?, ?, 'out', 0, 'device')");
                $stmt->bind_param("sss", $staff_id, $timestamp, $timestamp);
                if ($stmt->execute()) {
                    $newAttId = (int)$stmt->insert_id;
                    $inserted++;
                    hrmis_emit_attendance_event($conn, 'attendance.clock_out', $staff_id, $newAttId, ['device_name' => $device_name]);
                } else {
                    $skipped++;
                }
                $stmt->close();
            }
        }
    }

    echo json_encode([
        "status"    => "success",
        "message"   => "Processed " . count($logs) . " records: $inserted recorded, $skipped duplicates, $unmatched unmatched",
        "inserted"  => $inserted,
        "skipped"   => $skipped,
        "unmatched" => $unmatched
    ]);
    exit;
}

// ================================================================
// ACTION: push_staff — Sync staff records to cloud
// ================================================================
if ($action === 'push_staff') {
    $staff_list = $input['staff'] ?? [];
    $synced = 0;

    foreach ($staff_list as $s) {
        $staff_id   = $s['staff_id'] ?? '';
        $full_name  = $s['full_name'] ?? '';
        $job_title  = $s['job_title'] ?? '';
        $email      = $s['email'] ?? '';
        $phone      = $s['phone'] ?? '';
        $department = $s['department'] ?? '';
        $branch     = $s['branch'] ?? '';
        $fingerprint_id = !empty($s['fingerprint_id']) ? substr(trim($s['fingerprint_id']), 0, 255) : null;

        if (empty($staff_id)) continue;

        // Upsert: insert or update
        $stmt = $conn->prepare("SELECT id FROM staff WHERE staff_id = ?");
        $stmt->bind_param("s", $staff_id);
        $stmt->execute();
        $exists = $stmt->get_result();
        $stmt->close();

        try {
            if ($exists->num_rows > 0) {
                $stmt = $conn->prepare("UPDATE staff SET full_name=?, job_title=?, email=?, phone=?, department=?, branch=?, fingerprint_id=? WHERE staff_id=?");
                $stmt->bind_param("ssssssss", $full_name, $job_title, $email, $phone, $department, $branch, $fingerprint_id, $staff_id);
            } else {
                $stmt = $conn->prepare("INSERT INTO staff (staff_id, full_name, job_title, email, phone, department, branch, fingerprint_id) VALUES (?, ?, ?, ?, ?, ?, ?, ?)");
                $stmt->bind_param("ssssssss", $staff_id, $full_name, $job_title, $email, $phone, $department, $branch, $fingerprint_id);
            }

            if ($stmt->execute()) $synced++;
            $stmt->close();
        } catch (Throwable $e) {
            // Skip problematic row without halting entire sync
            if (isset($stmt) && $stmt) { $stmt->close(); }
        }
    }

    echo json_encode(["status" => "success", "message" => "Synced $synced staff records", "synced" => $synced]);
    exit;
}

// ================================================================
// ACTION: health — Check if cloud API is running
// ================================================================
if ($action === 'health') {
    echo json_encode([
        "status"  => "success",
        "message" => "Cloud API is running",
        "time"    => date("Y-m-d H:i:s"),
        "env"     => ENVIRONMENT
    ]);
    exit;
}

// Unknown action
http_response_code(400);
echo json_encode(["status" => "error", "message" => "Unknown action: $action"]);
