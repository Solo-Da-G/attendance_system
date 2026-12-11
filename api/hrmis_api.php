<?php
/**
 * HRMIS OPEN REST API (v1) — TDS Attendance System
 *
 * Clean, modern JSON API allowing any external HRMIS, ERP, or Payroll platform
 * to synchronize staff attendance, live clock-in status, payroll summaries, and staff profiles.
 *
 * Authentication:
 *   Authorization: Bearer <API_KEY>
 *   OR X-API-Key: <API_KEY>
 *
 * Endpoints (via /api/v1/<endpoint> or /api/hrmis_api.php?endpoint=<endpoint>):
 *   GET  /api/v1/health             - Test connectivity & verify key/scopes
 *   GET  /api/v1/attendance         - Paginated clock-in/out records (filter by date, from, to, staff_id, hrmis_employee_id, email, branch, work_mode, updated_since)
 *   GET  /api/v1/attendance/summary - Payroll-ready summary (hours, overtime, late minutes, office/wfh/hybrid days)
 *   GET  /api/v1/live-status        - Who is clocked in right now, completed, or not clocked in
 *   GET  /api/v1/staff              - Active staff directory with HRMIS ID mapping
 *   POST /api/v1/staff/sync         - Two-way staff upsert / mapping sync from HRMIS
 */

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Headers: Authorization, X-API-Key, Content-Type, Accept');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

include(__DIR__ . "/includes/config.php");
require_once(__DIR__ . "/lib/HrmisIntegration.php");

hrmis_ensure_schema($conn);

function hrmis_json_out(array $payload, int $status = 200): void
{
    if (function_exists('ob_get_length') && ob_get_length()) {
        @ob_clean();
    }
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    exit;
}

// Resolve endpoint cleanly from router or query parameter
$endpoint = trim((string)($_GET['endpoint'] ?? ''), '/');
if ($endpoint === '') {
    $uriPath = parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH) ?: '';
    if (preg_match('#(?:^|/)(?:api/)?v1/(.+)$#i', $uriPath, $m)) {
        $endpoint = trim($m[1], '/');
    }
}
$endpoint = strtolower($endpoint);
if ($endpoint === '' || $endpoint === 'index') {
    $endpoint = 'health';
}

$method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');

// Map required scope per endpoint
$scopeMap = [
    'health'             => '',
    'attendance'         => 'attendance:read',
    'attendance/summary' => 'summary:read',
    'live-status'        => 'attendance:read',
    'staff'              => 'staff:read',
    'staff/sync'         => 'staff:write',
];

if (!array_key_exists($endpoint, $scopeMap)) {
    hrmis_json_out([
        'status'    => 'error',
        'error'     => 'endpoint_not_found',
        'message'   => "Unknown endpoint '{$endpoint}'. Available endpoints: health, attendance, attendance/summary, live-status, staff, staff/sync.",
    ], 404);
}

$auth = hrmis_authenticate_request($conn, $scopeMap[$endpoint]);
if (!$auth['ok']) {
    hrmis_json_out([
        'status'  => 'error',
        'error'   => $auth['error'],
        'message' => $auth['message'],
    ], (int)$auth['code']);
}

$companyCode = get_system_setting($conn, 'hrmis_company_code', '');
$hasHrmisCol = db_has_column($conn, 'staff', 'hrmis_employee_id');
$hrmisSelect = $hasHrmisCol ? 's.hrmis_employee_id' : 'NULL AS hrmis_employee_id';

// =========================================================================
// 1. GET /api/v1/health
// =========================================================================
if ($endpoint === 'health') {
    hrmis_json_out([
        'status'       => 'ok',
        'service'      => 'TDS Attendance System — HRMIS Open API',
        'version'      => '1.0',
        'company_code' => $companyCode !== '' ? $companyCode : null,
        'timezone'     => date_default_timezone_get(),
        'server_time'  => date('c'),
        'auth'         => [
            'label'  => $auth['key']['label'],
            'prefix' => $auth['key']['key_prefix'],
            'scopes' => $auth['key']['scopes_array'],
        ],
        'endpoints'    => [
            'GET /api/v1/health',
            'GET /api/v1/attendance',
            'GET /api/v1/attendance/summary',
            'GET /api/v1/live-status',
            'GET /api/v1/staff',
            'POST /api/v1/staff/sync',
        ],
    ]);
}

