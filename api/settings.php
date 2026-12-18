<?php
include(__DIR__ . "/includes/config.php");
require_once(__DIR__ . "/lib/HrmisIntegration.php");
require_once(__DIR__ . "/lib/WebPush.php");

if (!isset($_SESSION['admin_id'])) {
    header("Location: index.php");
    exit;
}

if (!isset($_SESSION['role']) || !in_array($_SESSION['role'], ['admin', 'super_admin'])) {
    die("<h2 style='color:red;text-align:center;margin-top:100px;font-family:sans-serif;'>Access Denied.</h2>");
}

// Instant AJAX handler for Company Holiday Mode Toggle (Pause Clocking & Alarms)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['ajax_action'] ?? '') === 'save_holiday_mode') {
    header('Content-Type: application/json; charset=utf-8');
    $holidayOn   = (($_POST['company_holiday_mode'] ?? '0') === '1') ? '1' : '0';
    $holidayName = trim((string)($_POST['company_holiday_name'] ?? ''));
    if ($holidayName === '') $holidayName = 'Company Public Holiday';
    $holidayName = mb_substr($holidayName, 0, 120, 'UTF-8');

    set_system_setting($conn, 'company_holiday_mode', $holidayOn);
    set_system_setting($conn, 'company_holiday_name', $holidayName);

    try {
        $adminUser = $_SESSION['admin'] ?? 'Admin';
        $ip        = $_SERVER['REMOTE_ADDR'] ?? '';
        $detail    = $holidayOn === '1'
            ? "Admin ({$adminUser}) ENABLED Company Holiday Mode ({$holidayName}) — clocking & alarms paused."
            : "Admin ({$adminUser}) DISABLED Company Holiday Mode — normal working attendance & alarms resumed.";
        $aud = $conn->prepare("INSERT INTO `audit_log` (staff_id, full_name, event_type, event_detail, ip_address) VALUES ('admin', ?, 'company_holiday_toggle', ?, ?)");
        if ($aud) { $aud->bind_param("sss", $adminUser, $detail, $ip); $aud->execute(); $aud->close(); }
    } catch (Throwable $t) {}

    echo json_encode([
        'status'  => 'success',
        'enabled' => ($holidayOn === '1'),
        'name'    => $holidayName,
        'message' => ($holidayOn === '1')
            ? "🎄 Company Holiday Mode is now ON ({$holidayName}). All staff clocking & alarm reminders are paused!"
            : "✅ Normal Working Mode resumed! Staff can clock in/out and scheduled alarms are active again.",
    ]);
    exit;
}

// Ensure auto-backup columns exist
if (!db_has_column($conn, 'admin', 'auto_backup_freq')) {
    $conn->query("ALTER TABLE `admin` ADD COLUMN `auto_backup_freq` VARCHAR(20) DEFAULT 'never'");
}
if (!db_has_column($conn, 'admin', 'auto_backup_type')) {
    $conn->query("ALTER TABLE `admin` ADD COLUMN `auto_backup_type` VARCHAR(30) DEFAULT 'both'");
}
if (!db_has_column($conn, 'admin', 'last_backup_time')) {
    $conn->query("ALTER TABLE `admin` ADD COLUMN `last_backup_time` DATETIME NULL");
}

$success = "";
$error = "";

/* UPDATE SETTINGS */
if (isset($_POST['update_settings'])) {
    $username = trim($_POST['username']);
    $password = trim($_POST['password']);
    $admin_id = $_SESSION['admin_id'];

    if (empty($username)) {
        $error = "Username cannot be empty";
    } else {
        $auto_backup = $_POST['auto_backup_freq'] ?? 'never';
        $auto_type   = $_POST['auto_backup_type'] ?? 'both';

        if (!empty($password)) {
            $hashedPassword = password_hash($password, PASSWORD_DEFAULT);
            $stmt = $conn->prepare(
                "UPDATE admin SET username = ?, password = ?, auto_backup_freq = ?, auto_backup_type = ? WHERE id = ?"
            );
            $stmt->bind_param("ssssi", $username, $hashedPassword, $auto_backup, $auto_type, $admin_id);
        } else {
            $stmt = $conn->prepare(
                "UPDATE admin SET username = ?, auto_backup_freq = ?, auto_backup_type = ? WHERE id = ?"
            );
            $stmt->bind_param("sssi", $username, $auto_backup, $auto_type, $admin_id);
        }

        if ($stmt->execute()) {
            // Save Work From Home (WFH) settings
            $selected_wfh_days = isset($_POST['wfh_days']) && is_array($_POST['wfh_days']) ? $_POST['wfh_days'] : [];
            $valid_days = ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'];
            $clean_wfh_days = array_values(array_intersect($selected_wfh_days, $valid_days));
            $wfh_days_str = implode(',', $clean_wfh_days);
            set_system_setting($conn, 'wfh_days', $wfh_days_str);

            // Save Applicable Branches for WFH
            $wfh_branches_all = isset($_POST['wfh_branches_all']) ? '1' : '0';
            $selected_wfh_branches = isset($_POST['wfh_branches']) && is_array($_POST['wfh_branches']) ? $_POST['wfh_branches'] : [];
            if ($wfh_branches_all === '1' || empty($selected_wfh_branches) || in_array('all', $selected_wfh_branches, true)) {
                $wfh_branches_str = 'all';
            } else {
                $clean_branches = array_values(array_filter(array_map('trim', $selected_wfh_branches), function($b) { return !empty($b) && $b !== 'all'; }));
                $wfh_branches_str = empty($clean_branches) ? 'all' : implode(',', $clean_branches);
            }
            set_system_setting($conn, 'wfh_branches', $wfh_branches_str);

            $wfh_task_req = isset($_POST['wfh_task_required']) ? '1' : '0';
            set_system_setting($conn, 'wfh_task_required', $wfh_task_req);

            $success = "Settings updated successfully";
            $_SESSION['admin'] = $username;
        } else {
            $error = "Failed to update settings";
        }
        $stmt->close();
    }
}

/* FETCH CURRENT ADMIN */
$admin_id = $_SESSION['admin_id'];
$stmt = $conn->prepare("SELECT username, auto_backup_freq, auto_backup_type, email FROM `admin` WHERE id = ?");
$stmt->bind_param("i", $admin_id);
$stmt->execute();
$admin = $stmt->get_result()->fetch_assoc();
if (!isset($admin['auto_backup_freq'])) $admin['auto_backup_freq'] = 'never';
if (!isset($admin['auto_backup_type'])) $admin['auto_backup_type'] = 'both';
$stmt->close();

/* FETCH CURRENT WFH SETTINGS */
$current_wfh_days = get_wfh_days($conn);
$current_wfh_branches = function_exists('get_wfh_branches') ? get_wfh_branches($conn) : ['all'];
$current_wfh_req  = get_system_setting($conn, 'wfh_task_required', '0') === '1';

// Load all registered branches from branches table
$all_system_branches = [];
$b_res = $conn->query("SELECT branch_name FROM branches ORDER BY branch_name ASC");
if ($b_res) {
    while ($br = $b_res->fetch_assoc()) {
        $all_system_branches[] = $br['branch_name'];
    }
}

/* ENSURE HRMIS & PUSH SCHEMA + LOAD DATA FOR SETTINGS HUB */
hrmis_ensure_schema($conn);
$hrmis_api_enabled     = get_system_setting($conn, 'hrmis_api_enabled', '1') === '1';
$hrmis_webhook_enabled = get_system_setting($conn, 'hrmis_webhook_enabled', '0') === '1';
$hrmis_webhook_url     = get_system_setting($conn, 'hrmis_webhook_url', '');
$hrmis_webhook_secret  = get_system_setting($conn, 'hrmis_webhook_secret', '');
$hrmis_company_code    = get_system_setting($conn, 'hrmis_company_code', '');
$hrmis_work_start      = get_system_setting($conn, 'hrmis_work_start_time', '08:00');
$hrmis_grace_mins      = get_system_setting($conn, 'hrmis_grace_minutes', '15');
$hrmis_std_hours       = get_system_setting($conn, 'hrmis_standard_hours', '8');
$hrmis_base_url        = hrmis_get_base_url();

$api_keys_list = [];
$ak_res = $conn->query("SELECT id, label, key_prefix, scopes, allowed_ips, is_active, last_used_at, last_used_ip, request_count, created_by, created_at FROM `api_keys` ORDER BY id DESC");
if ($ak_res) {
    while ($row = $ak_res->fetch_assoc()) $api_keys_list[] = $row;
}

$webhook_logs = [];
$wl_res = $conn->query("SELECT id, event_type, staff_id, target_url, http_status, response_body, status, attempts, duration_ms, created_at FROM `hrmis_webhook_logs` ORDER BY id DESC LIMIT 15");
if ($wl_res) {
    while ($row = $wl_res->fetch_assoc()) $webhook_logs[] = $row;
}

// Background Alarm Push Notification settings & stats
$vapid_ready = false;
try {
    $vk = TDSWebPush::getVapidKeys($conn);
    $vapid_ready = !empty($vk['public_key']);
} catch (Throwable $t) {}

