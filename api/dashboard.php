<?php
include(__DIR__ . "/includes/config.php");

// Preserve native Android APK marker across login redirect (no effect on web/iPhone/desktop)
if (isset($_GET['tds_apk']) && $_GET['tds_apk'] === '2') {
    $_SESSION['tds_apk_v2'] = '1';
}

// Redirect to login if not authenticated
if (!isset($_SESSION['admin_id']) && !isset($_SESSION['staff_id'])) {
    $loginTarget = !empty($_SESSION['tds_apk_v2']) ? 'index.php?tds_apk=2' : 'index.php';
    header("Location: " . $loginTarget);
    exit;
}

$today_date = date("Y-m-d");
// Auto-close any stale open attendance (previous days) so they show as "Missed clock-out" from 12:00am.
try {
    $stale = $conn->prepare("SELECT id, clock_in FROM attendance WHERE clock_out IS NULL AND DATE(clock_in) < CURDATE() ORDER BY id DESC LIMIT 50");
    if ($stale) {
        $stale->execute();
        $rs = $stale->get_result();
        while ($r = $rs->fetch_assoc()) {
            $clock_in_date = date("Y-m-d", strtotime($r['clock_in']));
            $midnight = date("Y-m-d 00:00:00", strtotime($clock_in_date . " +1 day"));
            $upd = $conn->prepare("UPDATE attendance SET clock_out = ?, status = 'missed_out', total_hours = 0 WHERE id = ? AND clock_out IS NULL");
            if ($upd) {
                $upd->bind_param("si", $midnight, $r['id']);
                $upd->execute();
                $upd->close();
            }
        }
        $stale->close();
    }
} catch (Throwable $t) { /* ignore */ }

$is_admin = isset($_SESSION['admin_id']) || (isset($_SESSION['role']) && in_array($_SESSION['role'], ['admin', 'super_admin'], true));
$staff_id = $_SESSION['staff_id'] ?? null;
$display_name = $_SESSION['admin'] ?? 'User';
$staff_branch_name = '';
$staff_photo_ok = false;
$staff_job_title = '';
$staff_department = '';
$staff_photo = '';
$staff_photo_error = '';
$style_version = @filemtime(dirname(__DIR__) . "/asset/css/style.css") ?: time();
$face_api_version = @filemtime(dirname(__DIR__) . "/asset/js/face-api.min.js") ?: time();
$clock_face_version = @filemtime(dirname(__DIR__) . "/asset/js/clock-face.js") ?: time();
$audio_version = @filemtime(dirname(__DIR__) . "/asset/js/attendance-audio.js") ?: time();
$idle_logout_version = @filemtime(dirname(__DIR__) . "/asset/js/idle-logout.js") ?: time();

// WFH Schedule, Holiday Mode & Staff Leave Policy Check
$active_wfh_days      = function_exists('get_wfh_days') ? get_wfh_days($conn) : [];
$wfh_branches_list    = function_exists('get_wfh_branches') ? get_wfh_branches($conn) : ['all'];
$wfh_task_required    = function_exists('get_system_setting') ? (get_system_setting($conn, 'wfh_task_required', '0') === '1') : false;
$is_general_wfh_today = function_exists('is_wfh_day_today') ? is_wfh_day_today($conn) : false;
$is_wfh_day_today     = $is_general_wfh_today;
$branch_wfh_eligible  = true;
$is_holiday_mode      = function_exists('is_company_holiday_active') ? is_company_holiday_active($conn) : false;
$holiday_mode_name    = function_exists('get_company_holiday_name') ? get_company_holiday_name($conn) : 'Company Public Holiday';
$staff_leave_info     = ($staff_id && function_exists('get_staff_leave_status')) ? get_staff_leave_status($conn, (string)$staff_id) : ['disabled' => false, 'reason' => ''];
$is_staff_on_leave    = !empty($staff_leave_info['disabled']);
$staff_leave_reason   = $staff_leave_info['reason'] ?? 'On Leave';
$clocking_paused      = ($is_holiday_mode || $is_staff_on_leave);

// Determine greeting based on hour of the day
$current_hour = (int)date('H');
if ($current_hour < 12) {
    $greeting = "Good morning";
} elseif ($current_hour < 17) {
    $greeting = "Good afternoon";
} else {
    $greeting = "Good evening";
}

$th = 0;
$th_today = 0;
$th_yest = 0;

if (!function_exists('formatHours')) {
    function formatHours($decimal) {
        if (!$decimal) return "0 hrs 0 min";
        $h = floor($decimal);
        $m = floor(($decimal - $h) * 60);
        $s = round((($decimal - $h) * 60 - $m) * 60);
        $str = "";
        if ($h > 0) $str .= "{$h}hrs ";
        $str .= "{$m}min";
        if ($s > 0) $str .= " {$s}sec";
        return trim($str);
    }
}