// =========================================================================
// 2. GET /api/v1/attendance
// =========================================================================
if ($endpoint === 'attendance') {
    if ($method !== 'GET') {
        hrmis_json_out(['status' => 'error', 'message' => 'Use GET for /api/v1/attendance'], 405);
    }

    $date          = trim((string)($_GET['date'] ?? ''));
    $from          = trim((string)($_GET['from'] ?? ''));
    $to            = trim((string)($_GET['to'] ?? ''));
    $staffId       = trim((string)($_GET['staff_id'] ?? ''));
    $hrmisEmpId    = trim((string)($_GET['hrmis_employee_id'] ?? ''));
    $email         = trim((string)($_GET['email'] ?? ''));
    $branch        = trim((string)($_GET['branch'] ?? ''));
    $workMode      = trim((string)($_GET['work_mode'] ?? ''));
    $statusFilter  = trim((string)($_GET['status'] ?? ''));
    $updatedSince  = trim((string)($_GET['updated_since'] ?? ''));
    $page          = max(1, (int)($_GET['page'] ?? 1));
    $limit         = min(500, max(1, (int)($_GET['limit'] ?? 100)));
    $offset        = ($page - 1) * $limit;

    foreach (['date' => $date, 'from' => $from, 'to' => $to] as $k => $v) {
        if ($v !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $v)) {
            hrmis_json_out(['status' => 'error', 'error' => 'invalid_date', 'message' => "Parameter '{$k}' must be in YYYY-MM-DD format."], 400);
        }
    }

    $attCols = db_table_columns($conn, 'attendance');

    $where  = ["s.deleted_at IS NULL"];
    $types  = "";
    $params = [];

    if ($date !== '') {
        $where[]  = "DATE(a.clock_in) = ?";
        $types   .= "s";
        $params[] = $date;
    } else {
        if ($from !== '') {
            $where[]  = "DATE(a.clock_in) >= ?";
            $types   .= "s";
            $params[] = $from;
        }
        if ($to !== '') {
            $where[]  = "DATE(a.clock_in) <= ?";
            $types   .= "s";
            $params[] = $to;
        }
    }

    if ($staffId !== '') {
        $where[]  = "a.staff_id = ?";
        $types   .= "s";
        $params[] = $staffId;
    }
    if ($hrmisEmpId !== '' && $hasHrmisCol) {
        $where[]  = "s.hrmis_employee_id = ?";
        $types   .= "s";
        $params[] = $hrmisEmpId;
    }
    if ($email !== '') {
        $where[]  = "s.email = ?";
        $types   .= "s";
        $params[] = $email;
    }
    if ($branch !== '') {
        $branchConds = ["s.branch = ?"];
        $types .= "s";
        $params[] = $branch;
        if (in_array('branch_in', $attCols, true))  { $branchConds[] = "a.branch_in = ?";  $types .= "s"; $params[] = $branch; }
        if (in_array('branch_out', $attCols, true)) { $branchConds[] = "a.branch_out = ?"; $types .= "s"; $params[] = $branch; }
        $where[] = "(" . implode(" OR ", $branchConds) . ")";
    }
    if ($workMode !== '' && in_array('work_mode', $attCols, true)) {
        $where[]  = "a.work_mode = ?";
        $types   .= "s";
        $params[] = $workMode;
    }
    if ($statusFilter !== '') {
        $where[]  = "a.status = ?";
        $types   .= "s";
        $params[] = $statusFilter;
    }
    if ($updatedSince !== '') {
        $ts = strtotime($updatedSince);
        if ($ts !== false) {
            $sinceDt  = date('Y-m-d H:i:s', $ts);
            $where[]  = "(a.clock_in >= ? OR (a.clock_out IS NOT NULL AND a.clock_out >= ?))";
            $types   .= "ss";
            $params[] = $sinceDt;
            $params[] = $sinceDt;
        }
    }

    $whereSql = implode(' AND ', $where);

    // Count total
    $total = 0;
    $countSql = "SELECT COUNT(*) AS cnt FROM attendance a JOIN staff s ON s.staff_id = a.staff_id WHERE {$whereSql}";
    $cStmt = $conn->prepare($countSql);
    if ($cStmt) {
        if ($types !== '') $cStmt->bind_param($types, ...$params);
        $cStmt->execute();
        $total = (int)($cStmt->get_result()->fetch_assoc()['cnt'] ?? 0);
        $cStmt->close();
    }

    $selWorkMode   = in_array('work_mode', $attCols, true) ? 'a.work_mode' : "'office' AS work_mode";
    $selSource     = in_array('source', $attCols, true) ? 'a.source' : "'web' AS source";
    $selBranchIn   = in_array('branch_in', $attCols, true) ? 'a.branch_in' : 'NULL AS branch_in';
    $selBranchOut  = in_array('branch_out', $attCols, true) ? 'a.branch_out' : 'NULL AS branch_out';
    $selGeo        = in_array('is_geofenced', $attCols, true) ? 'a.is_geofenced' : '0 AS is_geofenced';
    $selLatIn      = in_array('lat_in', $attCols, true) ? 'a.lat_in' : 'NULL AS lat_in';
    $selLngIn      = in_array('lng_in', $attCols, true) ? 'a.lng_in' : 'NULL AS lng_in';
    $selLatOut     = in_array('lat_out', $attCols, true) ? 'a.lat_out' : 'NULL AS lat_out';
    $selLngOut     = in_array('lng_out', $attCols, true) ? 'a.lng_out' : 'NULL AS lng_out';
    $selTask       = in_array('wfh_task', $attCols, true) ? 'a.wfh_task' : 'NULL AS wfh_task';

    $dataSql = "SELECT a.id, a.staff_id, {$hrmisSelect}, s.full_name, s.email, s.department, s.job_title, s.branch AS assigned_branch,
                       a.clock_in, a.clock_out, a.status, a.total_hours,
                       {$selWorkMode}, {$selSource}, {$selBranchIn}, {$selBranchOut}, {$selGeo},
                       {$selLatIn}, {$selLngIn}, {$selLatOut}, {$selLngOut}, {$selTask}
                FROM attendance a
                JOIN staff s ON s.staff_id = a.staff_id
                WHERE {$whereSql}
                ORDER BY a.clock_in DESC, a.id DESC
                LIMIT ? OFFSET ?";

    $dStmt = $conn->prepare($dataSql);
    $records = [];
    if ($dStmt) {
        $dTypes  = $types . 'ii';
        $dParams = array_merge($params, [$limit, $offset]);
        $dStmt->bind_param($dTypes, ...$dParams);
        $dStmt->execute();
        $res = $dStmt->get_result();
        while ($row = $res->fetch_assoc()) {
            $records[] = [
                'attendance_id'     => (int)$row['id'],
                'staff_id'          => $row['staff_id'],
                'hrmis_employee_id' => $row['hrmis_employee_id'] ?: null,
                'full_name'         => $row['full_name'],
                'email'             => $row['email'] ?: null,
                'department'        => $row['department'] ?: null,
                'job_title'         => $row['job_title'] ?: null,
                'assigned_branch'   => $row['assigned_branch'] ?: null,
                'date'              => !empty($row['clock_in']) ? date('Y-m-d', strtotime($row['clock_in'])) : null,
                'clock_in'          => $row['clock_in'],
                'clock_out'         => $row['clock_out'],
                'status'            => $row['status'],
                'work_mode'         => $row['work_mode'] ?: 'office',
                'source'            => $row['source'] ?: 'web',
                'branch_in'         => $row['branch_in'] ?: null,
                'branch_out'        => $row['branch_out'] ?: null,
                'is_geofenced'      => (bool)$row['is_geofenced'],
                'total_hours'       => (float)($row['total_hours'] ?? 0),
                'wfh_task'          => $row['wfh_task'] ?: null,
                'coordinates'       => [
                    'in'  => ['lat' => $row['lat_in'] !== null ? (float)$row['lat_in'] : null, 'lng' => $row['lng_in'] !== null ? (float)$row['lng_in'] : null],
                    'out' => ['lat' => $row['lat_out'] !== null ? (float)$row['lat_out'] : null, 'lng' => $row['lng_out'] !== null ? (float)$row['lng_out'] : null],
                ],
            ];
        }
        $dStmt->close();
    }

    hrmis_json_out([
        'status'       => 'success',
        'company_code' => $companyCode !== '' ? $companyCode : null,
        'timezone'     => date_default_timezone_get(),
        'pagination'   => [
            'page'        => $page,
            'limit'       => $limit,
            'total'       => $total,
            'total_pages' => (int)ceil($total / $limit),
        ],
        'data'         => $records,
    ]);
}