$push_device_count = 0;
$push_staff_count  = 0;
$push_devices_list = [];
$unsubscribed_staff = [];
$total_active_staff = 0;
$st_cnt_res = $conn->query("SELECT COUNT(*) AS c FROM `staff` WHERE deleted_at IS NULL");
if ($st_cnt_res && $st_cnt_row = $st_cnt_res->fetch_assoc()) {
    $total_active_staff = (int)($st_cnt_row['c'] ?? 0);
}
if (db_has_table($conn, 'push_subscriptions')) {
    $ps_res = $conn->query("SELECT COUNT(*) AS devices, COUNT(DISTINCT staff_id) AS users FROM `push_subscriptions`");
    if ($ps_res && $ps_row = $ps_res->fetch_assoc()) {
        $push_device_count = (int)($ps_row['devices'] ?? 0);
        $push_staff_count  = (int)($ps_row['users'] ?? 0);
    }
    $pd_res = $conn->query("SELECT p.staff_id, COALESCE(s.full_name, p.staff_id) AS display_name, s.branch, p.user_agent, p.updated_at
                            FROM `push_subscriptions` p
                            LEFT JOIN `staff` s ON s.staff_id = p.staff_id
                            ORDER BY p.updated_at DESC
                            LIMIT 100");
    if ($pd_res) {
        while ($pd_row = $pd_res->fetch_assoc()) $push_devices_list[] = $pd_row;
    }
    $unsub_res = $conn->query("SELECT s.staff_id, s.full_name, s.branch, s.phone
                               FROM `staff` s
                               WHERE s.deleted_at IS NULL
                                 AND s.staff_id NOT IN (SELECT DISTINCT staff_id FROM `push_subscriptions`)
                               ORDER BY s.branch ASC, s.full_name ASC");
    if ($unsub_res) {
        while ($ur = $unsub_res->fetch_assoc()) $unsubscribed_staff[] = $ur;
    }
} else {
    $unsub_res = $conn->query("SELECT staff_id, full_name, branch, phone FROM `staff` WHERE deleted_at IS NULL ORDER BY branch ASC, full_name ASC");
    if ($unsub_res) {
        while ($ur = $unsub_res->fetch_assoc()) $unsubscribed_staff[] = $ur;
    }
}

$rem_enabled_cfg       = get_system_setting($conn, 'reminder_enabled', '1') === '1';
$rem_weekdays_cfg      = get_system_setting($conn, 'reminder_weekdays_only', '1') === '1';
$rem_email_fb_cfg      = get_system_setting($conn, 'reminder_email_fallback', '0') === '1';
$rem_onboard_cfg       = get_system_setting($conn, 'reminder_prompt_onboard', '1') === '1';
$rem_clock_in_cfg      = get_system_setting($conn, 'reminder_clock_in_times', '08:00,08:15,08:30');
$rem_clock_out_cfg     = get_system_setting($conn, 'reminder_clock_out_times', '17:05,17:15,17:30');
$holiday_mode_cfg      = is_company_holiday_active($conn);
$holiday_name_cfg      = get_company_holiday_name($conn);
$cron_secret_val       = defined('API_SECRET') ? API_SECRET : 'tds_cron_secret_2026';
$cron_trigger_url      = $hrmis_base_url . '/api/cron_attendance_reminders.php?key=' . urlencode($cron_secret_val);
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
  <meta name="theme-color" content="#0f172a">
  <meta name="apple-mobile-web-app-capable" content="yes">
  <meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">
  <meta name="apple-mobile-web-app-title" content="TDS Attendance">
  <link rel="manifest" href="/manifest.json">
  <link rel="apple-touch-icon" href="/asset/img/tds_logo.png">
<title>Admin Settings</title>
<link rel="stylesheet" href="/asset/css/style.css">
<style>
    .backup-box {
        border-radius: 14px;
        padding: 20px;
        margin-top: 22px;
        transition: all .2s ease;
    }
    .backup-btn {
        padding: 10px 16px;
        border-radius: 10px;
        text-decoration: none;
        font-weight: 700;
        font-size: 13px;
        display: inline-flex;
        align-items: center;
        gap: 6px;
        color: white;
        transition: transform .15s ease, box-shadow .15s ease;
    }
    .backup-btn:hover {
        transform: translateY(-1px);
    }
    .freq-prompt-box {
        background: #f8fafc;
        border: 1px dashed #cbd5e1;
        border-radius: 10px;
        padding: 12px 14px;
        margin-top: 12px;
        font-size: 13px;
        color: #334155;
    }
</style>
</head>
<body class="app-page">

<?php include(__DIR__ . "/includes/sidebar.php"); ?>

<div class="content">
    <div class="settings-box" style="max-width:800px; margin: 0 auto; background:var(--surface); padding:30px; border-radius:var(--radius-lg); box-shadow:var(--shadow);">
        <h2 style="margin-bottom:20px;">⚙️ Admin Settings</h2>

        <?php
        $rawHost = $servername ?? (getenv('DB_HOST') ?: (getenv('HOST') ?: 'localhost'));
        $dbVerQuery = $conn->query("SELECT VERSION()");
        $dbVerString = ($dbVerQuery && $vRow = $dbVerQuery->fetch_row()) ? $vRow[0] : '';
        $isTiDB = stripos($dbVerString, 'tidb') !== false || stripos($rawHost, 'tidbcloud') !== false;
        $isAiven = stripos($rawHost, 'aiven') !== false;
        ?>
        <div style="background: <?php echo $isTiDB ? 'rgba(16, 185, 129, 0.1)' : 'rgba(59, 130, 246, 0.1)'; ?>; border: 1.5px solid <?php echo $isTiDB ? '#10b981' : '#3b82f6'; ?>; border-radius: 10px; padding: 12px 16px; margin-bottom: 20px; display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 10px;">
            <div>
                <div style="font-size: 13px; font-weight: 800; color: <?php echo $isTiDB ? '#065f46' : '#1e40af'; ?>; display: flex; align-items: center; gap: 6px;">
                    <span style="display:inline-block; width:10px; height:10px; border-radius:50%; background:<?php echo $isTiDB ? '#10b981' : '#3b82f6'; ?>;"></span>
                    Current Live Database: <?php echo $isTiDB ? 'TiDB Cloud (Serverless Free)' : ($isAiven ? 'Aiven Cloud MySQL' : 'Connected Database'); ?>
                </div>
                <div style="font-size: 11px; color: #64748b; margin-top: 2px;">
                    Host: <code><?php echo htmlspecialchars($rawHost); ?></code> &bull; Engine: <code><?php echo htmlspecialchars($dbVerString ?: 'MySQL'); ?></code>
                </div>
            </div>
            <span style="font-size: 11px; font-weight: 700; background: <?php echo $isTiDB ? '#d1fae5' : '#dbeafe'; ?>; color: <?php echo $isTiDB ? '#065f46' : '#1e40af'; ?>; padding: 4px 10px; border-radius: 6px;">
                <?php echo $isTiDB ? '✅ TiDB Live & Active' : 'ℹ️ Running on Aiven'; ?>
            </span>
        </div>

        <?php if ($success) { ?>
            <p class="badge badge-success" style="display:block; margin-bottom:15px; text-align:center; padding:10px;"><?php echo $success; ?></p>
        <?php } ?>

        <?php if ($error) { ?>
            <p class="badge badge-danger" style="display:block; margin-bottom:15px; text-align:center; padding:10px;"><?php echo $error; ?></p>
        <?php } ?>

        <form method="POST">
            <label>Username</label>
            <input type="text" name="username" value="<?php echo htmlspecialchars($admin['username'] ?? ''); ?>" required>

            <label style="margin-top:15px; display:block;">New Password (leave blank to keep current)</label>
            <div class="password-input-wrap">
                <input type="password" id="adminSettingsPassField" name="password" placeholder="Enter new password" autocomplete="new-password">
                <button type="button" class="password-toggle-btn" onclick="togglePassVisibility('adminSettingsPassField', this)" aria-label="Show password" title="Show password">
                    <svg viewBox="0 0 24 24"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/><circle cx="12" cy="12" r="3"/></svg>
                </button>
            </div>

            <!-- ── SECTION 1: AUTOMATED EMAIL BACKUPS ── -->
            <div class="backup-box" style="background: rgba(139, 92, 246, 0.08); border: 1.5px solid rgba(139, 92, 246, 0.3);">
                <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:8px; margin-bottom:8px;">
                    <h4 style="margin: 0; color: #6d28d9; font-size:16px; display:flex; align-items:center; gap:8px;">
                        <span>🔄</span> Automated Scheduled Backups to Email
                    </h4>
                    <span style="font-size:11px; font-weight:700; background:#ede9fe; color:#6d28d9; padding:3px 8px; border-radius:6px;">Brevo Email Integration</span>
                </div>
                <p style="font-size: 13px; color: #4b5563; margin: 0 0 14px; line-height: 1.4;">
                    Configure automated backups to be sent directly to your administrator email address (<code><?php echo htmlspecialchars($admin['email'] ?? 'Admin Email'); ?></code>) in space-saving compressed format.
                </p>

                <!-- What to backup -->
                <label style="font-size: 13px; font-weight: 700; color: #475569; display: block; margin-bottom: 6px;">1. Select What to Receive in Your Email:</label>
                <select name="auto_backup_type" id="autoBackupType" style="width: 100%; padding: 11px; border-radius: 8px; border: 1px solid var(--border); font-size: 14px; background: white; margin-bottom: 14px;">
                    <option value="both" <?php echo ($admin['auto_backup_type'] === 'both') ? 'selected' : ''; ?>>📦 Both Database (.sql) &amp; Attendance Records (.csv) in ZIP (Recommended)</option>
                    <option value="excel" <?php echo ($admin['auto_backup_type'] === 'excel') ? 'selected' : ''; ?>>📊 Attendance &amp; Staff Records (.csv in ZIP)</option>
                    <option value="sql" <?php echo ($admin['auto_backup_type'] === 'sql') ? 'selected' : ''; ?>>🗄️ Database Backup (.sql only)</option>
                </select>

                <!-- Frequency -->
                <label style="font-size: 13px; font-weight: 700; color: #475569; display: block; margin-bottom: 6px;">2. Select Automated Schedule (Days, Weeks, or Months):</label>
                <select name="auto_backup_freq" id="autoBackupFreq" onchange="updateFreqNotice(this.value)" style="width: 100%; padding: 11px; border-radius: 8px; border: 1px solid var(--border); font-size: 14px; background: white;">
                    <option value="never" <?php echo ($admin['auto_backup_freq'] === 'never') ? 'selected' : ''; ?>>🚫 Disabled (Manual download only)</option>
                    <option value="24_hours" <?php echo ($admin['auto_backup_freq'] === '24_hours') ? 'selected' : ''; ?>>📅 Daily (Every 24 Hours)</option>
                    <option value="7_days" <?php echo ($admin['auto_backup_freq'] === '7_days') ? 'selected' : ''; ?>>📆 Weekly (Every 7 Days)</option>
                    <option value="14_days" <?php echo ($admin['auto_backup_freq'] === '14_days') ? 'selected' : ''; ?>>📆 Bi-Weekly (Every 14 Days)</option>
                    <option value="30_days" <?php echo ($admin['auto_backup_freq'] === '30_days') ? 'selected' : ''; ?>>🗓️ Monthly (Every 30 Days)</option>
                    <option value="90_days" <?php echo ($admin['auto_backup_freq'] === '90_days') ? 'selected' : ''; ?>>🗓️ Every 3 Months (Quarterly)</option>
                    <option value="180_days" <?php echo ($admin['auto_backup_freq'] === '180_days') ? 'selected' : ''; ?>>🗓️ Every 6 Months</option>
                    <option value="365_days" <?php echo ($admin['auto_backup_freq'] === '365_days') ? 'selected' : ''; ?>>🗓️ Every 1 Year (Annually)</option>
                </select>

                <div class="freq-prompt-box" id="freqPromptNotice" style="<?php echo ($admin['auto_backup_freq'] === 'never') ? 'display:none;' : ''; ?>">
                    <span id="freqNoticeText">
                        ✅ The system will automatically compress and email the latest records to <strong><?php echo htmlspecialchars($admin['email'] ?? 'admin'); ?></strong>.
                    </span>
                </div>

                <!-- Instant Manual SQL actions -->
                <div style="margin-top: 16px; pt-top: 12px; border-top: 1px dashed rgba(139, 92, 246, 0.3); padding-top: 14px; display: flex; gap: 10px; flex-wrap: wrap;">
                    <a href="backup.php?action=download" target="_blank" class="backup-btn" style="background: linear-gradient(135deg, #8b5cf6, #6d28d9); box-shadow: 0 4px 10px rgba(139, 92, 246, 0.3);">
                        <span>💾</span> Manual Download Database (.sql)
                    </a>
                    <a href="backup.php?action=view_sql" target="_blank" class="backup-btn" style="background: linear-gradient(135deg, #0ea5e9, #0284c7); box-shadow: 0 4px 10px rgba(14, 165, 233, 0.3);">
                        <span>📋</span> View &amp; Copy SQL for TiDB
                    </a>
                    <a href="backup.php?action=email" class="backup-btn" style="background: linear-gradient(135deg, #0284c7, #0369a1); box-shadow: 0 4px 10px rgba(2, 132, 199, 0.3);" onclick="return confirm('Send the database SQL backup to your email now?');">
                        <span>✉️</span> Email Database (.sql) Now
                    </a>
                </div>
            </div>

            <!-- ── SECTION 2: ATTENDANCE & EMPLOYEE EXCEL/CSV EXPORT ── -->
            <div class="backup-box" style="background: rgba(16, 185, 129, 0.08); border: 1.5px solid rgba(16, 185, 129, 0.3);">
                <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:8px; margin-bottom:8px;">
                    <h4 style="margin: 0; color: #047857; font-size: 16px; display: flex; align-items: center; gap: 8px;">
                        <span>📊</span> Download Attendance &amp; Staff Records (Excel / CSV)
                    </h4>
                    <span style="font-size:11px; font-weight:700; background:#d1fae5; color:#065f46; padding:3px 8px; border-radius:6px;">Searchable &amp; Sortable</span>
                </div>
                <p style="font-size: 13px; color: #4b5563; margin: 0 0 14px; line-height: 1.4;">
                    Download detailed clock-in/out records for all employees. Open in Microsoft Excel or Google Sheets to easily sort, search, and filter by any employee, date, branch, or total hours worked.
                </p>

                <!-- Month Picker & All Time Option -->
                <div style="background: white; border: 1px solid #d1fae5; border-radius: 10px; padding: 14px; margin-bottom: 16px;">
                    <div style="display:flex; gap:16px; align-items:center; flex-wrap:wrap;">
                        <div style="flex:1; min-width:200px;">
                            <label style="display:block; font-size:12px; font-weight:700; color:#065f46; margin-bottom:4px; text-transform:uppercase;">Select Month:</label>
                            <input type="month" id="attMonthSelect" value="<?php echo date('Y-m'); ?>" onchange="refreshExportUrls()" style="width:100%; padding:10px; border-radius:8px; border:1px solid #cbd5e1; font-size:14px; font-weight:600;">
                        </div>
                        <div style="flex:1; min-width:220px; display:flex; align-items:center; gap:8px; padding-top:18px;">
                            <label style="font-size:13px; font-weight:600; color:#334155; cursor:pointer; display:flex; align-items:center; gap:8px;">
                                <input type="checkbox" id="attAllTimeCheck" onchange="refreshExportUrls()" style="width:18px; height:18px; cursor:pointer;">
                                <span>Download All Months (All-Time History)</span>
                            </label>
                        </div>
                    </div>
                </div>

                <!-- Export & Email Buttons -->
                <div style="display: flex; gap: 10px; flex-wrap: wrap;">
                    <a id="btnAttCsv" href="backup.php?action=attendance_excel&month=<?php echo date('Y-m'); ?>" target="_blank" class="backup-btn" style="background: linear-gradient(135deg, #10b981, #059669); box-shadow: 0 4px 10px rgba(16, 185, 129, 0.3);">
                        <span>📊</span> Download Attendance Log (.csv)
                    </a>
                    <a id="btnAttZip" href="backup.php?action=attendance_excel&month=<?php echo date('Y-m'); ?>&zip=1" target="_blank" class="backup-btn" style="background: linear-gradient(135deg, #059669, #047857); box-shadow: 0 4px 10px rgba(5, 150, 105, 0.3);">
                        <span>📦</span> Download Compressed (.zip)
                    </a>
                    <a id="btnAttEmail" href="backup.php?action=email_attendance&month=<?php echo date('Y-m'); ?>" class="backup-btn" style="background: linear-gradient(135deg, #0284c7, #0369a1); box-shadow: 0 4px 10px rgba(2, 132, 199, 0.3);" onclick="return confirm('Email compressed attendance records to your inbox now?');">
                        <span>✉️</span> Email Records (.zip)
                    </a>
                    <a href="backup.php?action=employees_excel" target="_blank" class="backup-btn" style="background: linear-gradient(135deg, #0d9488, #0f766e); box-shadow: 0 4px 10px rgba(13, 148, 136, 0.3);">
                        <span>👥</span> Staff Directory (.csv)
                    </a>
                </div>
            </div>

            <!-- ── SECTION 3: WORK FROM HOME (WFH) SCHEDULE & REMOTE POLICY ── -->
            <div class="backup-box" style="background: rgba(14, 165, 233, 0.08); border: 1.5px solid rgba(14, 165, 233, 0.35);">
                <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:8px; margin-bottom:8px;">
                    <h4 style="margin: 0; color: #0284c7; font-size: 16px; display: flex; align-items: center; gap: 8px;">
                        <span>🏠</span> Work From Home (WFH) Schedule &amp; Remote Attendance
                    </h4>
                    <span id="wfhStatusPill" style="font-size:11px; font-weight:700; background:<?php echo empty($current_wfh_days) ? '#fee2e2' : '#e0f2fe'; ?>; color:<?php echo empty($current_wfh_days) ? '#dc2626' : '#0369a1'; ?>; padding:3px 8px; border-radius:6px;">
                        <?php echo empty($current_wfh_days) ? '⚠️ 100% Strict On-Site Only' : 'Active: ' . implode(', ', $current_wfh_days); ?>
                    </span>
                </div>
                <p style="font-size: 13px; color: #4b5563; margin: 0 0 14px; line-height: 1.45;">
                    Select the days of the week when staff are permitted to clock in remotely from home. 
                    <strong>Physical office geofencing is always active 24/7</strong> for cleaners, drivers, rotating staff, and emergency on-site visits.
                </p>

                <label style="font-size: 13px; font-weight: 700; color: #334155; display: block; margin-bottom: 8px;">
                    1. Select Active Work From Home Days:
                </label>
                
                <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(130px, 1fr)); gap: 10px; margin-bottom: 16px;">
                    <?php
                    $all_days = ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'];
                    foreach ($all_days as $day):
                        $isChecked = in_array($day, $current_wfh_days, true);
                    ?>
                    <label style="display: flex; align-items: center; gap: 8px; padding: 10px 12px; background: white; border: 1.5px solid <?php echo $isChecked ? '#0284c7' : '#cbd5e1'; ?>; border-radius: 10px; cursor: pointer; transition: all 0.15s ease; font-size: 13px; font-weight: 600; color: #1e293b;" class="wfh-day-label">
                        <input type="checkbox" name="wfh_days[]" value="<?php echo $day; ?>" <?php echo $isChecked ? 'checked' : ''; ?> onchange="updateWfhPreview()" style="width: 17px; height: 17px; accent-color: #0284c7; cursor: pointer;">
                        <span><?php echo $day; ?></span>
                    </label>
                    <?php endforeach; ?>
                </div>

                <!-- 2. Select Applicable Branches for Work From Home -->
                <label style="font-size: 13px; font-weight: 700; color: #334155; display: block; margin: 18px 0 8px;">
                    2. Select Applicable Branches for Work From Home:
                </label>
                <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(210px, 1fr)); gap: 10px; margin-bottom: 16px;">
                    <?php 
                    $isAllBranches = in_array('all', $current_wfh_branches, true); 
                    ?>
                    <label style="display: flex; align-items: center; gap: 8px; padding: 10px 12px; background: white; border: 1.5px solid <?php echo $isAllBranches ? '#0284c7' : '#cbd5e1'; ?>; border-radius: 10px; cursor: pointer; transition: all 0.15s ease; font-size: 13px; font-weight: 700; color: #1e293b;" class="wfh-branch-label">
                        <input type="checkbox" id="wfhBranchAll" name="wfh_branches_all" value="1" <?php echo $isAllBranches ? 'checked' : ''; ?> onchange="toggleWfhAllBranches(this)" style="width: 17px; height: 17px; accent-color: #0284c7; cursor: pointer;">
                        <span>🏢 All Branches (Company-Wide)</span>
                    </label>

                    <?php foreach ($all_system_branches as $sb): 
                        $isBranchChecked = $isAllBranches || in_array($sb, $current_wfh_branches, true);
                    ?>
                    <label style="display: flex; align-items: center; gap: 8px; padding: 10px 12px; background: white; border: 1.5px solid <?php echo $isBranchChecked ? '#0284c7' : '#cbd5e1'; ?>; border-radius: 10px; cursor: pointer; transition: all 0.15s ease; font-size: 13px; font-weight: 600; color: #1e293b;" class="wfh-branch-label">
                        <input type="checkbox" name="wfh_branches[]" value="<?php echo htmlspecialchars($sb); ?>" <?php echo $isBranchChecked ? 'checked' : ''; ?> onchange="toggleWfhSingleBranch(this)" style="width: 17px; height: 17px; accent-color: #0284c7; cursor: pointer;" class="wfh-individual-branch">
                        <span>📍 <?php echo htmlspecialchars($sb); ?></span>
                    </label>
                    <?php endforeach; ?>
                </div>

                <div id="wfhKillSwitchNotice" style="background:#fff1f2; border:1px solid #fecdd3; border-radius:8px; padding:10px 14px; margin-bottom:14px; font-size:12.5px; color:#9f1239; line-height:1.4; <?php echo !empty($current_wfh_days) ? 'display:none;' : ''; ?>">
                    <strong>🛑 Master Kill Switch Active:</strong> When no days are selected, Work From Home is completely disabled company-wide. All staff must be physically inside an authorized branch geofence (200m) to clock in or out.
                </div>

                <div id="wfhActiveNotice" style="background:#f0f9ff; border:1px solid #bae6fd; border-radius:8px; padding:10px 14px; margin-bottom:14px; font-size:12.5px; color:#0369a1; line-height:1.4; <?php echo empty($current_wfh_days) ? 'display:none;' : ''; ?>">
                    <strong>💡 Smart Transition Rule:</strong> Staff clocking in from home who later report to the office for emergencies can clock out at the office branch. The system seamlessly records this as a <strong>🔄 Hybrid (Home ➔ Office)</strong> session with exact hours.
                </div>

                <!-- Require Task Summary Toggle -->
                <div style="background: white; border: 1px solid #bae6fd; border-radius: 10px; padding: 12px 14px; display: flex; align-items: center; justify-content: space-between; gap: 12px;">
                    <div>
                        <div style="font-size: 13px; font-weight: 700; color: #1e293b;">Require Daily Work Focus / Task Summary</div>
                        <div style="font-size: 12px; color: #64748b;">Staff must type a 1-line note of what they accomplished or planned when clocking WFH.</div>
                    </div>
                    <label style="position: relative; display: inline-block; width: 44px; height: 24px; flex-shrink: 0;">
                        <input type="checkbox" name="wfh_task_required" value="1" <?php echo $current_wfh_req ? 'checked' : ''; ?> style="opacity: 0; width: 0; height: 0;">
                        <span style="position: absolute; cursor: pointer; inset: 0; background-color: <?php echo $current_wfh_req ? '#0284c7' : '#cbd5e1'; ?>; transition: .3s; border-radius: 24px;" onclick="this.previousElementSibling.click(); this.style.backgroundColor = this.previousElementSibling.checked ? '#0284c7' : '#cbd5e1';">
                            <span style="position: absolute; content: ''; height: 18px; width: 18px; left: <?php echo $current_wfh_req ? '23px' : '3px'; ?>; bottom: 3px; background-color: white; transition: .3s; border-radius: 50%;"></span>
                        </span>
                    </label>
                </div>
            </div>

            <button type="submit" name="update_settings" style="margin-top:25px; width:100%;">Save Settings</button>
        </form>

        <div class="back-link" style="margin-top:20px; text-align:center;">
            <a href="dashboard.php" style="color:var(--primary); text-decoration:none; font-weight:500;">← Back to Dashboard</a>
        </div>
    </div>

    <!-- ══════════════════════════════════════════════════════════════════ -->
    <!-- 🔗 SECTION 4: HRMIS & EXTERNAL OPEN API INTEGRATION HUB           -->
    <!-- ══════════════════════════════════════════════════════════════════ -->
    <div id="hrmisHubSection" class="settings-box" style="max-width:800px; margin: 30px auto; background:var(--surface); padding:30px; border-radius:var(--radius-lg); box-shadow:var(--shadow);">
        <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px; margin-bottom:10px;">
            <h3 style="margin:0; font-size:20px; font-weight:800; color:var(--text); display:flex; align-items:center; gap:8px;">
                <span>🔗</span> HRMIS &amp; External Open API Hub
            </h3>
            <div style="display:flex; gap:6px; flex-wrap:wrap;">
                <span id="hrmisApiPill" style="font-size:11px; font-weight:700; padding:4px 10px; border-radius:99px; background:<?php echo $hrmis_api_enabled ? '#d1fae5' : '#fee2e2'; ?>; color:<?php echo $hrmis_api_enabled ? '#065f46' : '#991b1b'; ?>;">
                    <?php echo $hrmis_api_enabled ? '✅ REST API v1 Live' : '🚫 REST API Disabled'; ?>
                </span>
                <span id="hrmisWhPill" style="font-size:11px; font-weight:700; padding:4px 10px; border-radius:99px; background:<?php echo $hrmis_webhook_enabled ? '#dbeafe' : '#f1f5f9'; ?>; color:<?php echo $hrmis_webhook_enabled ? '#1e40af' : '#64748b'; ?>;">
                    <?php echo $hrmis_webhook_enabled ? '⚡ Webhooks Active' : '⏸️ Webhooks Off'; ?>
                </span>
            </div>
        </div>
        <p style="font-size:13.5px; color:#475569; margin:0 0 18px; line-height:1.5;">
            Connect this Attendance System directly to any modern <strong>HRMIS, ERP, or Payroll platform</strong> (e.g. Odoo, BambooHR, SeamlessHR, Workday, or custom company HRMIS). Staff continue using our superior <strong>AI Face, Fingerprint, RFID E-Card, Geofence &amp; ZKTeco clocking</strong> while attendance synchronizes automatically into the HRMIS.
        </p>

        <div id="hrmisToast" style="display:none; padding:10px 14px; border-radius:10px; font-size:13px; font-weight:700; margin-bottom:16px;"></div>

        <!-- A. API & Payroll Rules + Webhook Settings -->
        <div class="backup-box" style="margin-top:0; background:rgba(37, 99, 235, 0.06); border:1.5px solid rgba(37, 99, 235, 0.25);">
            <h4 style="margin:0 0 12px; color:#1d4ed8; font-size:15px;">1. API Access, Payroll Rules &amp; Real-Time HRMIS Webhooks</h4>

            <div style="display:grid; grid-template-columns:repeat(auto-fit, minmax(220px, 1fr)); gap:12px; margin-bottom:14px;">
                <label style="display:flex; align-items:center; gap:8px; background:#fff; padding:10px 12px; border-radius:10px; border:1px solid #cbd5e1; cursor:pointer; font-size:13px; font-weight:700;">
                    <input type="checkbox" id="hrmisApiEnabled" <?php echo $hrmis_api_enabled ? 'checked' : ''; ?> style="width:17px; height:17px; accent-color:#2563eb;">
                    <span>Enable External REST API (Pull)</span>
                </label>
                <label style="display:flex; align-items:center; gap:8px; background:#fff; padding:10px 12px; border-radius:10px; border:1px solid #cbd5e1; cursor:pointer; font-size:13px; font-weight:700;">
                    <input type="checkbox" id="hrmisWebhookEnabled" <?php echo $hrmis_webhook_enabled ? 'checked' : ''; ?> style="width:17px; height:17px; accent-color:#2563eb;">
                    <span>Enable Real-Time Webhooks (Push)</span>
                </label>
            </div>

            <div style="display:grid; grid-template-columns:repeat(auto-fit, minmax(170px, 1fr)); gap:10px; margin-bottom:14px;">
                <div>
                    <label style="font-size:12px; font-weight:700; color:#334155; display:block; margin-bottom:4px;">Company Code (Optional)</label>
                    <input type="text" id="hrmisCompanyCode" value="<?php echo htmlspecialchars($hrmis_company_code); ?>" placeholder="e.g. TDS-NG-01" style="width:100%; padding:9px 10px; border-radius:8px; border:1px solid #cbd5e1; font-size:13px;">
                </div>
                <div>
                    <label style="font-size:12px; font-weight:700; color:#334155; display:block; margin-bottom:4px;">Work Resumption Time</label>
                    <input type="time" id="hrmisWorkStart" value="<?php echo htmlspecialchars($hrmis_work_start); ?>" style="width:100%; padding:9px 10px; border-radius:8px; border:1px solid #cbd5e1; font-size:13px;">
                </div>
                <div>
                    <label style="font-size:12px; font-weight:700; color:#334155; display:block; margin-bottom:4px;">Late Grace (Mins)</label>
                    <input type="number" id="hrmisGraceMins" min="0" max="180" value="<?php echo htmlspecialchars($hrmis_grace_mins); ?>" style="width:100%; padding:9px 10px; border-radius:8px; border:1px solid #cbd5e1; font-size:13px;">
                </div>
                <div>
                    <label style="font-size:12px; font-weight:700; color:#334155; display:block; margin-bottom:4px;">Standard Daily Hours</label>
                    <input type="number" id="hrmisStdHours" min="1" max="24" step="0.5" value="<?php echo htmlspecialchars($hrmis_std_hours); ?>" style="width:100%; padding:9px 10px; border-radius:8px; border:1px solid #cbd5e1; font-size:13px;">
                </div>
            </div>

            <label style="font-size:12px; font-weight:700; color:#334155; display:block; margin-bottom:4px;">HRMIS Webhook Receiver URL (receives instant JSON on every Clock-In / Clock-Out)</label>
            <div style="display:flex; gap:8px; flex-wrap:wrap; margin-bottom:12px;">
                <input type="url" id="hrmisWebhookUrl" value="<?php echo htmlspecialchars($hrmis_webhook_url); ?>" placeholder="https://hrmis.yourcompany.com/api/webhooks/attendance" style="flex:1; min-width:240px; padding:10px 12px; border-radius:8px; border:1px solid #cbd5e1; font-size:13px;">
                <button type="button" onclick="sendTestHrmisWebhook()" class="backup-btn" style="background:linear-gradient(135deg,#0ea5e9,#0284c7); border:none; cursor:pointer;">🧪 Send Test Event</button>
            </div>

            <label style="font-size:12px; font-weight:700; color:#334155; display:block; margin-bottom:4px;">Webhook HMAC-SHA256 Signing Secret (header: <code>X-TDS-Signature</code>)</label>
            <div style="display:flex; gap:8px; flex-wrap:wrap; margin-bottom:14px;">
                <input type="text" id="hrmisWebhookSecret" value="<?php echo htmlspecialchars($hrmis_webhook_secret); ?>" readonly style="flex:1; min-width:220px; padding:9px 12px; border-radius:8px; border:1px solid #cbd5e1; background:#f8fafc; font-family:monospace; font-size:12.5px;">
                <button type="button" onclick="copyTextValue(document.getElementById('hrmisWebhookSecret').value, 'Webhook secret copied!')" class="backup-btn" style="background:#334155; border:none; cursor:pointer;">📋 Copy</button>
                <button type="button" onclick="rotateHrmisWebhookSecret()" class="backup-btn" style="background:#f59e0b; border:none; cursor:pointer;">🔄 Rotate</button>
            </div>

            <button type="button" onclick="saveHrmisSettings()" class="backup-btn" style="background:linear-gradient(135deg,#2563eb,#1d4ed8); border:none; cursor:pointer;">💾 Save HRMIS Integration Settings</button>
        </div>

        <!-- B. API Keys Manager -->
        <div class="backup-box" style="background:rgba(16, 185, 129, 0.06); border:1.5px solid rgba(16, 185, 129, 0.28);">
            <h4 style="margin:0 0 10px; color:#047857; font-size:15px;">2. HRMIS API Keys (Generate &amp; Manage Access Tokens)</h4>
            <p style="font-size:12.5px; color:#475569; margin:0 0 12px;">Create a dedicated API key for each HRMIS or Payroll app. Keys are hashed with SHA-256 and shown only once upon creation.</p>

            <div style="display:grid; grid-template-columns:repeat(auto-fit, minmax(220px, 1fr)); gap:10px; margin-bottom:10px;">
                <input type="text" id="newApiKeyLabel" placeholder="Integration name (e.g. Odoo HRMIS Production)" style="padding:10px 12px; border-radius:8px; border:1px solid #cbd5e1; font-size:13px;">
                <input type="text" id="newApiKeyIps" placeholder="Allowed IPs (optional, comma-separated)" style="padding:10px 12px; border-radius:8px; border:1px solid #cbd5e1; font-size:13px;">
            </div>

            <div style="display:flex; gap:12px; flex-wrap:wrap; margin-bottom:12px; font-size:12.5px; font-weight:600; color:#334155;">
                <label style="display:flex; align-items:center; gap:5px; cursor:pointer;"><input type="checkbox" class="api-scope-cb" value="attendance:read" checked> attendance:read</label>
                <label style="display:flex; align-items:center; gap:5px; cursor:pointer;"><input type="checkbox" class="api-scope-cb" value="summary:read" checked> summary:read (Payroll)</label>
                <label style="display:flex; align-items:center; gap:5px; cursor:pointer;"><input type="checkbox" class="api-scope-cb" value="staff:read" checked> staff:read</label>
                <label style="display:flex; align-items:center; gap:5px; cursor:pointer;"><input type="checkbox" class="api-scope-cb" value="staff:write"> staff:write (2-Way Sync)</label>
            </div>

            <button type="button" onclick="createHrmisApiKey()" class="backup-btn" style="background:linear-gradient(135deg,#10b981,#059669); border:none; cursor:pointer;">🔑 Generate New API Key</button>

            <!-- Newly generated key display (shown once) -->
            <div id="newApiKeyBanner" style="display:none; margin-top:14px; background:#ecfdf5; border:2px solid #10b981; border-radius:10px; padding:14px;">
                <div style="font-size:13px; font-weight:800; color:#065f46; margin-bottom:6px;">✅ Copy Your New API Key Now (It Will Not Be Shown Again!)</div>
                <div style="display:flex; gap:8px; flex-wrap:wrap; align-items:center;">
                    <code id="newApiKeyValue" style="flex:1; background:#fff; padding:9px 12px; border-radius:6px; border:1px solid #a7f3d0; font-size:13px; word-break:break-all; color:#0f172a;"></code>
                    <button type="button" onclick="copyTextValue(document.getElementById('newApiKeyValue').textContent, 'API Key copied to clipboard!')" class="backup-btn" style="background:#047857; border:none; cursor:pointer;">📋 Copy Key</button>
                </div>
            </div>

            <!-- Existing keys list -->
            <div style="margin-top:16px; overflow-x:auto;">
                <?php if (empty($api_keys_list)): ?>
                    <div style="font-size:13px; color:#64748b; background:#fff; padding:14px; border-radius:10px; border:1px dashed #cbd5e1; text-align:center;">
                        No API keys generated yet. Click <strong>"Generate New API Key"</strong> above to connect an HRMIS.
                    </div>
                <?php else: ?>
                    <table style="width:100%; border-collapse:collapse; font-size:12.5px; background:#fff; border-radius:10px; overflow:hidden; border:1px solid #e2e8f0;">
                        <thead>
                            <tr style="background:#f8fafc; text-align:left; color:#475569;">
                                <th style="padding:9px 10px;">Integration</th>
                                <th style="padding:9px 10px;">Key Prefix</th>
                                <th style="padding:9px 10px;">Scopes</th>
                                <th style="padding:9px 10px;">Calls</th>
                                <th style="padding:9px 10px;">Status</th>
                                <th style="padding:9px 10px;">Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($api_keys_list as $ak): ?>
                            <tr style="border-top:1px solid #f1f5f9;">
                                <td style="padding:9px 10px; font-weight:700; color:#0f172a;">
                                    <?php echo htmlspecialchars($ak['label']); ?>
                                    <?php if (!empty($ak['last_used_at'])): ?>
                                        <div style="font-size:11px; font-weight:500; color:#64748b;">Last used: <?php echo htmlspecialchars($ak['last_used_at']); ?></div>
                                    <?php endif; ?>
                                </td>
                                <td style="padding:9px 10px;"><code><?php echo htmlspecialchars($ak['key_prefix']); ?></code></td>
                                <td style="padding:9px 10px; color:#475569;"><?php echo htmlspecialchars($ak['scopes']); ?></td>
                                <td style="padding:9px 10px; font-weight:700;"><?php echo (int)$ak['request_count']; ?></td>
                                <td style="padding:9px 10px;">
                                    <span style="padding:3px 8px; border-radius:99px; font-size:11px; font-weight:700; background:<?php echo $ak['is_active'] ? '#d1fae5' : '#fee2e2'; ?>; color:<?php echo $ak['is_active'] ? '#065f46' : '#991b1b'; ?>;">
                                        <?php echo $ak['is_active'] ? 'Active' : 'Disabled'; ?>
                                    </span>
                                </td>
                                <td style="padding:9px 10px; white-space:nowrap;">
                                    <button type="button" onclick="toggleHrmisApiKey(<?php echo (int)$ak['id']; ?>)" style="padding:4px 8px; border-radius:6px; border:1px solid #cbd5e1; background:#fff; cursor:pointer; font-size:11.5px; font-weight:700;">
                                        <?php echo $ak['is_active'] ? 'Pause' : 'Enable'; ?>
                                    </button>
                                    <button type="button" onclick="deleteHrmisApiKey(<?php echo (int)$ak['id']; ?>)" style="padding:4px 8px; border-radius:6px; border:1px solid #fecaca; background:#fef2f2; color:#dc2626; cursor:pointer; font-size:11.5px; font-weight:700;">Revoke</button>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                <?php endif; ?>
            </div>
        </div>

        <!-- C. Developer Quick-Start Endpoints -->
        <div class="backup-box" style="background:#0f172a; color:#e2e8f0; border:1.5px solid #1e293b;">
            <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:8px; margin-bottom:10px;">
                <h4 style="margin:0; color:#38bdf8; font-size:15px;">3. HRMIS Developer Endpoints (Copy &amp; Plug Into Any HRMIS)</h4>
                <button type="button" onclick="copyTextValue('<?php echo htmlspecialchars($hrmis_base_url); ?>/api/v1', 'Base API URL copied!')" style="background:#1e293b; color:#e2e8f0; border:1px solid #334155; padding:5px 10px; border-radius:6px; font-size:11.5px; font-weight:700; cursor:pointer;">📋 Copy Base URL</button>
            </div>
            <div style="font-size:12px; color:#94a3b8; margin-bottom:10px;">
                Auth Header: <code style="color:#facc15;">Authorization: Bearer &lt;YOUR_API_KEY&gt;</code> &nbsp;or&nbsp; <code style="color:#facc15;">X-API-Key: &lt;YOUR_API_KEY&gt;</code>
            </div>
            <div style="display:grid; gap:7px; font-family:monospace; font-size:12px;">
                <div><span style="color:#4ade80; font-weight:700;">GET</span>  <code><?php echo htmlspecialchars($hrmis_base_url); ?>/api/v1/health</code> <span style="color:#94a3b8;">— Verify key &amp; connection</span></div>
                <div><span style="color:#4ade80; font-weight:700;">GET</span>  <code><?php echo htmlspecialchars($hrmis_base_url); ?>/api/v1/attendance?from=2026-12-01&amp;to=2026-12-31</code> <span style="color:#94a3b8;">— Clock-in/out logs (supports <code>updated_since</code>, <code>staff_id</code>, <code>branch</code>, <code>email</code>)</span></div>
                <div><span style="color:#4ade80; font-weight:700;">GET</span>  <code><?php echo htmlspecialchars($hrmis_base_url); ?>/api/v1/attendance/summary?month=<?php echo date('Y-m'); ?></code> <span style="color:#94a3b8;">— Payroll-ready hours, overtime &amp; late minutes</span></div>
                <div><span style="color:#4ade80; font-weight:700;">GET</span>  <code><?php echo htmlspecialchars($hrmis_base_url); ?>/api/v1/live-status</code> <span style="color:#94a3b8;">— Who is clocked in / absent right now</span></div>
                <div><span style="color:#4ade80; font-weight:700;">GET</span>  <code><?php echo htmlspecialchars($hrmis_base_url); ?>/api/v1/staff</code> <span style="color:#94a3b8;">— Staff directory &amp; HRMIS ID mapping</span></div>
                <div><span style="color:#38bdf8; font-weight:700;">POST</span> <code><?php echo htmlspecialchars($hrmis_base_url); ?>/api/v1/staff/sync</code> <span style="color:#94a3b8;">— Two-way employee upsert from HRMIS</span></div>
            </div>
        </div>

        <!-- D. Recent Webhook Delivery Logs -->
        <div class="backup-box" style="background:#f8fafc; border:1px solid #e2e8f0;">
            <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:8px; margin-bottom:10px;">
                <h4 style="margin:0; color:#334155; font-size:14.5px;">4. Recent Webhook Delivery Logs</h4>
                <?php if (!empty($webhook_logs)): ?>
                <button type="button" onclick="clearWebhookLogs()" style="background:#fff; color:#64748b; border:1px solid #cbd5e1; padding:4px 10px; border-radius:6px; font-size:11.5px; font-weight:700; cursor:pointer;">🗑️ Clear Logs</button>
                <?php endif; ?>
            </div>
            <?php if (empty($webhook_logs)): ?>
                <div style="font-size:12.5px; color:#64748b; text-align:center; padding:12px;">No webhook events delivered yet. Enter your HRMIS Webhook URL above and click <strong>Send Test Event</strong>.</div>
            <?php else: ?>
                <div style="overflow-x:auto;">
                    <table style="width:100%; border-collapse:collapse; font-size:12px; background:#fff; border:1px solid #e2e8f0; border-radius:8px; overflow:hidden;">
                        <thead>
                            <tr style="background:#f1f5f9; text-align:left; color:#475569;">
                                <th style="padding:7px 9px;">Event</th>
                                <th style="padding:7px 9px;">Staff</th>
                                <th style="padding:7px 9px;">Result</th>
                                <th style="padding:7px 9px;">Time</th>
                                <th style="padding:7px 9px;">Action</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($webhook_logs as $wl): ?>
                            <tr style="border-top:1px solid #f1f5f9;">
                                <td style="padding:7px 9px;"><code><?php echo htmlspecialchars($wl['event_type']); ?></code></td>
                                <td style="padding:7px 9px;"><?php echo htmlspecialchars($wl['staff_id'] ?? '—'); ?></td>
                                <td style="padding:7px 9px;">
                                    <span style="padding:2px 7px; border-radius:99px; font-weight:700; font-size:11px; background:<?php echo $wl['status'] === 'success' ? '#d1fae5' : '#fee2e2'; ?>; color:<?php echo $wl['status'] === 'success' ? '#065f46' : '#991b1b'; ?>;">
                                        HTTP <?php echo (int)$wl['http_status']; ?> (<?php echo (int)$wl['duration_ms']; ?>ms)
                                    </span>
                                </td>
                                <td style="padding:7px 9px; color:#64748b;"><?php echo htmlspecialchars($wl['created_at']); ?></td>
                                <td style="padding:7px 9px;">
                                    <button type="button" onclick="retryHrmisWebhook(<?php echo (int)$wl['id']; ?>)" style="padding:3px 8px; border-radius:6px; border:1px solid #cbd5e1; background:#fff; cursor:pointer; font-size:11px; font-weight:700;">↻ Retry</button>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>
    </div>

    <!-- ══════════════════════════════════════════════════════════════════ -->
    <!-- 🎄 SECTION 4B: COMPANY HOLIDAY MODE (PAUSE CLOCKING & ALARMS)     -->
    <!-- ══════════════════════════════════════════════════════════════════ -->
    <div id="holidayModeSection" class="settings-box" style="max-width:800px; margin: 30px auto; background:var(--surface); padding:28px 30px; border-radius:var(--radius-lg); box-shadow:var(--shadow); border:2px solid <?php echo $holiday_mode_cfg ? '#f59e0b' : '#e2e8f0'; ?>;">
        <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px; margin-bottom:10px;">
            <h3 style="margin:0; font-size:20px; font-weight:800; color:var(--text); display:flex; align-items:center; gap:8px;">
                <span>🎄</span> Company Holiday Mode (Attendance &amp; Alarm Master Switch)
            </h3>
            <span id="holidayStatusBadge" style="font-size:12px; font-weight:800; padding:5px 12px; border-radius:99px; background:<?php echo $holiday_mode_cfg ? '#fef3c7' : '#dcfce7'; ?>; color:<?php echo $holiday_mode_cfg ? '#92400e' : '#166534'; ?>; border:1px solid <?php echo $holiday_mode_cfg ? '#fcd34d' : '#86efac'; ?>;">
                <?php echo $holiday_mode_cfg ? '🎄 HOLIDAY ACTIVE (PAUSED)' : '✅ NORMAL WORKING DAY'; ?>
            </span>
        </div>
        <p style="font-size:13.5px; color:#475569; margin:0 0 16px; line-height:1.5;">
            Turn this <strong>ON</strong> during public holidays (e.g. <strong>Christmas, New Year, Easter, Eid</strong>). While Holiday Mode is ON, <strong>nobody can clock in or out</strong> (Office, WFH, Face, Fingerprint, or Card) and <strong>all phone alarm notifications are completely paused</strong>.
        </p>

        <div id="holidayModeToast" style="display:none; padding:10px 14px; border-radius:10px; font-size:13px; font-weight:700; margin-bottom:14px;"></div>

        <div style="display:flex; flex-wrap:wrap; gap:14px; align-items:center; background:<?php echo $holiday_mode_cfg ? 'rgba(245,158,11,0.09)' : '#f8fafc'; ?>; border:1.5px solid <?php echo $holiday_mode_cfg ? '#fbbf24' : '#e2e8f0'; ?>; border-radius:14px; padding:16px;" id="holidayCardBox">
            <label style="display:flex; align-items:center; gap:10px; cursor:pointer; font-size:14px; font-weight:800; color:#0f172a; min-width:210px;">
                <input type="checkbox" id="companyHolidayToggle" <?php echo $holiday_mode_cfg ? 'checked' : ''; ?> onchange="saveCompanyHolidayMode()" style="width:22px; height:22px; accent-color:#d97706; cursor:pointer;">
                <span id="holidayToggleText"><?php echo $holiday_mode_cfg ? 'Holiday Mode: ON (Clocking Paused)' : 'Holiday Mode: OFF (Working Day)'; ?></span>
            </label>
            <div style="flex:1; min-width:220px;">
                <input type="text" id="companyHolidayName" value="<?php echo htmlspecialchars($holiday_name_cfg); ?>" maxlength="100" placeholder="e.g. Christmas & New Year Holiday" style="width:100%; box-sizing:border-box; padding:10px 12px; border-radius:10px; border:1px solid #cbd5e1; font-size:13px; font-weight:600;">
            </div>
            <button type="button" onclick="saveCompanyHolidayMode()" class="backup-btn" style="background:linear-gradient(135deg,#d97706,#b45309); border:none; cursor:pointer; white-space:nowrap;">💾 Save Holiday Status</button>
        </div>
    </div>

    <!-- ══════════════════════════════════════════════════════════════════ -->
    <!-- 🚨 SECTION 5: BACKGROUND ATTENDANCE ALARM NOTIFICATIONS           -->
    <!-- ══════════════════════════════════════════════════════════════════ -->
    <div id="alarmSettingsSection" class="settings-box" style="max-width:800px; margin: 30px auto; background:var(--surface); padding:30px; border-radius:var(--radius-lg); box-shadow:var(--shadow);">
        <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px; margin-bottom:10px;">
            <h3 style="margin:0; font-size:20px; font-weight:800; color:var(--text); display:flex; align-items:center; gap:8px;">
                <span>🚨</span> Background Attendance Alarm Notifications
            </h3>
            <div style="display:flex; gap:6px; flex-wrap:wrap;">
                <span style="font-size:11px; font-weight:700; padding:4px 10px; border-radius:99px; background:<?php echo $vapid_ready ? '#d1fae5' : '#fee2e2'; ?>; color:<?php echo $vapid_ready ? '#065f46' : '#991b1b'; ?>;">
                    <?php echo $vapid_ready ? '🔐 VAPID Web Push Ready' : '⚠️ VAPID Error'; ?>
                </span>
                <span style="font-size:11px; font-weight:700; padding:4px 10px; border-radius:99px; background:#e0f2fe; color:#0369a1;">
                    📱 <?php echo $push_device_count; ?> Device(s) &bull; <?php echo $push_staff_count; ?> User(s)
                </span>
            </div>
        </div>
        <p style="font-size:13.5px; color:#475569; margin:0 0 16px; line-height:1.5;">
            Sends real <strong>alarm-style background push alerts</strong> (with vibration, persistent lockscreen popup &amp; repeating in-app siren) to staff who have not clocked in or clocked out — <strong>even when the app is completely closed</strong>.
        </p>

        <div id="alarmSettingsToast" style="display:none; padding:10px 14px; border-radius:10px; font-size:13px; font-weight:700; margin-bottom:14px;"></div>

        <div class="backup-box" style="margin-top:0; background:rgba(239, 68, 68, 0.05); border:1.5px solid rgba(239, 68, 68, 0.25);">
            <div style="display:grid; grid-template-columns:repeat(auto-fit, minmax(190px, 1fr)); gap:10px; margin-bottom:14px;">
                <label style="display:flex; align-items:center; gap:8px; background:#fff; padding:10px 12px; border-radius:10px; border:1px solid #cbd5e1; cursor:pointer; font-size:13px; font-weight:700;">
                    <input type="checkbox" id="remEnabledCfg" <?php echo $rem_enabled_cfg ? 'checked' : ''; ?> style="width:17px; height:17px; accent-color:#dc2626;">
                    <span>Enable Attendance Alarms</span>
                </label>
                <label style="display:flex; align-items:center; gap:8px; background:#fff; padding:10px 12px; border-radius:10px; border:1px solid #cbd5e1; cursor:pointer; font-size:13px; font-weight:700;">
                    <input type="checkbox" id="remWeekdaysCfg" <?php echo $rem_weekdays_cfg ? 'checked' : ''; ?> style="width:17px; height:17px; accent-color:#dc2626;">
                    <span>Weekdays Only (Mon–Fri)</span>
                </label>
                <label style="display:flex; align-items:center; gap:8px; background:#fff; padding:10px 12px; border-radius:10px; border:1px solid #cbd5e1; cursor:pointer; font-size:13px; font-weight:700;">
                    <input type="checkbox" id="remEmailFbCfg" <?php echo $rem_email_fb_cfg ? 'checked' : ''; ?> style="width:17px; height:17px; accent-color:#dc2626;">
                    <span>Brevo Email Fallback</span>
                </label>
                <label style="display:flex; align-items:center; gap:8px; background:#fff; padding:10px 12px; border-radius:10px; border:1px solid #cbd5e1; cursor:pointer; font-size:13px; font-weight:700;">
                    <input type="checkbox" id="remOnboardCfg" <?php echo $rem_onboard_cfg ? 'checked' : ''; ?> style="width:17px; height:17px; accent-color:#059669;">
                    <span>1-Tap Staff Onboarding Popup</span>
                </label>
            </div>

            <div style="display:grid; grid-template-columns:repeat(auto-fit, minmax(230px, 1fr)); gap:12px; margin-bottom:14px;">
                <div>
                    <label style="font-size:12px; font-weight:700; color:#334155; display:block; margin-bottom:4px;">Morning Clock-In Alarm Times (24h HH:MM, comma-separated)</label>
                    <input type="text" id="remClockInTimes" value="<?php echo htmlspecialchars($rem_clock_in_cfg); ?>" placeholder="08:00,08:15,08:30" style="width:100%; padding:10px 12px; border-radius:8px; border:1px solid #cbd5e1; font-family:monospace; font-size:13px;">
                </div>
                <div>
                    <label style="font-size:12px; font-weight:700; color:#334155; display:block; margin-bottom:4px;">Evening Clock-Out Alarm Times (24h HH:MM, comma-separated)</label>
                    <input type="text" id="remClockOutTimes" value="<?php echo htmlspecialchars($rem_clock_out_cfg); ?>" placeholder="17:05,17:15,17:30" style="width:100%; padding:10px 12px; border-radius:8px; border:1px solid #cbd5e1; font-family:monospace; font-size:13px;">
                </div>
            </div>

            <div style="display:flex; gap:10px; flex-wrap:wrap; margin-bottom:16px;">
                <button type="button" onclick="saveAlarmSchedule()" class="backup-btn" style="background:linear-gradient(135deg,#dc2626,#b91c1c); border:none; cursor:pointer;">💾 Save Alarm Schedule</button>
                <button type="button" onclick="triggerInstantAlarm('clock_in')" class="backup-btn" style="background:linear-gradient(135deg,#f59e0b,#d97706); border:none; cursor:pointer;">🚨 Ring Clock-In Alarm Now</button>
                <button type="button" onclick="triggerInstantAlarm('clock_out')" class="backup-btn" style="background:linear-gradient(135deg,#2563eb,#1d4ed8); border:none; cursor:pointer;">🔔 Ring Clock-Out Alarm Now</button>
            </div>

            <div style="background:#fff; border:1px dashed #fca5a5; border-radius:10px; padding:12px 14px;">
                <div style="font-size:12.5px; font-weight:800; color:#991b1b; margin-bottom:6px;">⚡ Automatic Background Trigger URL (Schedule every 5 mins on free cron-job.org)</div>
                <div style="display:flex; gap:8px; flex-wrap:wrap; align-items:center;">
                    <input type="text" id="cronTriggerUrlField" value="<?php echo htmlspecialchars($cron_trigger_url); ?>" readonly style="flex:1; min-width:220px; padding:8px 10px; border-radius:8px; border:1px solid #e2e8f0; background:#f8fafc; font-family:monospace; font-size:11.5px;">
                    <button type="button" onclick="copyTextValue(document.getElementById('cronTriggerUrlField').value, 'Cron Trigger URL copied!', 'alarmSettingsToast')" class="backup-btn" style="background:#334155; border:none; cursor:pointer; padding:8px 12px;">📋 Copy URL</button>
                </div>
                <div style="font-size:11.5px; color:#64748b; margin-top:6px;">
                    Create a free 5-minute HTTP GET job at <strong>cron-job.org</strong> pointing to the URL above. Every time a scheduled alarm minute hits, the server pushes encrypted VAPID alarms straight to every unclocked staff member's phone — even when the app is closed!
                </div>
            </div>

            <!-- Registered Alarm Devices Visibility -->
            <details style="margin-top:14px; background:#fff; border:1px solid #e2e8f0; border-radius:10px; padding:10px 14px;">
                <summary style="cursor:pointer; font-size:13px; font-weight:700; color:#334155;">
                    📱 View Registered Staff Alarm Devices (<?php echo count($push_devices_list); ?> connected)
                </summary>
                <div style="margin-top:10px; overflow-x:auto;">
                    <?php if (empty($push_devices_list)): ?>
                        <div style="font-size:12.5px; color:#64748b; padding:8px 0;">No staff devices registered yet. Staff must sign in with their <strong>Staff ID</strong> and tap <strong>Allow</strong> on notifications.</div>
                    <?php else: ?>
                        <table style="width:100%; border-collapse:collapse; font-size:12px;">
                            <thead>
                                <tr style="background:#f8fafc; text-align:left; color:#475569;">
                                    <th style="padding:7px 8px;">User / Staff ID</th>
                                    <th style="padding:7px 8px;">Branch</th>
                                    <th style="padding:7px 8px;">Device / Browser</th>
                                    <th style="padding:7px 8px;">Last Synced</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($push_devices_list as $pd):
                                    $ua = (string)($pd['user_agent'] ?? '');
                                    $devLabel = stripos($ua, 'iPhone') !== false ? '📱 iPhone'
                                        : (stripos($ua, 'Android') !== false ? '📱 Android'
                                        : (stripos($ua, 'Windows') !== false ? '💻 Windows PC'
                                        : (stripos($ua, 'Mac') !== false ? '💻 Mac' : '🌐 Browser')));
                                    $isAdminAcc = str_starts_with((string)$pd['staff_id'], 'admin_');
                                ?>
                                <tr style="border-top:1px solid #f1f5f9;">
                                    <td style="padding:7px 8px; font-weight:700; color:#0f172a;">
                                        <?php echo htmlspecialchars($pd['display_name']); ?>
                                        <span style="font-weight:500; color:#64748b;">(<?php echo htmlspecialchars($pd['staff_id']); ?>)</span>
                                        <?php if ($isAdminAcc): ?>
                                            <span style="font-size:10px; background:#fef3c7; color:#92400e; padding:2px 6px; border-radius:99px; margin-left:4px;">Admin only</span>
                                        <?php endif; ?>
                                    </td>
                                    <td style="padding:7px 8px; color:#475569;"><?php echo htmlspecialchars($pd['branch'] ?: '—'); ?></td>
                                    <td style="padding:7px 8px; color:#475569;"><?php echo $devLabel; ?></td>
                                    <td style="padding:7px 8px; color:#64748b;"><?php echo htmlspecialchars($pd['updated_at'] ?? ''); ?></td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    <?php endif; ?>
                </div>
            </details>

            <!-- Staff Who Have NOT Enabled Alarms Yet -->
            <?php
            $enabledStaffOnly = max(0, $total_active_staff - count($unsubscribed_staff));
            $pctEnabled = $total_active_staff > 0 ? round(($enabledStaffOnly / $total_active_staff) * 100) : 0;
            $waMessage = "Hello Team, please open the TDS Attendance App (" . $hrmis_base_url . ") on your phone today.\n\nWhen the green popup appears, tap 'TAP HERE TO TURN ON ALERTS' and tap 'Allow' so your phone automatically reminds you to clock in & clock out.\n\n(iPhone users: first open the link in Safari, tap Share -> Add to Home Screen, then open the app icon and tap Allow.)";
            ?>
            <details style="margin-top:10px; background:#fffbeb; border:1px solid #fde68a; border-radius:10px; padding:10px 14px;">
                <summary style="cursor:pointer; font-size:13px; font-weight:700; color:#92400e; display:flex; align-items:center; justify-content:space-between; flex-wrap:wrap; gap:8px;">
                    <span>⚠️ Staff Not Yet Enabled (<?php echo count($unsubscribed_staff); ?> remaining &bull; <?php echo $enabledStaffOnly; ?>/<?php echo $total_active_staff; ?> active — <?php echo $pctEnabled; ?>%)</span>
                </summary>
                <div style="margin-top:10px;">
                    <div style="background:#fff; border:1px solid #fde68a; border-radius:8px; padding:10px 12px; margin-bottom:10px; display:flex; align-items:center; justify-content:space-between; flex-wrap:wrap; gap:8px;">
                        <span style="font-size:12px; color:#78350f;">With <strong>1-Tap Staff Onboarding Popup</strong> enabled above, these staff will be guided automatically on their next login — or copy a quick WhatsApp message for remote branches:</span>
                        <button type="button" onclick="copyTextValue(<?php echo htmlspecialchars(json_encode($waMessage), ENT_QUOTES, 'UTF-8'); ?>, 'WhatsApp broadcast message copied!', 'alarmSettingsToast')" class="backup-btn" style="background:#16a34a; border:none; cursor:pointer; padding:7px 12px; font-size:12px;">📋 Copy WhatsApp Reminder</button>
                    </div>
                    <?php if (empty($unsubscribed_staff)): ?>
                        <div style="font-size:13px; font-weight:700; color:#047857; padding:8px 0;">🎉 Amazing! 100% of active staff have enabled background alarm notifications!</div>
                    <?php else: ?>
                        <div style="overflow-x:auto; max-height:280px; overflow-y:auto;">
                            <table style="width:100%; border-collapse:collapse; font-size:12px; background:#fff; border-radius:8px; overflow:hidden;">
                                <thead>
                                    <tr style="background:#fef3c7; text-align:left; color:#92400e;">
                                        <th style="padding:7px 8px;">#</th>
                                        <th style="padding:7px 8px;">Staff Name</th>
                                        <th style="padding:7px 8px;">Staff ID</th>
                                        <th style="padding:7px 8px;">Branch</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($unsubscribed_staff as $uIdx => $us): ?>
                                    <tr style="border-top:1px solid #fef3c7;">
                                        <td style="padding:6px 8px; color:#92400e; font-weight:700;"><?php echo $uIdx + 1; ?></td>
                                        <td style="padding:6px 8px; font-weight:700; color:#0f172a;"><?php echo htmlspecialchars($us['full_name'] ?: $us['staff_id']); ?></td>
                                        <td style="padding:6px 8px; color:#475569;"><code><?php echo htmlspecialchars($us['staff_id']); ?></code></td>
                                        <td style="padding:6px 8px; color:#475569;"><?php echo htmlspecialchars($us['branch'] ?: '—'); ?></td>
                                    </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php endif; ?>
                </div>
            </details>
        </div>
    </div>

    <!-- DBeaver Guide Section -->
    <div class="settings-box" style="max-width:800px; margin: 40px auto; background:var(--surface); padding:30px; border-radius:var(--radius-lg); box-shadow:var(--shadow);">
        <h3 style="font-size: 20px; font-weight: 800; margin-bottom: 20px; color: var(--text); display: flex; align-items: center; gap: 10px;">📖 Database Restore Guide (DBeaver)</h3>
        <p style="margin-bottom:30px; color:var(--text-muted); font-size:14px;">Follow these steps to safely restore a <code>.sql</code> backup to your Aiven cloud database using DBeaver. (Do not upload large SQL files via PHP).</p>
        
        <div style="list-style: none; padding: 0;">
            <div style="display: flex; gap: 20px; margin-bottom: 24px; padding-bottom: 24px; border-bottom: 1px solid var(--border);">
                <div style="background: var(--primary); color: white; width: 32px; height: 32px; border-radius: 50%; display: flex; align-items: center; justify-content: center; font-weight: 800; flex-shrink: 0;">1</div>
                <div>
                    <h4 style="font-size: 16px; font-weight: 700; color: var(--text); margin-bottom: 6px;">Download DBeaver</h4>
                    <p style="color: var(--text-muted); font-size: 14px; margin: 0;">Install the free <a href="https://dbeaver.io/" target="_blank" style="color: var(--primary); font-weight: 600;">DBeaver Community Edition</a> on your computer.</p>
                </div>
            </div>
            <div style="display: flex; gap: 20px; margin-bottom: 24px; padding-bottom: 24px; border-bottom: 1px solid var(--border);">
                <div style="background: var(--primary); color: white; width: 32px; height: 32px; border-radius: 50%; display: flex; align-items: center; justify-content: center; font-weight: 800; flex-shrink: 0;">2</div>
                <div>
                    <h4 style="font-size: 16px; font-weight: 700; color: var(--text); margin-bottom: 6px;">Connect to MySQL</h4>
                    <p style="color: var(--text-muted); font-size: 14px; margin: 0;">Create a new MySQL connection using your cloud database host, port, username, password, and database name.</p>
                </div>
            </div>
            <div style="display: flex; gap: 20px;">
                <div style="background: var(--primary); color: white; width: 32px; height: 32px; border-radius: 50%; display: flex; align-items: center; justify-content: center; font-weight: 800; flex-shrink: 0;">3</div>
                <div>
                    <h4 style="font-size: 16px; font-weight: 700; color: var(--text); margin-bottom: 6px;">Execute SQL Script</h4>
                    <p style="color: var(--text-muted); font-size: 14px; margin: 0;">Open your downloaded <code>.sql</code> backup file in DBeaver and press <kbd style="background:var(--bg); padding:2px 6px; border-radius:4px; border:1px solid var(--border);">Ctrl+Alt+X</kbd> to execute script and restore.</p>
                </div>
            </div>
        </div>
    </div>
