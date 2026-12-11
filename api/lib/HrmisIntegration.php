<?php
/**
 * HRMIS INTEGRATION & OPEN API LIBRARY — TDS Attendance System
 *
 * Provides:
 *  - Auto-healing database tables (api_keys, hrmis_webhook_logs, staff.hrmis_employee_id)
 *  - Secure API Key generation, hashing (SHA-256), scoping, IP allowlisting, and authentication
 *  - Real-time HMAC-SHA256 signed Outbound Webhooks on every clock-in / clock-out event
 *  - Webhook delivery logging, test events, and one-click retry
 */

if (!function_exists('hrmis_ensure_schema')) {
    function hrmis_ensure_schema(mysqli $conn): void
    {
        static $done = false;
        if ($done) return;
        $done = true;

        try {
            // 1. API Keys table
            $conn->query("CREATE TABLE IF NOT EXISTS `api_keys` (
                `id` INT AUTO_INCREMENT PRIMARY KEY,
                `label` VARCHAR(120) NOT NULL,
                `key_prefix` VARCHAR(24) NOT NULL,
                `key_hash` VARCHAR(64) NOT NULL,
                `scopes` VARCHAR(255) NOT NULL DEFAULT 'attendance:read,staff:read,summary:read',
                `allowed_ips` TEXT NULL,
                `is_active` TINYINT(1) NOT NULL DEFAULT 1,
                `last_used_at` DATETIME NULL,
                `last_used_ip` VARCHAR(60) NULL,
                `request_count` INT NOT NULL DEFAULT 0,
                `created_by` VARCHAR(100) NULL,
                `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                UNIQUE KEY `uq_api_key_hash` (`key_hash`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

            // 2. Webhook delivery logs table
            $conn->query("CREATE TABLE IF NOT EXISTS `hrmis_webhook_logs` (
                `id` INT AUTO_INCREMENT PRIMARY KEY,
                `event_type` VARCHAR(60) NOT NULL,
                `staff_id` VARCHAR(50) NULL,
                `attendance_id` INT NULL,
                `target_url` VARCHAR(500) NOT NULL,
                `payload` LONGTEXT NOT NULL,
                `http_status` INT NULL,
                `response_body` TEXT NULL,
                `status` VARCHAR(20) NOT NULL DEFAULT 'failed',
                `attempts` INT NOT NULL DEFAULT 1,
                `duration_ms` INT NULL,
                `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                KEY `idx_wh_created` (`created_at`),
                KEY `idx_wh_status` (`status`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

            // 3. Optional HRMIS Employee ID mapping column on staff
            if (function_exists('db_has_table') && db_has_table($conn, 'staff') && function_exists('db_has_column') && !db_has_column($conn, 'staff', 'hrmis_employee_id')) {
                $conn->query("ALTER TABLE `staff` ADD COLUMN `hrmis_employee_id` VARCHAR(100) NULL AFTER `staff_id`");
            }

            // 4. Seed default HRMIS settings if not yet present
            if (function_exists('get_system_setting') && function_exists('set_system_setting')) {
                if (get_system_setting($conn, 'hrmis_webhook_secret', '') === '') {
                    set_system_setting($conn, 'hrmis_webhook_secret', 'whsec_' . bin2hex(random_bytes(24)));
                }
                if (get_system_setting($conn, 'hrmis_api_enabled', '') === '') {
                    set_system_setting($conn, 'hrmis_api_enabled', '1');
                }
                if (get_system_setting($conn, 'hrmis_work_start_time', '') === '') {
                    set_system_setting($conn, 'hrmis_work_start_time', '08:00');
                }
                if (get_system_setting($conn, 'hrmis_grace_minutes', '') === '') {
                    set_system_setting($conn, 'hrmis_grace_minutes', '15');
                }
                if (get_system_setting($conn, 'hrmis_standard_hours', '') === '') {
                    set_system_setting($conn, 'hrmis_standard_hours', '8');
                }
            }
        } catch (Throwable $t) {
            // Never interrupt page or clocking flow on auto-heal failure
        }
    }
}

if (!function_exists('hrmis_get_base_url')) {
    function hrmis_get_base_url(): string
    {
        $scheme = (function_exists('is_https_request') && is_https_request()) ? 'https' : 'http';
        $rawHost = (string)($_SERVER['HTTP_HOST'] ?? 'localhost');
        $host    = preg_replace('/[^a-zA-Z0-9.\-:]/', '', $rawHost) ?: 'localhost';
        return $scheme . '://' . $host;
    }
}

if (!function_exists('hrmis_get_client_ip')) {
    function hrmis_get_client_ip(): string
    {
        if (!empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
            $parts = explode(',', $_SERVER['HTTP_X_FORWARDED_FOR']);
            return trim($parts[0]);
        }
        return $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';
    }
}

if (!function_exists('hrmis_generate_api_key')) {
    function hrmis_generate_api_key(mysqli $conn, string $label, string $scopes, string $allowed_ips = '', string $created_by = 'Admin'): array
    {
        hrmis_ensure_schema($conn);

        $label = trim($label);
        if ($label === '') {
            return ['success' => false, 'message' => 'Integration name / label is required.'];
        }

        $validScopes = ['attendance:read', 'summary:read', 'staff:read', 'staff:write'];
        $requested   = array_filter(array_map('trim', explode(',', $scopes)));
        $cleanScopes = array_values(array_intersect($requested, $validScopes));
        if (empty($cleanScopes)) {
            $cleanScopes = ['attendance:read', 'summary:read', 'staff:read'];
        }
        $scopeStr = implode(',', $cleanScopes);

        $rawSecret = 'tds_live_' . bin2hex(random_bytes(24));
        $prefix    = substr($rawSecret, 0, 16) . '...';
        $hash      = hash('sha256', $rawSecret);
        $ips       = trim($allowed_ips);

        $stmt = $conn->prepare("INSERT INTO `api_keys` (label, key_prefix, key_hash, scopes, allowed_ips, is_active, created_by) VALUES (?, ?, ?, ?, ?, 1, ?)");
        if (!$stmt) {
            return ['success' => false, 'message' => 'Database error: ' . $conn->error];
        }
        $stmt->bind_param("ssssss", $label, $prefix, $hash, $scopeStr, $ips, $created_by);
        $ok = $stmt->execute();
        $id = (int)$stmt->insert_id;
        $err = $stmt->error;
        $stmt->close();

        if (!$ok) {
            return ['success' => false, 'message' => 'Failed to create API key: ' . $err];
        }

        return [
            'success'    => true,
            'id'         => $id,
            'label'      => $label,
            'key_prefix' => $prefix,
            'api_key'    => $rawSecret,
            'scopes'     => $scopeStr
        ];
    }
}

if (!function_exists('hrmis_extract_request_key')) {
    function hrmis_extract_request_key(): string
    {
        $headers = function_exists('getallheaders') ? getallheaders() : [];
        $norm = [];
        foreach ($headers as $k => $v) {
            $norm[strtolower($k)] = trim((string)$v);
        }

        $auth = $norm['authorization'] ?? ($_SERVER['HTTP_AUTHORIZATION'] ?? ($_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? ''));
        if ($auth !== '' && stripos($auth, 'Bearer ') === 0) {
            return trim(substr($auth, 7));
        }

        if (!empty($norm['x-api-key'])) {
            return $norm['x-api-key'];
        }
        if (!empty($_SERVER['HTTP_X_API_KEY'])) {
            return trim((string)$_SERVER['HTTP_X_API_KEY']);
        }
        if (!empty($_GET['api_key'])) {
            return trim((string)$_GET['api_key']);
        }
        return '';
    }
}

if (!function_exists('hrmis_authenticate_request')) {
    function hrmis_authenticate_request(mysqli $conn, string $required_scope = ''): array
    {
        hrmis_ensure_schema($conn);

        $apiEnabled = function_exists('get_system_setting') ? get_system_setting($conn, 'hrmis_api_enabled', '1') : '1';
        if ($apiEnabled !== '1') {
            return ['ok' => false, 'code' => 503, 'error' => 'api_disabled', 'message' => 'External HRMIS API access is currently disabled in Admin Settings.'];
        }

        $rawKey = hrmis_extract_request_key();
        if ($rawKey === '') {
            return ['ok' => false, 'code' => 401, 'error' => 'missing_api_key', 'message' => 'Missing API key. Pass Authorization: Bearer <API_KEY> or X-API-Key header.'];
        }

        $hash = hash('sha256', $rawKey);
        $stmt = $conn->prepare("SELECT id, label, key_prefix, scopes, allowed_ips, is_active FROM `api_keys` WHERE key_hash = ? LIMIT 1");
        if (!$stmt) {
            return ['ok' => false, 'code' => 500, 'error' => 'db_error', 'message' => 'API key lookup failed.'];
        }
        $stmt->bind_param("s", $hash);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if (!$row) {
            return ['ok' => false, 'code' => 401, 'error' => 'invalid_api_key', 'message' => 'Invalid API key.'];
        }

        if ((int)$row['is_active'] !== 1) {
            return ['ok' => false, 'code' => 403, 'error' => 'revoked_api_key', 'message' => 'This API key has been disabled or revoked.'];
        }

        $clientIp = hrmis_get_client_ip();
        $allowedIps = trim((string)($row['allowed_ips'] ?? ''));
        if ($allowedIps !== '') {
            $list = array_filter(array_map('trim', explode(',', $allowedIps)));
            if (!empty($list) && !in_array($clientIp, $list, true) && !in_array('*', $list, true)) {
                return ['ok' => false, 'code' => 403, 'error' => 'ip_not_allowed', 'message' => "Client IP ({$clientIp}) is not allowlisted for this API key."];
            }
        }

        $keyScopes = array_filter(array_map('trim', explode(',', (string)$row['scopes'])));
        if ($required_scope !== '' && !in_array($required_scope, $keyScopes, true)) {
            return ['ok' => false, 'code' => 403, 'error' => 'insufficient_scope', 'message' => "API key lacks required scope: {$required_scope}."];
        }

        // Update usage metrics asynchronously (non-fatal)
        try {
            $upd = $conn->prepare("UPDATE `api_keys` SET last_used_at = NOW(), last_used_ip = ?, request_count = request_count + 1 WHERE id = ?");
            if ($upd) {
                $keyId = (int)$row['id'];
                $upd->bind_param("si", $clientIp, $keyId);
                $upd->execute();
                $upd->close();
            }
        } catch (Throwable $t) {}

        $row['scopes_array'] = $keyScopes;
        return ['ok' => true, 'key' => $row];
    }
}

if (!function_exists('hrmis_dispatch_webhook')) {
    function hrmis_dispatch_webhook(
        mysqli $conn,
        string $event_type,
        array $data,
        ?string $staff_id = null,
        ?int $attendance_id = null,
        ?string $override_url = null,
        ?int $retry_log_id = null
    ): array {
        hrmis_ensure_schema($conn);

        $isTest  = ($event_type === 'webhook.test');
        $enabled = function_exists('get_system_setting') ? get_system_setting($conn, 'hrmis_webhook_enabled', '0') : '0';
        $url     = $override_url !== null ? trim($override_url) : trim(get_system_setting($conn, 'hrmis_webhook_url', ''));

        if (!$isTest && $enabled !== '1') {
            return ['skipped' => true, 'reason' => 'webhook_disabled'];
        }
        if ($url === '' || !preg_match('#^https?://#i', $url)) {
            return ['success' => false, 'error' => 'Invalid or empty Webhook URL. Must start with http:// or https://'];
        }

        $secret      = get_system_setting($conn, 'hrmis_webhook_secret', '');
        $companyCode = get_system_setting($conn, 'hrmis_company_code', '');
        $eventId     = 'evt_' . bin2hex(random_bytes(10));

        $envelope = [
            'event'        => $event_type,
            'event_id'     => $eventId,
            'timestamp'    => date('c'),
            'timezone'     => date_default_timezone_get(),
            'company_code' => $companyCode !== '' ? $companyCode : null,
            'data'         => $data,
        ];

        $payloadJson = json_encode($envelope, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $signature   = hash_hmac('sha256', $payloadJson, $secret);

        $headers = [
            'Content-Type: application/json',
            'User-Agent: TDS-Attendance-Webhook/1.0',
            'X-TDS-Event: ' . $event_type,
            'X-TDS-Delivery: ' . $eventId,
            'X-TDS-Timestamp: ' . time(),
            'X-TDS-Signature: sha256=' . $signature,
        ];

        $startMs  = (int)round(microtime(true) * 1000);
        $httpCode = 0;
        $respBody = '';
        $curlErr  = '';

        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_POST           => true,
                CURLOPT_POSTFIELDS     => $payloadJson,
                CURLOPT_HTTPHEADER     => $headers,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CONNECTTIMEOUT => 4,
                CURLOPT_TIMEOUT        => 6,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_SSL_VERIFYPEER => true,
            ]);
            $resp = curl_exec($ch);
            $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $curlErr  = curl_error($ch);
            curl_close($ch);
            $respBody = is_string($resp) ? substr($resp, 0, 1000) : ($curlErr ?: 'No response');
        } else {
            $ctx = stream_context_create([
                'http' => [
                    'method'        => 'POST',
                    'header'        => implode("\r\n", $headers),
                    'content'       => $payloadJson,
                    'timeout'       => 6,
                    'ignore_errors' => true,
                ],
            ]);
            $resp = @file_get_contents($url, false, $ctx);
            if (isset($http_response_header[0]) && preg_match('/\s(\d{3})\s/', $http_response_header[0], $m)) {
                $httpCode = (int)$m[1];
            }
            $respBody = is_string($resp) ? substr($resp, 0, 1000) : 'Connection failed';
        }

        $durationMs = max(1, (int)round(microtime(true) * 1000) - $startMs);
        $isSuccess  = ($httpCode >= 200 && $httpCode < 300);
        $statusStr  = $isSuccess ? 'success' : 'failed';

        try {
            if ($retry_log_id !== null && $retry_log_id > 0) {
                $upd = $conn->prepare("UPDATE `hrmis_webhook_logs` SET http_status = ?, response_body = ?, status = ?, attempts = attempts + 1, duration_ms = ?, target_url = ? WHERE id = ?");
                if ($upd) {
                    $upd->bind_param("issisi", $httpCode, $respBody, $statusStr, $durationMs, $url, $retry_log_id);
                    $upd->execute();
                    $upd->close();
                }
            } else {
                $ins = $conn->prepare("INSERT INTO `hrmis_webhook_logs` (event_type, staff_id, attendance_id, target_url, payload, http_status, response_body, status, attempts, duration_ms) VALUES (?, ?, ?, ?, ?, ?, ?, ?, 1, ?)");
                if ($ins) {
                    $ins->bind_param("ssississi", $event_type, $staff_id, $attendance_id, $url, $payloadJson, $httpCode, $respBody, $statusStr, $durationMs);
                    $ins->execute();
                    $ins->close();
                }
            }
        } catch (Throwable $t) {}

        return [
            'success'       => $isSuccess,
            'event_id'      => $eventId,
            'http_status'   => $httpCode,
            'duration_ms'   => $durationMs,
            'response_body' => $respBody,
            'error'         => $isSuccess ? null : ($curlErr ?: "HTTP {$httpCode}"),
        ];
    }
}