// =========================================================================
// 3. GET /api/v1/attendance/summary  (Payroll-Ready Aggregated Metrics)
// =========================================================================
if ($endpoint === 'attendance/summary') {
    if ($method !== 'GET') {
        hrmis_json_out(['status' => 'error', 'message' => 'Use GET for /api/v1/attendance/summary'], 405);
    }

    $month    = trim((string)($_GET['month'] ?? ''));
    $from     = trim((string)($_GET['from'] ?? ''));
    $to       = trim((string)($_GET['to'] ?? ''));
    $branch   = trim((string)($_GET['branch'] ?? ''));
    $staffId  = trim((string)($_GET['staff_id'] ?? ''));

    if ($month !== '' && preg_match('/^\d{4}-\d{2}$/', $month)) {
        $from = $month . '-01';
        $to   = date('Y-m-t', strtotime($from));
    } else {
        if ($from === '') $from = date('Y-m-01');
        if ($to === '')   $to   = date('Y-m-d');
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $from) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $to)) {
            hrmis_json_out(['status' => 'error', 'error' => 'invalid_date', 'message' => 'Parameters from/to must be YYYY-MM-DD (or pass month=YYYY-MM).'], 400);
        }
    }

    $workStartStr  = get_system_setting($conn, 'hrmis_work_start_time', '08:00');
    $graceMinutes  = max(0, (int)get_system_setting($conn, 'hrmis_grace_minutes', '15'));
    $standardHours = max(1.0, (float)get_system_setting($conn, 'hrmis_standard_hours', '8'));

    // Load staff
    $sWhere  = ["deleted_at IS NULL"];
    $sTypes  = "";
    $sParams = [];
    if ($branch !== '') { $sWhere[] = "branch = ?"; $sTypes .= "s"; $sParams[] = $branch; }
    if ($staffId !== '') { $sWhere[] = "staff_id = ?"; $sTypes .= "s"; $sParams[] = $staffId; }

    $staffMap = [];
    $sSql = "SELECT staff_id, " . ($hasHrmisCol ? "hrmis_employee_id" : "NULL AS hrmis_employee_id") . ", full_name, email, department, job_title, branch FROM staff WHERE " . implode(' AND ', $sWhere) . " ORDER BY full_name ASC";
    $sStmt = $conn->prepare($sSql);
    if ($sStmt) {
        if ($sTypes !== '') $sStmt->bind_param($sTypes, ...$sParams);
        $sStmt->execute();
        $res = $sStmt->get_result();
        while ($r = $res->fetch_assoc()) {
            $staffMap[$r['staff_id']] = [
                'staff_id'           => $r['staff_id'],
                'hrmis_employee_id'  => $r['hrmis_employee_id'] ?: null,
                'full_name'          => $r['full_name'],
                'email'              => $r['email'] ?: null,
                'department'         => $r['department'] ?: null,
                'job_title'          => $r['job_title'] ?: null,
                'branch'             => $r['branch'] ?: null,
                'days_present'       => 0,
                'office_days'        => 0,
                'wfh_days'           => 0,
                'hybrid_days'        => 0,
                'completed_sessions' => 0,
                'missed_clock_outs'  => 0,
                'late_days'          => 0,
                'total_late_minutes' => 0,
                'total_hours'        => 0.0,
                'regular_hours'      => 0.0,
                'overtime_hours'     => 0.0,
                'first_clock_in'     => null,
                'last_clock_out'     => null,
                '_dates'             => [],
            ];
        }
        $sStmt->close();
    }

    // Load attendance in range
    $attCols = db_table_columns($conn, 'attendance');
    $selMode = in_array('work_mode', $attCols, true) ? 'work_mode' : "'office' AS work_mode";
    $aStmt = $conn->prepare("SELECT staff_id, clock_in, clock_out, status, total_hours, {$selMode} FROM attendance WHERE DATE(clock_in) BETWEEN ? AND ? ORDER BY clock_in ASC");
    if ($aStmt) {
        $aStmt->bind_param("ss", $from, $to);
        $aStmt->execute();
        $res = $aStmt->get_result();
        while ($row = $res->fetch_assoc()) {
            $sid = $row['staff_id'];
            if (!isset($staffMap[$sid])) continue;

            $entry = &$staffMap[$sid];
            $d = date('Y-m-d', strtotime($row['clock_in']));
            if (!isset($entry['_dates'][$d])) {
                $entry['_dates'][$d] = true;
                $entry['days_present']++;
                $mode = strtolower((string)($row['work_mode'] ?? 'office'));
                if ($mode === 'wfh') $entry['wfh_days']++;
                elseif ($mode === 'hybrid') $entry['hybrid_days']++;
                else $entry['office_days']++;
            }

            // Late calculation
            $expectedStart = strtotime($d . ' ' . $workStartStr . ':00');
            $actualIn      = strtotime($row['clock_in']);
            if ($expectedStart !== false && $actualIn !== false) {
                $lateSec = $actualIn - ($expectedStart + ($graceMinutes * 60));
                if ($lateSec > 0) {
                    $entry['late_days']++;
                    $entry['total_late_minutes'] += (int)ceil($lateSec / 60);
                }
            }

            if ($row['status'] === 'missed_out') {
                $entry['missed_clock_outs']++;
            } elseif (!empty($row['clock_out'])) {
                $entry['completed_sessions']++;
            }

            $hrs = (float)($row['total_hours'] ?? 0);
            $entry['total_hours'] += $hrs;
            if ($hrs > $standardHours) {
                $entry['regular_hours']  += $standardHours;
                $entry['overtime_hours'] += ($hrs - $standardHours);
            } else {
                $entry['regular_hours']  += $hrs;
            }

            if ($entry['first_clock_in'] === null || $row['clock_in'] < $entry['first_clock_in']) {
                $entry['first_clock_in'] = $row['clock_in'];
            }
            if (!empty($row['clock_out']) && ($entry['last_clock_out'] === null || $row['clock_out'] > $entry['last_clock_out'])) {
                $entry['last_clock_out'] = $row['clock_out'];
            }
            unset($entry);
        }
        $aStmt->close();
    }

    $summary = [];
    foreach ($staffMap as $item) {
        unset($item['_dates']);
        $item['total_hours']    = round($item['total_hours'], 2);
        $item['regular_hours']  = round($item['regular_hours'], 2);
        $item['overtime_hours'] = round($item['overtime_hours'], 2);
        $summary[] = $item;
    }

    hrmis_json_out([
        'status'       => 'success',
        'company_code' => $companyCode !== '' ? $companyCode : null,
        'period'       => ['from' => $from, 'to' => $to],
        'rules'        => [
            'work_start_time'     => $workStartStr,
            'grace_minutes'       => $graceMinutes,
            'standard_daily_hours'=> $standardHours,
        ],
        'total_staff'  => count($summary),
        'data'         => $summary,
    ]);
}