</div>

<script>
function updateFreqNotice(freq) {
    const box = document.getElementById('freqPromptNotice');
    const txt = document.getElementById('freqNoticeText');
    if (freq === 'never') {
        box.style.display = 'none';
    } else {
        box.style.display = 'block';
        const labels = {
            '24_hours': 'Every 24 Hours (Daily)',
            '7_days': 'Every 7 Days (Weekly)',
            '14_days': 'Every 14 Days (Bi-Weekly)',
            '30_days': 'Every 30 Days (Monthly)',
            '90_days': 'Every 3 Months (Quarterly)',
            '180_days': 'Every 6 Months',
            '365_days': 'Every 1 Year (Annually)'
        };
        const sched = labels[freq] || freq;
        txt.innerHTML = '🔔 <strong>Scheduled Active:</strong> The system will automatically compress and email backups <strong>' + sched + '</strong> to <code><?php echo htmlspecialchars($admin['email'] ?? 'admin email'); ?></code>. Click <strong>"Save Settings"</strong> to apply.';
    }
}

function refreshExportUrls() {
    const allTime = document.getElementById('attAllTimeCheck').checked;
    const monthVal = allTime ? 'all' : (document.getElementById('attMonthSelect').value || 'all');
    
    document.getElementById('attMonthSelect').disabled = allTime;
    document.getElementById('attMonthSelect').style.opacity = allTime ? '0.5' : '1';

    document.getElementById('btnAttCsv').href = 'backup.php?action=attendance_excel&month=' + encodeURIComponent(monthVal);
    document.getElementById('btnAttZip').href = 'backup.php?action=attendance_excel&month=' + encodeURIComponent(monthVal) + '&zip=1';
    document.getElementById('btnAttEmail').href = 'backup.php?action=email_attendance&month=' + encodeURIComponent(monthVal);
}