if (!function_exists('hrmis_emit_attendance_event')) {
    /**
     * Safe, non-blocking helper called right after any clock-in or clock-out.
     * Short-circuits immediately when webhooks are disabled (0ms overhead).
     */
    function hrmis_emit_attendance_event(mysqli $conn, string $event_type, string $staff_id, ?int $attendance_id = null, array $extra = []): void
    {
        try {
            if (!function_exists('get_system_setting')) return;
            if (get_system_setting($conn, 'hrmis_webhook_enabled', '0') !== '1') return;
            $url = trim(get_system_setting($conn, 'hrmis_webhook_url', ''));
            if ($url === '') return;

            hrmis_ensure_schema($conn);

            // Load staff info
            $hasHrmisId = function_exists('db_has_column') && db_has_column($conn, 'staff', 'hrmis_employee_id');
            $staffSql = $hasHrmisId
                ? "SELECT staff_id, hrmis_employee_id, full_name, email, phone, department, job_title, branch FROM staff WHERE staff_id = ? LIMIT 1"
                : "SELECT staff_id, NULL AS hrmis_employee_id, full_name, email, phone, department, job_title, branch FROM staff WHERE staff_id = ? LIMIT 1";
            $staffRow = [];
            $st = $conn->prepare($staffSql);
            if ($st) {
                $st->bind_param("s", $staff_id);
                $st->execute();
                $staffRow = $st->get_result()->fetch_assoc() ?: [];
                $st->close();
            }

            // Load latest attendance row
            $attRow = [];
            if ($attendance_id !== null && $attendance_id > 0) {
                $at = $conn->prepare("SELECT * FROM attendance WHERE id = ? LIMIT 1");
                if ($at) {
                    $at->bind_param("i", $attendance_id);
                    $at->execute();
                    $attRow = $at->get_result()->fetch_assoc() ?: [];
                    $at->close();
                }
            }
            if (empty($attRow)) {
                $at = $conn->prepare("SELECT * FROM attendance WHERE staff_id = ? ORDER BY id DESC LIMIT 1");
                if ($at) {
                    $at->bind_param("s", $staff_id);
                    $at->execute();
                    $attRow = $at->get_result()->fetch_assoc() ?: [];
                    $at->close();
                }
            }

            $attId = isset($attRow['id']) ? (int)$attRow['id'] : $attendance_id;
            $payloadData = array_merge([
                'attendance_id'     => $attId,
                'staff_id'          => $staff_id,
                'hrmis_employee_id' => $staffRow['hrmis_employee_id'] ?? null,
                'full_name'         => $staffRow['full_name'] ?? null,
                'email'             => $staffRow['email'] ?? null,
                'department'        => $staffRow['department'] ?? null,
                'job_title'         => $staffRow['job_title'] ?? null,
                'assigned_branch'   => $staffRow['branch'] ?? null,
                'date'              => !empty($attRow['clock_in']) ? date('Y-m-d', strtotime($attRow['clock_in'])) : date('Y-m-d'),
                'clock_in'          => $attRow['clock_in'] ?? null,
                'clock_out'         => $attRow['clock_out'] ?? null,
                'status'            => $attRow['status'] ?? ($event_type === 'attendance.clock_out' ? 'out' : 'in'),
                'work_mode'         => $attRow['work_mode'] ?? 'office',
                'source'            => $attRow['source'] ?? 'web',
                'branch_in'         => $attRow['branch_in'] ?? null,
                'branch_out'        => $attRow['branch_out'] ?? null,
                'is_geofenced'      => isset($attRow['is_geofenced']) ? (bool)$attRow['is_geofenced'] : null,
                'total_hours'       => isset($attRow['total_hours']) ? (float)$attRow['total_hours'] : 0.0,
                'wfh_task'          => $attRow['wfh_task'] ?? null,
                'coordinates'       => [
                    'in'  => ['lat' => isset($attRow['lat_in']) ? (float)$attRow['lat_in'] : null, 'lng' => isset($attRow['lng_in']) ? (float)$attRow['lng_in'] : null],
                    'out' => ['lat' => isset($attRow['lat_out']) ? (float)$attRow['lat_out'] : null, 'lng' => isset($attRow['lng_out']) ? (float)$attRow['lng_out'] : null],
                ],
            ], $extra);

            hrmis_dispatch_webhook($conn, $event_type, $payloadData, $staff_id, $attId);
        } catch (Throwable $t) {
            // Silent fail — never interrupt attendance recording
        }
    }
}