// =========================================================================
// 4. GET /api/v1/live-status  (Real-Time Clocked-In / Absent Snapshot)
// =========================================================================
if ($endpoint === 'live-status') {
    if ($method !== 'GET') {
        hrmis_json_out(['status' => 'error', 'message' => 'Use GET for /api/v1/live-status'], 405);
    }

    $date   = trim((string)($_GET['date'] ?? date('Y-m-d')));
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
        hrmis_json_out(['status' => 'error', 'error' => 'invalid_date', 'message' => 'Parameter date must be in YYYY-MM-DD format.'], 400);
    }
    $branch = trim((string)($_GET['branch'] ?? ''));

    $attCols = db_table_columns($conn, 'attendance');
    $selMode = in_array('work_mode', $attCols, true) ? 'a.work_mode' : "'office' AS work_mode";
    $selBrIn = in_array('branch_in', $attCols, true) ? 'a.branch_in' : 'NULL AS branch_in';

    $sql = "SELECT s.staff_id, {$hrmisSelect}, s.full_name, s.email, s.department, s.branch,
                   a.id AS attendance_id, a.clock_in, a.clock_out, a.status, a.total_hours, {$selMode}, {$selBrIn}
            FROM staff s
            LEFT JOIN attendance a ON a.staff_id = s.staff_id AND DATE(a.clock_in) = ?
            WHERE s.deleted_at IS NULL" . ($branch !== '' ? " AND s.branch = ?" : "") . "
            ORDER BY s.full_name ASC, a.id DESC";

    $stmt = $conn->prepare($sql);
    $clockedInNow = [];
    $completed    = [];
    $notClockedIn = [];
    $wfhCount     = 0;

    if ($stmt) {
        if ($branch !== '') $stmt->bind_param("ss", $date, $branch);
        else $stmt->bind_param("s", $date);
        $stmt->execute();
        $res = $stmt->get_result();
        $seen = [];
        while ($row = $res->fetch_assoc()) {
            $sid = $row['staff_id'];
            if (isset($seen[$sid])) continue;
            $seen[$sid] = true;

            $item = [
                'staff_id'          => $sid,
                'hrmis_employee_id' => $row['hrmis_employee_id'] ?: null,
                'full_name'         => $row['full_name'],
                'email'             => $row['email'] ?: null,
                'department'        => $row['department'] ?: null,
                'branch'            => $row['branch'] ?: null,
                'clock_in'          => $row['clock_in'],
                'clock_out'         => $row['clock_out'],
                'work_mode'         => $row['clock_in'] ? ($row['work_mode'] ?: 'office') : null,
                'branch_in'         => $row['branch_in'] ?: null,
                'total_hours'       => $row['total_hours'] !== null ? (float)$row['total_hours'] : 0.0,
            ];

            if (!empty($row['clock_in'])) {
                if (in_array(strtolower((string)$item['work_mode']), ['wfh', 'hybrid'], true)) {
                    $wfhCount++;
                }
                if (empty($row['clock_out'])) {
                    $clockedInNow[] = $item;
                } else {
                    $completed[] = $item;
                }
            } else {
                $notClockedIn[] = $item;
            }
        }
        $stmt->close();
    }

    hrmis_json_out([
        'status'       => 'success',
        'date'         => $date,
        'company_code' => $companyCode !== '' ? $companyCode : null,
        'counts'       => [
            'total_staff'     => count($clockedInNow) + count($completed) + count($notClockedIn),
            'clocked_in_now'  => count($clockedInNow),
            'completed_today' => count($completed),
            'not_clocked_in'  => count($notClockedIn),
            'wfh_or_hybrid'   => $wfhCount,
        ],
        'clocked_in'     => $clockedInNow,
        'completed'      => $completed,
        'not_clocked_in' => $notClockedIn,
    ]);
}