function updateWfhPreview() {
    const checked = Array.from(document.querySelectorAll('input[name="wfh_days[]"]:checked')).map(cb => cb.value);
    const pill = document.getElementById('wfhStatusPill');
    const killNotice = document.getElementById('wfhKillSwitchNotice');
    const activeNotice = document.getElementById('wfhActiveNotice');

    // Update label styles
    document.querySelectorAll('.wfh-day-label').forEach(lbl => {
        const cb = lbl.querySelector('input');
        if (cb && cb.checked) {
            lbl.style.borderColor = '#0284c7';
            lbl.style.background = '#f0f9ff';
        } else {
            lbl.style.borderColor = '#cbd5e1';
            lbl.style.background = '#ffffff';
        }
    });

    if (checked.length === 0) {
        if (pill) {
            pill.style.background = '#fee2e2';
            pill.style.color = '#dc2626';
            pill.textContent = '⚠️ 100% Strict On-Site Only';
        }
        if (killNotice) killNotice.style.display = 'block';
        if (activeNotice) activeNotice.style.display = 'none';
    } else {
        if (pill) {
            pill.style.background = '#e0f2fe';
            pill.style.color = '#0369a1';
            pill.textContent = 'Active: ' + checked.join(', ');
        }
        if (killNotice) killNotice.style.display = 'none';
        if (activeNotice) activeNotice.style.display = 'block';
    }
}