if ($staff_id) {
    $photo_stmt = $conn->prepare("SELECT photo, branch, job_title, department FROM staff WHERE staff_id = ? LIMIT 1");
    if ($photo_stmt) {
        $photo_stmt->bind_param("s", $staff_id);
        $photo_stmt->execute();
        $photo_row = $photo_stmt->get_result()->fetch_assoc();
        $staff_branch_name = $photo_row['branch'] ?? '';
        $p = $photo_row['photo'] ?? '';
        $staff_photo = $p;
        $staff_job_title = $photo_row['job_title'] ?? '';
        $staff_department = $photo_row['department'] ?? '';
        $staff_photo_ok = strlen($p) > 500 && str_starts_with($p, 'data:image');
        
        if (!$staff_photo_ok && !empty($p)) {
            $staff_photo_error = "Photo exists but format is invalid (length: " . strlen($p) . "). Please re-upload.";
        } elseif (empty($p)) {
            $staff_photo_error = "No profile photo uploaded. Please ask admin to upload your photo.";
        }
        $photo_stmt->close();

        if ($staff_branch_name) {
            $branch_wfh_eligible = function_exists('is_branch_wfh_allowed') ? is_branch_wfh_allowed($conn, $staff_branch_name) : true;
            $is_wfh_day_today    = function_exists('is_wfh_day_today') ? is_wfh_day_today($conn, $staff_branch_name) : false;
        }
    }
}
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
  <link rel="apple-touch-icon" href="/asset/img/icon-192.png">
  <script>
    window.TDS_InstallPrompt = null;
    window.addEventListener('beforeinstallprompt', function(e) {
      e.preventDefault();
      window.TDS_InstallPrompt = e;
      window.dispatchEvent(new CustomEvent('tds:pwa-ready'));
    });
  </script>
  <title>Dashboard — Attendance System</title>
  <link rel="stylesheet" href="/asset/css/style.css?v=<?php echo $style_version; ?>">
  <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
  <script src="/asset/js/attendance-audio.js?v=<?php echo $audio_version; ?>"></script>
  <style>
    :root {
        --primary:        #10439f; /* TDS Brand Blue */
        --primary-light:  #2563eb;
        --primary-dark:   #0c327a;
        --primary-glow:   rgba(16, 67, 159, 0.15);
        --bg:             #f8fafc;
        --surface:        #ffffff;
        --surface-alt:    #f1f5f9;
        --border:         #e2e8f0;
        --text:           #0f172a;
        --text-muted:     #64748b;
        --radius-lg:      18px;
        --radius-xl:      24px;
        --shadow-sm:      0 2px 6px -1px rgba(0,0,0,0.04);
        --shadow:         0 8px 24px -4px rgba(16, 67, 159, 0.08), 0 2px 6px -1px rgba(0,0,0,0.03);
        --shadow-lg:      0 18px 40px -8px rgba(16, 67, 159, 0.12), 0 0 0 1px rgba(16,67,159,0.04);
    }
    
    body.dashboard-page { font-family: 'Plus Jakarta Sans', sans-serif; background: var(--bg); color: var(--text); width: 100%; max-width: 100%; overflow-x: hidden; }
    html, body { width: 100%; max-width: 100%; overflow-x: hidden; }
    .dashboard-page .content {
        box-sizing: border-box;
        padding: clamp(16px, 2vw, 24px);
        min-width: 0;
        margin-left: var(--sidebar-w);
        width: calc(100% - var(--sidebar-w));
        max-width: calc(100% - var(--sidebar-w));
    }

    /* Executive Top Header */
    .dashboard-header {
        background: linear-gradient(135deg, #020617 0%, #0b193d 45%, #10439f 100%);
        color: #ffffff; padding: clamp(16px, 2vw, 22px); border-radius: 18px;
        margin-bottom: 20px;
        box-shadow: 0 16px 36px -6px rgba(16, 67, 159, 0.25);
        position: relative; overflow: hidden;
    }
    .dashboard-header::after {
        content: ''; position: absolute; top: -60px; right: -60px; width: 220px; height: 220px;
        border-radius: 50%; background: radial-gradient(circle, rgba(37,99,235,0.25), transparent 70%);
        pointer-events: none;
    }
    .dashboard-header h2 { font-size: clamp(1.25rem, 2.4vw, 1.7rem); font-weight: 800; margin: 0 0 4px; letter-spacing: -0.4px; color: #ffffff !important; text-shadow: 0 2px 4px rgba(0,0,0,0.35); }
    .dashboard-header p { margin: 0; font-size: clamp(0.85rem, 1.4vw, 0.95rem); color: #f1f5f9 !important; font-weight: 600; opacity: 1 !important; text-shadow: 0 1px 3px rgba(0,0,0,0.4); letter-spacing: 0.2px; }

    /* Cards & Containers */
    .clocking-card, .widget-card, .recent-table, .att-log-panel, .broadcast-panel {
        background: var(--surface); border-radius: 18px;
        border: 1px solid var(--border); box-shadow: var(--shadow);
        transition: box-shadow 0.25s ease;
    }
    .clocking-card { padding: clamp(16px, 2vw, 22px); margin-bottom: 20px; }
    .clocking-card h3 { font-size: 1.1rem; font-weight: 800; margin-bottom: 6px; color: var(--text); }

    /* Camera Scanner Portal */
    #camera-container {
        width: min(220px, 55vw); margin: 0 auto 16px;
        border-radius: 50%; overflow: hidden; background: #020617;
        aspect-ratio: 1 / 1; position: relative; border: 4px solid #e2e8f0;
        box-shadow: 0 10px 24px rgba(0, 0, 0, 0.12);
        transition: all 0.3s ease;
    }
    #camera-container.active-scan {
        border-color: #10b981;
        box-shadow: 0 0 0 6px rgba(16, 185, 129, 0.2), 0 10px 24px rgba(0, 0, 0, 0.12);
    }
    #video { width: 100%; height: 100%; object-fit: cover; transform: scaleX(-1); }
    #canvas { display: none; }

    .scanning-overlay {
        position: absolute; inset: 0; border-radius: 50%;
        box-shadow: inset 0 0 0 6px rgba(37, 99, 235, 0.5);
        animation: pulseRadar 1.5s infinite; display: none; z-index: 10;
    }
    @keyframes pulseRadar {
        0% { transform: scale(0.96); opacity: 0.6; }
        50% { transform: scale(1.02); opacity: 1; }
        100% { transform: scale(0.96); opacity: 0.6; }
    }

    /* Interactive Work Mode Switcher (Office vs WFH) */
    .work-mode-switcher-wrap {
        width: 100%;
        box-sizing: border-box;
        margin-bottom: 16px;
    }
    .work-mode-switcher {
        display: grid;
        grid-template-columns: 1fr 1fr;
        gap: 8px;
        background: #f1f5f9;
        padding: 6px;
        border-radius: 16px;
        border: 1.5px solid #e2e8f0;
        width: 100%;
        box-sizing: border-box;
    }
    .work-mode-tab {
        display: flex;
        flex-direction: column;
        justify-content: space-between;
        min-width: 0;
        width: 100%;
        box-sizing: border-box;
        padding: 10px 10px;
        border-radius: 13px;
        border: 2px solid transparent;
        cursor: pointer;
        text-align: left;
        transition: all 0.22s cubic-bezier(0.4, 0, 0.2, 1);
        position: relative;
        user-select: none;
        overflow: hidden;
    }
    .mode-tab-top {
        display: flex;
        align-items: center;
        justify-content: space-between;
        width: 100%;
        margin-bottom: 6px;
    }
    .mode-tab-icon {
        font-size: 20px;
        line-height: 1;
        flex-shrink: 0;
    }
    .mode-tab-badge {
        font-size: 9px;
        font-weight: 800;
        letter-spacing: 0.3px;
        padding: 2px 6px;
        border-radius: 6px;
        text-transform: uppercase;
        flex-shrink: 0;
        line-height: 1.2;
    }
    .mode-tab-title {
        font-size: clamp(12px, 3.2vw, 13.5px);
        font-weight: 800;
        line-height: 1.2;
        white-space: nowrap;
        overflow: hidden;
        text-overflow: ellipsis;
        width: 100%;
    }
    .mode-tab-sub {
        font-size: clamp(9.5px, 2.4vw, 11px);
        font-weight: 600;
        line-height: 1.2;
        margin-top: 2px;
        white-space: nowrap;
        overflow: hidden;
        text-overflow: ellipsis;
        width: 100%;
        opacity: 0.9;
    }

    /* Office Mode: Distinct Emerald / Mint Gradient */
    .work-mode-tab.mode-office-inactive {
        background: linear-gradient(135deg, #f0fdf4 0%, #dcfce7 100%);
        border-color: #86efac;
        color: #166534;
    }
    .work-mode-tab.mode-office-inactive .mode-tab-badge {
        background: rgba(22, 101, 52, 0.12);
        color: #15803d;
        border: 1px solid rgba(22, 101, 52, 0.2);
    }
    .work-mode-tab.active-office {
        background: linear-gradient(135deg, #059669 0%, #10b981 100%);
        border-color: #047857;
        color: #ffffff !important;
        box-shadow: 0 4px 16px rgba(16, 185, 129, 0.35), 0 1px 3px rgba(0,0,0,0.08);
    }
    .work-mode-tab.active-office .mode-tab-title {
        color: #ffffff !important;
    }
    .work-mode-tab.active-office .mode-tab-sub {
        color: rgba(255, 255, 255, 0.92) !important;
    }
    .work-mode-tab.active-office .mode-tab-badge {
        background: #ffffff;
        color: #047857;
        box-shadow: 0 1px 3px rgba(0,0,0,0.12);
    }

    /* WFH Mode: Distinct Royal Blue / Azure Gradient */
    .work-mode-tab.mode-wfh-inactive {
        background: linear-gradient(135deg, #f0f9ff 0%, #e0f2fe 100%);
        border-color: #7dd3fc;
        color: #0369a1;
    }
    .work-mode-tab.mode-wfh-inactive .mode-tab-badge {
        background: rgba(3, 105, 161, 0.12);
        color: #0284c7;
        border: 1px solid rgba(3, 105, 161, 0.2);
    }
    .work-mode-tab.active-wfh {
        background: linear-gradient(135deg, #1d4ed8 0%, #2563eb 100%);
        border-color: #1e40af;
        color: #ffffff !important;
        box-shadow: 0 4px 16px rgba(37, 99, 235, 0.35), 0 1px 3px rgba(0,0,0,0.08);
    }
    .work-mode-tab.active-wfh .mode-tab-title {
        color: #ffffff !important;
    }
    .work-mode-tab.active-wfh .mode-tab-sub {
        color: rgba(255, 255, 255, 0.92) !important;
    }
    .work-mode-tab.active-wfh .mode-tab-badge {
        background: #ffffff;
        color: #1d4ed8;
        box-shadow: 0 1px 3px rgba(0,0,0,0.12);
    }

    /* WFH Locked State */
    .work-mode-tab.mode-locked {
        background: #f8fafc !important;
        border: 1.5px dashed #cbd5e1 !important;
        color: #64748b !important;
        opacity: 0.75;
        box-shadow: none !important;
    }
    .work-mode-tab.mode-locked .mode-tab-title {
        color: #64748b !important;
    }
    .work-mode-tab.mode-locked .mode-tab-sub {
        color: #94a3b8 !important;
    }
    .work-mode-tab.mode-locked .mode-tab-badge {
        background: #e2e8f0;
        color: #64748b;
    }

    /* Educational Low-Literacy Reassurance Banner */
    .wfh-reassurance-card {
        background: linear-gradient(135deg, #f0f9ff, #e0f2fe);
        border: 1.5px solid #7dd3fc;
        border-radius: 16px;
        padding: 13px 16px;
        margin-bottom: 16px;
        display: flex;
        align-items: flex-start;
        gap: 12px;
        color: #0369a1;
        animation: fadeInSlide .25s ease-out;
    }
    .reassurance-icon {
        font-size: 26px;
        line-height: 1;
        flex-shrink: 0;
        margin-top: 2px;
    }
    .reassurance-body strong {
        display: block;
        font-size: 13px;
        font-weight: 800;
        color: #0c4a6e;
        margin-bottom: 2px;
    }
    .reassurance-body p {
        font-size: 12px;
        margin: 0;
        line-height: 1.35;
        color: #075985;
    }

    /* High-Visibility 1-Line Task Box */
    .wfh-task-box {
        margin: 12px 0 16px;
        background: #ffffff;
        border: 1.5px solid #bae6fd;
        border-radius: 14px;
        padding: 12px 14px;
        box-shadow: 0 4px 12px rgba(2, 132, 199, 0.08);
        transition: all .2s ease;
    }
    .wfh-task-box:focus-within {
        border-color: #0284c7;
        box-shadow: 0 0 0 3px rgba(2, 132, 199, 0.15);
    }
    .wfh-task-box input {
        width: 100%;
        box-sizing: border-box;
        padding: 10px 14px;
        border: 1.5px solid #cbd5e1;
        border-radius: 10px;
        font-size: 13.5px;
        font-weight: 600;
        color: #0f172a;
        outline: none;
        background: #f8fafc;
        transition: border-color .2s;
    }
    .wfh-task-box input:focus {
        border-color: #0284c7;
        background: #ffffff;
    }
    @keyframes fadeInSlide {
        from { opacity: 0; transform: translateY(-4px); }
        to { opacity: 1; transform: translateY(0); }
    }

    /* WFH Traffic-Light Visual Indicator */
    .wfh-status-banner {
        display: flex;
        align-items: center;
        gap: 12px;
        padding: 13px 18px;
        border-radius: 16px;
        margin-bottom: 18px;
        transition: all 0.25s ease;
    }
    .wfh-status-banner.ready-office {
        background: #f0fdf4;
        border: 1.5px solid #22c55e;
        color: #166534;
        box-shadow: 0 4px 14px rgba(34, 197, 94, 0.12);
    }
    .wfh-status-banner.ready-wfh {
        background: #f0f9ff;
        border: 1.5px solid #0284c7;
        color: #0369a1;
        box-shadow: 0 4px 14px rgba(2, 132, 199, 0.12);
    }
    .wfh-status-banner.locked-geofence {
        background: #fef2f2;
        border: 1.5px solid #ef4444;
        color: #991b1b;
        box-shadow: 0 4px 14px rgba(239, 68, 68, 0.12);
    }
    .wfh-banner-icon {
        font-size: 26px;
        line-height: 1;
        flex-shrink: 0;
    }
    .wfh-banner-body {
        flex: 1;
        min-width: 0;
    }
    .wfh-banner-title {
        font-size: 13.5px;
        font-weight: 800;
        letter-spacing: -0.2px;
        line-height: 1.3;
    }
    .wfh-banner-sub {
        font-size: 12px;
        opacity: 0.9;
        margin-top: 2px;
        line-height: 1.35;
    }
    .wfh-pulse-dot {
        width: 12px;
        height: 12px;
        border-radius: 50%;
        flex-shrink: 0;
        animation: wfhDotPulse 1.6s infinite;
    }
    .wfh-pulse-dot.green { background: #22c55e; box-shadow: 0 0 0 4px rgba(34, 197, 94, 0.25); }
    .wfh-pulse-dot.blue { background: #0284c7; box-shadow: 0 0 0 4px rgba(2, 132, 199, 0.25); }
    .wfh-pulse-dot.red { background: #ef4444; box-shadow: 0 0 0 4px rgba(239, 68, 68, 0.25); }
    @keyframes wfhDotPulse {
        0%, 100% { transform: scale(1); opacity: 1; }
        50% { transform: scale(1.25); opacity: 0.7; }
    }

    /* Biometric Verification Tabs */
    .verification-tabs {
        display: flex; gap: 6px; justify-content: center;
        background: var(--surface-alt); padding: 5px; border-radius: 14px;
        margin: 0 auto 18px; max-width: 440px; border: 1px solid var(--border);
    }
    @keyframes cardPulse {
        0% { transform: scale(0.96); opacity: 0.8; }
        50% { transform: scale(1.08); opacity: 0.2; }
        100% { transform: scale(0.96); opacity: 0.8; }
    }
    .ver-tab-btn {
        flex: 1; padding: 8px 12px; border: none; border-radius: 10px;
        background: transparent; font-weight: 700; font-size: 13px;
        color: var(--text-muted); cursor: pointer; transition: all 0.25s ease;
        display: flex; align-items: center; justify-content: center; gap: 6px;
        font-family: inherit;
    }
    .ver-tab-btn.active {
        background: var(--surface); color: var(--primary);
        box-shadow: 0 4px 12px rgba(16, 67, 159, 0.12);
        font-weight: 800;
    }

    /* Thumbprint Scanner Portal */
    #thumbprint-portal {
        display: flex; flex-direction: column; align-items: center; justify-content: center;
        padding: 6px 0 16px;
    }
    .fingerprint-touch-card {
        width: 140px; height: 140px; border-radius: 50%;
        background: linear-gradient(145deg, #020617, #0b193d, #10439f);
        border: 4px solid #3b82f6;
        box-shadow: 0 10px 30px rgba(16, 67, 159, 0.35), 0 0 25px rgba(59, 130, 246, 0.35);
        display: flex; align-items: center; justify-content: center;
        cursor: pointer; position: relative; transition: all 0.3s cubic-bezier(0.16, 1, 0.3, 1);
        margin: 10px auto 18px;
    }
    .fingerprint-touch-card:hover {
        transform: scale(1.06);
        box-shadow: 0 14px 36px rgba(16, 67, 159, 0.45), 0 0 35px rgba(59, 130, 246, 0.55);
        border-color: #60a5fa;
    }
    .fingerprint-touch-card.scanning {
        animation: bioRipple 1.4s infinite;
        border-color: #10b981;
    }
    @keyframes bioRipple {
        0% { box-shadow: 0 0 0 0 rgba(16, 185, 129, 0.6); }
        70% { box-shadow: 0 0 0 25px rgba(16, 185, 129, 0); }
        100% { box-shadow: 0 0 0 0 rgba(16, 185, 129, 0); }
    }
    .bio-fingerprint-svg {
        width: 68px; height: 68px; fill: none; stroke: #93c5fd; stroke-width: 1.8;
        filter: drop-shadow(0 0 8px rgba(96, 165, 250, 0.6));
        transition: stroke 0.3s;
    }
    .fingerprint-touch-card:hover .bio-fingerprint-svg { stroke: #ffffff; }

    /* Action Buttons */
    #clockControls { display: flex; justify-content: center; width: 100%; margin-top: 6px; }
    .clock-btn {
        background: linear-gradient(135deg, var(--primary) 0%, var(--primary-light) 100%);
        color: white; border: none;
        padding: 12px 26px;
        font-size: 0.95rem; font-weight: 800;
        border-radius: 12px; cursor: pointer; transition: all 0.25s ease;
        box-shadow: 0 6px 18px -3px rgba(16, 67, 159, 0.35);
        width: 100%; max-width: 320px;
        letter-spacing: 0.2px;
    }
    .clock-btn:hover { transform: translateY(-2px); box-shadow: 0 10px 24px -4px rgba(16, 67, 159, 0.45); }
    .clock-btn.out {
        background: linear-gradient(135deg, #dc2626 0%, #ef4444 100%);
        box-shadow: 0 6px 18px -3px rgba(239, 68, 68, 0.35);
    }
    .clock-btn.out:hover { box-shadow: 0 10px 24px -4px rgba(239, 68, 68, 0.45); }
    .clock-btn:disabled { opacity: 0.55; cursor: not-allowed; transform: none; box-shadow: none; }

    .geo-register-btn {
        background: #0f766e; color: white; border: none; padding: 9px 16px;
        border-radius: 10px; font-weight: 700; font-size: 12.5px; cursor: pointer;
        margin-top: 8px; width: 100%; max-width: 320px; transition: all 0.2s;
    }
    .geo-register-btn:hover { background: #0d9488; }
    .gps-coords-box {
        background: #f0f9ff; border: 1px solid #bae6fd; border-radius: 10px;
        padding: 10px 14px; margin: 10px 0; font-size: 12.5px; text-align: left;
        color: #0c4a6e; word-break: break-all;
    }

    .status-line { margin-top: 8px; color: var(--text-muted); font-size: 0.85rem; font-weight: 600; text-align: center; }
    #apiResult { margin-top: 10px; font-weight: 700; font-size: 1rem; }
    .error-message { background: #fef2f2; color: #b91c1c; border: 1px solid #fecaca; padding: 10px 14px; border-radius: 10px; margin: 10px 0; font-size: 13px; font-weight: 600; }

    /* Search Section */
    .search-section { position: relative; width: 100%; margin-bottom: 8px; }
    .search-section .search-icon {
        position: absolute; left: 16px; top: 50%; transform: translateY(-50%);
        font-size: 16px; pointer-events: none; z-index: 2; color: #94a3b8;
    }
    .search-input {
        width: 100%; padding: 11px 16px 11px 44px; box-sizing: border-box;
        background: var(--surface);
        border: 1.5px solid var(--border);
        border-radius: 12px; font-size: 13.5px; font-weight: 600;
        box-shadow: var(--shadow-sm);
        transition: border-color 0.2s, box-shadow 0.2s;
        outline: none; color: var(--text);
        font-family: inherit;
    }
    .search-input:focus {
        border-color: var(--primary-light);
        box-shadow: 0 0 0 4px rgba(37, 99, 235, 0.12);
    }
    .search-hint { font-size: 11.5px; color: var(--primary-light); font-weight: 600; margin: 5px 0 14px 4px; }

    /* Executive Scorecards */
    .premium-scorecard {
        position: relative;
        background: var(--surface);
        color: var(--text);
        padding: 14px 16px;
        border-radius: 14px;
        border: 1px solid var(--border);
        box-shadow: var(--shadow-sm);
        display: flex; flex-direction: column; justify-content: space-between;
        min-height: 104px;
        transition: transform 0.2s ease, box-shadow 0.2s ease;
        overflow: hidden;
    }
    .premium-scorecard:hover {
        transform: translateY(-2px);
        box-shadow: var(--shadow);
    }
    .premium-scorecard::before {
        content: ''; position: absolute; top: 0; left: 0; right: 0; height: 3px;
        background: #94a3b8; border-radius: 14px 14px 0 0;
    }
    .premium-scorecard.blue::before   { background: #2563eb; }
    .premium-scorecard.green::before  { background: #10b981; }
    .premium-scorecard.red::before    { background: #ef4444; }
    .premium-scorecard.orange::before { background: #f59e0b; }
    .premium-scorecard.purple::before { background: #8b5cf6; }
    .premium-scorecard.teal::before   { background: #14b8a6; }
    .premium-scorecard.pink::before   { background: #ec4899; }

    .scorecard-top { display: flex; align-items: center; gap: 8px; margin-bottom: 6px; }
    .scorecard-icon {
        width: 32px; height: 32px; border-radius: 8px;
        background: var(--surface-alt);
        display: flex; align-items: center; justify-content: center;
        font-size: 16px; flex-shrink: 0;
    }
    .scorecard-label {
        font-size: 11px; font-weight: 800; text-transform: uppercase;
        letter-spacing: 0.5px; color: var(--text-muted);
    }
    .scorecard-value {
        font-size: 21px; font-weight: 800; color: var(--text);
        margin: 2px 0 1px; font-variant-numeric: tabular-nums;
    }
    .scorecard-sub { font-size: 11px; color: var(--text-muted); font-weight: 600; }

    /* Branch Scoreboard Grid */
    .scorecard-section { margin-bottom: 24px; }
    .scorecard-title {
        font-size: 16px; font-weight: 800; color: var(--text);
        margin-bottom: 12px; display: flex; align-items: center; gap: 8px;
    }
    .scorecard-grid {
        display: grid;
        grid-template-columns: repeat(auto-fill, minmax(210px, 1fr));
        gap: 12px;
    }
    .branch-score-card {
        background: var(--surface); border: 1px solid var(--border);
        border-radius: 14px; padding: 14px;
        box-shadow: var(--shadow-sm); position: relative; overflow: hidden;
        transition: transform 0.2s, box-shadow 0.2s;
    }
    .branch-score-card:hover { transform: translateY(-2px); box-shadow: var(--shadow); }
    .branch-score-card::before {
        content: ''; position: absolute; top: 0; left: 0; right: 0; height: 3px;
        background: linear-gradient(90deg, var(--primary), var(--primary-light));
    }
    .branch-score-header { display: flex; align-items: center; justify-content: space-between; margin-bottom: 10px; }
    .branch-score-name { font-weight: 800; font-size: 13.5px; color: var(--text); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
    .branch-score-stats { display: grid; grid-template-columns: 1fr 1fr; gap: 6px; }
    .branch-stat {
        background: var(--surface-alt); border-radius: 8px; padding: 7px 8px; text-align: center;
        transition: background 0.15s;
    }
    .branch-stat:hover { background: #e2e8f0; }
    .branch-stat-label { font-size: 9px; font-weight: 800; text-transform: uppercase; color: var(--text-muted); }
    .branch-stat-value { font-size: 16px; font-weight: 800; color: var(--text); }
    .branch-stat-value.in-val { color: #10b981; }
    .branch-stat-value.out-val { color: #3b82f6; }
    .branch-stat-value.wk-val { color: #8b5cf6; }
    .branch-stat-sub { font-size: 9px; color: var(--text-muted); font-weight: 600; }

    /* Broadcast & Panels */
    .broadcast-panel {
        background: linear-gradient(135deg, #fdf4ff 0%, #f5f3ff 100%);
        border: 1px solid #ddd6fe; border-radius: 20px;
        padding: 22px 24px; margin-bottom: 24px;
    }
    .broadcast-row { display: flex; gap: 10px; flex-wrap: wrap; align-items: flex-end; }
    .broadcast-target {
        padding: 12px 14px; border: 1.5px solid #c4b5fd; border-radius: 12px;
        font-size: 13.5px; font-weight: 600; background: white; color: #5b21b6;
        min-width: 180px; font-family: inherit;
    }
    .broadcast-msg {
        flex: 1; min-width: 220px; padding: 12px 14px; border: 1.5px solid #c4b5fd;
        border-radius: 12px; font-size: 13.5px; font-weight: 600; background: white;
        resize: none; font-family: inherit; outline: none;
    }
    .broadcast-send-btn {
        padding: 12px 24px; border: none; border-radius: 12px;
        background: linear-gradient(135deg, var(--primary), var(--primary-light));
        color: white; font-weight: 800; font-size: 14px; cursor: pointer;
        box-shadow: 0 4px 14px rgba(16, 67, 159, 0.3); transition: all 0.2s;
    }

    /* Collapsible Attendance Log */
    .att-log-panel {
        margin-bottom: 24px;
        overflow: hidden;
        overflow-x: clip;
        width: 100%;
        max-width: 100%;
    }
    .att-log-toggle {
        width: 100%; background: none; border: none; padding: 18px 22px;
        display: flex; align-items: center; gap: 12px; cursor: pointer; text-align: left;
        transition: background 0.18s;
    }
    .att-log-toggle:hover { background: var(--surface-alt); }
    .att-log-toggle-icon {
        width: 40px; height: 40px; border-radius: 12px;
        background: linear-gradient(135deg, var(--primary), var(--primary-light));
        color: white; font-size: 20px; display: flex; align-items: center; justify-content: center;
    }
    .att-log-toggle-title { font-size: 15.5px; font-weight: 800; color: var(--text); }
    .att-log-toggle-sub { font-size: 12px; color: var(--text-muted); font-weight: 600; }
    .att-log-badge { padding: 3px 10px; border-radius: 99px; font-size: 11px; font-weight: 800; }
    .att-log-badge.green { background: #dcfce7; color: #166534; }
    .att-log-badge.blue  { background: #dbeafe; color: #1e40af; }
    .att-log-badge.red   { background: #fee2e2; color: #991b1b; }
    .att-log-chevron { font-size: 16px; color: var(--primary); transition: transform 0.3s ease; }
    .att-log-chevron.open { transform: rotate(180deg); }
    .att-log-body {
        max-height: 0;
        overflow-y: hidden;
        overflow-x: clip;
        width: 100%;
        max-width: 100%;
        box-sizing: border-box;
        transition: max-height 0.4s ease;
    }
    .att-log-body.open { max-height: 2400px; }
    .att-log-body-inner {
        padding: 0 20px 20px;
        width: 100%;
        max-width: 100%;
        min-width: 0;
        box-sizing: border-box;
        overflow-x: clip;
    }
    .att-log-body .search-section {
        width: 100% !important;
        max-width: 100% !important;
        box-sizing: border-box;
        position: relative;
    }
    .att-log-body .search-input {
        width: 100% !important;
        box-sizing: border-box !important;
    }

    /* Tables */
    .table-scroll { width: 100%; overflow-x: auto; -webkit-overflow-scrolling: touch; }
    .table-scroll table { width: 100%; min-width: 550px; border-collapse: collapse; }
    .table-scroll th {
        text-align: left; padding: 12px 16px; font-size: 12px; font-weight: 800;
        text-transform: uppercase; letter-spacing: 0.6px;
    }
    .table-scroll td { padding: 12px 16px; font-size: 13.5px; border-bottom: 1px solid var(--border); }
    .staff-thumb { width: 34px; height: 34px; border-radius: 50%; object-fit: cover; margin-right: 8px; vertical-align: middle; }

    /* Notification & Modals */
    .top-notification {
        position: fixed; top: -100px; left: 50%; transform: translateX(-50%);
        z-index: 99999; padding: 14px 22px; border-radius: 14px; font-weight: 700; font-size: 14px;
        box-shadow: 0 15px 30px rgba(0,0,0,0.18); transition: top 0.35s ease, opacity 0.3s;
        display: flex; align-items: center; gap: 10px; max-width: 90%; width: 440px; opacity: 0; pointer-events: none;
    }
    .top-notification.show { top: 20px; opacity: 1; pointer-events: auto; }
    .top-notification.success { background: #f0fdf4; color: #166534; border: 1.5px solid #22c55e; }
    .top-notification.error { background: #fef2f2; color: #991b1b; border: 1.5px solid #ef4444; }

    .admin-notif-toast {
        position: fixed; bottom: 24px; right: 24px; z-index: 99998;
        background: linear-gradient(135deg, #0f172a, #1e293b); color: white;
        border-radius: 16px; padding: 16px 20px; max-width: 360px;
        box-shadow: 0 16px 36px rgba(0,0,0,0.3); border: 1px solid rgba(255,255,255,0.1);
        transform: translateX(120%); opacity: 0; transition: all 0.35s ease;
    }
    .admin-notif-toast.show { transform: translateX(0); opacity: 1; }
    .admin-notif-close {
        position: absolute; top: 10px; right: 12px; background: rgba(255,255,255,0.15);
        border: none; color: white; border-radius: 50%; width: 22px; height: 22px; cursor: pointer;
    }

    .clickable-card { cursor: pointer; transition: transform 0.2s, box-shadow 0.2s; }
    .clickable-card:hover { transform: translateY(-3px); box-shadow: var(--shadow-lg) !important; }

    .dashboard-modal-overlay {
        position: fixed; inset: 0; background: rgba(15, 23, 42, 0.6);
        backdrop-filter: blur(4px); z-index: 100000; display: none;
        align-items: center; justify-content: center; opacity: 0; transition: opacity 0.25s ease;
    }
    .dashboard-modal-overlay.show { display: flex; opacity: 1; }
    .dashboard-modal {
        background: var(--surface); width: 90%; max-width: 560px; border-radius: 20px;
        box-shadow: 0 25px 60px rgba(0,0,0,0.3); overflow: hidden; display: flex; flex-direction: column; max-height: 85vh;
    }
    .dashboard-modal-header {
        padding: 18px 22px; border-bottom: 1px solid var(--border);
        display: flex; align-items: center; justify-content: space-between;
    }
    .dashboard-modal-title { font-size: 16px; font-weight: 800; color: var(--text); }
    .dashboard-modal-close {
        background: var(--surface-alt); border: 1px solid var(--border); width: 32px; height: 32px;
        border-radius: 50%; display: flex; align-items: center; justify-content: center; cursor: pointer;
    }
    .dashboard-modal-body { padding: 0; overflow-y: auto; }
    .dashboard-modal-list { list-style: none; margin: 0; padding: 0; }
    .dashboard-modal-list li {
        padding: 14px 20px; border-bottom: 1px solid var(--border);
        display: flex; align-items: center; justify-content: space-between;
    }

    .footer { margin-top: 32px; font-size: 12.5px; color: var(--text-muted); text-align: center; }

    /* Accordion buttons */
    .accordion-btn {
        width: 100%; padding: 11px 16px; border: 1px solid var(--border);
        background: var(--surface-alt); border-radius: 12px; font-weight: 700;
        font-size: 13.5px; cursor: pointer; display: flex; justify-content: space-between; align-items: center;
        color: var(--text); font-family: inherit; margin-top: 12px;
    }
    .accordion-content { max-height: 0; overflow: hidden; transition: max-height 0.3s ease; }

    /* Dashboard Links & Action Buttons */
    .dashboard-links-container {
        display: flex; gap: 8px; flex-wrap: wrap; align-items: center;
    }
    .dash-quick-link {
        padding: 8px 16px; border-radius: 10px; background: var(--surface-alt);
        border: 1px solid var(--border); color: var(--text); font-weight: 700;
        font-size: 13px; text-decoration: none; text-align: center;
        transition: all 0.2s ease; display: inline-flex; align-items: center; justify-content: center;
    }
    .dash-quick-link:hover { background: #e2e8f0; color: var(--primary); }
    .dash-quick-link.primary {
        background: linear-gradient(135deg, var(--primary), var(--primary-light));
        border-color: transparent; color: #fff;
    }
    .dash-quick-link.primary:hover { opacity: 0.95; color: #fff; }

    .field-work-submit-btn {
        padding: 10px 22px; background: linear-gradient(135deg, #f59e0b, #d97706);
        color: white; border: none; border-radius: 11px; font-weight: 700;
        font-size: 13px; cursor: pointer; box-shadow: 0 4px 12px rgba(245,158,11,0.3);
        transition: all 0.2s; display: inline-flex; align-items: center; gap: 6px;
    }
    .field-work-submit-btn:hover {
        transform: translateY(-1px);
        box-shadow: 0 6px 16px rgba(245,158,11,0.4);
    }

    @media (max-width: 768px) {
        .dashboard-page .content {
            margin-left: 0 !important;
            padding: calc(var(--mobile-header-h) + var(--safe-top) + 14px) 14px calc(var(--bottom-nav-h) + var(--safe-bottom) + 28px) 14px !important;
            width: 100% !important;
            max-width: 100% !important;
            overflow-x: hidden !important;
        }
        .scorecard-grid { grid-template-columns: 1fr; }
        .broadcast-row { flex-direction: column; }
        .broadcast-target, .broadcast-msg, .broadcast-send-btn { width: 100%; }
        .dashboard-links-container { width: 100% !important; margin-top: 8px; }
        .dash-quick-link { flex: 1 1 calc(33.333% - 6px); min-width: 85px; padding: 8px 8px; font-size: 12px; }
        .field-work-submit-btn { width: 100% !important; justify-content: center !important; }
    }

    @media (max-width: 540px) {
        .today-record-row { justify-content: center !important; text-align: center; }
        .record-divider { display: none !important; }
        .dash-quick-link { flex: 1 1 100%; }
    }

    /* Attendance Reminder Modal */
    .att-reminder-modal-overlay {
        position: fixed; inset: 0; background: rgba(15, 23, 42, 0.78);
        backdrop-filter: blur(8px); -webkit-backdrop-filter: blur(8px);
        z-index: 99999; display: flex; align-items: center; justify-content: center;
        padding: 16px; animation: fadeInOverlay 0.25s ease;
    }
    .att-reminder-card {
        background: white; border-radius: 24px; padding: 28px 24px; width: 100%; max-width: 420px;
        text-align: center; box-shadow: 0 25px 50px -12px rgba(220, 38, 38, 0.35), 0 0 0 1px rgba(220, 38, 38, 0.15);
        position: relative; animation: popReminder 0.35s cubic-bezier(0.34, 1.56, 0.64, 1);
    }
    @keyframes popReminder {
        0% { transform: scale(0.85); opacity: 0; }
        100% { transform: scale(1); opacity: 1; }
    }
    .att-reminder-pulse-icon {
        font-size: 52px; width: 88px; height: 88px; margin: 0 auto 16px;
        border-radius: 50%; display: flex; align-items: center; justify-content: center;
        background: #fee2e2; border: 3px solid #ef4444;
        animation: reminderAlarmPulse 1.2s infinite;
    }
    .att-reminder-pulse-icon.blue {
        background: #dbeafe; border-color: #2563eb;
        animation: reminderAlarmPulseBlue 1.2s infinite;
    }
    @keyframes reminderAlarmPulse {
        0% { transform: scale(1); box-shadow: 0 0 0 0 rgba(239, 68, 68, 0.6); }
        70% { transform: scale(1.08); box-shadow: 0 0 0 18px rgba(239, 68, 68, 0); }
        100% { transform: scale(1); box-shadow: 0 0 0 0 rgba(239, 68, 68, 0); }
    }
    @keyframes reminderAlarmPulseBlue {
        0% { transform: scale(1); box-shadow: 0 0 0 0 rgba(37, 99, 235, 0.6); }
        70% { transform: scale(1.08); box-shadow: 0 0 0 18px rgba(37, 99, 235, 0); }
        100% { transform: scale(1); box-shadow: 0 0 0 0 rgba(37, 99, 235, 0); }
    }
    .att-reminder-badge {
        display: inline-block; padding: 4px 12px; border-radius: 99px;
        background: #fef2f2; color: #dc2626; font-size: 11px; font-weight: 800;
        letter-spacing: 0.8px; margin-bottom: 10px; border: 1px solid #fecaca;
    }
    .att-reminder-badge.blue {
        background: #eff6ff; color: #2563eb; border-color: #bfdbfe;
    }
    .att-reminder-title {
        font-size: 1.25rem; font-weight: 800; color: #0f172a; margin: 0 0 8px; line-height: 1.3;
    }
    .att-reminder-msg {
        font-size: 0.9rem; color: #64748b; line-height: 1.5; margin: 0 0 20px;
    }
    .att-reminder-actions { display: flex; flex-direction: column; gap: 10px; }
    .att-reminder-btn-primary {
        background: linear-gradient(135deg, #dc2626 0%, #ef4444 100%);
        color: white; border: none; padding: 14px 20px; border-radius: 14px;
        font-weight: 800; font-size: 15px; cursor: pointer; transition: all 0.2s;
        box-shadow: 0 8px 20px -4px rgba(239, 68, 68, 0.5);
    }
    .att-reminder-btn-primary.blue {
        background: linear-gradient(135deg, #1d4ed8 0%, #2563eb 100%);
        box-shadow: 0 8px 20px -4px rgba(37, 99, 235, 0.5);
    }
    .att-reminder-btn-primary:hover { transform: translateY(-2px); }
    .att-reminder-btn-secondary {
        background: #f1f5f9; color: #475569; border: 1px solid #cbd5e1;
        padding: 11px 18px; border-radius: 12px; font-weight: 700; font-size: 13.5px;
        cursor: pointer; transition: background 0.2s;
    }
    .att-reminder-btn-secondary:hover { background: #e2e8f0; color: #1e293b; }

    /* Web Push Banner */
    .web-push-prompt-banner {
        background: linear-gradient(135deg, #1e3a8a 0%, #2563eb 100%);
        color: white; border-radius: 16px; padding: 12px 18px; margin-bottom: 18px;
        display: flex; align-items: center; justify-content: space-between; gap: 14px;
        box-shadow: 0 8px 20px -4px rgba(37, 99, 235, 0.35); flex-wrap: wrap;
    }
    .web-push-prompt-content { display: flex; align-items: center; gap: 12px; min-width: 260px; flex: 1; }
    .web-push-prompt-icon { font-size: 24px; }
    .web-push-prompt-text { font-size: 13px; line-height: 1.4; color: #eff6ff; }
    .web-push-prompt-text strong { color: #ffffff; }
    .web-push-prompt-btns { display: flex; align-items: center; gap: 8px; }
    .btn-enable-push {
        background: #ffffff; color: #1d4ed8; border: none; padding: 8px 16px;
        border-radius: 10px; font-weight: 800; font-size: 12.5px; cursor: pointer;
        box-shadow: 0 4px 10px rgba(0,0,0,0.12); transition: transform 0.15s;
    }
    .btn-enable-push:hover { transform: translateY(-1px); }
    .btn-dismiss-push {
        background: rgba(255,255,255,0.2); color: white; border: none;
        width: 32px; height: 32px; border-radius: 50%; font-size: 13px; cursor: pointer;
        display: flex; align-items: center; justify-content: center;
    }
    .btn-dismiss-push:hover { background: rgba(255,255,255,0.3); }
  </style>
</head>
<body class="app-page dashboard-page">
  <div id="topNotification" class="top-notification"></div>

  <?php include(__DIR__ . "/includes/sidebar.php"); ?>

  <div class="content">
    <?php if (!empty($_SESSION['require_password_change'])): ?>
    <?php $change_pass_url = $staff_id ? 'change_staff_password.php?first_login=1' : 'change_password.php?first_login=1'; ?>
    <!-- First login password prompt modal -->
    <div class="dashboard-modal-overlay show" id="firstLoginModal" style="display:flex; opacity:1; z-index:999999;">
        <div class="dashboard-modal" style="text-align:center; padding:24px 20px; max-width:400px; border-radius:20px;">
            <div style="width:56px; height:56px; border-radius:50%; background:#fef3c7; color:#d97706; display:flex; align-items:center; justify-content:center; font-size:26px; margin:0 auto 12px;">
                🔐
            </div>
            <h3 style="margin:0 0 6px; font-size:18px; color:var(--text); font-weight:800;">Welcome, <?php echo htmlspecialchars($display_name); ?>! 👋</h3>
            <div style="font-size:12px; font-weight:600; color:#d97706; margin-bottom:12px; background:#fffbeb; padding:4px 10px; border-radius:99px; display:inline-block;">
                📅 <?php echo date('l, d F Y'); ?>
            </div>
            <p style="color:var(--text-muted); font-size:13px; line-height:1.45; margin:0 0 18px;">
                You are currently using your default password. For your account security, please create your personalized password.
            </p>
            <div style="display:flex; flex-direction:column; gap:8px;">
                <a href="<?php echo $change_pass_url; ?>" style="background:var(--primary); color:white; padding:11px; border-radius:12px; font-weight:700; font-size:14px; text-decoration:none; display:block; box-shadow:0 4px 12px rgba(16,67,159,0.25);">
                    Change Password Now
                </a>
                <button type="button" class="password-modal-dismiss-btn" onclick="document.getElementById('firstLoginModal').style.display='none'" style="background:transparent; border:none; color:var(--text-muted); padding:6px; font-weight:600; font-size:12.5px; cursor:pointer;">
                    Dismiss &bull; Remind Me Later
                </button>
            </div>
        </div>
    </div>

    <!-- Top alert banner -->
    <div style="background: linear-gradient(135deg, #fffbeb, #fef3c7); border: 1.5px solid #f59e0b; border-radius: 14px; padding: 12px 18px; margin-bottom: 20px; box-shadow: 0 2px 8px rgba(245, 158, 11, 0.12); display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 10px;">
        <div style="display: flex; align-items: center; gap: 10px;">
            <div style="width: 36px; height: 36px; border-radius: 10px; background: #f59e0b; color: white; display: flex; align-items: center; justify-content: center; font-size: 18px; flex-shrink: 0;">🔒</div>
            <div>
                <strong style="color: #92400e; font-size: 13.5px; display: block;">Default Password Active — Action Required</strong>
                <span style="color: #b45309; font-size: 12px;">Welcome! Please set a personalized password to secure your account.</span>
            </div>
        </div>
        <a href="<?php echo $change_pass_url; ?>" style="background: linear-gradient(135deg, #d97706, #b45309); color: white; padding: 8px 16px; border-radius: 8px; font-weight: 700; font-size: 12.5px; text-decoration: none; display: inline-flex; align-items: center; gap: 6px; box-shadow: 0 2px 6px rgba(180, 83, 9, 0.2);">
            Change Password →
        </a>
    </div>
    <?php endif; ?>

    <div class="dashboard-header">
        <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:18px; position:relative; z-index:2;">
            <div>
                <div style="display:inline-flex; align-items:center; gap:8px; background:rgba(255,255,255,0.12); padding:5px 14px; border-radius:99px; font-size:12px; font-weight:700; margin-bottom:8px; border:1px solid rgba(255,255,255,0.18);">
                    <span><?php echo $is_admin ? '🛡️ Administrator' : '👤 Staff Member'; ?></span>
                    <?php if($staff_branch_name): ?>
                        <span>·</span><span>📍 <?php echo htmlspecialchars($staff_branch_name); ?></span>
                    <?php endif; ?>
                </div>
                <h2><?php echo $greeting; ?>, <?php echo htmlspecialchars($display_name); ?> 👋</h2>
                <p>Enterprise Attendance &amp; Workforce Portal · Real-Time GPS &amp; Face Verification</p>
            </div>
            <div style="display:flex; align-items:center; gap:12px; flex-wrap:wrap;">
                <!-- Live Digital Time Chip -->
                <div style="background:rgba(255,255,255,0.12); border:1px solid rgba(255,255,255,0.2); padding:10px 18px; border-radius:16px; backdrop-filter:blur(10px); text-align:right;">
                    <div style="font-size:11px; font-weight:700; text-transform:uppercase; letter-spacing:1px; opacity:0.85;" id="liveDayName">Loading...</div>
                    <div style="font-size:18px; font-weight:800; font-variant-numeric:tabular-nums; display:flex; align-items:baseline; gap:4px;">
                        <span id="liveTime">00:00:00</span>
                        <span id="liveAmPm" style="font-size:11px; font-weight:700; opacity:0.9;"></span>
                    </div>
                </div>

                <!-- Theme Mood Quick Button -->
                <button type="button" onclick="openThemeMoodModal(event)" style="background:rgba(255,255,255,0.15); border:1px solid rgba(255,255,255,0.25); border-radius:16px; padding:0 16px; height:48px; display:inline-flex; align-items:center; gap:8px; cursor:pointer; color:white; font-size:13px; font-weight:700; box-shadow:0 4px 12px rgba(0,0,0,0.15); transition:all 0.2s;" title="Change Dashboard Background Color Mood">
                    <span style="font-size:18px;">🎨</span>
                    <span id="dashMoodLabel">Theme Mood</span>
                </button>

                <!-- Notifications Bell -->
                <button onclick="toggleInboxModal()" style="background:rgba(255,255,255,0.15); border:1px solid rgba(255,255,255,0.25); border-radius:16px; width:48px; height:48px; display:flex; align-items:center; justify-content:center; cursor:pointer; position:relative; box-shadow:0 4px 12px rgba(0,0,0,0.15); transition:all 0.2s;" aria-label="Notifications">
                    <span style="font-size:20px;">🔔</span>
                    <span id="inboxBadge" style="position:absolute; top:-4px; right:-4px; background:#ef4444; color:white; font-size:10.5px; font-weight:800; padding:2px 6px; border-radius:99px; display:none; border:2px solid #0f172a;">0</span>
                </button>
            </div>
        </div>
    </div>

    <!-- Hidden date string element for JS clock updater -->
    <span id="liveDateStr" style="display:none;"></span>

    <!-- Android Upgrade Banner (Shown ONLY to Android users still on old PWA or old APK v1) -->
    <div id="androidApkUpgradeBanner" style="display:none; background:linear-gradient(135deg, rgba(220,38,38,0.09), rgba(234,88,12,0.09)); border:1.5px solid rgba(220,38,38,0.35); border-radius:14px; padding:12px 16px; margin-bottom:14px; align-items:center; justify-content:space-between; flex-wrap:wrap; gap:10px; font-size:13px; color:#7f1d1d;">
        <div style="display:flex; align-items:center; gap:10px; flex:1; min-width:220px;">
            <span style="font-size:22px;">🔊</span>
            <div>
                <strong>New Android App v2.1 Available!</strong> Install to get automatic talking lock-screen alarms &amp; pop-ups (<em>&ldquo;Attention please, you have not clocked in/out today&rdquo;</em>).
            </div>
        </div>
        <div style="display:flex; gap:8px; align-items:center;">
            <a href="/api/download_app.php" download="TDS_Attendance.apk" style="background:linear-gradient(135deg,#dc2626,#b91c1c); color:#fff; text-decoration:none; border-radius:9px; padding:8px 14px; font-size:12.5px; font-weight:800; box-shadow:0 4px 12px rgba(220,38,38,0.28); white-space:nowrap;">⬇️ Download &amp; Upgrade</a>
            <button type="button" onclick="dismissAndroidUpgradeBanner()" aria-label="Dismiss" style="background:transparent; border:none; color:#991b1b; font-size:16px; font-weight:800; cursor:pointer; padding:4px 6px;">✕</button>
        </div>
    </div>

    <!-- Blocked Notifications Recovery Strip (so staff who previously tapped Block always have a way to re-enable) -->
    <div id="webPushBlockedBar" style="display:none; background:rgba(245,158,11,0.12); border:1.5px solid rgba(245,158,11,0.45); border-radius:12px; padding:10px 16px; margin-bottom:14px; align-items:center; justify-content:space-between; flex-wrap:wrap; gap:10px; font-size:13px; color:#92400e;">
        <div style="display:flex; align-items:center; gap:8px;">
            <span>🔕</span>
            <span><strong>Attendance Alerts Are Blocked</strong> on this browser — tap to see how to turn them back on.</span>
        </div>
        <button type="button" onclick="openLoudAlarmSetupModal()" style="background:#d97706; color:#fff; border:none; border-radius:8px; padding:6px 12px; font-size:12px; font-weight:800; cursor:pointer;">🔓 How to Enable Alerts</button>
    </div>

    <!-- Native Android APK Loud Alarm Engine Bar (Shown ONLY inside TDS_Attendance.apk v2+) -->
    <div id="nativeApkAlarmBar" style="display:none; background:linear-gradient(135deg, rgba(16,67,159,0.10), rgba(16,185,129,0.10)); border:1.5px solid rgba(16,67,159,0.35); border-radius:14px; padding:12px 16px; margin-bottom:16px; align-items:center; justify-content:space-between; flex-wrap:wrap; gap:10px; font-size:13px; color:#0f172a;">
        <div style="display:flex; align-items:center; gap:10px;">
            <span id="nativeApkAlarmIcon" style="font-size:20px;">🚨</span>
            <div id="nativeApkAlarmText">
                <strong>Built-In Loud Android Alarm Ready</strong> — tap once to enable exact lock-screen pop-up alarms with loud siren.
            </div>
        </div>
        <div style="display:flex; gap:8px; align-items:center; flex-wrap:wrap;">
            <button type="button" id="btnPairNativeAlarm" onclick="pairNativeAndroidAlarm()" style="background:#dc2626; color:#fff; border:none; border-radius:9px; padding:8px 14px; font-size:12.5px; font-weight:800; cursor:pointer; box-shadow:0 4px 12px rgba(220,38,38,0.28);">🔔 Activate Loud Native Alarm</button>
            <button type="button" id="btnTestNativeAlarm" onclick="triggerNativeAndroidAlarmTest()" style="display:none; background:#059669; color:#fff; border:none; border-radius:9px; padding:8px 14px; font-size:12.5px; font-weight:800; cursor:pointer;">🔊 Test Loud Native Alarm (6s)</button>
        </div>
    </div>

    <!-- Web Push Attendance Alarm Banner -->
    <div id="webPushPromptBanner" class="web-push-prompt-banner" style="display:none;">
        <div class="web-push-prompt-content">
            <span class="web-push-prompt-icon">🚨</span>
            <div class="web-push-prompt-text">
                <strong>Background Alarm Alerts:</strong> Turn on push alarms so your phone alerts you at scheduled clock-in &amp; clock-out times <strong>even when the app is closed</strong>.
            </div>
        </div>
        <div class="web-push-prompt-btns">
            <button type="button" class="btn-enable-push" id="btnEnablePushAlerts" onclick="enablePushNotifications()">🔔 Turn On Alarm Alerts</button>
            <button type="button" class="btn-dismiss-push" onclick="dismissPushPrompt()" aria-label="Dismiss">✕</button>
        </div>
    </div>

    <!-- Active Background Push Status Strip (shown once push alerts are enabled) -->
    <div id="webPushActiveBar" style="display:none; background:rgba(16,185,129,0.09); border:1px solid rgba(16,185,129,0.35); border-radius:12px; padding:10px 16px; margin-bottom:16px; align-items:center; justify-content:space-between; flex-wrap:wrap; gap:10px; font-size:13px; color:#065f46;">
        <div style="display:flex; align-items:center; gap:8px;">
            <span>🔔</span>
            <span id="webPushActiveText"><strong>Background Attendance Alarms Active</strong> — alerts will pop up even when the app is closed.</span>
        </div>
        <div style="display:flex; gap:8px; align-items:center; flex-wrap:wrap;">
            <button type="button" onclick="openLoudAlarmSetupModal()" style="background:#10439f; color:#fff; border:none; border-radius:8px; padding:6px 12px; font-size:12px; font-weight:700; cursor:pointer;">🔊 Loud Pop-Up Setup</button>
            <button type="button" id="btnBgAlarmTest" onclick="sendBackgroundDelayedAlarmTest()" style="background:#059669; color:#fff; border:none; border-radius:8px; padding:6px 12px; font-size:12px; font-weight:700; cursor:pointer;">📲 Test in Background (6s)</button>
        </div>
    </div>

    <?php if ($is_admin && !$staff_id): ?>
    <div style="background:#fff7ed;border:1px solid #fdba74;color:#9a3412;padding:16px 20px;border-radius:16px;margin-bottom:24px;font-size:14.5px;line-height:1.5;display:flex;align-items:center;gap:12px;">
        <span style="font-size:24px;">ℹ️</span>
        <div>
            <strong>Administrator Terminal Notice:</strong> Biometric facial clocking is assigned to <strong>Staff accounts</strong>. To test facial or GPS punch clocking, please sign in with your <strong>Staff ID</strong>.
        </div>
    </div>
    <?php endif; ?>

    <?php if ($staff_id): ?>
    <!-- Display photo error if any -->
    <?php if ($staff_photo_error): ?>
    <div class="error-message">
        <strong>⚠️ Face Verification Issue:</strong> <?php echo htmlspecialchars($staff_photo_error); ?>
    </div>
    <?php endif; ?>
    
    <div class="clocking-card">
        <!-- Interactive Work Mode Switcher (Office Branch vs Work From Home) -->
        <div class="work-mode-switcher-wrap">
            <div class="work-mode-switcher" id="workModeSwitcher">
                <button type="button" class="work-mode-tab <?php echo $is_wfh_day_today ? 'mode-office-inactive' : 'active-office'; ?>" id="modeOfficeTab" onclick="selectWorkLocationMode('office', true)">
                    <div class="mode-tab-top">
                        <span class="mode-tab-icon">🏢</span>
                        <span class="mode-tab-badge" id="modeOfficeBadge"><?php echo $is_wfh_day_today ? 'ON-SITE' : 'ACTIVE'; ?></span>
                    </div>
                    <div class="mode-tab-title">Office Branch</div>
                    <div class="mode-tab-sub">Geofence Active</div>
                </button>

                <button type="button" class="work-mode-tab <?php echo $is_wfh_day_today ? 'active-wfh' : 'mode-locked'; ?>" id="modeWfhTab" onclick="selectWorkLocationMode('wfh', true)">
                    <div class="mode-tab-top">
                        <span class="mode-tab-icon"><?php echo $is_wfh_day_today ? '🏠' : '🔒'; ?></span>
                        <span class="mode-tab-badge" id="modeWfhBadge"><?php echo $is_wfh_day_today ? 'ACTIVE' : 'OFFICE DAY'; ?></span>
                    </div>
                    <div class="mode-tab-title">Work From Home</div>
                    <div class="mode-tab-sub"><?php echo $is_wfh_day_today ? 'Remote GPS Active' : 'Report to branch'; ?></div>
                </button>
            </div>
        </div>

        <!-- Non-WFH Day Friendly Notice (Inline alert if WFH tapped on non-WFH day or excluded branch) -->
        <div id="wfhLockedNotice" style="display:none; background:#fef2f2; border:1.5px solid #f87171; border-radius:14px; padding:12px 16px; margin-bottom:16px; color:#991b1b; font-size:13px; line-height:1.4;">
            <div style="display:flex; align-items:center; justify-content:space-between; gap:10px;">
                <div style="display:flex; align-items:center; gap:8px;">
                    <span style="font-size:22px; flex-shrink:0;">🔒</span>
                    <div id="wfhLockedNoticeText">
                        <?php if ($is_general_wfh_today && !$branch_wfh_eligible): ?>
                            <strong>Remote Clocking Not Active For Your Branch:</strong><br>
                            <span>Work From Home is active for select branches today, but your branch (<strong><?php echo htmlspecialchars($staff_branch_name); ?></strong>) is scheduled for on-site attendance. Please clock in at your branch location.</span>
                        <?php else: ?>
                            <strong>Work From Home is Not Active Today:</strong><br>
                            <span>Today is an on-site office day. WFH is scheduled for: <strong><?php echo !empty($active_wfh_days) ? htmlspecialchars(implode(', ', array_map('ucfirst', $active_wfh_days))) : 'Tuesday & Thursday'; ?></strong>. Please report to your branch to clock in.</span>
                        <?php endif; ?>
                    </div>
                </div>
                <button type="button" onclick="document.getElementById('wfhLockedNotice').style.display='none'" style="background:none; border:none; font-size:18px; cursor:pointer; color:#991b1b; padding:0 4px;">✕</button>
            </div>
        </div>

        <!-- Educational Low-Literacy Reassurance Banner (Visible when WFH active) -->
        <div id="wfhReassuranceCard" class="wfh-reassurance-card" style="display: <?php echo $is_wfh_day_today ? 'flex' : 'none'; ?>;">
            <div class="reassurance-icon">🛡️</div>
            <div class="reassurance-body">
                <strong>Authorized Remote Clock-in (Geofencing is Safe)</strong>
                <p>Your company authorizes Work From Home today. Geofencing is <u>not breached or broken</u> — your remote GPS coordinates are securely captured and approved by management.</p>
            </div>
        </div>

        <!-- Intelligent Traffic-Light Work Mode Banner (Ultra-Visual for all staff) -->
        <div id="wfhIndicatorBanner" class="wfh-status-banner <?php echo $is_wfh_day_today ? 'ready-wfh' : 'ready-office'; ?>">
            <span class="wfh-banner-icon" id="wfhBannerIcon"><?php echo $is_wfh_day_today ? '🏠' : '🏢'; ?></span>
            <div class="wfh-banner-body">
                <div class="wfh-banner-title" id="wfhBannerTitle">
                    <?php echo $is_wfh_day_today ? '🏠 Work From Home Day Active' : '🏢 On-Site Office Attendance'; ?>
                </div>
                <div class="wfh-banner-sub" id="wfhBannerSub">
                    <?php 
                        $wfh_sched_txt = !empty($active_wfh_days) ? htmlspecialchars(implode(' & ', array_map('ucfirst', $active_wfh_days))) : 'Remote';
                        echo $is_wfh_day_today ? "{$wfh_sched_txt} remote schedule &bull; Verifying GPS location…" : 'Detecting your branch location…'; 
                    ?>
                </div>
            </div>
            <span class="wfh-pulse-dot <?php echo $is_wfh_day_today ? 'blue' : 'green'; ?>" id="wfhBannerDot"></span>
        </div>

        <!-- Multi-Modal Biometric Verification Tabs -->
        <div class="verification-tabs">
            <button type="button" class="ver-tab-btn active" id="tabFaceBtn" onclick="switchClockMode('face')">
                <span>📸</span> Face Scan
            </button>
            <button type="button" class="ver-tab-btn" id="tabBioBtn" onclick="switchClockMode('thumbprint')">
                <span>👆</span> Thumbprint
            </button>
            <button type="button" class="ver-tab-btn" id="tabCardBtn" onclick="switchClockMode('card')">
                <span>💳</span> E-Card / Badge
            </button>
        </div>

        <!-- 1. FACE VERIFICATION SECTION -->
        <div id="faceSection">
            <h3 style="text-align:center;">📸 Face Verification &amp; Clock In/Out</h3>
            <p style="text-align:center;color:var(--text-muted);margin-bottom:20px;">Look at the camera and click the button below</p>
            <div id="camera-container">
                <video id="video" autoplay playsinline></video>
                <div id="scanningOverlay" class="scanning-overlay"></div>
                <canvas id="canvas" width="640" height="480"></canvas>
            </div>
        </div>

        <!-- 2. THUMBPRINT / BIOMETRIC SECTION -->
        <div id="thumbprintSection" style="display:none;">
            <h3 style="text-align:center;">👆 Biometric Thumbprint Clocking</h3>
            <p style="text-align:center;color:var(--text-muted);margin-bottom:12px;">Touch your Android fingerprint sensor or Windows Hello scanner</p>
            
            <div id="thumbprint-portal">
                <div class="fingerprint-touch-card" id="bioTouchCard" onclick="handleBioTouch()" title="Click or touch sensor">
                    <svg class="bio-fingerprint-svg" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M12 2a9 9 0 0 0-9 9c0 3.2 1.7 6.1 4.3 7.7M12 2a9 9 0 0 1 9 9c0 3.2-1.7 6.1-4.3 7.7M12 6a5 5 0 0 0-5 5c0 1.8 1 3.4 2.5 4.3M12 6a5 5 0 0 1 5 5c0 1.8-1 3.4-2.5 4.3M12 10a1 1 0 0 0-1 1c0 .4.2.7.5.9M12 10a1 1 0 0 1 1 1c0 .4-.2.7-.5.9M12 14v4M9 21h6" />
                    </svg>
                </div>
                <div id="bioDeviceStatus" style="font-size:13px;font-weight:700;color:var(--primary);margin-bottom:12px;text-align:center;">Checking fingerprint sensor…</div>
            </div>
        </div>

        <!-- 3. E-CARD / RFID BADGE SECTION -->
        <div id="cardSection" style="display:none;">
            <h3 style="text-align:center;">💳 E-Card &amp; RFID Badge Clocking</h3>
            <p style="text-align:center;color:var(--text-muted);margin-bottom:14px;">Tap your RFID smart card on the USB reader or phone NFC sensor</p>
            
            <div id="card-portal" style="display:flex; flex-direction:column; align-items:center; justify-content:center; padding:6px 0 16px;">
                <div class="card-tap-pad" id="cardTapPad" onclick="focusCardInput()" title="Tap Card on Reader" style="width:140px; height:140px; border-radius:28px; background:linear-gradient(135deg, #4f46e5, #7c3aed); display:flex; flex-direction:column; align-items:center; justify-content:center; color:white; cursor:pointer; box-shadow:0 12px 28px rgba(79,70,229,0.35); transition:all 0.25s ease; position:relative; overflow:hidden;">
                    <span style="font-size:46px; filter:drop-shadow(0 4px 6px rgba(0,0,0,0.2));">💳</span>
                    <span style="font-size:12px; font-weight:800; margin-top:4px; letter-spacing:0.5px; text-transform:uppercase;">TAP CARD</span>
                    <div class="card-pulse-ring" style="position:absolute; inset:0; border-radius:28px; border:2px solid rgba(255,255,255,0.4); animation:cardPulse 2s infinite;"></div>
                </div>
                <div id="cardReaderStatus" style="font-size:13px; font-weight:700; color:#4f46e5; margin:14px 0 10px; text-align:center;">
                    Ready! Tap card on reader or enter badge ID below
                </div>

                <div style="width:100%; max-width:320px; display:flex; gap:8px; margin-top:4px;">
                    <input type="text" id="cardUidInput" placeholder="Card UID or Staff ID..." autocomplete="off" style="flex:1; padding:12px 14px; border:2px solid #cbd5e1; border-radius:12px; font-size:14px; font-weight:600; text-align:center; outline:none; transition:border-color 0.2s;" onkeydown="handleCardInputKey(event)">
                    <button type="button" id="cardClockSubmitBtn" onclick="submitCardClock()" style="padding:0 18px; background:#4f46e5; color:white; border:none; border-radius:12px; font-weight:700; font-size:14px; cursor:pointer; box-shadow:0 4px 12px rgba(79,70,229,0.3);">
                        Clock
                    </button>
                </div>
            </div>
        </div>

        <div id="apiResult" style="text-align:center;"></div>

        <?php
            // Auto-close missed clock-out from previous day(s)
            $missed_stmt = $conn->prepare("SELECT id, clock_in FROM `attendance` WHERE staff_id = ? AND clock_out IS NULL ORDER BY id DESC LIMIT 1");
            if ($missed_stmt) {
                $missed_stmt->bind_param("s", $staff_id);
                $missed_stmt->execute();
                $missed_res = $missed_stmt->get_result();
                if ($missed_res && $missed_res->num_rows > 0) {
                    $m = $missed_res->fetch_assoc();
                    $clock_in_date = date("Y-m-d", strtotime($m['clock_in']));
                    $today_date    = date("Y-m-d");
                    if ($clock_in_date < $today_date) {
                        $midnight   = date("Y-m-d 00:00:00", strtotime($clock_in_date . " +1 day"));
                        $upd_missed = $conn->prepare("UPDATE `attendance` SET clock_out = ?, status = 'missed_out', total_hours = 0 WHERE id = ? AND clock_out IS NULL");
                        if ($upd_missed) { $upd_missed->bind_param("si", $midnight, $m['id']); $upd_missed->execute(); $upd_missed->close(); }
                    }
                }
                $missed_stmt->close();
            }

            // ── One attendance session per day ──────────────────────────
            $sessions_today = [];
            $stmt_sessions  = $conn->prepare("SELECT id, clock_in, clock_out FROM `attendance` WHERE staff_id = ? AND DATE(clock_in) = CURDATE() ORDER BY id ASC");
            if ($stmt_sessions) {
                $stmt_sessions->bind_param("s", $staff_id);
                $stmt_sessions->execute();
                $res_sessions = $stmt_sessions->get_result();
                while ($sr = $res_sessions->fetch_assoc()) {
                    $sessions_today[] = $sr;
                }
                $stmt_sessions->close();
            }

            $total_sessions    = count($sessions_today);
            $last_session      = $total_sessions > 0 ? $sessions_today[$total_sessions - 1] : null;
            $currently_in      = $last_session && $last_session['clock_out'] === null;
            $attendance_done   = $total_sessions >= 1 && !$currently_in;
            $can_clock_in      = !$currently_in && $total_sessions === 0;
            $can_clock_out     = $currently_in;

            // 7PM cutoff
            $past_7pm = (int)date('G') >= 19;
        ?>

        <!-- High-Visibility 1-Line Comment / Work Summary Box (Shown on BOTH Office & WFH Days) -->
        <div id="wfhTaskWrap" class="wfh-task-box" style="display: <?php echo (!$clocking_paused && !$attendance_done && !$past_7pm) ? 'block' : 'none'; ?>;">
            <div style="display:flex; align-items:center; justify-content:space-between; margin-bottom:6px; gap:8px;">
                <label id="wfhTaskLabel" for="wfhTaskInput" style="font-size:12.5px; font-weight:700; color:#0369a1; display:flex; align-items:center; gap:6px;">
                    <span>📝</span>
                    <?php if ($is_wfh_day_today): ?>
                        Today's Work Summary <?php if($wfh_task_required): ?><span style="color:#ef4444; font-size:11px;">(Required)</span><?php else: ?><span style="color:#64748b; font-weight:500; font-size:11px;">(Optional)</span><?php endif; ?>:
                    <?php else: ?>
                        Short Comment / Early Out Reason <span style="color:#64748b; font-weight:500; font-size:11px;">(Optional)</span>:
                    <?php endif; ?>
                </label>
                <span id="wfhTaskCharCount" style="font-size:11.5px; font-weight:700; color:#0284c7; background:#e0f2fe; padding:2px 8px; border-radius:10px; white-space:nowrap;">0 / <?php echo $is_wfh_day_today ? '40' : '20'; ?></span>
            </div>
            <input type="text" id="wfhTaskInput" maxlength="<?php echo $is_wfh_day_today ? '40' : '20'; ?>" placeholder="<?php echo $is_wfh_day_today ? 'e.g. Sales calls, client support, audit...' : 'e.g. Hospital, Field work (max 20)'; ?>" autocomplete="off" oninput="updateTaskCharCount(this)">
        </div>

        <?php if ($is_holiday_mode): ?>
        <div style="background:linear-gradient(135deg,#fffbeb,#fef3c7); border:2px solid #f59e0b; color:#92400e; padding:14px 16px; border-radius:14px; margin-bottom:14px; text-align:center; font-size:13.5px; font-weight:700; line-height:1.5;">
            🎄 <strong>Company Holiday Active: <?php echo htmlspecialchars($holiday_mode_name); ?></strong><br>
            <span style="font-weight:600; font-size:12.5px;">Clock-in, clock-out &amp; all alarm reminders are paused. Enjoy your holiday!</span>
        </div>
        <?php elseif ($is_staff_on_leave): ?>
        <div style="background:linear-gradient(135deg,#fef3c7,#ffedd5); border:2px solid #ea580c; color:#9a3412; padding:14px 16px; border-radius:14px; margin-bottom:14px; text-align:center; font-size:13.5px; font-weight:700; line-height:1.5;">
            🏖️ <strong>Attendance Clocking Paused (<?php echo htmlspecialchars($staff_leave_reason); ?>)</strong><br>
            <span style="font-weight:600; font-size:12.5px;">Office &amp; Work From Home clocking and alarm reminders are disabled while you are on leave. Contact HR/Admin when you resume.</span>
        </div>
        <?php endif; ?>

        <div id="clockControls">
            <?php if ($is_holiday_mode): ?>
                <button id="clockBtn" class="clock-btn" disabled data-prevent-enable="true"
                    style="background:#d97706;box-shadow:none;">🎄 Company Holiday — Clocking Paused</button>
                <button id="bioClockBtn" class="clock-btn" style="display:none;background:#d97706;box-shadow:none;" disabled data-prevent-enable="true">🎄 Company Holiday — Paused</button>
            <?php elseif ($is_staff_on_leave): ?>
                <button id="clockBtn" class="clock-btn" disabled data-prevent-enable="true"
                    style="background:#ea580c;box-shadow:none;">🏖️ On Leave — Clocking Disabled</button>
                <button id="bioClockBtn" class="clock-btn" style="display:none;background:#ea580c;box-shadow:none;" disabled data-prevent-enable="true">🏖️ On Leave — Disabled</button>
            <?php elseif ($past_7pm): ?>
                <button id="clockBtn" class="clock-btn" disabled data-prevent-enable="true"
                    style="background:#64748b;box-shadow:none;">⏰ Clock-in/out disabled after 7:00 PM</button>
                <button id="bioClockBtn" class="clock-btn" style="display:none;background:#64748b;box-shadow:none;" disabled>⏰ Disabled after 7:00 PM</button>
            <?php elseif ($attendance_done): ?>
                <button id="clockBtn" class="clock-btn" disabled data-prevent-enable="true"
                    style="background:#64748b;box-shadow:none;">✅ Attendance completed for today</button>
                <button id="bioClockBtn" class="clock-btn" style="display:none;background:#64748b;box-shadow:none;" disabled>✅ Attendance completed today</button>
            <?php elseif ($can_clock_out): ?>
                <button id="clockBtn" class="clock-btn out" disabled onclick="processClocking('clock_out')">Verify &amp; Clock Out</button>
                <button id="bioClockBtn" class="clock-btn out" style="display:none;" onclick="processBiometricClock()">👆 Touch Sensor to Clock Out</button>
            <?php elseif ($can_clock_in): ?>
                <button id="clockBtn" class="clock-btn" disabled onclick="processClocking('clock_in')">Verify &amp; Clock In</button>
                <button id="bioClockBtn" class="clock-btn" style="display:none;" onclick="processBiometricClock()">👆 Touch Sensor to Clock In</button>
            <?php else: ?>
                <button id="clockBtn" class="clock-btn" disabled data-prevent-enable="true"
                    style="background:#64748b;box-shadow:none;">Attendance unavailable for today</button>
                <button id="bioClockBtn" class="clock-btn" style="display:none;background:#64748b;box-shadow:none;" disabled>Attendance unavailable</button>
            <?php endif; ?>
        </div>
        
        <!-- Registration button for biometric when in thumbprint tab -->
        <div id="bioRegControl" style="display:none;margin-top:10px;text-align:center;">
            <button type="button" class="geo-register-btn" onclick="registerCurrentDevice()" style="background:linear-gradient(135deg,#2563eb,#10439f);">
                ✨ Register This Device's Thumbprint
            </button>
        </div>

        <!-- Daily attendance status -->
        <p style="text-align:center;font-size:13px;color:var(--text-muted);margin-top:12px;font-weight:600;">
            📊 Daily attendance: <strong style="color:var(--primary);"><?php echo $total_sessions > 0 ? ($currently_in ? 'Clocked in' : 'Completed') : 'Not started'; ?></strong>
            <?php if($past_7pm): ?>&nbsp;· <span style="color:#ef4444;font-weight:700;">⏰ After 7 PM</span><?php endif; ?>
        </p>
        
        <p id="faceStatus" class="status-line">🔄 Loading face recognition...</p>
        <div id="gpsCoordsBox" class="gps-coords-box" style="display:none;">
            <strong>Your GPS location:</strong><br>
            <span id="liveGpsText">Waiting…</span>
        </div>
        <p id="geoStatus" class="status-line">📍 Detecting location...</p>
        <button type="button" id="registerLocBtn" class="geo-register-btn" onclick="registerMyClockLocation()">
            📍 Register my clock location
        </button>
        <p style="font-size:12px;color:var(--text-muted);margin-top:8px;text-align:center;">
            Use this to set your exact clock-in location if GPS is inaccurate
        </p>
    </div>

    <!-- ── Field Work / Emergency / Missed Clock-Out Comment Box (Staff Only) ── -->
    <div class="clocking-card" id="fieldWorkCard" style="margin-top:0;border-top:2px solid #fbbf24;background:linear-gradient(135deg,#fffbeb,#fef3c7);">
        <div style="display:flex;align-items:center;justify-content:space-between;gap:8px;margin-bottom:6px;">
            <h3 style="color:#92400e;display:flex;align-items:center;gap:10px;margin:0;font-size:15px;">
                <span style="background:#f59e0b;color:white;width:32px;height:32px;border-radius:10px;display:inline-flex;align-items:center;justify-content:center;font-size:16px;">🏃</span>
                Field Work / Early or Missed Clock-Out Reason
            </h3>
            <span id="fieldWorkCharCount" style="font-size:11.5px;font-weight:800;color:#92400e;background:#fde68a;padding:3px 9px;border-radius:10px;white-space:nowrap;">0 / 20</span>
        </div>
        <p style="color:#78350f;font-size:12.5px;margin-bottom:10px;font-weight:600;">
            Went for field work, hospital/emergency, or unable to clock out before 7 PM? Leave a brief reason (max 20 letters) — it appears in the Attendance Report for Admin &amp; Audit.
        </p>
        <input type="text" id="fieldWorkMsg" maxlength="20" autocomplete="off" oninput="updateFieldWorkCharCount(this)"
            style="width:100%;padding:11px 14px;border:1.5px solid #fbbf24;border-radius:12px;font-size:13.5px;font-weight:600;font-family:inherit;background:white;outline:none;box-sizing:border-box;color:#1e293b;"
            placeholder="e.g. Went to hospital, Field work 8pm">
        <div style="display:flex;justify-content:flex-start;margin-top:10px;">
            <button onclick="submitFieldWorkComment()" id="fieldWorkBtn" class="field-work-submit-btn">
                📤 Submit Comment to Report
            </button>
        </div>
        <div id="fieldWorkStatus" style="margin-top:8px;font-size:12.5px;font-weight:700;min-height:18px;text-align:left;"></div>
    </div>

    <div class="clocking-card">
        <div style="display:flex;align-items:center;gap:14px;justify-content:space-between;flex-wrap:wrap;">
            <div style="display:flex;align-items:center;gap:12px;">
                <?php if ($staff_photo_ok): ?>
                    <img src="<?php echo htmlspecialchars($staff_photo); ?>" alt="Profile" style="width:48px;height:48px;border-radius:50%;object-fit:cover;border:2px solid rgba(79,70,229,.35);flex-shrink:0;">
                <?php else: ?>
                    <div style="width:48px;height:48px;border-radius:50%;display:flex;align-items:center;justify-content:center;background:#0f172a;color:#e2e8f0;font-weight:800;flex-shrink:0;">?</div>
                <?php endif; ?>
                <div>
                    <div style="font-weight:800;font-size:15px;"><?php echo htmlspecialchars($display_name); ?></div>
                    <div style="color:var(--text-muted);font-weight:600;font-size:12.5px;">
                        <?php echo htmlspecialchars($staff_id); ?>
                        <?php if ($staff_job_title): ?> · <?php echo htmlspecialchars($staff_job_title); ?><?php endif; ?>
                        <?php if ($staff_department): ?> · <?php echo htmlspecialchars($staff_department); ?><?php endif; ?>
                    </div>
                </div>
            </div>
            <div class="dashboard-links-container">
                <a href="my_attendance.php" class="dash-quick-link">My Attendance</a>
                <a href="my_report.php" class="dash-quick-link">My Report</a>
                <a href="my_profile.php" class="dash-quick-link primary">My Profile</a>
            </div>
        </div>
    </div>
    
    <div class="recent-table" style="margin-top: 20px;">
        <h3 style="display:flex;align-items:center;gap:10px;font-size:15px;">
            <div style="background: linear-gradient(135deg, var(--primary), var(--primary-light)); color: white; width: 32px; height: 32px; border-radius: 10px; display: flex; align-items: center; justify-content: center; font-size: 17px; box-shadow: 0 4px 10px rgba(16, 67, 159, 0.2);">🕒</div>
            Your Recent Attendance
        </h3>
        
        <?php
        $today_records = [];
        $history_records = [];
        
        $stmt = $conn->prepare("SELECT clock_in, clock_out, status FROM attendance WHERE staff_id = ? ORDER BY clock_in DESC LIMIT 15");
        if ($stmt) {
            $stmt->bind_param("s", $staff_id);
            $stmt->execute();
            $res = $stmt->get_result();
            while ($r = $res->fetch_assoc()) {
                $clock_date = date("Y-m-d", strtotime($r['clock_in']));
                if ($clock_date === $today_date) {
                    $today_records[] = $r;
                } else {
                    $history_records[] = $r;
                }
            }
            $stmt->close();
        }
        ?>
        
        <!-- Today's Attendance Display -->
        <div style="background: linear-gradient(135deg, #f8fafc, #f1f5f9); border-radius: 14px; padding: 14px 18px; margin-bottom: 16px; border: 1px solid #e2e8f0; box-shadow: inset 0 2px 4px rgba(255,255,255,0.7);">
            <h4 style="margin: 0 0 10px 0; font-size: 13px; color: #475569; font-weight: 800; text-transform: uppercase; letter-spacing: 0.8px;">Today's Record</h4>
            <?php if (empty($today_records)): ?>
                <div style="text-align: center; color: #94a3b8; font-weight: 600; padding: 8px 0; font-size: 13px;">No clock-in record for today yet.</div>
            <?php else: ?>
                <?php foreach ($today_records as $tr): ?>
                    <div class="today-record-row" style="display: flex; justify-content: space-between; align-items: center; background: white; padding: 12px 18px; border-radius: 10px; box-shadow: 0 2px 8px rgba(0,0,0,0.03); margin-bottom: 8px; flex-wrap: wrap; gap: 12px;">
                        <div>
                            <div style="font-size: 11px; font-weight: 700; color: #94a3b8; text-transform: uppercase; margin-bottom: 2px;">Clock In</div>
                            <div style="font-size: 16px; font-weight: 800; color: #10b981;"><?php echo date("h:i A", strtotime($tr['clock_in'])); ?></div>
                        </div>
                        <div class="record-divider" style="width: 1px; height: 26px; background: #e2e8f0;"></div>
                        <div>
                            <div style="font-size: 11px; font-weight: 700; color: #94a3b8; text-transform: uppercase; margin-bottom: 2px;">Clock Out</div>
                            <div style="font-size: 16px; font-weight: 800; color: <?php echo $tr['clock_out'] ? '#ef4444' : '#94a3b8'; ?>;">
                                <?php echo $tr['clock_out'] ? date("h:i A", strtotime($tr['clock_out'])) : 'Still Working'; ?>
                            </div>
                        </div>
                        <div class="record-divider" style="width: 1px; height: 26px; background: #e2e8f0;"></div>
                        <div>
                            <?php
                            $badgeClass = 'badge-warning';
                            $label = strtoupper((string)($tr['status'] ?? ''));
                            if ($tr['status'] === 'in') { $badgeClass = 'badge-success'; $label = 'WORKING'; }
                            elseif ($tr['status'] === 'out') { $badgeClass = 'badge-info'; $label = 'COMPLETED'; }
                            elseif ($tr['status'] === 'missed_out') { $badgeClass = 'badge-danger'; $label = 'MISSED OUT'; }
                            ?>
                            <span class="badge <?php echo $badgeClass; ?>" style="padding: 6px 12px; font-size: 11.5px; font-weight: 800;"><?php echo $label; ?></span>
                        </div>
                    </div>
                <?php endforeach; ?>
            <?php endif; ?>
        </div>

        <!-- Accordion for Historical Attendance -->
        <?php if (!empty($history_records)): ?>
        <button class="accordion-btn" onclick="toggleHistoryAccordion(this)">
            <span>📅 View Previous Days</span>
            <span class="icon">▾</span>
        </button>
        <div class="accordion-content">
            <div class="table-scroll" style="border: 1px solid var(--border); border-radius: 12px; overflow: hidden;">
                <table id="staffAttendanceTable" class="responsive-table">
                    <thead style="background: #f8fafc;">
                        <tr>
                            <th>Date</th>
                            <th>Clock In</th>
                            <th>Clock Out</th>
                            <th>Status</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($history_records as $r): ?>
                            <?php
                                $badgeClass = 'badge-warning';
                                $label = strtoupper((string)($r['status'] ?? ''));
                                if ($r['status'] === 'in') { $badgeClass = 'badge-success'; $label = 'IN'; }
                                elseif ($r['status'] === 'out') { $badgeClass = 'badge-info'; $label = 'OUT'; }
                                elseif ($r['status'] === 'missed_out') { $badgeClass = 'badge-danger'; $label = 'missed(out)'; }
                                $stat = "<span class='badge {$badgeClass}'>{$label}</span>";
                                $out = $r['clock_out'] ? date("h:i A", strtotime($r['clock_out'])) : '—';
                            ?>
                            <tr>
                                <td data-label='Date' style="font-weight: 600;"><?php echo date("M d, Y", strtotime($r['clock_in'])); ?></td>
                                <td data-label='Clock In' style="color:#10b981; font-weight: 700;"><?php echo date("h:i A", strtotime($r['clock_in'])); ?></td>
                                <td data-label='Clock Out' style="color:#ef4444; font-weight: 700;"><?php echo $out; ?></td>
                                <td data-label='Status'><?php echo $stat; ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
        <script>
            function toggleHistoryAccordion(btn) {
                btn.classList.toggle('active');
                const content = btn.nextElementSibling;
                if (content.style.maxHeight && content.style.maxHeight !== '0px') {
                    content.style.maxHeight = '0px';
                    content.classList.remove('active');
                } else {
                    content.style.maxHeight = content.scrollHeight + 'px';
                    content.classList.add('active');
                }
            }
        </script>
        <?php endif; ?>
    </div>
    
    <?php
    $stmt_th = $conn->prepare("SELECT SUM(total_hours) as th FROM attendance WHERE staff_id = ? AND YEARWEEK(clock_in, 1) = YEARWEEK(CURDATE(), 1) AND WEEKDAY(clock_in) <= 4");
    if ($stmt_th) {
        $stmt_th->bind_param("s", $staff_id);
        $stmt_th->execute();
        $th = $stmt_th->get_result()->fetch_assoc()['th'] ?? 0;
        $stmt_th->close();
    }
    
    $stmt_today = $conn->prepare("SELECT SUM(total_hours) as th FROM attendance WHERE staff_id = ? AND DATE(clock_in) = CURDATE()");
    if ($stmt_today) {
        $stmt_today->bind_param("s", $staff_id);
        $stmt_today->execute();
        $th_today = $stmt_today->get_result()->fetch_assoc()['th'] ?? 0;
        $stmt_today->close();
    }
    
    $stmt_yest = $conn->prepare("SELECT SUM(total_hours) as th FROM attendance WHERE staff_id = ? AND DATE(clock_in) = CURDATE() - INTERVAL 1 DAY");
    if ($stmt_yest) {
        $stmt_yest->bind_param("s", $staff_id);
        $stmt_yest->execute();
        $th_yest = $stmt_yest->get_result()->fetch_assoc()['th'] ?? 0;
        $stmt_yest->close();
    }
    
    $stmt_month_th = $conn->prepare("SELECT SUM(total_hours) as th FROM attendance WHERE staff_id = ? AND MONTH(clock_in) = MONTH(CURDATE()) AND YEAR(clock_in) = YEAR(CURDATE())");
    $th_month = 0;
    if ($stmt_month_th) {
        $stmt_month_th->bind_param("s", $staff_id);
        $stmt_month_th->execute();
        $th_month = $stmt_month_th->get_result()->fetch_assoc()['th'] ?? 0;
        $stmt_month_th->close();
    }
    
    $stmt_days = $conn->prepare("SELECT COUNT(DISTINCT DATE(clock_in)) as days FROM attendance WHERE staff_id = ? AND MONTH(clock_in) = MONTH(CURDATE()) AND YEAR(clock_in) = YEAR(CURDATE())");
    $days_present = 0;
    if ($stmt_days) {
        $stmt_days->bind_param("s", $staff_id);
        $stmt_days->execute();
        $days_present = $stmt_days->get_result()->fetch_assoc()['days'] ?? 0;
        $stmt_days->close();
    }
    
    $stmt_missed = $conn->prepare("SELECT COUNT(*) as missed FROM attendance WHERE staff_id = ? AND status = 'missed_out' AND MONTH(clock_in) = MONTH(CURDATE()) AND YEAR(clock_in) = YEAR(CURDATE())");
    $missed_count = 0;
    if ($stmt_missed) {
        $stmt_missed->bind_param("s", $staff_id);
        $stmt_missed->execute();
        $missed_count = $stmt_missed->get_result()->fetch_assoc()['missed'] ?? 0;
        $stmt_missed->close();
    }
    ?>
    <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(175px, 1fr)); gap: 14px; margin-top: 18px;">
        <div class="premium-scorecard green">
            <div class="scorecard-top">
                <div class="scorecard-icon">⏳</div>
                <div class="scorecard-label">Total Time This Week</div>
            </div>
            <div class="scorecard-value"><?php echo formatHours($th); ?></div>
            <div class="scorecard-sub">Work time this week</div>
        </div>
        
        <div class="premium-scorecard orange">
            <div class="scorecard-top" style="justify-content:space-between;">
                <div style="display:flex;align-items:center;gap:12px;">
                    <div class="scorecard-icon">☀️</div>
                    <div class="scorecard-label" id="timeTrackedLabel">Today's Hours</div>
                </div>
                <button onclick="toggleDayTracked()" style="background: #f1f5f9; border: 1px solid #e2e8f0; color: #475569; border-radius: 50%; width: 28px; height: 28px; cursor: pointer; display: flex; align-items: center; justify-content: center; transition: background 0.2s;">
                    <svg id="timeTrackedIcon" width="14" height="14" fill="currentColor" viewBox="0 0 16 16"><path fill-rule="evenodd" d="M11.354 1.646a.5.5 0 0 1 0 .708L5.707 8l5.647 5.646a.5.5 0 0 1-.708.708l-6-6a.5.5 0 0 1 0-.708l6-6a.5.5 0 0 1 .708 0z"/></svg>
                </button>
            </div>
            <div class="scorecard-value" id="timeTrackedValue"><?php echo formatHours($th_today); ?></div>
            <div class="scorecard-sub">Tracked today</div>
        </div>
        
        <div class="premium-scorecard purple">
            <div class="scorecard-top">
                <div class="scorecard-icon">🗓️</div>
                <div class="scorecard-label">Days Present (Month)</div>
            </div>
            <div class="scorecard-value"><?php echo (int)$days_present; ?></div>
            <div class="scorecard-sub">Days logged this month</div>
        </div>
        
        <div class="premium-scorecard blue">
            <div class="scorecard-top">
                <div class="scorecard-icon">⏱️</div>
                <div class="scorecard-label">Total Hours (Month)</div>
            </div>
            <div class="scorecard-value"><?php echo formatHours($th_month); ?></div>
            <div class="scorecard-sub">Monthly total</div>
        </div>
        
        <div class="premium-scorecard <?php echo $missed_count > 0 ? 'red' : 'pink'; ?>">
            <div class="scorecard-top">
                <div class="scorecard-icon">⚠️</div>
                <div class="scorecard-label">Missed Clock-Outs</div>
            </div>
            <div class="scorecard-value"><?php echo (int)$missed_count; ?></div>
            <div class="scorecard-sub"><?php echo $missed_count > 0 ? 'Needs attention' : 'All clear this month'; ?></div>
        </div>
    </div>

    <?php elseif ($is_admin): ?>
    <?php
    // Admin Summary Stats
    $total_staff = 0;
    $present_today = 0;
    $absent_today = 0;

    $res_staff = $conn->query("SELECT COUNT(*) as c FROM staff WHERE deleted_at IS NULL");
    if ($res_staff) {
        $total_staff = $res_staff->fetch_assoc()['c'];
    }

    $res_present = $conn->query("SELECT COUNT(DISTINCT a.staff_id) as c FROM attendance a JOIN staff s ON a.staff_id = s.staff_id WHERE DATE(a.clock_in) = CURDATE() AND s.deleted_at IS NULL");
    if ($res_present) {
        $present_today = $res_present->fetch_assoc()['c'];
    }

    $absent_today = max(0, $total_staff - $present_today);
    
    $res_th_today = $conn->query("SELECT SUM(a.total_hours) as th FROM attendance a JOIN staff s ON a.staff_id = s.staff_id WHERE DATE(a.clock_in) = CURDATE() AND s.deleted_at IS NULL");
    $admin_th_today = 0;
    if ($res_th_today) {
        $admin_th_today = $res_th_today->fetch_assoc()['th'] ?? 0;
    }
    
    $res_missed_yest = $conn->query("SELECT COUNT(*) as c FROM attendance a JOIN staff s ON a.staff_id = s.staff_id WHERE DATE(a.clock_in) = CURDATE() - INTERVAL 1 DAY AND a.status = 'missed_out' AND s.deleted_at IS NULL");
    $missed_yest = 0;
    if ($res_missed_yest) {
        $missed_yest = $res_missed_yest->fetch_assoc()['c'] ?? 0;
    }

    // 7-Day Attendance Trend for Chart.js
    $chart_labels = [];
    $chart_data = [];
    for ($i = 6; $i >= 0; $i--) {
        $d = date("Y-m-d", strtotime("-$i days"));
        $chart_labels[] = date("D", strtotime($d));
        $res_chart = $conn->query("SELECT COUNT(DISTINCT a.staff_id) as c FROM attendance a JOIN staff s ON a.staff_id = s.staff_id WHERE DATE(a.clock_in) = '$d' AND s.deleted_at IS NULL");
        $chart_data[] = $res_chart ? $res_chart->fetch_assoc()['c'] : 0;
    }

    // ── Branch Scorecard Data ───────────────────────────────────────
    // Get all unique branches from branches table + staff with no branch (active staff only)
    $branch_scores = [];

    // Daily clock-in and clock-out per branch (active staff.branch used)
    $score_daily_sql = "
        SELECT
            COALESCE(NULLIF(TRIM(s.branch),''), '__NO_BRANCH__') AS branch_key,
            COUNT(DISTINCT CASE WHEN DATE(a.clock_in) = CURDATE() THEN a.staff_id END) AS daily_in,
            COUNT(DISTINCT CASE WHEN DATE(a.clock_in) = CURDATE() AND a.clock_out IS NOT NULL AND a.status != 'missed_out' THEN a.staff_id END) AS daily_out
        FROM staff s
        LEFT JOIN attendance a ON a.staff_id = s.staff_id
        WHERE s.deleted_at IS NULL
        GROUP BY branch_key
        ORDER BY branch_key ASC
    ";
    $score_weekly_sql = "
        SELECT
            COALESCE(NULLIF(TRIM(s.branch),''), '__NO_BRANCH__') AS branch_key,
            COUNT(DISTINCT CASE WHEN YEARWEEK(a.clock_in,1) = YEARWEEK(CURDATE(),1) THEN a.staff_id END) AS weekly_in,
            COUNT(DISTINCT CASE WHEN YEARWEEK(a.clock_in,1) = YEARWEEK(CURDATE(),1) AND a.clock_out IS NOT NULL AND a.status != 'missed_out' THEN a.staff_id END) AS weekly_out
        FROM staff s
        LEFT JOIN attendance a ON a.staff_id = s.staff_id
        WHERE s.deleted_at IS NULL
        GROUP BY branch_key
        ORDER BY branch_key ASC
    ";

    $daily_map  = [];
    $weekly_map = [];

    $rd = $conn->query($score_daily_sql);
    if ($rd) { while ($row = $rd->fetch_assoc()) { $daily_map[$row['branch_key']] = $row; } }

    $rw = $conn->query($score_weekly_sql);
    if ($rw) { while ($row = $rw->fetch_assoc()) { $weekly_map[$row['branch_key']] = $row; } }

    // Merge keys
    $all_branch_keys = array_unique(array_merge(array_keys($daily_map), array_keys($weekly_map)));
    sort($all_branch_keys);

    foreach ($all_branch_keys as $bk) {
        $branch_scores[] = [
            'key'        => $bk,
            'name'       => ($bk === '__NO_BRANCH__') ? '⚫ No Branch Assigned' : $bk,
            'daily_in'   => (int)($daily_map[$bk]['daily_in']  ?? 0),
            'daily_out'  => (int)($daily_map[$bk]['daily_out'] ?? 0),
            'weekly_in'  => (int)($weekly_map[$bk]['weekly_in']  ?? 0),
            'weekly_out' => (int)($weekly_map[$bk]['weekly_out'] ?? 0),
        ];
    }

    // ── Fetch branches for broadcast dropdown ──────────────────────
    $branch_list_res = $conn->query("SELECT branch_name FROM branches ORDER BY branch_name ASC");
    $branch_list = [];
    if ($branch_list_res) {
        while ($bl = $branch_list_res->fetch_assoc()) {
            $branch_list[] = $bl['branch_name'];
        }
    }
    ?>
    <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(175px, 1fr)); gap: 14px; margin-bottom: 20px;">
        <div class="premium-scorecard blue clickable-card" onclick="openDashboardDetailsModal('total_staff')">
            <div class="scorecard-top">
                <div class="scorecard-icon">👥</div>
                <div class="scorecard-label">Total Staff</div>
            </div>
            <div class="scorecard-value"><?php echo (int)$total_staff; ?></div>
            <div class="scorecard-sub">Click to view all staff</div>
        </div>

        <div class="premium-scorecard green clickable-card" onclick="openDashboardDetailsModal('present_today')">
            <div class="scorecard-top">
                <div class="scorecard-icon">✅</div>
                <div class="scorecard-label">Present Today</div>
            </div>
            <div class="scorecard-value"><?php echo (int)$present_today; ?></div>
            <div class="scorecard-sub">Clocked in today</div>
        </div>

        <div class="premium-scorecard red clickable-card" onclick="openDashboardDetailsModal('absent_today')">
            <div class="scorecard-top">
                <div class="scorecard-icon">❌</div>
                <div class="scorecard-label">Absent Today</div>
            </div>
            <div class="scorecard-value"><?php echo (int)$absent_today; ?></div>
            <div class="scorecard-sub">Not yet clocked in</div>
        </div>

        <div class="premium-scorecard orange clickable-card" onclick="openDashboardDetailsModal('total_branches')">
            <div class="scorecard-top">
                <div class="scorecard-icon">🏢</div>
                <div class="scorecard-label">Total Branches</div>
            </div>
            <div class="scorecard-value"><?php echo count($branch_scores); ?></div>
            <div class="scorecard-sub">Active office locations</div>
        </div>

        <div class="premium-scorecard purple">
            <div class="scorecard-top">
                <div class="scorecard-icon">⏱️</div>
                <div class="scorecard-label">Total Hours Today</div>
            </div>
            <div class="scorecard-value"><?php echo formatHours($admin_th_today); ?></div>
            <div class="scorecard-sub">Collective work hours</div>
        </div>

        <div class="premium-scorecard <?php echo $missed_yest > 0 ? 'pink' : 'teal'; ?>">
            <div class="scorecard-top">
                <div class="scorecard-icon">⚠️</div>
                <div class="scorecard-label">Missed Clock-Out (Yest.)</div>
            </div>
            <div class="scorecard-value"><?php echo (int)$missed_yest; ?></div>
            <div class="scorecard-sub"><?php echo $missed_yest > 0 ? 'Needs attention' : 'All clear yesterday'; ?></div>
        </div>
    </div>


    <!-- Chart.js Visualization -->
    <div style="background: white; border-radius: 24px; padding: 24px; margin-bottom: 24px; box-shadow: var(--shadow-sm); border: 1px solid var(--border);">
        <h3 style="margin-bottom: 15px; font-size: 16px; color: var(--text);">📊 7-Day Attendance Trend</h3>
        <canvas id="attendanceChart" height="80"></canvas>
    </div>

    <!-- ── Branch Scoreboard (Rigid Grid Layout) ── -->
    <div class="scorecard-section">
        <div class="scorecard-title">
            🏆 Branch Attendance Scoreboard
            <span style="font-size:12px;font-weight:700;color:#4f46e5;background:#eef2ff;padding:5px 12px;border-radius:99px;border:1px solid #c7d2fe;">
                ⚡ <?php echo count($branch_scores); ?> Active Location<?php echo count($branch_scores) !== 1 ? 's' : ''; ?>
            </span>
        </div>
        <div class="scorecard-grid" id="scorecardGrid">
        <?php 
        $rank = 1;
        foreach ($branch_scores as $bs): 
            $rank_badge = $rank === 1 ? '🥇 #1 Top' : ($rank === 2 ? '🥈 #2' : ($rank === 3 ? '🥉 #3' : '#'.$rank));
        ?>
            <div class="branch-score-card <?php echo $bs['key'] === '__NO_BRANCH__' ? 'no-branch' : ''; ?>"
                 data-branch="<?php echo htmlspecialchars(strtoupper($bs['name'])); ?>">
                <div class="branch-score-header">
                    <div class="branch-score-name" title="<?php echo htmlspecialchars($bs['name']); ?>">
                        <span>🏢</span> <?php echo htmlspecialchars($bs['name']); ?>
                    </div>
                    <span style="font-size:11px;font-weight:800;background:rgba(16,67,159,0.08);color:#10439f;padding:3px 10px;border-radius:99px;">
                        <?php echo $rank_badge; ?>
                    </span>
                </div>

                <div class="branch-score-stats">
                    <div class="branch-stat clickable-card" onclick="openDashboardDetailsModal('branch_today_in', '<?php echo addslashes($bs['key']); ?>')">
                        <div class="branch-stat-label">Today In</div>
                        <div class="branch-stat-value in-val"><?php echo $bs['daily_in']; ?></div>
                        <div class="branch-stat-sub">clocked in</div>
                    </div>
                    <div class="branch-stat clickable-card" onclick="openDashboardDetailsModal('branch_today_out', '<?php echo addslashes($bs['key']); ?>')">
                        <div class="branch-stat-label">Today Out</div>
                        <div class="branch-stat-value out-val"><?php echo $bs['daily_out']; ?></div>
                        <div class="branch-stat-sub">clocked out</div>
                    </div>
                    <div class="branch-stat clickable-card" style="grid-column:1;" onclick="openDashboardDetailsModal('branch_week_in', '<?php echo addslashes($bs['key']); ?>')">
                        <div class="branch-stat-label">Week In</div>
                        <div class="branch-stat-value wk-val"><?php echo $bs['weekly_in']; ?></div>
                        <div class="branch-stat-sub">this week</div>
                    </div>
                    <div class="branch-stat clickable-card" onclick="openDashboardDetailsModal('branch_week_out', '<?php echo addslashes($bs['key']); ?>')">
                        <div class="branch-stat-label">Week Out</div>
                        <div class="branch-stat-value" style="color:#f59e0b;"><?php echo $bs['weekly_out']; ?></div>
                        <div class="branch-stat-sub">this week</div>
                    </div>
                </div>
            </div>
        <?php 
        $rank++;
        endforeach; 
        ?>
        </div>
    </div>

    <!-- ── Admin Broadcast Message ── -->
    <!-- ── Admin Broadcast Billboard Panel ── -->
    <div class="broadcast-panel">
        <div style="display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:10px;margin-bottom:14px;">
            <h3 style="margin:0;">📢 Command Broadcast Billboard</h3>
            <span style="font-size:11.5px;font-weight:700;background:rgba(124,58,237,0.12);color:#6d28d9;padding:4px 12px;border-radius:99px;">
                📡 Instant Notification System
            </span>
        </div>
        <p style="font-size:13px;color:#5b21b6;margin-top:-6px;margin-bottom:16px;font-weight:600;">
            Broadcast real-time announcements to staff terminals across all branches.
        </p>
        <div class="broadcast-row">
            <select id="broadcastTarget" class="broadcast-target">
                <option value="all">📣 Everyone (All Staff)</option>
                <?php foreach ($branch_list as $bl): ?>
                <option value="<?php echo htmlspecialchars($bl); ?>">
                    📍 <?php echo htmlspecialchars($bl); ?>
                </option>
                <?php endforeach; ?>
            </select>
            <textarea id="broadcastMsg" class="broadcast-msg" rows="2"
                placeholder="Type broadcast message here… it will pop up on active staff screens immediately."></textarea>
            <button class="broadcast-send-btn" id="broadcastSendBtn" onclick="sendBroadcast()">
                🚀 Send Broadcast
            </button>
        </div>
        <div id="broadcastStatus" class="broadcast-status"></div>
    </div>

    <!-- ── Field Work Messages Panel (Admin View) ── -->
    <?php
        // Fetch today's field work comments
        $fw_count = 0;
        $fw_rows  = [];
        try {
            $conn->query("CREATE TABLE IF NOT EXISTS field_work_comments (id INT AUTO_INCREMENT PRIMARY KEY, staff_id VARCHAR(50) NOT NULL, full_name VARCHAR(200), branch VARCHAR(100), comment TEXT NOT NULL, created_at DATETIME DEFAULT CURRENT_TIMESTAMP, is_read TINYINT(1) DEFAULT 0) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
            $fw_res = $conn->query("SELECT * FROM field_work_comments WHERE DATE(created_at) = CURDATE() ORDER BY created_at DESC LIMIT 50");
            if ($fw_res) { while ($fr = $fw_res->fetch_assoc()) { $fw_rows[] = $fr; } }
            $fw_unread = $conn->query("SELECT COUNT(*) as c FROM field_work_comments WHERE is_read=0");
            $fw_count  = $fw_unread ? (int)$fw_unread->fetch_assoc()['c'] : 0;
        } catch(Throwable $e) {}
    ?>
    <div style="background:linear-gradient(135deg,#fffbeb,#fef3c7);border:1.5px solid #fbbf24;border-radius:24px;padding:24px 28px;margin-bottom:28px;box-shadow:0 8px 24px rgba(245,158,11,0.12);">
        <div style="display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:12px;margin-bottom:16px;">
            <h3 style="font-size:17px;font-weight:800;color:#92400e;margin:0;display:flex;align-items:center;gap:10px;">
                <span style="background:#f59e0b;color:white;width:36px;height:36px;border-radius:12px;display:inline-flex;align-items:center;justify-content:center;font-size:18px;">🏃</span>
                Field Work Messages
                <?php if($fw_count > 0): ?>
                <span style="background:#ef4444;color:white;font-size:11px;font-weight:800;padding:3px 9px;border-radius:99px;border:2px solid white;"><?php echo $fw_count; ?> NEW</span>
                <?php endif; ?>
            </h3>
            <div style="display:flex;gap:10px;align-items:center;flex-wrap:wrap;">
                <button onclick="loadFieldWorkComments('today')" id="fwTodayBtn"
                    style="padding:8px 16px;border:none;border-radius:10px;background:#f59e0b;color:white;font-weight:700;font-size:13px;cursor:pointer;">Today</button>
                <button onclick="loadFieldWorkComments('all')" id="fwAllBtn"
                    style="padding:8px 16px;border:1.5px solid #fbbf24;border-radius:10px;background:white;color:#92400e;font-weight:700;font-size:13px;cursor:pointer;">All Time</button>
                <button onclick="markAllFwRead()"
                    style="padding:8px 16px;border:1.5px solid #fbbf24;border-radius:10px;background:white;color:#92400e;font-weight:700;font-size:13px;cursor:pointer;">✓ Mark All Read</button>
            </div>
        </div>
        <div id="fwCommentsList">
            <?php if(empty($fw_rows)): ?>
                <div style="text-align:center;color:#78350f;font-weight:600;padding:20px 0;opacity:0.7;">No field work messages for today.</div>
            <?php else: ?>
                <?php foreach($fw_rows as $fw): ?>
                <div class="fw-comment-card" data-id="<?php echo $fw['id']; ?>"
                    style="background:white;border-radius:16px;padding:16px 20px;margin-bottom:12px;border-left:4px solid <?php echo $fw['is_read'] ? '#fbbf24' : '#ef4444'; ?>;box-shadow:0 4px 12px rgba(0,0,0,0.06);display:flex;align-items:flex-start;gap:14px;justify-content:space-between;flex-wrap:wrap;">
                    <div style="flex:1;min-width:200px;">
                        <div style="display:flex;align-items:center;gap:8px;margin-bottom:6px;flex-wrap:wrap;">
                            <strong style="font-size:15px;color:#1e293b;"><?php echo htmlspecialchars($fw['full_name']); ?></strong>
                            <span style="font-size:11px;font-weight:700;background:rgba(16,67,159,0.06);color:#10439f;padding:2px 8px;border-radius:99px;"><?php echo htmlspecialchars($fw['branch'] ?: 'No Branch'); ?></span>
                            <span style="font-size:11px;font-weight:700;background:<?php echo $fw['is_read'] ? '#f0fdf4' : '#fef2f2'; ?>;color:<?php echo $fw['is_read'] ? '#166534' : '#ef4444'; ?>;padding:2px 8px;border-radius:99px;"><?php echo $fw['is_read'] ? 'READ' : 'UNREAD'; ?></span>
                        </div>
                        <p style="margin:0;color:#334155;font-size:14px;line-height:1.6;"><?php echo nl2br(htmlspecialchars($fw['comment'])); ?></p>
                        <div style="font-size:11px;color:#94a3b8;font-weight:600;margin-top:8px;"><?php echo date('M d, Y h:i A', strtotime($fw['created_at'])); ?></div>
                    </div>
                    <?php if(!$fw['is_read']): ?>
                    <button onclick="markFwRead(<?php echo $fw['id']; ?>, this)"
                        style="padding:8px 14px;border:none;border-radius:10px;background:#10b981;color:white;font-weight:700;font-size:12px;cursor:pointer;white-space:nowrap;flex-shrink:0;">✓ Mark Read</button>
                    <?php endif; ?>
                </div>
                <?php endforeach; ?>
            <?php endif; ?>
        </div>
    </div>

    <!-- ── Audit Trail Panel (Admin) ── -->
    <div style="background:white;border:1px solid #e0e7ff;border-radius:24px;overflow:hidden;margin-bottom:28px;box-shadow:0 4px 24px rgba(79,70,229,0.09);">
        <button class="att-log-toggle" id="auditLogToggle" onclick="toggleAuditLog()" aria-expanded="false">
            <div class="att-log-toggle-icon" style="background:linear-gradient(135deg,#1e293b,#334155);">🛡️</div>
            <div class="att-log-toggle-text">
                <div class="att-log-toggle-title">Audit Trail</div>
                <div class="att-log-toggle-sub">System events log · Clock-ins, rejections, field work, blocked attempts</div>
            </div>
            <div style="display:flex;gap:8px;align-items:center;">
                <button onclick="event.stopPropagation();loadAuditLog('all')" style="padding:5px 12px;border:1.5px solid #e2e8f0;border-radius:8px;font-size:11px;font-weight:700;background:white;color:#475569;cursor:pointer;">All Time</button>
                <button onclick="event.stopPropagation();loadAuditLog('today')" style="padding:5px 12px;border:none;border-radius:8px;font-size:11px;font-weight:700;background:#1e293b;color:white;cursor:pointer;">Today</button>
            </div>
            <div class="att-log-chevron" id="auditLogChevron">▾</div>
        </button>
        <div class="att-log-body" id="auditLogBody">
            <div class="att-log-body-inner">
                <div id="auditLogContent" style="min-height:60px;display:flex;align-items:center;justify-content:center;color:var(--text-muted);font-weight:600;">
                    Click "Today" or "All Time" to load the audit trail.
                </div>
            </div>
        </div>
    </div>

    <div style="margin-bottom: 20px; display: flex; justify-content: flex-end; gap: 10px; flex-wrap: wrap;">
        <a href="backup.php?action=download" target="_blank" style="background: linear-gradient(135deg, #8b5cf6, #6d28d9); color: white; padding: 9px 15px; border-radius: 10px; text-decoration: none; font-weight: 700; font-size: 12.5px; box-shadow: 0 3px 8px rgba(139, 92, 246, 0.25); display: inline-flex; align-items: center; gap: 6px; transition: transform 0.2s;">
            <span>💾</span> Download SQL Backup
        </a>
        <a href="backup.php?action=email" style="background: linear-gradient(135deg, #0284c7, #0369a1); color: white; padding: 9px 15px; border-radius: 10px; text-decoration: none; font-weight: 700; font-size: 12.5px; box-shadow: 0 3px 8px rgba(2, 132, 199, 0.25); display: inline-flex; align-items: center; gap: 6px; transition: transform 0.2s;" onclick="return confirm('Send the database backup to your email now?');">
            <span>✉️</span> Email SQL Backup
        </a>
        <a href="backup.php?action=attendance_excel&month=<?php echo date('Y-m'); ?>" target="_blank" style="background: linear-gradient(135deg, #10b981, #059669); color: white; padding: 9px 15px; border-radius: 10px; text-decoration: none; font-weight: 700; font-size: 12.5px; box-shadow: 0 3px 8px rgba(16, 185, 129, 0.25); display: inline-flex; align-items: center; gap: 6px; transition: transform 0.2s;">
            <span>📊</span> Download Attendance Log (.csv)
        </a>
        <a href="backup.php?action=email_attendance&month=<?php echo date('Y-m'); ?>" style="background: linear-gradient(135deg, #0d9488, #0f766e); color: white; padding: 9px 15px; border-radius: 10px; text-decoration: none; font-weight: 700; font-size: 12.5px; box-shadow: 0 3px 8px rgba(13, 148, 136, 0.25); display: inline-flex; align-items: center; gap: 6px; transition: transform 0.2s;" onclick="return confirm('Email this month\'s compressed attendance records to your inbox now?');">
            <span>📧</span> Email Month Records (.zip)
        </a>
    </div>

    <!-- Hidden iframe to trigger auto backups seamlessly in the background if needed -->
    <iframe src="backup.php?action=auto" style="display:none;" title="Auto Backup Trigger"></iframe>

    <!-- ── Collapsible Attendance Log ── -->
    <?php
        $hasFwDashTbl = function_exists('db_has_table') ? db_has_table($conn, 'field_work_comments') : false;
        $hasDashMode  = function_exists('db_has_column') ? db_has_column($conn, 'attendance', 'work_mode') : true;
        $hasDashTask  = function_exists('db_has_column') ? db_has_column($conn, 'attendance', 'wfh_task') : true;
        $dashModeExpr = $hasDashMode ? "a.work_mode" : "'office' AS work_mode";
        $dashTaskExpr = $hasDashTask ? "a.wfh_task" : "NULL AS wfh_task";
        $fwDashExpr = $hasFwDashTbl
            ? "(SELECT GROUP_CONCAT(fw.comment ORDER BY fw.created_at ASC SEPARATOR ' | ') FROM field_work_comments fw WHERE fw.staff_id = a.staff_id AND DATE(fw.created_at) = DATE(a.clock_in))"
            : "NULL";
        // Pre-count stats for the toggle header (optimized query without heavy base64 blobs)
        $log_res = $conn->query("SELECT a.id, a.staff_id, a.clock_in, a.clock_out, a.status, {$dashModeExpr}, {$dashTaskExpr},
                                        {$fwDashExpr} AS field_comment,
                                        (a.photo_in IS NOT NULL AND a.photo_in != '') AS has_photo_in, 
                                        (a.photo_out IS NOT NULL AND a.photo_out != '') AS has_photo_out, 
                                        s.full_name, 
                                        (s.photo IS NOT NULL AND s.photo != '') AS has_photo, 
                                        COALESCE(NULLIF(TRIM(s.branch),''), 'No Branch') AS branch_name 
                                 FROM attendance a 
                                 JOIN staff s ON a.staff_id = s.staff_id 
                                 WHERE s.deleted_at IS NULL
                                 ORDER BY a.id DESC LIMIT 100");
        $log_rows      = [];
        $log_working   = 0;
        $log_completed = 0;
        $log_missed    = 0;
        if ($log_res && !is_bool($log_res)) {
            while ($r = $log_res->fetch_assoc()) {
                $log_rows[] = $r;
                if (($r['status'] ?? '') === 'missed_out')   $log_missed++;
                elseif (!empty($r['clock_out']))             $log_completed++;
                else                                         $log_working++;
            }
        }
        $log_total = count($log_rows);
    ?>
    <div class="att-log-panel">
        <!-- Toggle Header -->
        <button class="att-log-toggle" id="attLogToggle" onclick="toggleAttLog()" aria-expanded="false" aria-controls="attLogBody">
            <div class="att-log-toggle-icon">📋</div>
            <div class="att-log-toggle-text">
                <div class="att-log-toggle-title">Staff Attendance Log</div>
                <div class="att-log-toggle-sub">Click to expand · Recent 100 records · Search by name, ID or branch</div>
            </div>
            <div class="att-log-toggle-badges">
                <?php if ($log_working > 0): ?>
                <span class="att-log-badge green">🟢 <?php echo $log_working; ?> Working</span>
                <?php endif; ?>
                <?php if ($log_completed > 0): ?>
                <span class="att-log-badge blue">✅ <?php echo $log_completed; ?> Done</span>
                <?php endif; ?>
                <?php if ($log_missed > 0): ?>
                <span class="att-log-badge red">⚠️ <?php echo $log_missed; ?> Missed</span>
                <?php endif; ?>
            </div>
            <div class="att-log-chevron" id="attLogChevron">▾</div>
        </button>

        <!-- Collapsible Body -->
        <div class="att-log-body" id="attLogBody">
            <div class="att-log-body-inner">

                <!-- Search Box -->
                <div class="search-section" style="margin-bottom:8px; width:100%; max-width:100% !important; box-sizing:border-box;">
                    <span class="search-icon">🔍</span>
                    <input type="text" id="staffSearch" class="search-input"
                           style="margin:0; width:100%; box-sizing:border-box;"
                           placeholder="Search by name, staff ID, branch, or status…"
                           oninput="filterTable()" autocomplete="off">
                </div>
                <p class="search-hint" style="margin:6px 0 16px 0;">💡 e.g. type <strong>Head Office</strong> or <strong>Lekki</strong> to filter that branch</p>

                <!-- Table -->
                <div class="table-scroll" style="border-radius:16px;overflow-x:auto;-webkit-overflow-scrolling:touch;border:1px solid #e0e7ff;">
                <table id="attendanceTable" class="responsive-table">
                    <thead style="background:linear-gradient(135deg, var(--primary), var(--primary-light));">
                        <tr>
                            <th style="color:white;padding:14px 16px;font-size:12px;font-weight:700;text-transform:uppercase;letter-spacing:.8px;">Staff Name</th>
                            <th style="color:white;padding:14px 16px;font-size:12px;font-weight:700;text-transform:uppercase;letter-spacing:.8px;">Staff ID</th>
                            <th style="color:white;padding:14px 16px;font-size:12px;font-weight:700;text-transform:uppercase;letter-spacing:.8px;">Branch</th>
                            <th style="color:white;padding:14px 16px;font-size:12px;font-weight:700;text-transform:uppercase;letter-spacing:.8px;">Clock In</th>
                            <th style="color:white;padding:14px 16px;font-size:12px;font-weight:700;text-transform:uppercase;letter-spacing:.8px;">Clock Out</th>
                            <th style="color:white;padding:14px 16px;font-size:12px;font-weight:700;text-transform:uppercase;letter-spacing:.8px;">Selfie</th>
                            <th style="color:white;padding:14px 16px;font-size:12px;font-weight:700;text-transform:uppercase;letter-spacing:.8px;">Status</th>
                            <th style="color:white;padding:14px 16px;font-size:12px;font-weight:700;text-transform:uppercase;letter-spacing:.8px;">Comment / Reason</th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php
                    if ($log_total > 0) {
                        foreach ($log_rows as $idx => $row) {
                            $status_badge = 'badge-success';
                            $status_text  = 'Working';
                            if (($row['status'] ?? '') === 'missed_out') {
                                $status_badge = 'badge-danger';
                                $status_text  = 'missed(clockout)';
                            } elseif (!empty($row['clock_out'])) {
                                $status_badge = 'badge-info';
                                $status_text  = 'Completed';
                            }
                            $branch_disp = htmlspecialchars($row['branch_name']);
                            $row_bg      = ($idx % 2 === 0) ? '' : 'style="background:#fafbff;"';

                            echo "<tr data-branch='".strtoupper(htmlspecialchars($row['branch_name']))."' {$row_bg}>";
                            echo "<td data-label='Staff Name' style='padding:12px 16px;'>";
                            if (!empty($row['has_photo'])) {
                                $staffPhotoUrl = "/api/photo.php?type=staff&id=" . urlencode($row['staff_id']);
                                echo "<img src='{$staffPhotoUrl}' class='staff-thumb' loading='lazy' alt='Avatar'>";
                            }
                            echo "<strong>".htmlspecialchars($row['full_name'])."</strong></td>";
                            echo "<td data-label='Staff ID' style='padding:12px 16px;'><code style='background:#f1f5f9;padding:2px 7px;border-radius:6px;font-size:13px;'>".htmlspecialchars($row['staff_id'])."</code></td>";
                            echo "<td data-label='Branch' style='padding:12px 16px;'><span style='background:rgba(16,67,159,0.06);color:#10439f;border-radius:8px;padding:3px 9px;font-size:12px;font-weight:700;'>{$branch_disp}</span></td>";
                            echo "<td data-label='Clock In' style='padding:12px 16px;font-size:13px;'>".date('M j, g:i A', strtotime($row['clock_in']))."</td>";
                            $clockOutLabel = '<span style="color:#94a3b8;">—</span>';
                            if (!empty($row['clock_out'])) {
                                $clockOutLabel = date('M j, g:i A', strtotime($row['clock_out']));
                                if (($row['status'] ?? '') === 'missed_out') $clockOutLabel .= " <small style='color:#ef4444;'>(missed clockout)</small>";
                            }
                            echo "<td data-label='Clock Out' style='padding:12px 16px;font-size:13px;'>".$clockOutLabel."</td>";
                            echo "<td data-label='Selfie' style='padding:12px 16px;'>";
                            if (!empty($row['has_photo_in']) || !empty($row['has_photo_out'])) {
                                $selfieUrl = "/api/photo.php?type=attendance&id=" . (int)$row['id'];
                                echo "<img src='{$selfieUrl}' style='border-radius:10px;width:42px;height:42px;object-fit:cover;cursor:pointer;border:2px solid #e0e7ff;' onclick='showFull(\"{$selfieUrl}\")' loading='lazy' alt='Selfie'>";
                            } else {
                                echo "<span style='color:#cbd5e1;font-size:18px;'>🚫</span>";
                            }
                            echo "</td>";
                            echo "<td data-label='Status' style='padding:12px 16px;'><span class='badge {$status_badge}'>{$status_text}</span></td>";
                            $dashCommentParts = [];
                            if (!empty(trim((string)($row['field_comment'] ?? '')))) {
                                $dashCommentParts[] = "<span style='display:inline-block;background:#fef3c7;color:#92400e;border:1px solid #fcd34d;padding:2px 7px;border-radius:7px;font-size:11.5px;font-weight:700;'>🏃 " . htmlspecialchars($row['field_comment']) . "</span>";
                            }
                            if (!empty(trim((string)($row['wfh_task'] ?? '')))) {
                                $dashCommentParts[] = "<span style='display:inline-block;background:#e0f2fe;color:#0369a1;border:1px solid #bae6fd;padding:2px 7px;border-radius:7px;font-size:11.5px;font-weight:600;'>📝 " . htmlspecialchars($row['wfh_task']) . "</span>";
                            }
                            $dashCommentHtml = !empty($dashCommentParts) ? implode('<br>', $dashCommentParts) : "<span style='color:#94a3b8;'>—</span>";
                            echo "<td data-label='Comment / Reason' style='padding:12px 16px;max-width:220px;'>{$dashCommentHtml}</td>";
                            echo "</tr>";
                        }
                    } else {
                        echo "<tr><td colspan='8' style='text-align:center;padding:32px;color:#94a3b8;'>No attendance records found</td></tr>";
                    }
                    ?>
                    </tbody>
                </table>
                </div>
                <!-- Row count -->
                <div style="margin-top:10px;font-size:12px;color:#94a3b8;font-weight:600;text-align:right;" id="attLogCount">
                    Showing <?php echo $log_total; ?> of <?php echo $log_total; ?> records
                </div>
            </div>
        </div>
    </div>
    <?php endif; ?>

    <div class="footer">
        &copy; <?php echo date("Y"); ?> Attendance System | Powered by Solomon
    </div>
  </div>

  <!-- Admin Notification Toast (for incoming admin broadcasts) -->
  <div id="adminNotifToast" class="admin-notif-toast" role="alert" aria-live="polite">
      <button class="admin-notif-close" id="adminNotifClose" onclick="dismissAdminNotif()" aria-label="Close">✕</button>
      <div class="admin-notif-toast-header">📢 Message from Admin</div>
      <div class="admin-notif-toast-msg" id="adminNotifMsg"></div>
      <div class="admin-notif-toast-meta" id="adminNotifMeta"></div>
  </div>

  <!-- High-Priority Attendance Alarm Modal -->
  <div id="attendanceReminderModal" class="att-reminder-modal-overlay" style="display:none;" role="dialog" aria-modal="true">
      <div class="att-reminder-card">
          <div class="att-reminder-pulse-icon" id="attReminderIcon">🚨</div>
          <div class="att-reminder-badge" id="attReminderBadge">🚨 ATTENDANCE ALARM RINGING</div>
          <div id="attReminderClock" style="font-size:2rem; font-weight:900; color:#0f172a; letter-spacing:1px; margin:4px 0 8px; font-variant-numeric:tabular-nums;">--:--</div>
          <h3 id="attReminderTitle" class="att-reminder-title">You Have Not Clocked In Today!</h3>
          <p id="attReminderMsg" class="att-reminder-msg">It is currently <strong>08:15 AM</strong>. Please verify your attendance now to maintain your punctuality score.</p>
          <div class="att-reminder-actions" style="display:flex; flex-direction:column; gap:10px;">
              <button type="button" id="attReminderActionBtn" class="att-reminder-btn-primary" onclick="handleReminderPunchAction()">
                  👆 Punch Attendance Now
              </button>
              <div style="display:flex; gap:10px;">
                  <button type="button" class="att-reminder-btn-secondary" style="flex:1; background:#fef3c7; color:#92400e; border:1px solid #fcd34d; font-weight:700;" onclick="snoozeAttendanceReminder(10)">
                      ⏰ Snooze 10m
                  </button>
                  <button type="button" class="att-reminder-btn-secondary" style="flex:1;" onclick="dismissAttendanceReminder()">
                      🔕 Stop Alarm
                  </button>
              </div>
          </div>
      </div>
  </div>

  <!-- 1-Tap Staff Alarm Onboarding Popup (Guided Self-Setup for Non-Tech Staff & Remote States) -->
  <div id="alarmOnboardModal" class="att-reminder-modal-overlay" style="display:none; z-index:100001;" role="dialog" aria-modal="true">
      <div class="att-reminder-card" style="max-width:430px; border:2px solid rgba(16,185,129,0.35); box-shadow:0 25px 50px -12px rgba(5,150,105,0.28);">
          <div id="onboardPulseIcon" class="att-reminder-pulse-icon" style="background:#d1fae5; border-color:#10b981; animation:none; font-size:46px;">🔔</div>
          <div id="onboardBadge" class="att-reminder-badge" style="background:#ecfdf5; color:#047857; border-color:#a7f3d0;">1-TIME QUICK SETUP (2 SECONDS)</div>
          <h3 id="onboardTitle" class="att-reminder-title" style="font-size:1.3rem;">Turn On Attendance Alarms</h3>
          <p id="onboardSubtitle" class="att-reminder-msg" style="margin-bottom:14px;">
              Never forget to clock in or clock out! Your phone will automatically alert you — <strong>even when the app is closed</strong>.
          </p>

          <!-- Dynamic step box (swaps cleanly for Android/Desktop vs iPhone Safari vs Blocked) -->
          <div id="onboardStepsBox" style="background:#f8fafc; border:1px solid #e2e8f0; border-radius:14px; padding:14px 16px; text-align:left; font-size:13.5px; color:#334155; line-height:1.55; margin-bottom:18px;">
              <div style="margin-bottom:6px;"><strong>Step 1:</strong> Tap the big green button below.</div>
              <div><strong>Step 2:</strong> Tap <strong>"Allow"</strong> when your phone asks.</div>
          </div>

          <div id="onboardStatusMsg" style="display:none; padding:10px 12px; border-radius:10px; font-size:13px; font-weight:700; margin-bottom:14px;"></div>

          <div style="display:flex; flex-direction:column; gap:10px;">
              <button type="button" id="onboardPrimaryBtn" onclick="handleOnboardEnableClick()" style="width:100%; padding:15px 18px; border:none; border-radius:14px; background:linear-gradient(135deg,#10b981,#059669); color:#fff; font-size:15.5px; font-weight:800; cursor:pointer; box-shadow:0 8px 20px rgba(16,185,129,0.35);">
                  🔔 TAP HERE TO TURN ON ALERTS
              </button>
              <button type="button" id="onboardSkipBtn" onclick="dismissAlarmOnboarding()" style="width:100%; padding:10px; border:none; background:transparent; color:#64748b; font-size:13px; font-weight:600; cursor:pointer; text-decoration:underline;">
                  Not now — take me to clock in
              </button>
          </div>
      </div>
  </div>

  <!-- Loud Background Pop-Up & Ringtone Setup Modal (Samsung / Android / iPhone) -->
  <div id="loudAlarmSetupModal" class="att-reminder-modal-overlay" style="display:none; z-index:100002; overflow-y:auto; padding:16px;" role="dialog" aria-modal="true">
      <div class="att-reminder-card" style="max-width:470px; max-height:92vh; overflow-y:auto; text-align:left; border:2px solid rgba(16,67,159,0.3); position:relative;">
          <button type="button" onclick="closeLoudAlarmSetupModal()" aria-label="Close" style="position:absolute; top:14px; right:16px; background:#f1f5f9; color:#334155; border:none; width:32px; height:32px; border-radius:50%; font-size:20px; font-weight:700; cursor:pointer; line-height:1;">&times;</button>

          <div style="text-align:center; margin-bottom:14px;">
              <div style="display:inline-flex; align-items:center; justify-content:center; width:56px; height:56px; border-radius:16px; background:linear-gradient(135deg,#dc2626,#b91c1c); color:#fff; font-size:28px; margin-bottom:8px; box-shadow:0 8px 20px rgba(220,38,38,0.28);">🔊</div>
              <div style="font-size:11px; font-weight:800; letter-spacing:0.6px; color:#b91c1c; background:#fef2f2; border:1px solid #fecaca; display:inline-block; padding:4px 10px; border-radius:999px; margin-bottom:6px;">BACKGROUND POP-UP &amp; LOUD SOUND</div>
              <h3 style="margin:0 0 6px; font-size:1.22rem; font-weight:800; color:#0f172a;">Make Background Alarms Loud &amp; Pop Up</h3>
              <p style="margin:0; font-size:12.8px; color:#475569; line-height:1.5;">
                  On Android/Samsung phones, Chrome defaults web alerts to <strong>silent tray delivery</strong> (no pop-up banner &amp; short ping). Do this <strong>15-second setup once</strong> so alarms pop over every app with a loud siren even when closed:
              </p>
          </div>

          <!-- Step 1: Download & Preview Pleasant Voice Alarm Tone -->
          <div style="background:#fff7ed; border:1px solid #fed7aa; border-radius:14px; padding:12px 14px; margin-bottom:12px;">
              <div style="font-size:13px; font-weight:800; color:#9a3412; margin-bottom:6px;">Step 1: Get the Pleasant Voice Attendance Tone</div>
              <div style="font-size:11.8px; color:#7c2d12; margin-bottom:8px;">Soft bell chime + clear spoken voice: <em>&ldquo;Attention please, TDS Attendance reminder...&rdquo;</em></div>
              <div style="display:flex; gap:8px; flex-wrap:wrap;">
                  <a href="/asset/audio/tds-alarm-ringtone.wav?v=2" download="TDS_Attendance_Voice_Alert.wav" style="flex:1; min-width:160px; display:inline-flex; align-items:center; justify-content:center; gap:6px; background:#ea580c; color:#fff; text-decoration:none; padding:9px 12px; border-radius:10px; font-size:12.5px; font-weight:800; box-shadow:0 4px 12px rgba(234,88,12,0.25);">
                      ⬇️ Download Voice Alert Tone
                  </a>
                  <button type="button" id="btnPreviewAlarmTone" onclick="togglePreviewAlarmTone()" style="background:#fff; color:#9a3412; border:1.5px solid #fdba74; border-radius:10px; padding:9px 12px; font-size:12.5px; font-weight:800; cursor:pointer;">
                      ▶ Preview Voice
                  </button>
              </div>
          </div>

          <!-- Step 2: Android / Samsung Notification Categories -->
          <div id="loudSetupAndroidSteps" style="background:#f8fafc; border:1px solid #e2e8f0; border-radius:14px; padding:12px 14px; margin-bottom:12px; font-size:12.8px; color:#334155; line-height:1.6;">
              <div style="font-size:13px; font-weight:800; color:#0f172a; margin-bottom:6px;">Step 2: Turn ON Pop-Up &amp; Loud Sound (Samsung / Android)</div>
              <div>1. Open <strong>Phone Settings &rarr; Apps &rarr; TDS Attendance &rarr; Notifications</strong>.</div>
              <div>2. Scroll to the bottom and tap <strong>Notification categories</strong>.</div>
              <div>3. Tap the site category (<strong>Sites</strong> / <strong>General</strong> / <strong>Notifications</strong>).</div>
              <div>4. Turn <strong>ON</strong> <strong style="color:#10439f;">Show as pop-up</strong> (or <em>Pop on screen</em>) &amp; <strong>Vibrate</strong>.</div>
              <div>5. Tap <strong>Sound</strong> &rarr; choose <strong>TDS_Attendance_Alarm</strong> (or your loudest alarm ringtone).</div>
              <div style="margin-top:6px; font-size:11.5px; color:#64748b;"><em>Tip: On Samsung, if you don't see "Notification categories", enable Settings &rarr; Notifications &rarr; Advanced settings &rarr; Manage notification categories for each app.</em></div>
          </div>

          <div id="loudSetupIosSteps" style="display:none; background:#f0f9ff; border:1px solid #bae6fd; border-radius:14px; padding:12px 14px; margin-bottom:12px; font-size:12.8px; color:#0c4a6e; line-height:1.6;">
              <div style="font-size:13px; font-weight:800; margin-bottom:6px;">iPhone / iPad Pop-Up &amp; Sound Checklist</div>
              <div>1. Open TDS Attendance from your <strong>Home Screen icon</strong> (not inside the Safari browser tab).</div>
              <div>2. Check the <strong>physical Silent/Mute switch</strong> on the left side of your iPhone — make sure orange is <strong>NOT</strong> showing and volume is up (silent mode makes alerts vibrate-only!).</div>
              <div>3. Open <strong>iPhone Settings &rarr; Notifications &rarr; TDS Attendance</strong>.</div>
              <div>4. Turn <strong>ON</strong> Allow Notifications, Lock Screen, Notification Centre, <strong>Banners</strong>, and <strong>Sounds</strong>.</div>
              <div>5. Tap <strong>Banner Style</strong> and pick <strong>Persistent</strong> so the alert stays popped up on screen until you tap it.</div>
              <div style="margin-top:6px; font-size:11.5px; color:#0369a1;"><em>Note: Apple iOS plays the standard iPhone alert chime when locked and speaks the voice reminder automatically as soon as you tap/open the alert.</em></div>
          </div>

          <!-- Step 3: Real Background Test -->
          <div style="background:#ecfdf5; border:1px solid #a7f3d0; border-radius:14px; padding:12px 14px; margin-bottom:14px;">
              <div style="font-size:13px; font-weight:800; color:#065f46; margin-bottom:4px;">Step 3: Test While App Is Closed (6-Second Countdown)</div>
              <div style="font-size:12px; color:#047857; margin-bottom:10px; line-height:1.45;">
                  Tap the button below, then <strong>immediately press your Home button or lock your screen</strong>. In 6 seconds, your phone will fire a real background alarm!
              </div>
              <div id="loudSetupTestStatus" style="display:none; padding:8px 10px; border-radius:8px; font-size:12.5px; font-weight:700; margin-bottom:8px;"></div>
              <button type="button" id="btnModalBgTest" onclick="sendBackgroundDelayedAlarmTest(true)" style="width:100%; padding:12px; border:none; border-radius:11px; background:linear-gradient(135deg,#059669,#047857); color:#fff; font-size:13.5px; font-weight:800; cursor:pointer; box-shadow:0 6px 16px rgba(5,150,105,0.28);">
                  📲 Send Background Pop-Up Test (6s)
              </button>
          </div>

          <button type="button" onclick="closeLoudAlarmSetupModal()" style="width:100%; padding:10px; border:1px solid #cbd5e1; border-radius:10px; background:#fff; color:#334155; font-size:13px; font-weight:700; cursor:pointer;">
              Done
          </button>
      </div>
  </div>

<?php if ($staff_id): ?>
<script src="/asset/js/face-api.min.js?v=<?php echo $face_api_version; ?>"></script>
<script src="/asset/js/clock-face.js?v=<?php echo $clock_face_version; ?>"></script>
<?php endif; ?>
<?php if ($is_admin): ?>
<script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
<script>
    document.addEventListener("DOMContentLoaded", function() {
        const ctx = document.getElementById('attendanceChart');
        if (ctx) {
            new Chart(ctx, {
                type: 'line',
                data: {
                    labels: <?php echo json_encode($chart_labels); ?>,
                    datasets: [{
                        label: 'Staff Present',
                        data: <?php echo json_encode($chart_data); ?>,
                        borderColor: '#10439f',
                        backgroundColor: 'rgba(16, 67, 159, 0.1)',
                        borderWidth: 3,
                        pointBackgroundColor: '#10439f',
                        pointBorderColor: '#fff',
                        pointRadius: 5,
                        fill: true,
                        tension: 0.4
                    }]
                },
                options: {
                    responsive: true,
                    plugins: { legend: { display: false } },
                    scales: {
                        y: { beginAtZero: true, ticks: { stepSize: 1 } },
                        x: { grid: { display: false } }
                    }
                }
            });
        }
    });
</script>
<?php endif; ?>
<script>
    let video = null;
    let canvas = null;
    let clockBtn = null;
    let currentCoords = null;
    let locationWarmupPromise = null;

    let notificationTimeout = null;
    function showTopNotification(msg, isSuccess = false) {
        const notification = document.getElementById('topNotification');
        if (!notification) return;

        if (notificationTimeout) {
            clearTimeout(notificationTimeout);
        }
        notification.classList.remove('show', 'success', 'error');

        notification.classList.add(isSuccess ? 'success' : 'error');
        notification.innerHTML = (isSuccess ? '<span>✅</span> ' : '<span>⚠️</span> ') + msg;
        
        void notification.offsetWidth; // Force reflow
        notification.classList.add('show');

        notificationTimeout = setTimeout(() => {
            notification.classList.remove('show');
        }, 5000);
    }

    function showApiError(msg) {
        const overlay = document.getElementById('scanningOverlay');
        const cam = document.getElementById('camera-container');
        const result = document.getElementById('apiResult');
        if (overlay) overlay.style.display = 'none';
        if (cam) cam.style.borderColor = '#ef4444';
        if (result) {
            result.style.color = '#ef4444';
            result.innerHTML = '❌ ' + msg;
            setTimeout(() => {
                if (result && result.textContent.startsWith('❌')) result.innerHTML = '';
            }, 5000);
        }
        showTopNotification(msg, false);
    }

    function showApiSuccess(msg) {
        const result = document.getElementById('apiResult');
        if (result) {
            result.style.color = '#10b981';
            result.innerHTML = '✅ ' + msg;
        }
        showTopNotification(msg, true);
    }

    // ── UNIFIED ULTRA-FAST LOCATION ENGINE (Sub-second indoor Wi-Fi/Cell fix + silent GPS upgrade) ──
    const TDSLocation = (() => {
        let cachedCoords = null;
        let cachedAt = 0;
        let watchId = null;
        let watchStopTimer = null;
        let warmupInFlight = null;

        // Hydrate instant 0ms coords from sessionStorage if < 3 mins old
        try {
            const saved = JSON.parse(sessionStorage.getItem('tds_fast_gps') || 'null');
            if (saved && saved.lat && saved.lng && (Date.now() - (saved.ts || 0)) < 180000) {
                cachedCoords = { latitude: saved.lat, longitude: saved.lng, accuracy: saved.acc || 50 };
                cachedAt = saved.ts;
                currentCoords = cachedCoords;
                window._lastCoordTime = cachedAt;
            }
        } catch (_) {}

        function acceptCoords(coords) {
            if (!coords || !coords.latitude || !coords.longitude) return;
            const prevAcc = cachedCoords ? (cachedCoords.accuracy || 9999) : 9999;
            const newAcc = coords.accuracy || 9999;
            const isStale = (Date.now() - cachedAt) > 25000;
            // Accept immediately if first fix, stale, or more accurate than current fix
            if (!cachedCoords || isStale || newAcc <= prevAcc + 15) {
                cachedCoords = { latitude: coords.latitude, longitude: coords.longitude, accuracy: newAcc };
                cachedAt = Date.now();
                currentCoords = cachedCoords;
                window._lastCoordTime = cachedAt;
                try {
                    sessionStorage.setItem('tds_fast_gps', JSON.stringify({
                        lat: cachedCoords.latitude, lng: cachedCoords.longitude, acc: newAcc, ts: cachedAt
                    }));
                } catch (_) {}
                updateGeoStatusText(cachedCoords);
                if (typeof onFastLocationUpdate === 'function') {
                    onFastLocationUpdate(cachedCoords);
                }
            }
            // Stop high-accuracy GPS watch as soon as we have a pinpoint fix (< 45m) to save battery
            if (watchId !== null && newAcc > 0 && newAcc <= 45) {
                stopWatch();
            }
        }

        function stopWatch() {
            if (watchId !== null && navigator.geolocation) {
                try { navigator.geolocation.clearWatch(watchId); } catch (_) {}
                watchId = null;
            }
            if (watchStopTimer) { clearTimeout(watchStopTimer); watchStopTimer = null; }
        }

        function warmup() {
            if (!navigator.geolocation) return Promise.resolve(null);
            if (cachedCoords && (Date.now() - cachedAt) < 45000) {
                updateGeoStatusText(cachedCoords);
                return Promise.resolve({ coords: cachedCoords });
            }
            if (warmupInFlight) return warmupInFlight;

            // Start silent high-accuracy background refinement (auto-stops after 10s or <45m fix)
            if (watchId === null) {
                try {
                    watchId = navigator.geolocation.watchPosition(
                        (pos) => acceptCoords(pos.coords),
                        () => {},
                        { enableHighAccuracy: true, maximumAge: 60000, timeout: 10000 }
                    );
                    watchStopTimer = setTimeout(stopWatch, 10000);
                } catch (_) {}
            }

            // Race instant Wi-Fi/Cell fused fix (~150-300ms indoors!) so phone NEVER stalls 8s waiting on satellites
            warmupInFlight = new Promise((resolve) => {
                let done = false;
                const finish = (pos) => {
                    if (done) return;
                    done = true;
                    warmupInFlight = null;
                    if (pos && pos.coords) acceptCoords(pos.coords);
                    resolve(pos || (cachedCoords ? { coords: cachedCoords } : null));
                };

                navigator.geolocation.getCurrentPosition(
                    (pos) => finish(pos),
                    () => {
                        navigator.geolocation.getCurrentPosition(
                            (p2) => finish(p2),
                            () => finish(null),
                            { enableHighAccuracy: true, timeout: 4500, maximumAge: 180000 }
                        );
                    },
                    { enableHighAccuracy: false, timeout: 2200, maximumAge: 180000 }
                );
            });
            return warmupInFlight;
        }

        async function getFastPosition(maxWaitMs = 2500) {
            if (cachedCoords && (Date.now() - cachedAt) < 180000) {
                return { coords: cachedCoords };
            }
            const res = await Promise.race([
                warmup(),
                new Promise((resolve) => setTimeout(() => resolve(cachedCoords ? { coords: cachedCoords } : null), maxWaitMs))
            ]);
            if (res && res.coords) return res;
            if (cachedCoords) return { coords: cachedCoords };
            return getPosition({ enableHighAccuracy: false, timeout: 3000, maximumAge: 180000 }).then((p) => {
                acceptCoords(p.coords);
                return p;
            });
        }

        function getCached(ttlMs = 180000) {
            return (cachedCoords && (Date.now() - cachedAt) < ttlMs) ? cachedCoords : null;
        }

        return { warmup, getFastPosition, getCached, acceptCoords, stopWatch };
    })();
    window.TDSLocation = TDSLocation;

    function getPosition(options) {
        return new Promise((resolve, reject) => {
            if (!navigator.geolocation) {
                reject(new Error('Geolocation not supported on this device'));
                return;
            }
            navigator.geolocation.getCurrentPosition(resolve, reject, options);
        });
    }

    function warmupLocation() {
        locationWarmupPromise = TDSLocation.warmup();
        return locationWarmupPromise;
    }

    async function getBestPosition() {
        return TDSLocation.getFastPosition(2400);
    }

    async function updateGeoStatusText(coords) {
        const geoBox = document.getElementById('gpsCoordsBox');
        const geoText = document.getElementById('liveGpsText');
        if (geoBox && geoText && coords) {
            geoBox.style.display = 'block';
            geoText.innerHTML = `Lat: ${coords.latitude.toFixed(6)}, Lng: ${coords.longitude.toFixed(6)}<br>Accuracy: ±${Math.round(coords.accuracy || 0)}m`;
        }
        const geoStatus = document.getElementById('geoStatus');
        if (geoStatus) {
            geoStatus.innerHTML = coords ? '📍 Location detected ✓' : '📍 Waiting for location permission...';
            geoStatus.style.color = coords ? '#10b981' : '';
        }

        if (coords && !window._autoDetectedBranch) {
            window._autoDetectedBranch = true;
            try {
                const fd = new FormData();
                fd.append('lat', coords.latitude);
                fd.append('lng', coords.longitude);
                const resp = await fetch('/api/check_location.php', { method: 'POST', body: fd, credentials: 'same-origin' });
                const data = await resp.json();
                if (data.status === 'success') {
                    if (geoStatus) {
                        geoStatus.innerHTML = `📍 Auto-detected at branch: <strong>${data.branch}</strong>`;
                        geoStatus.style.color = '#10b981';
                    }
                    const regBtn = document.getElementById('registerLocBtn');
                    if (regBtn) regBtn.style.display = 'none';
                    
                    const helperText = regBtn ? regBtn.nextElementSibling : null;
                    if (helperText && helperText.tagName.toLowerCase() === 'p') {
                        helperText.style.display = 'none';
                    }
                }
            } catch (e) {}
        }
    }

    async function prepareFaceRecognition() {
        const statusEl = document.getElementById('faceStatus');
        const cameraContainer = document.getElementById('camera-container');
        if (!statusEl || typeof ClockFace === 'undefined') {
            throw new Error('Face verification library not available.');
        }

        statusEl.innerHTML = '⚡ Loading face recognition…';
        const sid = (typeof STAFF_ID !== 'undefined' && STAFF_ID) ? STAFF_ID : '';

        // Start loading AI models immediately (50ms from permanent sw.js cache on repeat visits!)
        const modelsPromise = ClockFace.loadModels();

        const onLiveFaceState = (state) => {
            if (!statusEl) return;
            if (state === 'verified') {
                statusEl.innerHTML = '✅ <strong style="color:#10b981;">Face verified — tap Clock In / Out now!</strong>';
            } else if (state === 'mismatch') {
                statusEl.innerHTML = '⚠️ <span style="color:#d97706;">Face does not match profile — center your face in good light.</span>';
            } else {
                statusEl.innerHTML = '✅ Face recognition ready. Look squarely at the camera.';
            }
        };

        // FAST-PATH: If this staff member's 128-float face descriptor is already cached locally,
        // become ready immediately once models load — refresh profile photo silently in background!
        if (sid && typeof ClockFace.loadCachedDescriptorForStaff === 'function' && ClockFace.loadCachedDescriptorForStaff(sid)) {
            await modelsPromise;
            if (typeof currentClockMode === 'undefined' || currentClockMode === 'face') {
                await ClockFace.startLiveDetection(video, cameraContainer, onLiveFaceState);
            }
            statusEl.innerHTML = '✅ Face recognition ready. Look squarely at the camera.';

            // Silent background sync in case Admin updated this staff's profile photo
            fetch('/api/staff_profile.php', { credentials: 'same-origin', cache: 'no-store' })
                .then((r) => (r.ok ? r.json() : null))
                .then((d) => {
                    if (d && d.status === 'success' && d.photo) {
                        ClockFace.loadProfilePhoto(d.photo, sid).catch(() => {});
                    }
                })
                .catch(() => {});
            return true;
        }

        // First-time load on this device: fetch profile photo & load AI models IN PARALLEL (2x faster!)
        const [profileData] = await Promise.all([
            fetch('/api/staff_profile.php', { credentials: 'same-origin', cache: 'no-store' }).then((r) => r.json()),
            modelsPromise
        ]);

        if (!profileData || profileData.status !== 'success' || !profileData.photo) {
            throw new Error((profileData && profileData.message) || 'Your profile photo is missing. Please contact admin.');
        }

        statusEl.innerHTML = '🔄 Preparing your face profile…';
        await ClockFace.loadProfilePhoto(profileData.photo, sid);
        if (typeof currentClockMode === 'undefined' || currentClockMode === 'face') {
            await ClockFace.startLiveDetection(video, cameraContainer, onLiveFaceState);
        }

        statusEl.innerHTML = '✅ Face recognition ready. Look squarely at the camera.';
        return true;
    }

    async function registerMyClockLocation() {
        if (!navigator.geolocation) {
            alert('GPS not supported on this device');
            return;
        }

        try {
            const pos = await getBestPosition();
            const lat = pos.coords.latitude;
            const lng = pos.coords.longitude;

            const formData = new FormData();
            formData.append('lat', lat);
            formData.append('lng', lng);
            formData.append('sync_branch', '1');

            const resp = await fetch('/api/register_clock_location.php', {
                method: 'POST',
                body: formData,
                credentials: 'same-origin'
            });
            const data = await resp.json();

            if (data.status === 'success') {
                alert('✅ ' + data.message);
                if (data.branch_updated) {
                    alert(`📍 Branch "${data.branch_updated}" GPS updated to your current location!`);
                }
                location.reload();
            } else {
                alert('❌ ' + (data.message || 'Registration failed'));
            }
        } catch (err) {
            alert('GPS error: ' + err.message);
        }
    }

    async function processClocking(action) {
        if (typeof CLOCKING_PAUSED !== 'undefined' && CLOCKING_PAUSED) {
            showApiError('Attendance clocking is currently paused (Company Holiday or Staff On Leave).');
            return;
        }
        if (window.TDSAudio) {
            try { TDSAudio.unlock(); } catch(_) {}
        }

        // ── 7 PM Client-side cutoff ─────────────────────────────────
        const nowHour = new Date().getHours();
        if (nowHour >= 19) {
            showApiError('⏰ Clock-in and clock-out are disabled after 7:00 PM. Please contact your admin if you need assistance.');
            return;
        }

        if (typeof ClockFace === 'undefined') {
            showApiError('Face verification not loaded. Refresh the page.');
            return;
        }
        if (!ClockFace.isReady()) {
            showApiError('Face recognition is still loading. Please wait a moment.');
            return;
        }

        const overlay = document.getElementById('scanningOverlay');
        const cameraContainer = document.getElementById('camera-container');
        const btn = document.getElementById('clockBtn');
        if (!btn || !video || !canvas) return;

        overlay.style.display = 'block';
        cameraContainer.style.borderColor = '#3b82f6';
        btn.disabled = true;
        const originalText = btn.innerHTML;
        btn.innerHTML = 'Verifying face…';

        // Pause background detection to dedicate 100% CPU to clocking
        if (typeof ClockFace !== 'undefined' && ClockFace.stopLiveDetection) {
            ClockFace.stopLiveDetection();
        }

        let posResult;
        let faceResult;

        const [posSettled, faceSettled] = await Promise.allSettled([
            getBestPosition(),
            ClockFace.verifyVideoFace(video)
        ]);

        if (posSettled.status === 'fulfilled') {
            posResult = posSettled.value;
        } else {
            showApiError('GPS failed: ' + (posSettled.reason?.message || 'Please enable location access'));
            btn.disabled = false;
            btn.innerHTML = originalText;
            overlay.style.display = 'none';
            return;
        }

        if (faceSettled.status === 'fulfilled') {
            faceResult = faceSettled.value;
        } else {
            showApiError(faceSettled.reason?.message || 'Face verification failed.');
            btn.disabled = false;
            btn.innerHTML = originalText;
            overlay.style.display = 'none';
            return;
        }

        if (!faceResult.match) {
            showApiError(faceResult.message || 'Face does not match your profile photo.');
            btn.disabled = false;
            btn.innerHTML = originalText;
            overlay.style.display = 'none';
            setTimeout(() => { cameraContainer.style.borderColor = '#e2e8f0'; }, 2000);
            return;
        }

        const ctx = canvas.getContext('2d');
        canvas.width = 240;
        canvas.height = 180;
        ctx.drawImage(video, 0, 0, 240, 180);
        const photoData = canvas.toDataURL('image/jpeg', 0.55);

        btn.innerHTML = 'Saving attendance…';

        const formData = new FormData();
        formData.append('action', action);
        formData.append('lat', posResult.coords.latitude);
        formData.append('lng', posResult.coords.longitude);
        formData.append('gps_accuracy', String(posResult.coords.accuracy || 0));
        formData.append('photo', photoData);
        formData.append('face_verified', '1');
        formData.append('face_distance', String(faceResult.distance));
        formData.append('selected_mode', currentSelectedWorkMode);

        const taskInput = document.getElementById('wfhTaskInput');
        if (taskInput && taskInput.value.trim()) {
            formData.append('task', taskInput.value.trim());
        }

        const controller = new AbortController();
        const timeoutId = setTimeout(() => controller.abort(), 30000);

        const slowWebTimer = setTimeout(() => {
            if (btn) btn.innerHTML = '📡 Slow connection… processing, do not tap…';
        }, 2500);

        try {
            const res = await fetch('/api/web_clock.php', {
                method: 'POST',
                body: formData,
                signal: controller.signal,
                credentials: 'same-origin'
            });
            clearTimeout(timeoutId);
            clearTimeout(slowWebTimer);

            const text = await res.text();
            let data;
            try {
                data = JSON.parse(text);
            } catch {
                throw new Error('Server returned an invalid response. Try again.');
            }

            overlay.style.display = 'none';
            if (data.status === 'success') {
                cameraContainer.style.borderColor = '#10b981';
                showApiSuccess(data.message);
                btn.innerHTML = 'Verified!';
                if (window.TDSAudio) {
                    if (action === 'clock_out' || (data.message && data.message.toLowerCase().includes('out'))) {
                        TDSAudio.playClockOut();
                        if (typeof clearSystemAlarmNotifications === 'function') clearSystemAlarmNotifications();
                    } else {
                        TDSAudio.playClockIn();
                        if (typeof clearSystemAlarmNotifications === 'function') clearSystemAlarmNotifications('clock_in');
                    }
                } else if (typeof clearSystemAlarmNotifications === 'function') {
                    clearSystemAlarmNotifications();
                }
                setTimeout(() => location.reload(), 1500);
            } else if (data.status === 'warning') {
                cameraContainer.style.borderColor = '#f59e0b';
                showApiError(data.message);
                btn.disabled = false;
                btn.innerHTML = originalText;
                if (window.TDSAudio) TDSAudio.playSuccess();
                setTimeout(() => { cameraContainer.style.borderColor = '#e2e8f0'; }, 3000);
            } else {
                let errMsg = data.message || 'Verification failed.';
                if (data.debug && data.debug.dist) {
                    errMsg += ' Distance: ' + data.debug.dist + 'm';
                }
                showApiError(errMsg);
                btn.disabled = false;
                btn.innerHTML = originalText;
                setTimeout(() => { cameraContainer.style.borderColor = '#e2e8f0'; }, 2000);
            }
        } catch (err) {
            clearTimeout(timeoutId);
            const msg = err.name === 'AbortError'
                ? 'Request timed out. Check your connection.'
                : (err.message || 'Network error. Please try again.');
            showApiError(msg);
            btn.disabled = false;
            btn.innerHTML = originalText;
            overlay.style.display = 'none';
        }
    }

    function filterTable() {
        const input = document.getElementById("staffSearch");
        if (!input) return;
        const filter = input.value.trim().toUpperCase();
        const table = document.getElementById("attendanceTable");
        if (!table) return;
        const rows = table.getElementsByTagName("tr");
        let visibleCount = 0;
        for (let i = 1; i < rows.length; i++) {
            if (!filter) { rows[i].style.display = ""; visibleCount++; continue; }
            let found = false;
            // Check branch attribute first (fast branch-level search)
            const branchAttr = (rows[i].getAttribute('data-branch') || '').toUpperCase();
            if (branchAttr && branchAttr.indexOf(filter) > -1) { found = true; }
            // Also search all cells
            if (!found) {
                const tds = rows[i].getElementsByTagName("td");
                for (let j = 0; j < tds.length; j++) {
                    if (tds[j] && tds[j].textContent.toUpperCase().indexOf(filter) > -1) { found = true; break; }
                }
            }
            rows[i].style.display = found ? "" : "none";
            if (found) visibleCount++;
        }
        // Update search hint
        const hint = document.querySelector('.search-hint');
        const countEl = document.getElementById('attLogCount');
        const totalRows = rows.length - 1;
        if (hint && filter) {
            hint.textContent = `\uD83D\uDD0E Showing ${visibleCount} result${visibleCount !== 1 ? 's' : ''} for "${input.value}"`;
        } else if (hint) {
            hint.textContent = '\uD83D\uDCA1 e.g. type Miss Dalemo or Head Office to filter that branch';
        }
        if (countEl) {
            countEl.textContent = `Showing ${visibleCount} of ${totalRows} records`;
        }
    }

    // ── Toggle Attendance Log Panel ─────────────────────────────────
    function toggleAttLog() {
        const body    = document.getElementById('attLogBody');
        const chevron = document.getElementById('attLogChevron');
        const btn     = document.getElementById('attLogToggle');
        if (!body) return;
        const panel   = body.closest('.att-log-panel');
        const inner   = body.querySelector('.att-log-body-inner');
        if (body) body.scrollLeft = 0;
        if (inner) inner.scrollLeft = 0;
        if (panel) panel.scrollLeft = 0;

        const isOpen = body.classList.contains('open');
        if (isOpen) {
            body.classList.remove('open');
            if (chevron) chevron.classList.remove('open');
            if (btn) btn.setAttribute('aria-expanded', 'false');
        } else {
            body.classList.add('open');
            if (chevron) chevron.classList.add('open');
            if (btn) btn.setAttribute('aria-expanded', 'true');
            // Auto-focus search when opening safely without horizontal scrolling
            setTimeout(() => {
                if (body) body.scrollLeft = 0;
                if (inner) inner.scrollLeft = 0;
                if (panel) panel.scrollLeft = 0;
                const s = document.getElementById('staffSearch');
                if (s) {
                    try {
                        s.focus({ preventScroll: true });
                    } catch (e) {
                        s.focus();
                    }
                }
            }, 460);
        }
    }

    // ── Admin Broadcast ──────────────────────────────────────────────
    async function sendBroadcast() {
        const target  = document.getElementById('broadcastTarget')?.value || 'all';
        const message = document.getElementById('broadcastMsg')?.value?.trim();
        const status  = document.getElementById('broadcastStatus');
        const btn     = document.getElementById('broadcastSendBtn');
        if (!message) {
            if (status) { status.style.color = '#ef4444'; status.textContent = '⚠️ Please type a message first.'; }
            return;
        }
        if (btn) btn.disabled = true;
        if (status) { status.style.color = '#7c3aed'; status.textContent = '⏳ Sending…'; }
        try {
            const fd = new FormData();
            fd.append('action',  'send');
            fd.append('message', message);
            fd.append('target',  target);
            const res  = await fetch('/api/notifications.php', { method: 'POST', body: fd, credentials: 'same-origin' });
            const data = await res.json();
            if (data.status === 'success') {
                if (status) { status.style.color = '#10b981'; status.textContent = '✅ Notification sent successfully!'; }
                document.getElementById('broadcastMsg').value = '';
                setTimeout(() => { if (status) status.textContent = ''; }, 4000);
            } else {
                if (status) { status.style.color = '#ef4444'; status.textContent = '❌ ' + (data.message || 'Failed to send'); }
            }
        } catch(e) {
            if (status) { status.style.color = '#ef4444'; status.textContent = '❌ Network error. Try again.'; }
        } finally {
            if (btn) btn.disabled = false;
        }
    }

    // ── Staff Notification Poller ───────────────────────────────────
    let _pendingNotifs = [];
    let _notifIndex    = 0;
    let _currentNotifId = null;

    async function pollAdminNotifications() {
        try {
            const res  = await fetch('/api/notifications.php?action=fetch', { credentials: 'same-origin' });
            const data = await res.json();
            if (data.status === 'success' && Array.isArray(data.notifications) && data.notifications.length > 0) {
                _pendingNotifs = data.notifications;
                _notifIndex    = 0;
                showNextNotif();
            }
        } catch (_) {}
    }

    function showNextNotif() {
        if (_notifIndex >= _pendingNotifs.length) return;
        const n = _pendingNotifs[_notifIndex];
        _currentNotifId = n.id;
        const toast   = document.getElementById('adminNotifToast');
        const msgEl   = document.getElementById('adminNotifMsg');
        const metaEl  = document.getElementById('adminNotifMeta');
        if (!toast || !msgEl) return;
        msgEl.textContent  = n.message;
        if (metaEl) metaEl.textContent = 'From ' + n.created_by + ' · ' + n.created_at;
        toast.classList.add('show');
        // Auto-dismiss after 30 seconds then show next
        setTimeout(() => { dismissAdminNotif(); }, 30000);
    }

    function dismissAdminNotif() {
        const toast = document.getElementById('adminNotifToast');
        if (toast) toast.classList.remove('show');
        if (_currentNotifId) {
            const fd = new FormData();
            fd.append('action', 'dismiss');
            fd.append('id', _currentNotifId);
            fetch('/api/notifications.php', { method: 'POST', body: fd, credentials: 'same-origin' }).catch(() => {});
            _currentNotifId = null;
        }
        _notifIndex++;
        setTimeout(() => { showNextNotif(); }, 600);
    }

    // ── Field Work Comment Submission (Staff) ───────────────────────
    async function submitFieldWorkComment() {
        const msg = document.getElementById('fieldWorkMsg');
        const btn = document.getElementById('fieldWorkBtn');
        const status = document.getElementById('fieldWorkStatus');
        if (!msg || !msg.value.trim()) {
            if (status) { status.style.color = '#ef4444'; status.textContent = '⚠️ Please type your field work note first.'; }
            return;
        }
        if (btn) btn.disabled = true;
        if (status) { status.style.color = '#7c3aed'; status.textContent = '⏳ Submitting...'; }
        try {
            const fd = new FormData();
            fd.append('action', 'submit');
            fd.append('comment', msg.value.trim());
            const res = await fetch('/api/field_work_comment.php', { method: 'POST', body: fd, credentials: 'same-origin' });
            const data = await res.json();
            if (data.status === 'success') {
                if (status) { status.style.color = '#10b981'; status.textContent = '✅ ' + data.message; }
                msg.value = '';
                updateFieldWorkCharCount(msg);
                showTopNotification('Comment submitted to report successfully!', true);
            } else {
                if (status) { status.style.color = '#ef4444'; status.textContent = '❌ ' + (data.message || 'Failed.'); }
            }
        } catch(e) {
            if (status) { status.style.color = '#ef4444'; status.textContent = '❌ Network error. Try again.'; }
        } finally {
            if (btn) btn.disabled = false;
        }
    }

    // ── Admin: Load Field Work Comments ────────────────────────────
    async function loadFieldWorkComments(filter) {
        const list = document.getElementById('fwCommentsList');
        if (!list) return;
        list.innerHTML = '<div style="text-align:center;padding:20px;color:#78350f;font-weight:600;">⏳ Loading...</div>';
        try {
            const res = await fetch('/api/field_work_comment.php?action=fetch&filter=' + encodeURIComponent(filter), { credentials: 'same-origin' });
            const data = await res.json();
            if (data.status === 'success') {
                if (!data.comments || data.comments.length === 0) {
                    list.innerHTML = '<div style="text-align:center;color:#78350f;font-weight:600;padding:20px;opacity:0.7;">No field work messages found.</div>';
                    return;
                }
                list.innerHTML = data.comments.map(fw => `
                    <div class="fw-comment-card" data-id="${fw.id}"
                        style="background:white;border-radius:16px;padding:16px 20px;margin-bottom:12px;border-left:4px solid ${fw.is_read == 1 ? '#fbbf24' : '#ef4444'};box-shadow:0 4px 12px rgba(0,0,0,0.06);display:flex;align-items:flex-start;gap:14px;justify-content:space-between;flex-wrap:wrap;">
                        <div style="flex:1;min-width:200px;">
                            <div style="display:flex;align-items:center;gap:8px;margin-bottom:6px;flex-wrap:wrap;">
                                <strong style="font-size:15px;color:#1e293b;">${fw.full_name || 'Unknown'}</strong>
                                <span style="font-size:11px;font-weight:700;background:rgba(16,67,159,0.06);color:#10439f;padding:2px 8px;border-radius:99px;">${fw.branch || 'No Branch'}</span>
                                <span style="font-size:11px;font-weight:700;background:${fw.is_read == 1 ? '#f0fdf4' : '#fef2f2'};color:${fw.is_read == 1 ? '#166534' : '#ef4444'};padding:2px 8px;border-radius:99px;">${fw.is_read == 1 ? 'READ' : 'UNREAD'}</span>
                            </div>
                            <p style="margin:0;color:#334155;font-size:14px;line-height:1.6;">${fw.comment.replace(/\n/g,'<br>')}</p>
                            <div style="font-size:11px;color:#94a3b8;font-weight:600;margin-top:8px;">${new Date(fw.created_at).toLocaleString()}</div>
                        </div>
                        ${fw.is_read == 0 ? `<button onclick="markFwRead(${fw.id}, this)" style="padding:8px 14px;border:none;border-radius:10px;background:#10b981;color:white;font-weight:700;font-size:12px;cursor:pointer;white-space:nowrap;flex-shrink:0;">✓ Mark Read</button>` : ''}
                    </div>
                `).join('');
            } else {
                list.innerHTML = '<div style="color:#ef4444;text-align:center;padding:20px;">Failed to load: ' + (data.message || '') + '</div>';
            }
        } catch(e) {
            list.innerHTML = '<div style="color:#ef4444;text-align:center;padding:20px;">Network error.</div>';
        }
    }

    async function markFwRead(id, btn) {
        if (btn) btn.disabled = true;
        const fd = new FormData();
        fd.append('action', 'mark_read');
        fd.append('id', id);
        await fetch('/api/field_work_comment.php', { method: 'POST', body: fd, credentials: 'same-origin' }).catch(()=>{});
        // Update UI
        const card = document.querySelector(`.fw-comment-card[data-id="${id}"]`);
        if (card) {
            card.style.borderLeftColor = '#fbbf24';
            const badges = card.querySelectorAll('span');
            badges.forEach(s => { if (s.textContent.trim() === 'UNREAD') { s.textContent = 'READ'; s.style.background='#f0fdf4'; s.style.color='#166534'; } });
            if (btn) btn.remove();
        }
    }

    async function markAllFwRead() {
        const fd = new FormData();
        fd.append('action', 'mark_all_read');
        await fetch('/api/field_work_comment.php', { method: 'POST', body: fd, credentials: 'same-origin' }).catch(()=>{});
        loadFieldWorkComments('today');
    }

    // ── Admin: Audit Trail ──────────────────────────────────────────
    function toggleAuditLog() {
        const body    = document.getElementById('auditLogBody');
        const chevron = document.getElementById('auditLogChevron');
        const btn     = document.getElementById('auditLogToggle');
        if (!body) return;
        const isOpen = body.classList.contains('open');
        if (isOpen) {
            body.classList.remove('open');
            if (chevron) chevron.classList.remove('open');
            if (btn) btn.setAttribute('aria-expanded', 'false');
        } else {
            body.classList.add('open');
            if (chevron) chevron.classList.add('open');
            if (btn) btn.setAttribute('aria-expanded', 'true');
            loadAuditLog('today');
        }
    }

    const EVENT_ICONS = {
        'clock_in': '✅', 'clock_out': '🏁', 'blocked_after_6pm': '⏰', 'blocked_after_7pm': '⏰',
        'location_rejected': '📍', 'face_rejected': '❌', 'field_work_comment': '🏃',
        'default': '📋'
    };
    const EVENT_COLORS = {
        'clock_in': '#10b981', 'clock_out': '#3b82f6', 'blocked_after_6pm': '#f59e0b', 'blocked_after_7pm': '#f59e0b',
        'location_rejected': '#ef4444', 'face_rejected': '#ef4444', 'field_work_comment': '#f59e0b',
        'default': '#64748b'
    };

    async function loadAuditLog(filter) {
        const content = document.getElementById('auditLogContent');
        if (!content) return;
        content.innerHTML = '<div style="text-align:center;padding:20px;color:var(--text-muted);">⏳ Loading audit trail...</div>';

        const body = document.getElementById('auditLogBody');
        if (body && !body.classList.contains('open')) {
            body.classList.add('open');
            const chevron = document.getElementById('auditLogChevron');
            if (chevron) chevron.classList.add('open');
        }

        try {
            const res = await fetch('/api/audit_log.php?action=fetch&filter=' + encodeURIComponent(filter) + '&limit=100', { credentials: 'same-origin' });
            const data = await res.json();
            if (data.status === 'success') {
                if (!data.logs || data.logs.length === 0) {
                    content.innerHTML = '<div style="text-align:center;padding:20px;color:var(--text-muted);">No audit records found for this period.</div>';
                    return;
                }
                content.innerHTML = `
                    <div style="overflow-x:auto;">
                    <table style="width:100%;border-collapse:collapse;font-size:13px;">
                        <thead>
                            <tr style="background:#f8fafc;">
                                <th style="padding:10px 14px;text-align:left;font-weight:700;color:#64748b;font-size:11px;text-transform:uppercase;border-bottom:1px solid #e2e8f0;">Event</th>
                                <th style="padding:10px 14px;text-align:left;font-weight:700;color:#64748b;font-size:11px;text-transform:uppercase;border-bottom:1px solid #e2e8f0;">Staff</th>
                                <th style="padding:10px 14px;text-align:left;font-weight:700;color:#64748b;font-size:11px;text-transform:uppercase;border-bottom:1px solid #e2e8f0;">Detail</th>
                                <th style="padding:10px 14px;text-align:left;font-weight:700;color:#64748b;font-size:11px;text-transform:uppercase;border-bottom:1px solid #e2e8f0;">Time</th>
                                <th style="padding:10px 14px;text-align:left;font-weight:700;color:#64748b;font-size:11px;text-transform:uppercase;border-bottom:1px solid #e2e8f0;">IP</th>
                            </tr>
                        </thead>
                        <tbody>
                            ${data.logs.map((log, i) => {
                                const icon  = EVENT_ICONS[log.event_type] || EVENT_ICONS['default'];
                                const color = EVENT_COLORS[log.event_type] || EVENT_COLORS['default'];
                                const rowBg = i % 2 === 0 ? '' : 'background:#fafbff;';
                                return `<tr style="${rowBg}">
                                    <td style="padding:10px 14px;border-bottom:1px solid #f1f5f9;">
                                        <span style="background:${color}22;color:${color};padding:3px 9px;border-radius:99px;font-size:11px;font-weight:700;white-space:nowrap;">${icon} ${log.event_type.replace(/_/g,' ')}</span>
                                    </td>
                                    <td style="padding:10px 14px;border-bottom:1px solid #f1f5f9;font-weight:600;">
                                        ${log.full_name || ''} <span style="color:#94a3b8;font-size:11px;">(${log.staff_id || '-'})</span>
                                    </td>
                                    <td style="padding:10px 14px;border-bottom:1px solid #f1f5f9;color:#475569;max-width:260px;word-break:break-word;">${log.event_detail || '-'}</td>
                                    <td style="padding:10px 14px;border-bottom:1px solid #f1f5f9;color:#64748b;white-space:nowrap;">${new Date(log.created_at).toLocaleString()}</td>
                                    <td style="padding:10px 14px;border-bottom:1px solid #f1f5f9;color:#94a3b8;font-size:11px;">${log.ip_address || '-'}</td>
                                </tr>`;
                            }).join('')}
                        </tbody>
                    </table>
                    </div>
                    <div style="font-size:12px;color:#94a3b8;font-weight:600;text-align:right;margin-top:8px;padding-right:14px;">
                        Showing ${data.logs.length} records ${filter === 'today' ? 'for today' : '(all time)'}
                    </div>
                `;
            } else {
                content.innerHTML = '<div style="color:#ef4444;text-align:center;padding:20px;">' + (data.message || 'Failed to load audit trail') + '</div>';
            }
        } catch(e) {
            content.innerHTML = '<div style="color:#ef4444;text-align:center;padding:20px;">Network error loading audit trail.</div>';
        }
    }

    function showFull(src) { window.open(src, '_blank'); }
    
    function updateClock() {
        const now = new Date();
        
        let h = now.getHours();
        let m = now.getMinutes();
        let s = now.getSeconds();
        const ampm = h >= 12 ? 'PM' : 'AM';
        h = h % 12;
        h = h ? h : 12;
        
        m = m < 10 ? '0' + m : m;
        s = s < 10 ? '0' + s : s;
        
        const liveTime = document.getElementById('liveTime');
        const liveAmPm = document.getElementById('liveAmPm');
        if(liveTime) liveTime.textContent = h + ':' + m + ':' + s;
        if(liveAmPm) liveAmPm.textContent = ampm;
        
        const days = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];
        const months = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
        
        const liveDayName = document.getElementById('liveDayName');
        const liveDateStr = document.getElementById('liveDateStr');
        
        if(liveDayName) liveDayName.textContent = days[now.getDay()];
        if(liveDateStr) liveDateStr.textContent = months[now.getMonth()] + ' ' + now.getDate() + ', ' + now.getFullYear();
    }
    
    async function init() {
        video = document.getElementById('video');
        canvas = document.getElementById('canvas');
        clockBtn = document.getElementById('clockBtn');
        const faceStatus = document.getElementById('faceStatus');

        if (!video) return;

        // If clocking is paused (Holiday Mode or Staff On Leave), skip camera & face AI to save battery/RAM
        if (typeof CLOCKING_PAUSED !== 'undefined' && CLOCKING_PAUSED) {
            if (faceStatus) faceStatus.innerHTML = '⏸️ Camera & clocking paused during Holiday / Leave.';
            return;
        }

        // Start location detection IMMEDIATELY in parallel with camera startup (saves ~1 second!)
        warmupLocation();

        try {
            if (faceStatus) faceStatus.innerHTML = '🔄 Starting camera...';

            const stream = await navigator.mediaDevices.getUserMedia({
                video: {
                    facingMode: 'user',
                    width: { ideal: 480 },
                    height: { ideal: 360 }
                },
                audio: false
            });
            video.srcObject = stream;
            await video.play();

            const success = await prepareFaceRecognition();
            if (success && clockBtn && !clockBtn.hasAttribute('data-prevent-enable')) {
                clockBtn.disabled = false;
            }
        } catch (err) {
            console.error('Camera error:', err);
            if (faceStatus) {
                faceStatus.innerHTML = err && err.message
                    ? '❌ ' + err.message
                    : '❌ Camera access denied. Please allow camera access.';
            }
        }
    }
    
    const timeToday = "<?php echo formatHours($th_today); ?>";
    const timeYest = "<?php echo formatHours($th_yest); ?>";
    let showingToday = true;
    
    function toggleDayTracked() {
        const label = document.getElementById('timeTrackedLabel');
        const val = document.getElementById('timeTrackedValue');
        const icon = document.getElementById('timeTrackedIcon');
        
        if (showingToday) {
            label.textContent = "Yesterday";
            val.textContent = timeYest;
            if(icon) icon.innerHTML = '<path fill-rule="evenodd" d="M4.646 1.646a.5.5 0 0 1 .708 0l6 6a.5.5 0 0 1 0 .708l-6 6a.5.5 0 0 1-.708-.708L10.293 8 4.646 2.354a.5.5 0 0 1 0-.708z"/>';
            showingToday = false;
        } else {
            label.textContent = "Today";
            val.textContent = timeToday;
            if(icon) icon.innerHTML = '<path fill-rule="evenodd" d="M11.354 1.646a.5.5 0 0 1 0 .708L5.707 8l5.647 5.646a.5.5 0 0 1-.708.708l-6-6a.5.5 0 0 1 0-.708l6-6a.5.5 0 0 1 .708 0z"/>';
            showingToday = true;
        }
    }
    
    document.addEventListener('DOMContentLoaded', function() {
        updateClock();
        setInterval(updateClock, 1000);
        <?php if ($staff_id): ?>
        init();
        <?php endif; ?>
        // Poll for admin notifications every 30 seconds
        pollAdminNotifications();
        setInterval(pollAdminNotifications, 30000);
    });
</script>
<!-- Inbox Modal -->
<div class="dashboard-modal-overlay" id="inboxModalOverlay" onclick="if(event.target===this) toggleInboxModal()">
    <div class="dashboard-modal">
        <div class="dashboard-modal-header">
            <div class="dashboard-modal-title">Notifications Inbox</div>
            <div class="dashboard-modal-close" onclick="toggleInboxModal()">✕</div>
        </div>
        <div class="dashboard-modal-body">
            <div id="inboxLoading" style="padding: 40px; text-align: center; color: var(--text-muted);">
                ⏳ Loading notifications...
            </div>
            <ul class="dashboard-modal-list" id="inboxList" style="display: none;">
            </ul>
        </div>
    </div>
</div>

<script>
    function toggleInboxModal() {
        const overlay = document.getElementById('inboxModalOverlay');
        if (overlay.classList.contains('show')) {
            overlay.classList.remove('show');
        } else {
            overlay.classList.add('show');
            loadInbox();
        }
    }

    function loadInbox() {
        const list = document.getElementById('inboxList');
        const loading = document.getElementById('inboxLoading');
        const badge = document.getElementById('inboxBadge');
        
        list.style.display = 'none';
        loading.style.display = 'block';
        
        fetch('/api/notifications.php?action=fetch_inbox', { credentials: 'same-origin' })
            .then(r => r.json())
            .then(res => {
                loading.style.display = 'none';
                if (res.status === 'success' && res.notifications) {
                    list.innerHTML = '';
                    if (res.notifications.length === 0) {
                        list.innerHTML = '<li style="justify-content:center;color:var(--text-muted);padding:30px;">No notifications found.</li>';
                    } else {
                        res.notifications.forEach(n => {
                            let isUnread = !n.read_at;
                            let li = document.createElement('li');
                            li.style.flexDirection = 'column';
                            li.style.alignItems = 'flex-start';
                            li.style.gap = '8px';
                            if (isUnread) li.style.background = 'var(--surface-alt)';
                            
                            let dateStr = new Date(n.created_at).toLocaleString();
                            
                            li.innerHTML = `
                                <div style="display:flex; justify-content:space-between; width:100%; align-items:center;">
                                    <span style="font-weight:700; font-size:15px; color:var(--text);">${n.created_by}</span>
                                    <span style="font-size:12px; color:var(--text-muted); font-weight:600;">${dateStr}</span>
                                </div>
                                <div style="font-size:14px; color:var(--text); line-height:1.5;">${n.message}</div>
                                ${isUnread ? '<div style="font-size:11px; font-weight:800; color:#10b981; margin-top:4px;">NEW</div>' : '<div style="font-size:11px; font-weight:700; color:var(--text-muted); margin-top:4px;">READ</div>'}
                            `;
                            
                            // Mark as read if unread
                            if (isUnread) {
                                li.onclick = () => {
                                    const fd = new FormData();
                                    fd.append('action', 'dismiss');
                                    fd.append('id', n.id);
                                    fetch('/api/notifications.php', { method: 'POST', body: fd, credentials: 'same-origin' })
                                        .then(() => loadInbox()); // reload to update badge & status
                                };
                                li.style.cursor = 'pointer';
                            }
                            
                            list.appendChild(li);
                        });
                    }
                    list.style.display = 'block';
                    
                    if (badge) {
                        if (res.unread_count > 0) {
                            badge.style.display = 'block';
                            badge.textContent = res.unread_count;
                        } else {
                            badge.style.display = 'none';
                        }
                    }
                }
            })
            .catch(err => {
                loading.style.display = 'none';
                list.innerHTML = '<li style="color:#ef4444;justify-content:center;">Failed to load inbox.</li>';
                list.style.display = 'block';
            });
    }
    
    // Initial badge load
    document.addEventListener('DOMContentLoaded', () => {
        fetch('/api/notifications.php?action=fetch_inbox', { credentials: 'same-origin' })
            .then(r => r.json())
            .then(res => {
                const badge = document.getElementById('inboxBadge');
                if (badge && res.status === 'success' && res.unread_count > 0) {
                    badge.style.display = 'block';
                    badge.textContent = res.unread_count;
                }
            }).catch(e => {});
    });
</script>

<!-- Dashboard Details Modal -->
<div class="dashboard-modal-overlay" id="dashboardDetailsOverlay" onclick="if(event.target===this) closeDashboardDetailsModal()">
    <div class="dashboard-modal">
        <div class="dashboard-modal-header">
            <div class="dashboard-modal-title" id="dashboardDetailsTitle">Details</div>
            <div class="dashboard-modal-close" onclick="closeDashboardDetailsModal()">✕</div>
        </div>
        <div class="dashboard-modal-body">
            <div id="dashboardDetailsLoading" style="padding: 40px; text-align: center; color: var(--text-muted);">
                ⏳ Loading...
            </div>
            <ul class="dashboard-modal-list" id="dashboardDetailsList" style="display: none;">
            </ul>
        </div>
    </div>
</div>

<script>
    function openDashboardDetailsModal(type, branch = '') {
        const overlay = document.getElementById('dashboardDetailsOverlay');
        const title = document.getElementById('dashboardDetailsTitle');
        const list = document.getElementById('dashboardDetailsList');
        const loading = document.getElementById('dashboardDetailsLoading');
        
        let titleText = 'Details';
        if (type === 'total_staff') titleText = 'Total Staff';
        if (type === 'present_today') titleText = 'Present Today';
        if (type === 'absent_today') titleText = 'Absent Today';
        if (type === 'total_branches') titleText = 'Branches';
        if (type === 'branch_today_in') titleText = branch + ' - Today In';
        if (type === 'branch_today_out') titleText = branch + ' - Today Out';
        if (type === 'branch_week_in') titleText = branch + ' - Week In';
        if (type === 'branch_week_out') titleText = branch + ' - Week Out';
        
        title.innerText = titleText;
        list.innerHTML = '';
        list.style.display = 'none';
        loading.style.display = 'block';
        
        overlay.classList.add('show');
        
        fetch('/api/get_dashboard_details.php?type=' + encodeURIComponent(type) + '&branch=' + encodeURIComponent(branch))
            .then(r => r.json())
            .then(res => {
                loading.style.display = 'none';
                if (res.status === 'success' && res.data) {
                    if (res.data.length === 0) {
                        list.innerHTML = '<li style="justify-content:center;color:var(--text-muted);padding:30px;">No records found.</li>';
                    } else {
                        res.data.forEach(item => {
                            let li = document.createElement('li');
                            let html = `<div style="display:flex;align-items:center;gap:12px;">
                                <div style="width:40px;height:40px;border-radius:50%;background:var(--primary-light);color:#fff;display:flex;align-items:center;justify-content:center;font-weight:700;">
                                    ${item.name.charAt(0).toUpperCase()}
                                </div>
                                <div>
                                    <div style="font-weight:700;font-size:15px;">${item.name} <span style="font-size:12px;color:var(--text-muted);font-weight:600;">(${item.id})</span></div>
                                    <div style="font-size:13px;color:var(--text-muted);margin-top:2px;">
                                        <span style="background:var(--surface-alt);padding:2px 8px;border-radius:12px;font-weight:600;font-size:11px;">${item.branch}</span>
                                        ${item.dept ? ' · ' + item.dept : ''}
                                    </div>
                                </div>
                            </div>`;
                            
                            if (item.time_in || item.time_out) {
                                html += `<div style="text-align:right;">
                                    <div style="font-size:13px;font-weight:700;color:#10b981;">IN: ${item.time_in || '-'}</div>
                                    <div style="font-size:13px;font-weight:700;color:#f59e0b;margin-top:2px;">OUT: ${item.time_out || '-'}</div>
                                </div>`;
                            } else if (item.status === 'absent') {
                                html += `<div style="text-align:right;"><span style="background:#fef2f2;color:#ef4444;padding:4px 10px;border-radius:12px;font-size:12px;font-weight:700;border:1px solid #fecaca;">Absent</span></div>`;
                            }
                            li.innerHTML = html;
                            list.appendChild(li);
                        });
                    }
                    list.style.display = 'block';
                } else {
                    list.innerHTML = '<li style="color:#ef4444;justify-content:center;">Error loading data: ' + (res.message || 'Unknown error') + '</li>';
                    list.style.display = 'block';
                }
            })
            .catch(err => {
                loading.style.display = 'none';
                list.innerHTML = '<li style="color:#ef4444;justify-content:center;">Failed to connect to server.</li>';
                list.style.display = 'block';
            });
    }
    
    function closeDashboardDetailsModal() {
        document.getElementById('dashboardDetailsOverlay').classList.remove('show');
    }
</script>

<script>
    function formatHoursJS(decimal) {
        if (!decimal || decimal <= 0) return "0min";
        const h = Math.floor(decimal);
        const m = Math.floor((decimal - h) * 60);
        const s = Math.round(((decimal - h) * 60 - m) * 60);
        let str = "";
        if (h > 0) str += `${h}hrs `;
        if (m > 0 || (h === 0 && s === 0)) str += `${m}min`;
        if (s > 0) str += ` ${s}sec`;
        return str.trim();
    }
</script>

<?php $__dash_bio_v = @filemtime(dirname(__DIR__) . '/asset/js/biometric.js') ?: time(); ?>
<script src="/asset/js/biometric.js?v=<?php echo $__dash_bio_v; ?>"></script>
<script>
const IS_WFH_DAY_TODAY = <?php echo $is_wfh_day_today ? 'true' : 'false'; ?>;
const WFH_TASK_REQUIRED = <?php echo $wfh_task_required ? 'true' : 'false'; ?>;
const CAN_SHOW_CLOCK_COMMENT = <?php echo (isset($attendance_done, $past_7pm, $clocking_paused) && !$clocking_paused && !$attendance_done && !$past_7pm) ? 'true' : 'false'; ?>;
const CLOCKING_PAUSED = <?php echo !empty($clocking_paused) ? 'true' : 'false'; ?>;
const IS_GENERAL_WFH_TODAY = <?php echo $is_general_wfh_today ? 'true' : 'false'; ?>;
const IS_BRANCH_WFH_ELIGIBLE = <?php echo $branch_wfh_eligible ? 'true' : 'false'; ?>;
const STAFF_BRANCH = <?php echo json_encode($staff_branch_name); ?>;
const ACTIVE_WFH_DAYS_STR = <?php echo json_encode(!empty($active_wfh_days) ? implode(', ', array_map('ucfirst', $active_wfh_days)) : 'Tuesday & Thursday'); ?>;
const IS_ALREADY_IN = <?php echo !empty($currently_in) ? 'true' : 'false'; ?>;
const STAFF_ID = '<?php echo htmlspecialchars($staff_id ?? ''); ?>';
let currentClockMode = 'face';
let currentSelectedWorkMode = '<?php echo $is_wfh_day_today ? "wfh" : "office"; ?>';
let userManuallySelectedMode = false;
let bioEnrolled = false;
try {
    if (STAFF_ID && localStorage.getItem('tds_bio_enrolled_' + STAFF_ID) === '1') {
        bioEnrolled = true;
    }
} catch(_) {}

function updateTaskCharCount(input) {
    const counter = document.getElementById('wfhTaskCharCount');
    if (!counter || !input) return;
    const maxLen = parseInt(input.getAttribute('maxlength') || '40', 10);
    const len = input.value.length;
    counter.textContent = `${len} / ${maxLen}`;
    if (len >= maxLen - 2) {
        counter.style.color = '#ef4444';
        counter.style.background = '#fee2e2';
    } else if (len >= Math.floor(maxLen * 0.75)) {
        counter.style.color = '#d97706';
        counter.style.background = '#fef3c7';
    } else {
        counter.style.color = '#0284c7';
        counter.style.background = '#e0f2fe';
    }
}

function updateFieldWorkCharCount(input) {
    const counter = document.getElementById('fieldWorkCharCount');
    if (!counter || !input) return;
    const maxLen = parseInt(input.getAttribute('maxlength') || '20', 10);
    const len = input.value.length;
    counter.textContent = `${len} / ${maxLen}`;
    if (len >= maxLen) {
        counter.style.color = '#dc2626';
        counter.style.background = '#fee2e2';
    } else {
        counter.style.color = '#92400e';
        counter.style.background = '#fde68a';
    }
}

function updateClockButtonLabels(mode, isOut) {
    const clockBtn = document.getElementById('clockBtn');
    const bioBtn = document.getElementById('bioClockBtn');
    if (!clockBtn) return;
    if (clockBtn.dataset.preventEnable === "true") return;

    if (isOut) {
        if (mode === 'wfh') {
            clockBtn.innerHTML = '🏠 Verify & Clock Out (Work From Home)';
            if (bioBtn) bioBtn.innerHTML = '👆 Touch Sensor to Clock Out (Home)';
        } else if (mode === 'hybrid') {
            clockBtn.innerHTML = '🔄 Clock Out at Office (Hybrid Shift)';
            if (bioBtn) bioBtn.innerHTML = '🔄 Touch Sensor at Office (Hybrid)';
        } else {
            clockBtn.innerHTML = '🏢 Verify & Clock Out at Branch';
            if (bioBtn) bioBtn.innerHTML = '👆 Touch Sensor to Clock Out';
        }
    } else {
        if (mode === 'wfh') {
            clockBtn.innerHTML = '🏠 Verify & Clock In (Work From Home)';
            if (bioBtn) bioBtn.innerHTML = '👆 Touch Sensor to Clock In (Home)';
        } else {
            clockBtn.innerHTML = '🏢 Verify & Clock In at Branch';
            if (bioBtn) bioBtn.innerHTML = '👆 Touch Sensor to Clock In';
        }
    }
}

function selectWorkLocationMode(mode, isUserClick = false) {
    if (isUserClick) {
        userManuallySelectedMode = true;
    }
    const modeOfficeTab = document.getElementById('modeOfficeTab');
    const modeWfhTab = document.getElementById('modeWfhTab');
    const lockedNotice = document.getElementById('wfhLockedNotice');
    const reassuranceCard = document.getElementById('wfhReassuranceCard');
    const taskWrap = document.getElementById('wfhTaskWrap');

    if (mode === 'wfh') {
        if (!IS_WFH_DAY_TODAY) {
            if (lockedNotice) {
                const noticeText = document.getElementById('wfhLockedNoticeText');
                if (noticeText) {
                    if (IS_GENERAL_WFH_TODAY && !IS_BRANCH_WFH_ELIGIBLE) {
                        noticeText.innerHTML = `<strong>Remote Clocking Not Active For Your Branch:</strong><br><span>Work From Home is active for select branches today, but your branch (<strong>${STAFF_BRANCH}</strong>) is scheduled for on-site attendance. Please clock in at your branch location.</span>`;
                    } else {
                        noticeText.innerHTML = `<strong>Work From Home is Not Active Today:</strong><br><span>Today is an on-site office day. WFH is scheduled for: <strong>${ACTIVE_WFH_DAYS_STR}</strong>. Please report to your branch to clock in.</span>`;
                    }
                }
                lockedNotice.style.display = 'block';
            }
            return;
        }
        if (lockedNotice) lockedNotice.style.display = 'none';
        currentSelectedWorkMode = 'wfh';

        if (modeOfficeTab) {
            modeOfficeTab.classList.remove('active-office');
            modeOfficeTab.classList.add('mode-office-inactive');
            const offBadge = document.getElementById('modeOfficeBadge');
            if (offBadge) offBadge.textContent = 'ON-SITE';
        }
        if (modeWfhTab) {
            modeWfhTab.classList.remove('mode-wfh-inactive', 'mode-locked');
            modeWfhTab.classList.add('active-wfh');
            const wfhBadge = document.getElementById('modeWfhBadge');
            if (wfhBadge) wfhBadge.textContent = 'ACTIVE';
        }
        if (reassuranceCard) reassuranceCard.style.display = 'flex';
        if (taskWrap) {
            taskWrap.style.display = CAN_SHOW_CLOCK_COMMENT ? 'block' : 'none';
            const taskInput = document.getElementById('wfhTaskInput');
            const taskLabel = document.getElementById('wfhTaskLabel');
            if (taskInput) {
                taskInput.maxLength = 40;
                taskInput.placeholder = 'e.g. Sales calls, client support, audit...';
                updateTaskCharCount(taskInput);
            }
            if (taskLabel) {
                taskLabel.innerHTML = '<span>📝</span> WFH Work Summary / Comment <span style="color:#64748b; font-weight:500; font-size:11px;">(' + (WFH_TASK_REQUIRED ? '<span style="color:#ef4444;">Required</span>' : 'Optional') + ')</span>:';
            }
        }

        updateClockButtonLabels('wfh', IS_ALREADY_IN);
    } else {
        // Office Mode
        if (lockedNotice) lockedNotice.style.display = 'none';
        currentSelectedWorkMode = 'office';

        if (modeOfficeTab) {
            modeOfficeTab.classList.remove('mode-office-inactive');
            modeOfficeTab.classList.add('active-office');
            const offBadge = document.getElementById('modeOfficeBadge');
            if (offBadge) offBadge.textContent = 'ACTIVE';
        }
        if (modeWfhTab) {
            modeWfhTab.classList.remove('active-wfh');
            if (IS_WFH_DAY_TODAY) {
                modeWfhTab.classList.add('mode-wfh-inactive');
                const wfhBadge = document.getElementById('modeWfhBadge');
                if (wfhBadge) wfhBadge.textContent = 'AVAILABLE';
            } else {
                modeWfhTab.classList.add('mode-locked');
                const wfhBadge = document.getElementById('modeWfhBadge');
                if (wfhBadge) wfhBadge.textContent = 'OFFICE DAY';
            }
        }
        if (reassuranceCard) reassuranceCard.style.display = 'none';

        // Keep short 20-letter comment box available on Normal Office Days too (only while shift is open & before 7 PM)
        if (taskWrap) {
            taskWrap.style.display = CAN_SHOW_CLOCK_COMMENT ? 'block' : 'none';
            const taskInput = document.getElementById('wfhTaskInput');
            const taskLabel = document.getElementById('wfhTaskLabel');
            if (taskInput) {
                taskInput.maxLength = 20;
                if (taskInput.value.length > 20) taskInput.value = taskInput.value.slice(0, 20);
                taskInput.placeholder = 'e.g. Hospital, Field work (max 20)';
                updateTaskCharCount(taskInput);
            }
            if (taskLabel) {
                taskLabel.innerHTML = '<span>📝</span> Short Comment / Early Out Reason <span style="color:#64748b; font-weight:500; font-size:11px;">(Optional)</span>:';
            }
        }

        updateClockButtonLabels('office', IS_ALREADY_IN);
    }
}

function switchClockMode(mode) {
    currentClockMode = mode;
    try { localStorage.setItem('tds_last_clock_mode', mode); } catch (_) {}
    const tabFace = document.getElementById('tabFaceBtn');
    const tabBio = document.getElementById('tabBioBtn');
    const tabCard = document.getElementById('tabCardBtn');
    const faceSec = document.getElementById('faceSection');
    const bioSec = document.getElementById('thumbprintSection');
    const cardSec = document.getElementById('cardSection');
    const faceBtn = document.getElementById('clockBtn');
    const bioBtn = document.getElementById('bioClockBtn');
    const bioReg = document.getElementById('bioRegControl');
    const faceStatus = document.getElementById('faceStatus');

    if (mode === 'face') {
        if (tabFace) tabFace.classList.add('active');
        if (tabBio) tabBio.classList.remove('active');
        if (tabCard) tabCard.classList.remove('active');
        if (faceSec) faceSec.style.display = 'block';
        if (bioSec) bioSec.style.display = 'none';
        if (cardSec) cardSec.style.display = 'none';
        if (faceBtn) faceBtn.style.display = 'block';
        if (bioBtn) bioBtn.style.display = 'none';
        if (bioReg) bioReg.style.display = 'none';
        if (faceStatus) faceStatus.style.display = 'block';
        if (typeof ClockFace !== 'undefined' && ClockFace.isReady && ClockFace.isReady() && video) {
            const camBox = document.getElementById('camera-container');
            ClockFace.startLiveDetection(video, camBox);
        }
    } else if (mode === 'thumbprint') {
        // Immediately stop background face AI loop so 100% of phone RAM & CPU goes to instant fingerprint!
        if (typeof ClockFace !== 'undefined' && ClockFace.stopLiveDetection) {
            ClockFace.stopLiveDetection();
        }
        if (tabFace) tabFace.classList.remove('active');
        if (tabBio) tabBio.classList.add('active');
        if (tabCard) tabCard.classList.remove('active');
        if (faceSec) faceSec.style.display = 'none';
        if (bioSec) bioSec.style.display = 'block';
        if (cardSec) cardSec.style.display = 'none';
        if (faceBtn) faceBtn.style.display = 'none';
        if (bioBtn) bioBtn.style.display = 'block';
        if (faceStatus) faceStatus.style.display = 'none';
        checkBiometrics();
        if (window.TDSBiometric) {
            TDSBiometric.warmupGps();
        }
    } else if (mode === 'card') {
        if (typeof ClockFace !== 'undefined' && ClockFace.stopLiveDetection) {
            ClockFace.stopLiveDetection();
        }
        if (tabFace) tabFace.classList.remove('active');
        if (tabBio) tabBio.classList.remove('active');
        if (tabCard) tabCard.classList.add('active');
        if (faceSec) faceSec.style.display = 'none';
        if (bioSec) bioSec.style.display = 'none';
        if (cardSec) cardSec.style.display = 'block';
        if (faceBtn) faceBtn.style.display = 'none';
        if (bioBtn) bioBtn.style.display = 'none';
        if (bioReg) bioReg.style.display = 'none';
        if (faceStatus) faceStatus.style.display = 'none';
        focusCardInput();
        startNfcReader();
    }
}

// Pre-warm biometrics & shared GPS without duplicate network waterfalls
if (typeof TDSBiometric !== 'undefined') {
    TDSBiometric.isSupported();
    TDSBiometric.warmupGps();
}

async function checkBiometrics() {
    const statusText = document.getElementById('bioDeviceStatus');
    const bioReg = document.getElementById('bioRegControl');
    const bioBtn = document.getElementById('bioClockBtn');

    // Instant local cache display for zero perception lag
    if (bioEnrolled) {
        if (statusText) statusText.innerHTML = `<span style="color:#10b981;">✅ Sensor Ready. Touch sensor or button to clock.</span>`;
        if (bioReg) bioReg.style.display = 'none';
        if (bioBtn && !bioBtn.dataset.preventEnable) bioBtn.disabled = false;
    }

    try {
        const supported = await TDSBiometric.isSupported();
        if (!supported) {
            if (statusText) statusText.innerHTML = '<span style="color:#ef4444;">⚠️ Biometric sensor not supported on this browser. Use Chrome/Edge/Safari on Android or PC.</span>';
            return;
        }

        const res = await TDSBiometric.getStatus();
        if (res.status === 'success' && res.enrolled) {
            bioEnrolled = true;
            try { if (STAFF_ID) localStorage.setItem('tds_bio_enrolled_' + STAFF_ID, '1'); } catch(_) {}
            if (statusText) statusText.innerHTML = `<span style="color:#10b981;">✅ Sensor Ready (${res.count} registered device${res.count > 1 ? 's' : ''}). Touch sensor to clock.</span>`;
            if (bioReg) bioReg.style.display = 'none';
            if (bioBtn && !bioBtn.dataset.preventEnable) bioBtn.disabled = false;
        } else {
            bioEnrolled = false;
            try { if (STAFF_ID) localStorage.removeItem('tds_bio_enrolled_' + STAFF_ID); } catch(_) {}
            if (statusText) statusText.innerHTML = '<span style="color:#2563eb;">ℹ️ No thumbprint enrolled on this account yet. Click below to register this device.</span>';
            if (bioReg) bioReg.style.display = 'block';
            if (bioBtn && !bioBtn.dataset.preventEnable) bioBtn.disabled = true;
        }
    } catch (e) {
        if (!bioEnrolled && statusText) statusText.innerHTML = '<span style="color:#ef4444;">Status: ' + e.message + '</span>';
    }
}

async function handleBioTouch() {
    if (CLOCKING_PAUSED) {
        showTopNotification('Attendance clocking is currently paused (Holiday / Leave).', false);
        return;
    }
    if (!bioEnrolled) {
        registerCurrentDevice();
    } else {
        processBiometricClock();
    }
}

async function registerCurrentDevice() {
    const statusText = document.getElementById('bioDeviceStatus');
    const bioCard = document.getElementById('bioTouchCard');
    if (statusText) statusText.innerHTML = '🔄 Prompting fingerprint sensor… Please touch your scanner.';
    if (bioCard) bioCard.classList.add('scanning');

    try {
        if (typeof TDSBiometric === 'undefined' || !window.TDSBiometric) {
            throw new Error("Biometric module is loading. Please refresh the page and try again.");
        }
        const res = await TDSBiometric.register();
        if (bioCard) bioCard.classList.remove('scanning');
        alert('🎉 Success: ' + (res.message || 'Fingerprint enrolled!'));
        checkBiometrics();
    } catch (err) {
        if (bioCard) bioCard.classList.remove('scanning');
        alert('❌ Registration failed: ' + err.message);
        if (statusText) statusText.innerHTML = '<span style="color:#ef4444;">' + err.message + '</span>';
    }
}

let isBioClockingInFlight = false;
async function processBiometricClock() {
    if (isBioClockingInFlight) return;
    isBioClockingInFlight = true;

    if (window.TDSAudio) {
        try { TDSAudio.unlock(); } catch(_) {}
    }

    const statusText = document.getElementById('bioDeviceStatus');
    const bioCard = document.getElementById('bioTouchCard');
    const bioBtn = document.getElementById('bioClockBtn');
    const resultBox = document.getElementById('apiResult');
    const originalBioText = bioBtn ? bioBtn.innerHTML : '👆 Touch Sensor to Clock';

    if (bioCard) bioCard.classList.add('scanning');
    if (bioBtn) {
        bioBtn.disabled = true;
        bioBtn.innerHTML = '⏳ Verifying and sending to server… Please wait.';
    }
    if (statusText) statusText.innerHTML = '👆 <strong>Touch your fingerprint sensor now…</strong>';

    try {
        const taskInput = document.getElementById('wfhTaskInput');
        const taskVal = taskInput ? taskInput.value.trim() : '';
        const res = await TDSBiometric.clock(taskVal, currentSelectedWorkMode, () => {
            if (bioBtn) bioBtn.innerHTML = '📡 Slow connection detected. Processing your punch, do not tap again…';
            if (statusText) statusText.innerHTML = '📡 <strong>Slow connection detected. Processing your punch, do not tap again…</strong>';
        }, typeof STAFF_ID !== 'undefined' ? STAFF_ID : '');

        if (bioCard) bioCard.classList.remove('scanning');

        if (res.status === 'warning') {
            // 5-minute safety cooldown active (anti-double-punch)
            if (statusText) statusText.innerHTML = '<span style="color:#d97706;font-weight:700;">' + res.message + '</span>';
            if (resultBox) {
                resultBox.innerHTML = '<div style="background:#fffbeb;color:#92400e;border:1.5px solid #f59e0b;padding:14px;border-radius:14px;margin-top:14px;font-weight:700;">' + res.message + '</div>';
            }
            if (window.TDSAudio) TDSAudio.playSuccess();
            if (bioBtn) {
                bioBtn.disabled = false;
                bioBtn.innerHTML = originalBioText;
            }
            return;
        }

        if (statusText) statusText.innerHTML = '<span style="color:#10b981;">' + res.message + '</span>';
        if (resultBox) {
            resultBox.innerHTML = '<div style="background:#f0fdf4;color:#166534;border:1.5px solid #22c55e;padding:14px;border-radius:14px;margin-top:14px;font-weight:700;">🎉 ' + res.message + '</div>';
        }
        if (window.TDSAudio) {
            if (res.action === 'clock_out' || (res.message && res.message.toLowerCase().includes('out'))) {
                TDSAudio.playClockOut();
                if (typeof clearSystemAlarmNotifications === 'function') clearSystemAlarmNotifications();
            } else {
                TDSAudio.playClockIn();
                if (typeof clearSystemAlarmNotifications === 'function') clearSystemAlarmNotifications('clock_in');
            }
        } else if (typeof clearSystemAlarmNotifications === 'function') {
            clearSystemAlarmNotifications();
        }
        if (bioBtn) bioBtn.innerHTML = '✅ Recorded!';
        setTimeout(() => location.reload(), 450);
    } catch (err) {
        if (window.TDSAudio) TDSAudio.playError();
        if (bioCard) bioCard.classList.remove('scanning');
        if (bioBtn) {
            bioBtn.disabled = false;
            bioBtn.innerHTML = originalBioText;
        }
        if (statusText) statusText.innerHTML = '<span style="color:#ef4444;">' + err.message + '</span>';
        if (resultBox) {
            resultBox.innerHTML = '<div style="background:#fef2f2;color:#991b1b;border:1.5px solid #ef4444;padding:12px;border-radius:12px;margin-top:14px;font-weight:600;">❌ ' + err.message + '</div>';
        }
    } finally {
        isBioClockingInFlight = false;
    }
}

// ── Smart Live Location & WFH Mode Auto-Detection (Powered by Unified Instant TDSLocation) ──
let _lastBranchCheckKey = '';
async function onFastLocationUpdate(coords) {
    if (!coords || !coords.latitude || !coords.longitude) return;
    const key = coords.latitude.toFixed(4) + ',' + coords.longitude.toFixed(4);
    if (key === _lastBranchCheckKey) return;
    _lastBranchCheckKey = key;

    try {
        const res = await fetch(`/api/check_location.php?lat=${coords.latitude}&lng=${coords.longitude}`, { credentials: 'same-origin' });
        const data = await res.json();

        const banner = document.getElementById('wfhIndicatorBanner');
        const icon = document.getElementById('wfhBannerIcon');
        const title = document.getElementById('wfhBannerTitle');
        const sub = document.getElementById('wfhBannerSub');
        const dot = document.getElementById('wfhBannerDot');

        if (!banner || !data) return;

        if (data.work_mode === 'office') {
            banner.className = 'wfh-status-banner ready-office';
            if (icon) icon.textContent = '🏢';
            if (title) title.textContent = `🏢 Inside ${data.branch || 'Office Branch'} (Ready to Clock)`;
            const distText = data.distance ? ` (${Math.round(data.distance)}m inside radius)` : '';
            if (sub) sub.textContent = `On-site branch perimeter verified${distText} • Physical presence active`;
            if (dot) dot.className = 'wfh-pulse-dot green';

            const officeBadge = document.getElementById('modeOfficeBadge');
            if (officeBadge) officeBadge.textContent = 'VERIFIED';

            if (!userManuallySelectedMode) {
                selectWorkLocationMode('office', false);
                if (IS_ALREADY_IN) {
                    updateClockButtonLabels('hybrid', true);
                }
            }
        } else if (data.work_mode === 'wfh') {
            banner.className = 'wfh-status-banner ready-wfh';
            if (icon) icon.textContent = '🏠';
            if (title) title.textContent = `🏠 Work From Home Active (Remote Mode)`;
            const daysStr = (data.wfh_days && data.wfh_days.length) ? data.wfh_days.map(d => d.charAt(0).toUpperCase() + d.slice(1)).join(' & ') : ACTIVE_WFH_DAYS_STR;
            if (sub) sub.textContent = `${daysStr} Remote Attendance Schedule • Geofencing Safe & Approved`;
            if (dot) dot.className = 'wfh-pulse-dot blue';

            const wfhBadge = document.getElementById('modeWfhBadge');
            if (wfhBadge) wfhBadge.textContent = 'REMOTE GPS';

            if (!userManuallySelectedMode) {
                selectWorkLocationMode('wfh', false);
            }
        } else if (data.status === 'branch_not_eligible') {
            banner.className = 'wfh-status-banner locked-geofence';
            if (icon) icon.textContent = '🔒';
            if (title) title.textContent = `🔒 Work From Home Not Scheduled for Your Branch`;
            if (sub) sub.textContent = data.message || `Your branch (${STAFF_BRANCH}) is on-site today. Please report to your branch to clock in.`;
            if (dot) dot.className = 'wfh-pulse-dot red';

            const wfhBadge = document.getElementById('modeWfhBadge');
            if (wfhBadge) wfhBadge.textContent = 'BRANCH ON-SITE';

            if (!userManuallySelectedMode) {
                selectWorkLocationMode('office', false);
            }
        } else {
            banner.className = 'wfh-status-banner locked-geofence';
            if (icon) icon.textContent = '🛑';
            if (title) title.textContent = `🛑 Outside Office Geofence (Clocking Locked)`;
            const distKm = data.distance ? (data.distance > 1000 ? (data.distance / 1000).toFixed(1) + 'km' : Math.round(data.distance) + 'm') : 'Away';
            if (sub) sub.textContent = `You are ${distKm} away from ${data.branch || 'your branch'}. You must report to an office branch to clock in today.`;
            if (dot) dot.className = 'wfh-pulse-dot red';

            const wfhBadge = document.getElementById('modeWfhBadge');
            if (wfhBadge) {
                wfhBadge.textContent = (IS_GENERAL_WFH_TODAY && !IS_BRANCH_WFH_ELIGIBLE) ? 'BRANCH ON-SITE' : 'OFFICE DAY';
            }

            if (!userManuallySelectedMode) {
                selectWorkLocationMode('office', false);
            }
        }
    } catch (_) {}
}

async function checkLiveLocationStatus() {
    if (!navigator.geolocation || typeof TDSLocation === 'undefined') return;
    const cached = TDSLocation.getCached(180000);
    if (cached) {
        onFastLocationUpdate(cached);
    }
    TDSLocation.warmup();
}

// Kick off automatic location detection on load and tab focus
if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', checkLiveLocationStatus);
} else {
    checkLiveLocationStatus();
}
window.addEventListener('focus', checkLiveLocationStatus);

// ── E-Card / RFID Smart Badge Clocking ──────────────────────────
let nfcScanning = false;
let nfcReaderInstance = null;

function focusCardInput() {
    const input = document.getElementById('cardUidInput');
    if (input) {
        input.focus();
        input.select();
    }
}

function handleCardInputKey(event) {
    if (event.key === 'Enter') {
        event.preventDefault();
        submitCardClock();
    }
}

// Global USB RFID reader keyboard wedge interceptor
let lastKeyTime = Date.now();
let readerBuffer = '';
window.addEventListener('keydown', function(e) {
    if (currentClockMode !== 'card') return;
    const activeEl = document.activeElement;
    if (activeEl && activeEl.id === 'cardUidInput') return;
    if (activeEl && (activeEl.tagName === 'INPUT' || activeEl.tagName === 'TEXTAREA')) return;

    const now = Date.now();
    if (now - lastKeyTime > 300) {
        readerBuffer = '';
    }
    lastKeyTime = now;

    if (e.key === 'Enter') {
        if (readerBuffer.length >= 3) {
            e.preventDefault();
            const input = document.getElementById('cardUidInput');
            if (input) input.value = readerBuffer;
            readerBuffer = '';
            submitCardClock();
        }
    } else if (e.key && e.key.length === 1) {
        readerBuffer += e.key;
    }
});

async function startNfcReader() {
    if (!('NDEFReader' in window)) return;
    if (nfcScanning) return;
    try {
        nfcReaderInstance = new NDEFReader();
        await nfcReaderInstance.scan();
        nfcScanning = true;
        const statusText = document.getElementById('cardReaderStatus');
        if (statusText) statusText.innerHTML = '<span style="color:#10b981;">📲 Contactless NFC Active: Tap card against device</span>';
        nfcReaderInstance.onreading = event => {
            const serial = event.serialNumber || (event.message && event.message.records && event.message.records[0] ? event.message.records[0].data : '');
            if (serial) {
                const cleanSerial = String(serial).replace(/[:\s]/g, '').toUpperCase();
                const input = document.getElementById('cardUidInput');
                if (input) input.value = cleanSerial;
                submitCardClock();
            }
        };
    } catch (e) {
        console.log('Web NFC not started/declined:', e);
    }
}

async function submitCardClock() {
    if (typeof CLOCKING_PAUSED !== 'undefined' && CLOCKING_PAUSED) {
        showTopNotification('Attendance clocking is currently paused (Company Holiday or Staff On Leave).', false);
        return;
    }
    const input = document.getElementById('cardUidInput');
    const submitBtn = document.getElementById('cardClockSubmitBtn');
    const pad = document.getElementById('cardTapPad');
    const statusText = document.getElementById('cardReaderStatus');
    const resultBox = document.getElementById('apiResult');

    const cardUid = input ? input.value.trim() : '';
    if (!cardUid) {
        if (statusText) statusText.innerHTML = '<span style="color:#ef4444;">⚠️ Please tap your card on the reader or enter badge ID</span>';
        if (input) input.focus();
        return;
    }

    if (submitBtn) {
        submitBtn.disabled = true;
        submitBtn.textContent = '...';
    }
    if (statusText) statusText.innerHTML = '<span style="color:#4f46e5;">⏳ Verifying card with server...</span>';
    if (pad) {
        pad.style.transform = 'scale(0.95)';
        pad.style.boxShadow = '0 0 25px rgba(79,70,229,0.7)';
    }

    try {
        let lat = null, lng = null;
        if (typeof userLat !== 'undefined' && userLat && typeof userLng !== 'undefined' && userLng) {
            lat = userLat;
            lng = userLng;
        } else if (navigator.geolocation) {
            try {
                const pos = await new Promise((res, rej) => {
                    navigator.geolocation.getCurrentPosition(res, rej, { timeout: 3000, maximumAge: 60000 });
                });
                lat = pos.coords.latitude;
                lng = pos.coords.longitude;
            } catch (gErr) {}
        }

        const resp = await fetch('card_clock.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ card_uid: cardUid, latitude: lat, longitude: lng })
        });
        const res = await resp.json();

        if (res.status === 'success') {
            if (window.TDSAudio && TDSAudio.playSuccess) TDSAudio.playSuccess();
            if (pad) {
                pad.style.background = 'linear-gradient(135deg, #10b981, #059669)';
                pad.style.transform = 'scale(1.05)';
            }
            if (statusText) statusText.innerHTML = `<span style="color:#10b981;font-weight:800;">${res.message}</span>`;
            if (resultBox) {
                resultBox.innerHTML = `
                    <div style="background:#ecfdf5; color:#065f46; border:2px solid #10b981; padding:18px; border-radius:18px; margin-top:14px; text-align:center; box-shadow:0 8px 24px rgba(16,185,129,0.2);">
                        <div style="font-size:32px; margin-bottom:4px;">🎉</div>
                        <h3 style="margin:0 0 6px; font-size:18px; color:#065f46;">${res.action === 'in' ? 'Clock-In Successful!' : 'Clock-Out Successful!'}</h3>
                        <p style="margin:0; font-size:15px; font-weight:700;">${res.staff_name} <span style="font-size:13px; opacity:0.8;">(${res.staff_id})</span></p>
                        <p style="margin:4px 0 0; font-size:13px; opacity:0.85;">⏰ Time: <strong>${res.time}</strong> ${res.total_hours ? '• Total: <strong>' + res.total_hours + ' hrs</strong>' : ''}</p>
                    </div>
                `;
            }
            if (input) input.value = '';
            setTimeout(function() {
                location.reload();
            }, 2500);
        } else if (res.status === 'info') {
            if (statusText) statusText.innerHTML = `<span style="color:#2563eb;font-weight:700;">${res.message}</span>`;
            if (resultBox) {
                resultBox.innerHTML = `<div style="background:#eff6ff;color:#1e40af;border:1.5px solid #3b82f6;padding:14px;border-radius:14px;margin-top:14px;font-weight:600;">${res.message}</div>`;
            }
            if (input) input.value = '';
        } else {
            if (window.TDSAudio && TDSAudio.playError) TDSAudio.playError();
            if (pad) {
                pad.style.background = 'linear-gradient(135deg, #ef4444, #b91c1c)';
                pad.style.transform = 'scale(1)';
            }
            if (statusText) statusText.innerHTML = `<span style="color:#ef4444;font-weight:700;">${res.message}</span>`;
            if (resultBox) {
                resultBox.innerHTML = `<div style="background:#fef2f2;color:#991b1b;border:1.5px solid #ef4444;padding:14px;border-radius:14px;margin-top:14px;font-weight:600;">${res.message}</div>`;
            }
            if (input) {
                input.focus();
                input.select();
            }
        }
    } catch (e) {
        if (statusText) statusText.innerHTML = '<span style="color:#ef4444;">Connection error: ' + e.message + '</span>';
    } finally {
        if (submitBtn) {
            submitBtn.disabled = false;
            submitBtn.textContent = 'Clock';
        }
        setTimeout(function() {
            if (pad && pad.style.background.indexOf('10b981') === -1) {
                pad.style.background = 'linear-gradient(135deg, #4f46e5, #7c3aed)';
                pad.style.transform = 'scale(1)';
            }
        }, 3000);
    }
}

// Auto update and synchronize dashboard with database
(function() {
    let lastRefresh = Date.now();
    document.addEventListener('visibilitychange', function() {
        if (!document.hidden && Date.now() - lastRefresh > 45000) {
            lastRefresh = Date.now();
            const activeModal = document.querySelector('.modal[style*="display: flex"], .modal[style*="display: block"]');
            const isTyping = document.activeElement && (document.activeElement.tagName === 'INPUT' || document.activeElement.tagName === 'TEXTAREA');
            if (!activeModal && !isTyping) {
                location.reload();
            }
        }
    });
    setInterval(function() {
        if (!document.hidden) {
            const activeModal = document.querySelector('.modal[style*="display: flex"], .modal[style*="display: block"]');
            const isTyping = document.activeElement && (document.activeElement.tagName === 'INPUT' || document.activeElement.tagName === 'TEXTAREA');
            if (!activeModal && !isTyping) {
                location.reload();
            }
        }
    }, 120000);
})();

// ════════════════════════════════════════════════════════════════════
// 🚨 ALARM-STYLE ATTENDANCE REMINDER SYSTEM & TRUE VAPID WEB PUSH
// ════════════════════════════════════════════════════════════════════
<?php
$rem_enabled   = get_system_setting($conn, 'reminder_enabled', '1') === '1';
$rem_weekdays  = get_system_setting($conn, 'reminder_weekdays_only', '1') === '1';
$rem_onboard   = get_system_setting($conn, 'reminder_prompt_onboard', '1') === '1';
$rem_in_times  = array_values(array_filter(array_map('trim', explode(',', get_system_setting($conn, 'reminder_clock_in_times', '08:00,08:15,08:30')))));
$rem_out_times = array_values(array_filter(array_map('trim', explode(',', get_system_setting($conn, 'reminder_clock_out_times', '17:05,17:15,17:30')))));
?>
const USER_ATTENDANCE_STATE = {
    isStaff: <?php echo $staff_id ? 'true' : 'false'; ?>,
    clockedIn: <?php echo (!empty($today_records)) ? 'true' : 'false'; ?>,
    clockedOut: <?php echo (!empty($today_records) && !empty($today_records[0]['clock_out'])) ? 'true' : 'false'; ?>,
    clockInTime: <?php echo (!empty($today_records)) ? json_encode(date('h:i A', strtotime($today_records[0]['clock_in']))) : 'null'; ?>
};

const ALARM_SCHEDULE = {
    enabled: <?php echo ($rem_enabled && !$clocking_paused) ? 'true' : 'false'; ?>,
    weekdaysOnly: <?php echo $rem_weekdays ? 'true' : 'false'; ?>,
    promptOnboard: <?php echo $rem_onboard ? 'true' : 'false'; ?>,
    clockInTimes: <?php echo json_encode(!empty($rem_in_times) ? $rem_in_times : ['08:00', '08:15', '08:30']); ?>,
    clockOutTimes: <?php echo json_encode(!empty($rem_out_times) ? $rem_out_times : ['17:05', '17:15', '17:30']); ?>
};

let activeAlarmType = 'clock_in';
let alarmClockInterval = null;
let alarmSnoozeTimeout = null;

function getTodayStorageKey() {
    const d = new Date();
    return d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0');
}

function urlBase64ToUint8Array(base64String) {
    const padding = '='.repeat((4 - (base64String.length % 4)) % 4);
    const base64 = (base64String + padding).replace(/-/g, '+').replace(/_/g, '/');
    const rawData = window.atob(base64);
    const outputArray = new Uint8Array(rawData.length);
    for (let i = 0; i < rawData.length; ++i) {
        outputArray[i] = rawData.charCodeAt(i);
    }
    return outputArray;
}

// Clear stale attendance alarm notifications from the phone notification tray
async function clearSystemAlarmNotifications(alarmType = null) {
    try {
        if ('serviceWorker' in navigator) {
            const reg = await navigator.serviceWorker.ready;
            if (reg && reg.active) {
                reg.active.postMessage({ type: 'CLEAR_ATTENDANCE_ALARMS', alarmType: alarmType });
            }
            if (reg && reg.getNotifications) {
                const list = await reg.getNotifications();
                list.forEach((n) => {
                    const tag = String(n.tag || '');
                    const nType = n.data && n.data.type ? n.data.type : null;
                    if ((tag.startsWith('tds-alarm-') || tag.startsWith('tds-attendance-alarm-')) &&
                        (!alarmType || nType === alarmType || tag.includes(alarmType))) {
                        n.close();
                    }
                });
            }
        }
    } catch (_) {}
}

// Fire native OS notification even if user is in another tab/app
async function fireSystemAlarmNotification(type, title, body) {
    if (!('Notification' in window) || Notification.permission !== 'granted') return;
    const bannerImage = type === 'clock_out' ? '/asset/img/alarm-banner-out.png' : '/asset/img/alarm-banner-in.png';
    try {
        if ('serviceWorker' in navigator) {
            const reg = await navigator.serviceWorker.ready;
            if (reg && reg.showNotification) {
                await clearSystemAlarmNotifications();
                await reg.showNotification(title, {
                    body: body,
                    icon: '/asset/img/icon-192.png',
                    badge: '/asset/img/notif-badge-96.png',
                    image: bannerImage,
                    tag: 'tds-alarm-' + type + '-local-' + (Date.now() % 100000),
                    renotify: true,
                    requireInteraction: true,
                    silent: false,
                    vibrate: [700, 180, 700, 180, 1000, 220, 700, 180, 700, 180, 1000],
                    data: { url: '/api/dashboard.php?alarm_action=' + type, type: type },
                    actions: [
                        { action: 'clock_now', title: type === 'clock_out' ? '👆 Clock Out Now' : '👆 Clock In Now' },
                        { action: 'snooze', title: '⏰ Snooze 10m' }
                    ]
                });
                return;
            }
        }
        new Notification(title, { body: body, icon: '/asset/img/icon-192.png', requireInteraction: true });
    } catch (_) {}
}

function showAttendanceReminderModal(type, slot, alsoNotifyOS = true) {
    activeAlarmType = type === 'clock_out' ? 'clock_out' : 'clock_in';
    const modal = document.getElementById('attendanceReminderModal');
    const icon = document.getElementById('attReminderIcon');
    const badge = document.getElementById('attReminderBadge');
    const clockEl = document.getElementById('attReminderClock');
    const title = document.getElementById('attReminderTitle');
    const msg = document.getElementById('attReminderMsg');
    const actionBtn = document.getElementById('attReminderActionBtn');
    if (!modal) return;

    const updateClock = () => {
        const now = new Date();
        if (clockEl) {
            clockEl.textContent = now.toLocaleTimeString([], { hour: '2-digit', minute: '2-digit', second: '2-digit' });
        }
    };
    updateClock();
    if (alarmClockInterval) clearInterval(alarmClockInterval);
    alarmClockInterval = setInterval(updateClock, 1000);

    const now = new Date();
    const timeStr = now.toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' });
    let osTitle = '';
    let osBody = '';

    if (activeAlarmType === 'clock_out') {
        if (icon) { icon.textContent = '🚨'; icon.className = 'att-reminder-pulse-icon blue'; }
        if (badge) { badge.textContent = '🚨 CLOSE OF WORK ALARM'; badge.className = 'att-reminder-badge blue'; }
        if (title) title.textContent = 'You Have Not Clocked Out Today!';
        if (msg) msg.innerHTML = `It is currently <strong>${timeStr}</strong>. Your shift has concluded for the day. Please clock out before the <strong>7:00 PM</strong> cutoff.`;
        if (actionBtn) { actionBtn.textContent = '👆 Clock Out Now'; actionBtn.className = 'att-reminder-btn-primary blue'; }
        osTitle = '🚨 ALARM: You Have Not Clocked Out Today!';
        osBody = `It is ${timeStr}. Please clock out now before the 7:00 PM cutoff!`;
    } else {
        if (icon) { icon.textContent = '🚨'; icon.className = 'att-reminder-pulse-icon'; }
        if (badge) { badge.textContent = '🚨 CLOCK-IN ALARM RINGING'; badge.className = 'att-reminder-badge'; }
        if (title) title.textContent = 'You Have Not Clocked In Today!';
        if (msg) msg.innerHTML = `It is currently <strong>${timeStr}</strong>. You have not recorded your attendance yet today. Tap below to clock in immediately.`;
        if (actionBtn) { actionBtn.textContent = '👆 Clock In Now'; actionBtn.className = 'att-reminder-btn-primary'; }
        osTitle = '🚨 ALARM: You Have Not Clocked In Today!';
        osBody = `It is ${timeStr}. You haven't clocked in yet today — tap to punch attendance now!`;
    }

    modal.style.display = 'flex';

    // Start repeating loud alarm siren + voice + phone vibration
    if (window.TDSAudio && typeof TDSAudio.startAlarmLoop === 'function') {
        try { TDSAudio.startAlarmLoop(activeAlarmType); } catch(_) {}
    } else if (window.TDSAudio) {
        try { TDSAudio.playReminder(activeAlarmType); } catch(_) {}
    }

    // Also fire native OS notification so it pops up even if the browser is minimized/backgrounded
    if (alsoNotifyOS) {
        fireSystemAlarmNotification(activeAlarmType, osTitle, osBody);
    }
}

function dismissAttendanceReminder() {
    const modal = document.getElementById('attendanceReminderModal');
    if (modal) modal.style.display = 'none';
    if (alarmClockInterval) { clearInterval(alarmClockInterval); alarmClockInterval = null; }
    if (window.TDSAudio && typeof TDSAudio.stopAlarmLoop === 'function') {
        try { TDSAudio.stopAlarmLoop(); } catch(_) {}
    }
}

async function syncLiveAttendanceState() {
    try {
        const res = await fetch('/api/push_subscribe.php?action=check_status', { credentials: 'include' });
        if (!res.ok) return;
        const data = await res.json();
        if (data && data.status === 'success' && data.is_staff) {
            USER_ATTENDANCE_STATE.clockedIn = !!data.clocked_in;
            USER_ATTENDANCE_STATE.clockedOut = !!data.clocked_out;
            if (data.clock_in_time) USER_ATTENDANCE_STATE.clockInTime = data.clock_in_time;
            if (USER_ATTENDANCE_STATE.clockedOut) {
                clearSystemAlarmNotifications();
            } else if (USER_ATTENDANCE_STATE.clockedIn) {
                clearSystemAlarmNotifications('clock_in');
            }
        }
    } catch (_) {}
}

function snoozeAttendanceReminder(minutes = 10) {
    const snoozeType = activeAlarmType;
    dismissAttendanceReminder();
    if (alarmSnoozeTimeout) clearTimeout(alarmSnoozeTimeout);
    const wakeAt = Date.now() + (minutes * 60 * 1000);
    localStorage.setItem('tds_alarm_snooze_until_' + getTodayStorageKey(), String(wakeAt));
    // Also persist snooze on server so a real background push fires ~10m later even if user closes the app
    fetch('/api/push_subscribe.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        credentials: 'include',
        keepalive: true,
        body: JSON.stringify({ action: 'snooze', type: snoozeType, minutes: minutes })
    }).catch(() => {});
    showTopNotification(`⏰ Alarm snoozed for ${minutes} minutes. We will remind you again if you haven't clocked ${snoozeType === 'clock_out' ? 'out' : 'in'}.`, true);
    alarmSnoozeTimeout = setTimeout(async () => {
        await syncLiveAttendanceState();
        if ((snoozeType === 'clock_in' && !USER_ATTENDANCE_STATE.clockedIn) ||
            (snoozeType === 'clock_out' && USER_ATTENDANCE_STATE.clockedIn && !USER_ATTENDANCE_STATE.clockedOut)) {
            showAttendanceReminderModal(snoozeType, 'snooze_ring', document.visibilityState !== 'visible');
        }
    }, minutes * 60 * 1000);
}

function handleReminderPunchAction() {
    dismissAttendanceReminder();
    const target = document.getElementById('bioClockBtn') || document.getElementById('snapBtn');
    if (target) {
        target.scrollIntoView({ behavior: 'smooth', block: 'center' });
        target.focus();
        const card = document.querySelector('.clocking-card');
        if (card) {
            card.style.transition = 'box-shadow 0.3s';
            card.style.boxShadow = '0 0 0 4px rgba(37, 99, 235, 0.45)';
            setTimeout(() => { card.style.boxShadow = ''; }, 2500);
        }
    }
}

function parseTimeToMins(hhmm) {
    const parts = String(hhmm || '').split(':').map(Number);
    if (parts.length < 2 || isNaN(parts[0]) || isNaN(parts[1])) return -1;
    return parts[0] * 60 + parts[1];
}

let isCheckingReminders = false;

// Check every 20 seconds against configured alarm slots (plus missed-window catch-up)
async function checkAttendanceReminders() {
    if (!USER_ATTENDANCE_STATE.isStaff || !ALARM_SCHEDULE.enabled || isCheckingReminders) return;

    const now = new Date();
    const day = now.getDay(); // 0=Sun, 6=Sat
    if (ALARM_SCHEDULE.weekdaysOnly && (day === 0 || day === 6)) return;

    const todayKey = getTodayStorageKey();
    const snoozeUntil = parseInt(localStorage.getItem('tds_alarm_snooze_until_' + todayKey) || '0', 10);
    if (snoozeUntil > Date.now()) return;

    const nowMins = now.getHours() * 60 + now.getMinutes();
    let targetSlot = null;
    let targetType = null;

    // 1. Morning Clock-In Alarms (exact configured slots + catch-up up to 11:30 AM)
    if (!USER_ATTENDANCE_STATE.clockedIn) {
        const sortedIn = [...ALARM_SCHEDULE.clockInTimes].map(parseTimeToMins).filter(m => m >= 0).sort((a, b) => a - b);
        for (let i = sortedIn.length - 1; i >= 0; i--) {
            const slotMin = sortedIn[i];
            if (nowMins >= slotMin && nowMins <= 690) { // up to 11:30 AM
                const slotKey = 'in_' + slotMin;
                if (!localStorage.getItem('tds_alarm_' + todayKey + '_' + slotKey)) {
                    targetSlot = slotKey;
                    targetType = 'clock_in';
                }
                break;
            }
        }
    }

    // 2. Evening Clock-Out Alarms (exact configured slots + catch-up up to 7:00 PM)
    if (!targetSlot && USER_ATTENDANCE_STATE.clockedIn && !USER_ATTENDANCE_STATE.clockedOut) {
        const sortedOut = [...ALARM_SCHEDULE.clockOutTimes].map(parseTimeToMins).filter(m => m >= 0).sort((a, b) => a - b);
        for (let i = sortedOut.length - 1; i >= 0; i--) {
            const slotMin = sortedOut[i];
            if (nowMins >= slotMin && nowMins < 1140) { // up to 7:00 PM
                const slotKey = 'out_' + slotMin;
                if (!localStorage.getItem('tds_alarm_' + todayKey + '_' + slotKey)) {
                    targetSlot = slotKey;
                    targetType = 'clock_out';
                }
                break;
            }
        }
    }

    if (targetSlot) {
        isCheckingReminders = true;
        try {
            // Double-check live server status before ringing so RFID/ZKTeco/other-device punches never trigger a false alarm
            await syncLiveAttendanceState();
            const stillNeedsAlert = (targetType === 'clock_in' && !USER_ATTENDANCE_STATE.clockedIn) ||
                                    (targetType === 'clock_out' && USER_ATTENDANCE_STATE.clockedIn && !USER_ATTENDANCE_STATE.clockedOut);
            if (stillNeedsAlert) {
                localStorage.setItem('tds_alarm_' + todayKey + '_' + targetSlot, '1');
                // Only fire OS notification here if tab is NOT visible (visible tab rings loud in-app modal directly without creating duplicate tray alerts)
                showAttendanceReminderModal(targetType, targetSlot, document.visibilityState !== 'visible');
            }
        } finally {
            isCheckingReminders = false;
        }
    }
}

// Manual testing helper accessible in console
window.triggerAttendanceReminderTest = function(type = 'clock_in') {
    showAttendanceReminderModal(type, 'manual_test', true);
};

// ── TRUE VAPID Web Push Subscription Registration ──
async function registerVapidPushSubscription(silent = false) {
    if (!('serviceWorker' in navigator) || !('PushManager' in window)) {
        if (!silent) showTopNotification("⚠️ This browser does not support background Web Push. Install the app to your Home Screen (Android/iOS 16.4+) for background alarms.", false);
        return false;
    }

    // Avoid duplicate concurrent sync with sidebar.php on silent page loads
    if (silent) {
        if (window.__tdsPushSyncInFlight) {
            await window.__tdsPushSyncInFlight;
            return true;
        }
        try {
            const lastSync = parseInt(sessionStorage.getItem('tds_push_last_sync') || '0', 10);
            if (Date.now() - lastSync < 60000) return true;
        } catch (_) {}
    }

    const runner = (async () => {
    try {
        // 1. Fetch real VAPID P-256 public key from server
        const keyRes = await fetch('/api/push_subscribe.php?action=vapid_public_key', { credentials: 'include' });
        const keyData = await keyRes.json();
        if (!keyData || keyData.status !== 'success' || !keyData.public_key) {
            if (!silent) showTopNotification("❌ Could not load push alarm key from server.", false);
            return false;
        }

        const appServerKey = urlBase64ToUint8Array(keyData.public_key);
        // Ensure latest sw.js is registered & updated before waiting on ready
        try {
            const existingReg = await navigator.serviceWorker.register('/sw.js', { scope: '/' });
            if (existingReg && existingReg.update) existingReg.update().catch(() => {});
        } catch (_) {}
        const reg = await navigator.serviceWorker.ready;

        // Register Periodic Background Sync if supported (Android/Chrome PWA extra layer)
        if ('periodicSync' in reg) {
            try {
                const status = await navigator.permissions.query({ name: 'periodic-background-sync' });
                if (status.state === 'granted') {
                    await reg.periodicSync.register('tds-attendance-alarm-check', { minInterval: 15 * 60 * 1000 });
                }
            } catch (_) {}
        }

        let sub = await reg.pushManager.getSubscription();
        // If an old subscription exists with a mismatched/null key, recreate it cleanly
        if (sub) {
            const existingKey = sub.options && sub.options.applicationServerKey;
            let sameKey = false;
            if (existingKey) {
                const existingArr = new Uint8Array(existingKey);
                if (existingArr.length === appServerKey.length) {
                    sameKey = existingArr.every((v, i) => v === appServerKey[i]);
                }
            }
            if (!sameKey) {
                try { await sub.unsubscribe(); } catch (_) {}
                sub = null;
            }
        }

        if (!sub) {
            sub = await reg.pushManager.subscribe({
                userVisibleOnly: true,
                applicationServerKey: appServerKey
            });
        }

        if (sub) {
            const saveRes = await fetch('/api/push_subscribe.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                credentials: 'include',
                body: JSON.stringify({ action: 'subscribe', subscription: sub.toJSON ? sub.toJSON() : sub })
            });
            const saveData = await saveRes.json();
            if (saveData && saveData.status === 'success') {
                try { sessionStorage.setItem('tds_push_last_sync', String(Date.now())); } catch (_) {}
                const activeBar = document.getElementById('webPushActiveBar');
                if (activeBar) activeBar.style.display = 'flex';
                if (!silent) showTopNotification(saveData.message || "🔔 Background Alarm Alerts enabled on this device!", true);
                return true;
            }
        }
    } catch (e) {
        console.error('VAPID push registration error:', e);
        if (!silent) showTopNotification("⚠️ Alarm push setup failed: " + (e.message || 'Check browser notification settings'), false);
    }
    return false;
    })();
    window.__tdsPushSyncInFlight = runner;
    try {
        return await runner;
    } finally {
        if (window.__tdsPushSyncInFlight === runner) window.__tdsPushSyncInFlight = null;
    }
}

async function initPushNotificationBanner() {
    if (!('Notification' in window) || !('serviceWorker' in navigator)) return;

    const banner = document.getElementById('webPushPromptBanner');
    const activeBar = document.getElementById('webPushActiveBar');
    const blockedBar = document.getElementById('webPushBlockedBar');

    if (Notification.permission === 'granted') {
        if (banner) banner.style.display = 'none';
        if (blockedBar) blockedBar.style.display = 'none';
        if (activeBar) activeBar.style.display = 'flex';
        // Silently ensure valid VAPID subscription is saved on server!
        registerVapidPushSubscription(true);
        return;
    }

    if (Notification.permission === 'denied') {
        if (banner) banner.style.display = 'none';
        if (blockedBar && !isNativeAndroidApk()) blockedBar.style.display = 'flex';
        return;
    }

    const dismissedToday = localStorage.getItem('tds_push_dismissed_' + getTodayStorageKey());
    if (dismissedToday) {
        if (banner) banner.style.display = 'none';
        return;
    }

    if (banner) banner.style.display = 'flex';
}

async function enablePushNotifications() {
    const banner = document.getElementById('webPushPromptBanner');
    const btn = document.getElementById('btnEnablePushAlerts');
    if (btn) { btn.disabled = true; btn.textContent = 'Activating...'; }
    try {
        const perm = await Notification.requestPermission();
        if (perm === 'granted') {
            if (banner) banner.style.display = 'none';
            await registerVapidPushSubscription(false);
        } else {
            if (banner) banner.style.display = 'none';
            showTopNotification("⚠️ Notification permission was blocked. Enable notifications in your browser/phone settings to receive background alarms.", false);
        }
    } catch (e) {
        if (banner) banner.style.display = 'none';
    } finally {
        if (btn) { btn.disabled = false; btn.textContent = '🔔 Turn On Alarm Alerts'; }
    }
}

async function sendTestBackgroundAlarm() {
    try {
        const type = (USER_ATTENDANCE_STATE.clockedIn && !USER_ATTENDANCE_STATE.clockedOut) ? 'clock_out' : 'clock_in';
        const fireTest = async () => {
            const res = await fetch('/api/push_subscribe.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                credentials: 'include',
                body: JSON.stringify({ action: 'test_self', type: type })
            });
            return res.json();
        };

        // Fast-path: send immediately in 1 single request (~0.4s); only re-subscribe if server has no device yet
        let data = await fireTest();
        if (!data || data.status !== 'success') {
            const ok = await registerVapidPushSubscription(true);
            if (ok) data = await fireTest();
        }
        showTopNotification((data && data.message) || 'Test alarm triggered!', Boolean(data && data.status === 'success'));
    } catch (e) {
        showTopNotification('❌ Could not send test alarm push.', false);
    }
}

// ── Loud Background Pop-Up & Ringtone Setup Modal + Real 6s Background Test ──
let previewAlarmAudioEl = null;

function openLoudAlarmSetupModal() {
    const modal = document.getElementById('loudAlarmSetupModal');
    if (!modal) return;
    const isIOS = /iPhone|iPad|iPod/i.test(navigator.userAgent);
    const androidBox = document.getElementById('loudSetupAndroidSteps');
    const iosBox = document.getElementById('loudSetupIosSteps');
    if (androidBox) androidBox.style.display = isIOS ? 'none' : 'block';
    if (iosBox) iosBox.style.display = isIOS ? 'block' : 'none';
    modal.style.display = 'flex';
}

function closeLoudAlarmSetupModal() {
    const modal = document.getElementById('loudAlarmSetupModal');
    if (modal) modal.style.display = 'none';
    if (previewAlarmAudioEl) {
        try { previewAlarmAudioEl.pause(); previewAlarmAudioEl.currentTime = 0; } catch (_) {}
    }
    const btn = document.getElementById('btnPreviewAlarmTone');
    if (btn) btn.textContent = '▶ Preview';
}

function togglePreviewAlarmTone() {
    const btn = document.getElementById('btnPreviewAlarmTone');
    const type = (USER_ATTENDANCE_STATE.clockedIn && !USER_ATTENDANCE_STATE.clockedOut) ? 'clock_out' : 'clock_in';
    if (btn && btn.dataset.playing === '1') {
        if (window.TDSAudio) TDSAudio.stopAlarmLoop();
        if (previewAlarmAudioEl) { try { previewAlarmAudioEl.pause(); previewAlarmAudioEl.currentTime = 0; } catch (_) {} }
        btn.dataset.playing = '0';
        btn.textContent = '▶ Preview Voice';
        return;
    }
    if (btn) { btn.dataset.playing = '1'; btn.textContent = '⏹ Stop'; }
    if (window.TDSAudio && typeof TDSAudio.playVoiceAnnouncement === 'function') {
        TDSAudio.playVoiceAnnouncement(type);
        setTimeout(() => {
            if (btn && btn.dataset.playing === '1') {
                btn.dataset.playing = '0';
                btn.textContent = '▶ Preview Voice';
            }
        }, 8500);
        return;
    }
    const audioUrl = (type === 'clock_out' ? '/asset/audio/tds-alarm-clock-out.wav?v=2' : '/asset/audio/tds-alarm-clock-in.wav?v=2');
    previewAlarmAudioEl = new Audio(audioUrl);
    previewAlarmAudioEl.addEventListener('ended', () => {
        if (btn) { btn.dataset.playing = '0'; btn.textContent = '▶ Preview Voice'; }
    });
    previewAlarmAudioEl.play().catch(() => {
        if (btn) { btn.dataset.playing = '0'; btn.textContent = '▶ Preview Voice'; }
    });
}

async function sendBackgroundDelayedAlarmTest(fromModal = false) {
    const type = (USER_ATTENDANCE_STATE.clockedIn && !USER_ATTENDANCE_STATE.clockedOut) ? 'clock_out' : 'clock_in';
    const barBtn = document.getElementById('btnBgAlarmTest');
    const modalBtn = document.getElementById('btnModalBgTest');
    const statusBox = document.getElementById('loudSetupTestStatus');

    const setStatus = (msg, isOk) => {
        if (fromModal && statusBox) {
            statusBox.style.display = 'block';
            statusBox.style.background = isOk ? '#d1fae5' : '#fee2e2';
            statusBox.style.color = isOk ? '#065f46' : '#991b1b';
            statusBox.textContent = msg;
        } else {
            showTopNotification(msg, isOk);
        }
    };

    if (barBtn) barBtn.disabled = true;
    if (modalBtn) modalBtn.disabled = true;

    try {
        // Fire the 6-second server-delayed push IMMEDIATELY (zero pre-delay so iPhone users locking their screen right away never abort the request!)
        const fireDelayed = () => fetch('/api/push_subscribe.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            credentials: 'include',
            keepalive: true,
            body: JSON.stringify({ action: 'test_self', type: type, delay: 6 })
        });

        setStatus('⏳ Swipe Home or LOCK your phone NOW! Background alert arriving in 6s…', true);
        let secs = 6;
        const cdTimer = setInterval(() => {
            secs--;
            if (secs > 0) {
                if (modalBtn) modalBtn.textContent = `⏳ Lock Screen / Swipe Home (${secs}s)…`;
                if (barBtn) barBtn.textContent = `⏳ Minimize Now (${secs}s)…`;
            } else {
                clearInterval(cdTimer);
            }
        }, 1000);

        let res = await fireDelayed();
        let data = await res.json();
        if (!data || data.status !== 'success') {
            clearInterval(cdTimer);
            const ok = await registerVapidPushSubscription(true);
            if (ok) {
                res = await fireDelayed();
                data = await res.json();
            }
        }
        clearInterval(cdTimer);
        if (data && data.status === 'success') {
            setStatus('✅ Background alarm delivered! If it did NOT pop up or only vibrated, check Silent Switch & Notification settings above.', true);
        } else {
            setStatus((data && data.message) || '⚠️ Could not deliver background test push.', false);
        }
    } catch (e) {
        setStatus('❌ Background test request interrupted. Wait 1 second after tapping before locking your phone.', false);
    } finally {
        if (barBtn) { barBtn.disabled = false; barBtn.textContent = '📲 Test in Background (6s)'; }
        if (modalBtn) { modalBtn.disabled = false; modalBtn.textContent = '📲 Send Background Pop-Up Test (6s)'; }
    }
}

function dismissPushPrompt() {
    const banner = document.getElementById('webPushPromptBanner');
    if (banner) banner.style.display = 'none';
    localStorage.setItem('tds_push_dismissed_' + getTodayStorageKey(), '1');
}

// Listen for real-time messages from Service Worker (push arrived, snooze clicked, or notification tapped)
if ('serviceWorker' in navigator) {
    navigator.serviceWorker.addEventListener('message', function(event) {
        const msg = event.data || {};
        if (msg.type === 'ATTENDANCE_ALARM_PUSH' && msg.payload) {
            // Only ring in-app looping alarm if tab is actively visible AND the push just arrived (<90s old)
            const isFresh = !msg.payload.sentAt || (Date.now() - msg.payload.sentAt) < 90000;
            if (document.visibilityState === 'visible' && isFresh) {
                showAttendanceReminderModal(msg.payload.type || 'clock_in', msg.payload.slot || 'push', false);
            }
        } else if (msg.type === 'ATTENDANCE_ALARM_SNOOZE') {
            snoozeAttendanceReminder(msg.minutes || 10);
        } else if (msg.type === 'ATTENDANCE_ALARM_FOCUS_CLOCK') {
            handleReminderPunchAction();
        }
    });
}

// ── 1-Tap Staff Alarm Onboarding Popup (for non-tech & remote-state staff) ──
let onboardMode = 'default'; // 'default' | 'ios_safari' | 'blocked'

function dismissAlarmOnboarding() {
    const modal = document.getElementById('alarmOnboardModal');
    if (modal) modal.style.display = 'none';
    try { sessionStorage.setItem('tds_onboard_skipped_session', '1'); } catch (_) {}
}

function showOnboardStatus(text, isSuccess) {
    const box = document.getElementById('onboardStatusMsg');
    if (!box) return;
    box.style.display = 'block';
    box.style.background = isSuccess ? '#ecfdf5' : '#fef2f2';
    box.style.color = isSuccess ? '#065f46' : '#991b1b';
    box.style.border = isSuccess ? '1px solid #6ee7b7' : '1px solid #fca5a5';
    box.textContent = text;
}

function maybeShowAlarmOnboardingPopup() {
    if (!USER_ATTENDANCE_STATE.isStaff || !ALARM_SCHEDULE.enabled || !ALARM_SCHEDULE.promptOnboard) return;
    // Skip Web Push onboarding popup if native Android APK alarm engine is already paired
    try {
        if (isNativeAndroidApk() && localStorage.getItem('tds_native_apk_paired') === '1') return;
    } catch (_) {}
    try {
        if (sessionStorage.getItem('tds_onboard_skipped_session') === '1') return;
    } catch (_) {}

    // Never collide with an active ringing alarm modal
    const alarmModal = document.getElementById('attendanceReminderModal');
    if (alarmModal && alarmModal.style.display === 'flex') return;

    const modal = document.getElementById('alarmOnboardModal');
    if (!modal) return;

    const isIOS = /iPhone|iPad|iPod/i.test(navigator.userAgent);
    const isStandalone = (window.matchMedia && window.matchMedia('(display-mode: standalone)').matches) || (window.navigator.standalone === true);

    const icon = document.getElementById('onboardPulseIcon');
    const badge = document.getElementById('onboardBadge');
    const title = document.getElementById('onboardTitle');
    const steps = document.getElementById('onboardStepsBox');
    const primaryBtn = document.getElementById('onboardPrimaryBtn');
    const skipBtn = document.getElementById('onboardSkipBtn');

    // Case 0: Inside Native Android APK v2+ (use native pairing deep link — avoids Chrome TWA Notification.requestPermission hang!)
    if (isNativeAndroidApk()) {
        onboardMode = 'native_apk';
        if (icon) { icon.textContent = '🔊'; icon.style.background = '#d1fae5'; icon.style.borderColor = '#10b981'; }
        if (badge) { badge.textContent = '1-TAP VOICE ALARM SETUP'; badge.style.background = '#ecfdf5'; badge.style.color = '#047857'; badge.style.borderColor = '#a7f3d0'; }
        if (title) title.textContent = 'Turn On Voice Attendance Alarms';
        if (steps) {
            steps.innerHTML =
                '<div style="margin-bottom:6px;"><strong>Step 1:</strong> Tap the big green button below.</div>' +
                '<div><strong>Step 2:</strong> Tap <strong>"Allow"</strong> when Android asks — your phone will speak &ldquo;Attention please, you have not clocked in/out today&rdquo; even when locked!</div>';
        }
        if (primaryBtn) {
            primaryBtn.textContent = '🔔 ACTIVATE VOICE ALARMS NOW';
            primaryBtn.style.background = 'linear-gradient(135deg,#10b981,#059669)';
        }
        if (skipBtn) skipBtn.style.display = 'block';
        modal.style.display = 'flex';
        return;
    }

    // Case 1: iPhone/iPad inside Safari browser (must Add to Home Screen first for iOS push)
    if (isIOS && !isStandalone) {
        onboardMode = 'ios_safari';
        if (icon) { icon.textContent = '📱'; icon.style.background = '#e0f2fe'; icon.style.borderColor = '#0284c7'; }
        if (badge) { badge.textContent = 'IPHONE 3-STEP SETUP'; badge.style.background = '#e0f2fe'; badge.style.color = '#0369a1'; badge.style.borderColor = '#bae6fd'; }
        if (title) title.textContent = 'Add App to iPhone Home Screen';
        if (steps) {
            steps.innerHTML =
                '<div style="margin-bottom:8px;"><strong>Step 1:</strong> Tap the <strong>Share button (⬆️)</strong> at the bottom of Safari.</div>' +
                '<div style="margin-bottom:8px;"><strong>Step 2:</strong> Scroll down and tap <strong>"Add to Home Screen" (➕)</strong>.</div>' +
                '<div><strong>Step 3:</strong> Open the new <strong>TDS Attendance</strong> icon on your Home Screen and tap <strong>Allow</strong>!</div>';
        }
        if (primaryBtn) {
            primaryBtn.textContent = '✅ Got It — Continue to Clock In';
            primaryBtn.style.background = 'linear-gradient(135deg,#0284c7,#0369a1)';
        }
        if (skipBtn) skipBtn.style.display = 'none';
        modal.style.display = 'flex';
        return;
    }

    if (!('Notification' in window) || !('serviceWorker' in navigator) || !('PushManager' in window)) {
        return;
    }

    // Already enabled — never show onboarding popup!
    if (Notification.permission === 'granted') {
        return;
    }

    // Case 2: Previously accidentally blocked
    if (Notification.permission === 'denied') {
        onboardMode = 'blocked';
        if (icon) { icon.textContent = '🔕'; icon.style.background = '#fef3c7'; icon.style.borderColor = '#f59e0b'; }
        if (badge) { badge.textContent = 'NOTIFICATIONS CURRENTLY BLOCKED'; badge.style.background = '#fef3c7'; badge.style.color = '#92400e'; badge.style.borderColor = '#fcd34d'; }
        if (title) title.textContent = 'Unblock Attendance Alarms';
        if (steps) {
            steps.innerHTML = isIOS
                ? '<div style="margin-bottom:6px;"><strong>Step 1:</strong> Open iPhone <strong>Settings → Notifications → TDS Attendance</strong>.</div><div><strong>Step 2:</strong> Turn ON <strong>Allow Notifications</strong>, then return here.</div>'
                : '<div style="margin-bottom:6px;"><strong>Step 1:</strong> Tap the <strong>Lock / Tune icon (🔒)</strong> next to the website address at the top.</div><div><strong>Step 2:</strong> Tap <strong>Permissions → Notifications → Allow</strong>, then tap below.</div>';
        }
        if (primaryBtn) {
            primaryBtn.textContent = '🔄 I Turned It On — Check Again';
            primaryBtn.style.background = 'linear-gradient(135deg,#f59e0b,#d97706)';
        }
        if (skipBtn) { skipBtn.style.display = 'block'; skipBtn.textContent = 'Continue to Clock In'; }
        modal.style.display = 'flex';
        return;
    }

    // Case 3: Default (not asked yet — Android Chrome, Edge, Desktop, iPhone Home Screen PWA)
    onboardMode = 'default';
    modal.style.display = 'flex';
}

async function handleOnboardEnableClick() {
    if (onboardMode === 'ios_safari') {
        dismissAlarmOnboarding();
        return;
    }
    if (onboardMode === 'blocked') {
        location.reload();
        return;
    }
    if (onboardMode === 'native_apk' || isNativeAndroidApk()) {
        const btn = document.getElementById('onboardPrimaryBtn');
        if (btn) { btn.disabled = true; btn.textContent = '⏳ Activating Native Voice Alarm…'; }
        try {
            await pairNativeAndroidAlarm();
        } finally {
            setTimeout(() => {
                if (btn) { btn.disabled = false; btn.textContent = '🔔 ACTIVATE VOICE ALARMS NOW'; }
            }, 2500);
        }
        return;
    }

    const btn = document.getElementById('onboardPrimaryBtn');
    if (btn) { btn.disabled = true; btn.textContent = '⏳ Waiting for you to tap Allow…'; }

    try {
        // Race with a 10s safety timeout so mobile browsers/TWAs can never hang forever on this screen
        const perm = await Promise.race([
            Notification.requestPermission(),
            new Promise((resolve) => setTimeout(() => resolve('timeout'), 10000))
        ]);
        if (perm === 'timeout') {
            showOnboardStatus('⚠️ Your browser did not show the Allow popup. Tap "Not now" below or enable Notifications in Phone Settings → Apps → TDS Attendance.', false);
            if (btn) { btn.disabled = false; btn.textContent = '🔄 Try Again'; }
            return;
        }
        if (perm === 'granted') {
            if (btn) btn.textContent = '⏳ Connecting your phone…';
            try { sessionStorage.removeItem('tds_push_last_sync'); } catch (_) {}
            const ok = await registerVapidPushSubscription(true);
            const banner = document.getElementById('webPushPromptBanner');
            if (banner) banner.style.display = 'none';
            const activeBar = document.getElementById('webPushActiveBar');
            if (activeBar) activeBar.style.display = 'flex';

            if (window.TDSAudio) { try { TDSAudio.playSuccess(); } catch (_) {} }
            showOnboardStatus(ok ? '🎉 All Done! Your phone will now remind you automatically!' : '✅ Permission granted! Alerts are now active.', true);
            if (btn) btn.textContent = '✅ Connected!';
            setTimeout(() => {
                const modal = document.getElementById('alarmOnboardModal');
                if (modal) modal.style.display = 'none';
            }, 1300);
        } else if (perm === 'denied') {
            showOnboardStatus('⚠️ You tapped Block. Tap the lock icon (🔒) beside the address bar to turn Notifications back ON.', false);
            if (btn) { btn.disabled = false; btn.textContent = '🔄 Try Again'; }
        } else {
            showOnboardStatus('ℹ️ Please tap the green button again and select "Allow" so your reminders work.', false);
            if (btn) { btn.disabled = false; btn.textContent = '🔔 TAP HERE TO TURN ON ALERTS'; }
        }
    } catch (e) {
        showOnboardStatus('⚠️ Could not activate alerts on this browser. You can still clock in normally.', false);
        if (btn) { btn.disabled = false; btn.textContent = '🔔 TAP HERE TO TURN ON ALERTS'; }
    }
}

// ── Native Android APK v2 Loud Alarm Bridge (Strictly inactive on Desktop, iPhone & Browser) ──
const IS_SERVER_NATIVE_APK = <?php echo (!empty($_SESSION['tds_apk_v2'])) ? 'true' : 'false'; ?>;

function isNativeAndroidApk() {
    const isAndroid = /Android/i.test(navigator.userAgent || '');
    if (!isAndroid) return false;
    const params = new URLSearchParams(window.location.search);
    if (params.get('tds_apk') === '2' || IS_SERVER_NATIVE_APK) {
        try { localStorage.setItem('tds_native_apk_v2', '1'); } catch (_) {}
        return true;
    }
    try { return localStorage.getItem('tds_native_apk_v2') === '1'; } catch (_) { return false; }
}

function dismissAndroidUpgradeBanner() {
    const b = document.getElementById('androidApkUpgradeBanner');
    if (b) b.style.display = 'none';
    try { localStorage.setItem('tds_android_upgrade_dismissed_' + getTodayStorageKey(), '1'); } catch (_) {}
}

function initAndroidUpgradeBanner() {
    if (!USER_ATTENDANCE_STATE.isStaff) return;
    const isAndroid = /Android/i.test(navigator.userAgent || '');
    if (!isAndroid || isNativeAndroidApk()) return;
    try {
        if (localStorage.getItem('tds_android_upgrade_dismissed_' + getTodayStorageKey()) === '1') return;
    } catch (_) {}
    const b = document.getElementById('androidApkUpgradeBanner');
    if (b) b.style.display = 'flex';
}

function initNativeAndroidAlarmBar() {
    if (!USER_ATTENDANCE_STATE.isStaff || !isNativeAndroidApk()) return;
    const bar = document.getElementById('nativeApkAlarmBar');
    if (!bar) return;

    const params = new URLSearchParams(window.location.search);
    if (params.get('native_paired') === '1') {
        try { localStorage.setItem('tds_native_apk_paired', '1'); } catch (_) {}
    }

    const isPaired = (() => {
        try { return localStorage.getItem('tds_native_apk_paired') === '1'; } catch (_) { return false; }
    })();

    const iconEl = document.getElementById('nativeApkAlarmIcon');
    const textEl = document.getElementById('nativeApkAlarmText');
    const pairBtn = document.getElementById('btnPairNativeAlarm');
    const testBtn = document.getElementById('btnTestNativeAlarm');

    bar.style.display = 'flex';
    if (isPaired) {
        bar.style.background = 'rgba(16,185,129,0.11)';
        bar.style.borderColor = 'rgba(16,185,129,0.4)';
        if (iconEl) iconEl.textContent = '✅';
        if (textEl) textEl.innerHTML = '<strong>Loud Native Android Alarm Active</strong> — exact lock-screen pop-up &amp; loud siren enabled automatically.';
        if (pairBtn) {
            pairBtn.textContent = '🔄 Re-Sync Schedule';
            pairBtn.style.background = '#10439f';
            pairBtn.style.boxShadow = 'none';
        }
        if (testBtn) testBtn.style.display = 'inline-block';
        // Hide redundant Web Push bar once native engine is active so UI stays crisp
        const wpBanner = document.getElementById('webPushPromptBanner');
        const wpActive = document.getElementById('webPushActiveBar');
        if (wpBanner) wpBanner.style.display = 'none';
        if (wpActive) wpActive.style.display = 'none';
    }
}

async function pairNativeAndroidAlarm() {
    const btn = document.getElementById('btnPairNativeAlarm');
    if (btn) { btn.disabled = true; btn.textContent = '⏳ Connecting…'; }
    try {
        const res = await fetch('/api/mobile_alarm_api.php?action=issue_token&v=2.0.0', { credentials: 'include' });
        const data = await res.json();
        if (!data || data.status !== 'success' || !data.token) {
            showTopNotification((data && data.message) || 'Could not issue native alarm token.', false);
            return;
        }
        const deepLink = 'tdsattendance://pair?token=' + encodeURIComponent(data.token)
            + '&staff=' + encodeURIComponent(data.staff_id || '')
            + '&name=' + encodeURIComponent(data.staff_name || 'Staff Member');
        window.location.href = deepLink;
    } catch (e) {
        showTopNotification('Could not connect to native alarm engine.', false);
    } finally {
        setTimeout(() => {
            if (btn) { btn.disabled = false; btn.textContent = '🔔 Activate Loud Native Alarm'; }
        }, 2500);
    }
}

function triggerNativeAndroidAlarmTest() {
    const type = (USER_ATTENDANCE_STATE.clockedIn && !USER_ATTENDANCE_STATE.clockedOut) ? 'clock_out' : 'clock_in';
    window.location.href = 'tdsattendance://test-alarm?delay=6&type=' + encodeURIComponent(type);
}

// Start alarm monitor on dashboard load
document.addEventListener('DOMContentLoaded', function() {
    // Auto-clear stale alarm notifications from phone tray once user has clocked in or out
    if (USER_ATTENDANCE_STATE.clockedOut) {
        clearSystemAlarmNotifications();
    } else if (USER_ATTENDANCE_STATE.clockedIn) {
        clearSystemAlarmNotifications('clock_in');
    }

    const loudSetupModal = document.getElementById('loudAlarmSetupModal');
    if (loudSetupModal) {
        loudSetupModal.addEventListener('click', function(e) {
            if (e.target === loudSetupModal) closeLoudAlarmSetupModal();
        });
    }

    checkAttendanceReminders();
    setInterval(checkAttendanceReminders, 20000);
    initPushNotificationBanner();
    initNativeAndroidAlarmBar();
    initAndroidUpgradeBanner();
    setTimeout(maybeShowAlarmOnboardingPopup, 1200);

    // Restore staff member's preferred clocking method (e.g. Thumbprint) immediately for faster low-RAM performance
    try {
        const lastMode = localStorage.getItem('tds_last_clock_mode');
        if (lastMode === 'thumbprint' && document.getElementById('tabBioBtn')) {
            switchClockMode('thumbprint');
        }
    } catch (_) {}

    // If user tapped a background push alarm notification to open the app, focus clocking card immediately
    const urlParams = new URLSearchParams(window.location.search);
    const alarmAction = urlParams.get('alarm_action');
    if (alarmAction === 'clock_in' || alarmAction === 'clock_out') {
        setTimeout(() => {
            if ((alarmAction === 'clock_in' && !USER_ATTENDANCE_STATE.clockedIn) ||
                (alarmAction === 'clock_out' && USER_ATTENDANCE_STATE.clockedIn && !USER_ATTENDANCE_STATE.clockedOut)) {
                handleReminderPunchAction();
            }
        }, 600);
    }
});
</script>

<script src="/asset/js/idle-logout.js?v=<?php echo $idle_logout_version; ?>" defer></script>
</body>
</html>