// =========================================================================
// 5. GET /api/v1/staff  (Active Staff Directory)
// =========================================================================
if ($endpoint === 'staff') {
    if ($method !== 'GET') {
        hrmis_json_out(['status' => 'error', 'message' => 'Use GET for /api/v1/staff'], 405);
    }

    $branch = trim((string)($_GET['branch'] ?? ''));
    $hasCard = db_has_column($conn, 'staff', 'card_uid');
    $hasFp   = db_has_column($conn, 'staff', 'fingerprint_id');

    $sql = "SELECT staff_id, " . ($hasHrmisCol ? "hrmis_employee_id" : "NULL AS hrmis_employee_id") . ",
                   full_name, email, phone, department, job_title, branch,
                   " . ($hasCard ? "card_uid" : "NULL AS card_uid") . ",
                   " . ($hasFp ? "fingerprint_id" : "NULL AS fingerprint_id") . "
            FROM staff
            WHERE deleted_at IS NULL" . ($branch !== '' ? " AND branch = ?" : "") . "
            ORDER BY full_name ASC";

    $stmt = $conn->prepare($sql);
    $staff = [];
    if ($stmt) {
        if ($branch !== '') $stmt->bind_param("s", $branch);
        $stmt->execute();
        $res = $stmt->get_result();
        while ($row = $res->fetch_assoc()) {
            $staff[] = [
                'staff_id'          => $row['staff_id'],
                'hrmis_employee_id' => $row['hrmis_employee_id'] ?: null,
                'full_name'         => $row['full_name'],
                'email'             => $row['email'] ?: null,
                'phone'             => $row['phone'] ?: null,
                'department'        => $row['department'] ?: null,
                'job_title'         => $row['job_title'] ?: null,
                'branch'            => $row['branch'] ?: null,
                'has_card'          => !empty($row['card_uid']),
                'has_fingerprint'   => !empty($row['fingerprint_id']),
            ];
        }
        $stmt->close();
    }

    hrmis_json_out([
        'status'       => 'success',
        'company_code' => $companyCode !== '' ? $companyCode : null,
        'count'        => count($staff),
        'data'         => $staff,
    ]);
}