function toggleWfhAllBranches(allCheckbox) {
    const individual = document.querySelectorAll('.wfh-individual-branch');
    individual.forEach(cb => {
        cb.checked = allCheckbox.checked;
        cb.closest('label').style.borderColor = allCheckbox.checked ? '#0284c7' : '#cbd5e1';
    });
    allCheckbox.closest('label').style.borderColor = allCheckbox.checked ? '#0284c7' : '#cbd5e1';
}

function toggleWfhSingleBranch(singleCb) {
    const allCb = document.getElementById('wfhBranchAll');
    singleCb.closest('label').style.borderColor = singleCb.checked ? '#0284c7' : '#cbd5e1';
    const individual = document.querySelectorAll('.wfh-individual-branch');
    const allChecked = Array.from(individual).every(cb => cb.checked);
    if (allCb) {
        allCb.checked = allChecked;
        allCb.closest('label').style.borderColor = allChecked ? '#0284c7' : '#cbd5e1';
    }
}

function togglePassVisibility(inputId, btn) {
    const input = document.getElementById(inputId);
    if (!input) return;
    const isPass = input.type === 'password';
    input.type = isPass ? 'text' : 'password';
    const svg = btn ? btn.querySelector('svg') : null;
    if (svg) {
        if (isPass) {
            svg.innerHTML = '<path d="M17.94 17.94A10.07 10.07 0 0 1 12 20c-7 0-11-8-11-8a18.45 18.45 0 0 1 5.06-5.94M9.9 4.24A9.12 9.12 0 0 1 12 4c7 0 11 8 11 8a18.5 18.5 0 0 1-2.16 3.19m-6.72-1.07a3 3 0 1 1-4.24-4.24"/><line x1="1" y1="1" x2="23" y2="23"/>';
            btn.style.color = '#2563eb';
            btn.setAttribute('aria-label', 'Hide password');
            btn.setAttribute('title', 'Hide password');
        } else {
            svg.innerHTML = '<path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/><circle cx="12" cy="12" r="3"/>';
            btn.style.color = '#94a3b8';
            btn.setAttribute('aria-label', 'Show password');
            btn.setAttribute('title', 'Show password');
        }
    }
}

// ── HRMIS INTEGRATION HUB & ALARM SCHEDULE JS ──
function showHubNotice(boxId, message, isOk) {
    const box = document.getElementById(boxId);
    if (!box) return;
    box.style.display = 'block';
    box.style.background = isOk ? '#ecfdf5' : '#fef2f2';
    box.style.color = isOk ? '#065f46' : '#991b1b';
    box.style.border = isOk ? '1px solid #6ee7b7' : '1px solid #fca5a5';
    box.textContent = message;
}

function copyTextValue(text, msg, toastId = 'hrmisToast') {
    if (!text) return;
    if (navigator.clipboard && navigator.clipboard.writeText) {
        navigator.clipboard.writeText(text).then(() => showHubNotice(toastId, '📋 ' + (msg || 'Copied!'), true));
    } else {
        const ta = document.createElement('textarea');
        ta.value = text;
        document.body.appendChild(ta);
        ta.select();
        document.execCommand('copy');
        document.body.removeChild(ta);
        showHubNotice(toastId, '📋 ' + (msg || 'Copied!'), true);
    }
}

async function hrmisPost(payload) {
    const res = await fetch('hrmis_manage.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        credentials: 'include',
        body: JSON.stringify(payload)
    });
    return res.json();
}

async function saveCompanyHolidayMode() {
    const toggle = document.getElementById('companyHolidayToggle');
    const nameEl = document.getElementById('companyHolidayName');
    const isOn   = toggle && toggle.checked ? '1' : '0';
    const name   = nameEl ? nameEl.value.trim() : 'Company Public Holiday';

    try {
        const fd = new FormData();
        fd.append('ajax_action', 'save_holiday_mode');
        fd.append('company_holiday_mode', isOn);
        fd.append('company_holiday_name', name);
        const res = await fetch('settings.php', { method: 'POST', body: fd, credentials: 'include' });
        const data = await res.json();
        showHubNotice('holidayModeToast', data.message || 'Holiday status updated.', data.status === 'success');
        if (data.status === 'success') {
            const badge = document.getElementById('holidayStatusBadge');
            const label = document.getElementById('holidayToggleText');
            const box   = document.getElementById('holidayCardBox');
            const sec   = document.getElementById('holidayModeSection');
            if (data.enabled) {
                if (badge) { badge.textContent = '🎄 HOLIDAY ACTIVE (PAUSED)'; badge.style.background = '#fef3c7'; badge.style.color = '#92400e'; badge.style.borderColor = '#fcd34d'; }
                if (label) label.textContent = 'Holiday Mode: ON (Clocking Paused)';
                if (box)   { box.style.background = 'rgba(245,158,11,0.09)'; box.style.borderColor = '#fbbf24'; }
                if (sec)   sec.style.borderColor = '#f59e0b';
            } else {
                if (badge) { badge.textContent = '✅ NORMAL WORKING DAY'; badge.style.background = '#dcfce7'; badge.style.color = '#166534'; badge.style.borderColor = '#86efac'; }
                if (label) label.textContent = 'Holiday Mode: OFF (Working Day)';
                if (box)   { box.style.background = '#f8fafc'; box.style.borderColor = '#e2e8f0'; }
                if (sec)   sec.style.borderColor = '#e2e8f0';
            }
        }
    } catch (e) {
        showHubNotice('holidayModeToast', '❌ Failed to save Holiday Mode.', false);
    }
}