// =========================================================================
// 6. POST /api/v1/staff/sync  (Two-Way Staff Upsert / HRMIS ID Mapping)
// =========================================================================
if ($endpoint === 'staff/sync') {
    if ($method !== 'POST') {
        hrmis_json_out(['status' => 'error', 'message' => 'Use POST for /api/v1/staff/sync'], 405);
    }

    $body = json_decode(file_get_contents('php://input'), true);
    if (!is_array($body)) {
        hrmis_json_out(['status' => 'error', 'message' => 'Invalid JSON payload.'], 400);
    }

    $employees = isset($body['employees']) && is_array($body['employees']) ? $body['employees'] : [$body];
    $created = 0;
    $updated = 0;
    $deactivated = 0;
    $errors = [];

    foreach ($employees as $idx => $emp) {
        if (!is_array($emp)) continue;
        $sid        = trim((string)($emp['staff_id'] ?? ''));
        $hrmisId    = trim((string)($emp['hrmis_employee_id'] ?? ''));
        $fullName   = trim((string)($emp['full_name'] ?? ''));
        $email      = trim((string)($emp['email'] ?? ''));
        $phone      = trim((string)($emp['phone'] ?? ''));
        $department = trim((string)($emp['department'] ?? ''));
        $jobTitle   = trim((string)($emp['job_title'] ?? ''));
        $branch     = trim((string)($emp['branch'] ?? ''));
        $isActive   = !isset($emp['active']) || (bool)$emp['active'];

        if ($sid === '' && $hrmisId === '' && $email === '') {
            $errors[] = "Item #{$idx}: provide at least one of staff_id, hrmis_employee_id, or email.";
            continue;
        }

        // Find existing staff by staff_id, hrmis_employee_id, or email
        $existing = null;
        if ($sid !== '') {
            $st = $conn->prepare("SELECT id, staff_id FROM staff WHERE staff_id = ? LIMIT 1");
            if ($st) { $st->bind_param("s", $sid); $st->execute(); $existing = $st->get_result()->fetch_assoc(); $st->close(); }
        }
        if (!$existing && $hrmisId !== '' && $hasHrmisCol) {
            $st = $conn->prepare("SELECT id, staff_id FROM staff WHERE hrmis_employee_id = ? LIMIT 1");
            if ($st) { $st->bind_param("s", $hrmisId); $st->execute(); $existing = $st->get_result()->fetch_assoc(); $st->close(); }
        }
        if (!$existing && $email !== '') {
            $st = $conn->prepare("SELECT id, staff_id FROM staff WHERE email = ? LIMIT 1");
            if ($st) { $st->bind_param("s", $email); $st->execute(); $existing = $st->get_result()->fetch_assoc(); $st->close(); }
        }

        if ($existing) {
            if (!$isActive) {
                $del = $conn->prepare("UPDATE staff SET deleted_at = NOW() WHERE id = ?");
                if ($del) { $id = (int)$existing['id']; $del->bind_param("i", $id); $del->execute(); $del->close(); $deactivated++; }
                continue;
            }
            $sets = ["deleted_at = NULL"];
            $uTypes = "";
            $uParams = [];
            if ($hrmisId !== '' && $hasHrmisCol) { $sets[] = "hrmis_employee_id = ?"; $uTypes .= "s"; $uParams[] = $hrmisId; }
            if ($fullName !== '')   { $sets[] = "full_name = ?";  $uTypes .= "s"; $uParams[] = $fullName; }
            if ($email !== '')      { $sets[] = "email = ?";      $uTypes .= "s"; $uParams[] = $email; }
            if ($phone !== '')      { $sets[] = "phone = ?";      $uTypes .= "s"; $uParams[] = $phone; }
            if ($department !== '') { $sets[] = "department = ?"; $uTypes .= "s"; $uParams[] = $department; }
            if ($jobTitle !== '')   { $sets[] = "job_title = ?";  $uTypes .= "s"; $uParams[] = $jobTitle; }
            if ($branch !== '')     { $sets[] = "branch = ?";     $uTypes .= "s"; $uParams[] = $branch; }

            $uTypes .= "i";
            $uParams[] = (int)$existing['id'];
            $upd = $conn->prepare("UPDATE staff SET " . implode(', ', $sets) . " WHERE id = ?");
            if ($upd) {
                $upd->bind_param($uTypes, ...$uParams);
                if ($upd->execute()) $updated++;
                else $errors[] = "Item #{$idx}: update failed ({$upd->error})";
                $upd->close();
            }
        } else {
            if (!$isActive) continue;
            $newSid = $sid !== '' ? $sid : ($hrmisId !== '' ? $hrmisId : 'EMP-' . strtoupper(substr(md5($email), 0, 6)));
            if ($fullName === '') {
                $errors[] = "Item #{$idx} ({$newSid}): full_name is required when creating a new staff record.";
                continue;
            }
            $defaultPass = password_hash($newSid, PASSWORD_DEFAULT);
            $cols = ['staff_id', 'full_name', 'job_title', 'department', 'branch', 'email', 'phone', 'password', 'photo'];
            $vals = ['?', '?', '?', '?', '?', '?', '?', '?', "''"];
            $iTypes = "ssssssss";
            $iParams = [$newSid, $fullName, $jobTitle, $department, $branch, $email, $phone, $defaultPass];
            if ($hasHrmisCol && $hrmisId !== '') {
                $cols[] = 'hrmis_employee_id';
                $vals[] = '?';
                $iTypes .= 's';
                $iParams[] = $hrmisId;
            }
            if (db_has_column($conn, 'staff', 'must_change_password')) {
                $cols[] = 'must_change_password';
                $vals[] = '1';
            }
            $ins = $conn->prepare("INSERT INTO staff (" . implode(', ', $cols) . ") VALUES (" . implode(', ', $vals) . ")");
            if ($ins) {
                $ins->bind_param($iTypes, ...$iParams);
                if ($ins->execute()) $created++;
                else $errors[] = "Item #{$idx} ({$newSid}): insert failed ({$ins->error})";
                $ins->close();
            }
        }
    }

    hrmis_json_out([
        'status'      => empty($errors) ? 'success' : 'partial',
        'created'     => $created,
        'updated'     => $updated,
        'deactivated' => $deactivated,
        'errors'      => $errors,
    ]);
}