async function saveHrmisSettings() {
    try {
        const data = await hrmisPost({
            action: 'save_settings',
            hrmis_api_enabled: document.getElementById('hrmisApiEnabled').checked ? 1 : 0,
            hrmis_webhook_enabled: document.getElementById('hrmisWebhookEnabled').checked ? 1 : 0,
            hrmis_webhook_url: document.getElementById('hrmisWebhookUrl').value.trim(),
            hrmis_company_code: document.getElementById('hrmisCompanyCode').value.trim(),
            hrmis_work_start_time: document.getElementById('hrmisWorkStart').value || '08:00',
            hrmis_grace_minutes: document.getElementById('hrmisGraceMins').value || '15',
            hrmis_standard_hours: document.getElementById('hrmisStdHours').value || '8'
        });
        showHubNotice('hrmisToast', (data.status === 'success' ? '✅ ' : '❌ ') + data.message, data.status === 'success');
        if (data.status === 'success') {
            setTimeout(() => location.reload(), 900);
        }
    } catch (e) {
        showHubNotice('hrmisToast', '❌ Failed to save HRMIS settings.', false);
    }
}

async function createHrmisApiKey() {
    const label = document.getElementById('newApiKeyLabel').value.trim();
    if (!label) {
        showHubNotice('hrmisToast', '⚠️ Please enter an integration name (e.g. Odoo HRMIS).', false);
        return;
    }
    const scopes = Array.from(document.querySelectorAll('.api-scope-cb:checked')).map(cb => cb.value);
    const allowedIps = document.getElementById('newApiKeyIps').value.trim();

    try {
        const data = await hrmisPost({ action: 'create_key', label, scopes, allowed_ips: allowedIps });
        if (data.status === 'success' && data.data && data.data.api_key) {
            document.getElementById('newApiKeyValue').textContent = data.data.api_key;
            document.getElementById('newApiKeyBanner').style.display = 'block';
            document.getElementById('newApiKeyLabel').value = '';
            showHubNotice('hrmisToast', '🔑 API key created! Copy it from the green box below before refreshing.', true);
        } else {
            showHubNotice('hrmisToast', '❌ ' + (data.message || 'Could not create API key.'), false);
        }
    } catch (e) {
        showHubNotice('hrmisToast', '❌ Network error creating API key.', false);
    }
}

async function toggleHrmisApiKey(id) {
    const data = await hrmisPost({ action: 'toggle_key', id });
    if (data.status === 'success') location.reload();
    else showHubNotice('hrmisToast', '❌ ' + data.message, false);
}

async function deleteHrmisApiKey(id) {
    if (!confirm('Permanently revoke this API key? Any HRMIS using it will immediately lose access.')) return;
    const data = await hrmisPost({ action: 'delete_key', id });
    if (data.status === 'success') location.reload();
    else showHubNotice('hrmisToast', '❌ ' + data.message, false);
}

async function rotateHrmisWebhookSecret() {
    if (!confirm('Generate a new Webhook signing secret? You will need to update your HRMIS receiver.')) return;
    const data = await hrmisPost({ action: 'rotate_secret' });
    if (data.status === 'success') {
        document.getElementById('hrmisWebhookSecret').value = data.secret;
        showHubNotice('hrmisToast', '✅ ' + data.message, true);
    } else {
        showHubNotice('hrmisToast', '❌ ' + data.message, false);
    }
}

async function sendTestHrmisWebhook() {
    const url = document.getElementById('hrmisWebhookUrl').value.trim();
    if (!url) {
        showHubNotice('hrmisToast', '⚠️ Please enter a Webhook URL first.', false);
        return;
    }
    showHubNotice('hrmisToast', '⏳ Sending signed test webhook...', true);
    try {
        const data = await hrmisPost({ action: 'test_webhook', url });
        showHubNotice('hrmisToast', data.message || 'Done', data.status === 'success');
        setTimeout(() => location.reload(), 1400);
    } catch (e) {
        showHubNotice('hrmisToast', '❌ Test webhook request failed.', false);
    }
}

async function retryHrmisWebhook(logId) {
    showHubNotice('hrmisToast', '⏳ Retrying webhook delivery...', true);
    const data = await hrmisPost({ action: 'retry_webhook', log_id: logId });
    showHubNotice('hrmisToast', data.message || 'Done', data.status === 'success');
    setTimeout(() => location.reload(), 1200);
}

async function clearWebhookLogs() {
    if (!confirm('Clear all webhook delivery logs?')) return;
    const data = await hrmisPost({ action: 'clear_logs' });
    if (data.status === 'success') location.reload();
}

async function saveAlarmSchedule() {
    try {
        const data = await hrmisPost({
            action: 'save_reminder_settings',
            reminder_enabled: document.getElementById('remEnabledCfg').checked ? 1 : 0,
            reminder_weekdays_only: document.getElementById('remWeekdaysCfg').checked ? 1 : 0,
            reminder_email_fallback: document.getElementById('remEmailFbCfg').checked ? 1 : 0,
            reminder_prompt_onboard: document.getElementById('remOnboardCfg').checked ? 1 : 0,
            reminder_clock_in_times: document.getElementById('remClockInTimes').value.trim(),
            reminder_clock_out_times: document.getElementById('remClockOutTimes').value.trim()
        });
        if (data.status === 'success') {
            if (data.clock_in_times) document.getElementById('remClockInTimes').value = data.clock_in_times;
            if (data.clock_out_times) document.getElementById('remClockOutTimes').value = data.clock_out_times;
        }
        showHubNotice('alarmSettingsToast', (data.status === 'success' ? '✅ ' : '❌ ') + data.message, data.status === 'success');
    } catch (e) {
        showHubNotice('alarmSettingsToast', '❌ Failed to save alarm schedule.', false);
    }
}

async function triggerInstantAlarm(type) {
    const label = type === 'clock_out' ? 'Clock-Out' : 'Clock-In';
    if (!confirm(`Send an immediate ${label} background alarm push (and email fallback if enabled) to all staff who haven't clocked ${type === 'clock_out' ? 'out' : 'in'} today?`)) return;
    showHubNotice('alarmSettingsToast', `⏳ Sending ${label} alarm pushes to unclocked staff...`, true);
    try {
        const res = await fetch(`cron_attendance_reminders.php?force=1&slot=${encodeURIComponent(type)}`, { credentials: 'include' });
        const data = await res.json();
        if (data.status === 'success' && data.data) {
            const d = data.data;
            showHubNotice('alarmSettingsToast', `✅ ${label} Alarm Sent! Unclocked staff: ${d.target_count} | Push delivered: ${d.push_sent_staff} staff (${d.push_sent_devices} devices) | Email sent: ${d.email_sent}`, true);
        } else {
            showHubNotice('alarmSettingsToast', '❌ ' + (data.message || 'Alarm dispatch failed.'), false);
        }
    } catch (e) {
        showHubNotice('alarmSettingsToast', '❌ Network error triggering alarm.', false);
    }
}
</script>
</body>
</html>
