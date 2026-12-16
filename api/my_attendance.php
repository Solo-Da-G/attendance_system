<?php
include(__DIR__ . "/includes/config.php");

if (empty($_SESSION['staff_id'])) {
    header("Location: index.php");
    exit;
}

$staff_id = $_SESSION['staff_id'];
$from = isset($_GET['from']) ? trim($_GET['from']) : '';
$to = isset($_GET['to']) ? trim($_GET['to']) : '';

$hasFwTable = function_exists('db_has_table') ? db_has_table($conn, 'field_work_comments') : false;
$fwExpr = $hasFwTable
    ? "(SELECT GROUP_CONCAT(fw.comment ORDER BY fw.created_at ASC SEPARATOR ' | ') FROM field_work_comments fw WHERE fw.staff_id = attendance.staff_id AND DATE(fw.created_at) = DATE(attendance.clock_in))"
    : "NULL";

$rows = [];
if ($from !== '' && $to !== '') {
    $stmt = $conn->prepare("SELECT clock_in, clock_out, status, total_hours, work_mode, wfh_task, {$fwExpr} AS field_comment FROM attendance WHERE staff_id = ? AND DATE(clock_in) BETWEEN ? AND ? ORDER BY clock_in DESC");
    $stmt->bind_param("sss", $staff_id, $from, $to);
    $stmt->execute();
    $res = $stmt->get_result();
    while ($r = $res->fetch_assoc()) $rows[] = $r;
    $stmt->close();
} else {
    $stmt = $conn->prepare("SELECT clock_in, clock_out, status, total_hours, work_mode, wfh_task, {$fwExpr} AS field_comment FROM attendance WHERE staff_id = ? ORDER BY clock_in DESC LIMIT 200");
    $stmt->bind_param("s", $staff_id);
    $stmt->execute();
    $res = $stmt->get_result();
    while ($r = $res->fetch_assoc()) $rows[] = $r;
    $stmt->close();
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
  <link rel="apple-touch-icon" href="/asset/img/tds_logo.png">
<title>My Attendance</title>
<link rel="stylesheet" href="/asset/css/style.css">
</head>
<body class="app-page attendance-page">

<?php include(__DIR__ . "/includes/sidebar.php"); ?>

<div class="content">
  <h2>My Attendance</h2>
  <p class="subtitle">Your personal attendance history</p>

  <form method="GET">
    <label>From:</label>
    <input type="date" name="from" value="<?php echo htmlspecialchars($from); ?>">
    <label>To:</label>
    <input type="date" name="to" value="<?php echo htmlspecialchars($to); ?>">
    <button type="submit">Filter</button>
    <a href="my_attendance.php" style="margin-left:10px; color:var(--primary); font-weight:600;">Reset</a>
    <button type="button" class="print-btn" onclick="window.print()">🖨️ Print</button>
  </form>

  <div class="table-card">
    <div class="table-scroll">
      <table class="responsive-table">
        <thead>
          <tr>
            <th>Date</th>
            <th>Work Mode</th>
            <th>Time In</th>
            <th>Time Out</th>
            <th>Status</th>
            <th>Total Hours</th>
            <th>Comment / Reason</th>
          </tr>
        </thead>
        <tbody>
          <?php if (!empty($rows)): ?>
            <?php foreach ($rows as $row): ?>
              <?php
                $date = date("Y-m-d", strtotime($row['clock_in']));
                $timeIn = date("h:i A", strtotime($row['clock_in']));
                $timeOut = $row['clock_out'] ? date("h:i A", strtotime($row['clock_out'])) : "—";
                $statusClass = strtolower($row['status'] ?? 'in');
                $hrs = isset($row['total_hours']) ? (float)$row['total_hours'] : 0;

                $workMode = strtolower((string)($row['work_mode'] ?? 'office'));
                if ($workMode === 'wfh') {
                    $taskTitle = !empty($row['wfh_task']) ? 'Task: ' . htmlspecialchars($row['wfh_task']) : 'Work From Home';
                    $modeBadge = '<span class="badge" style="background:#fef3c7; color:#b45309; padding:4px 8px; border-radius:6px; font-weight:700; font-size:11px;" title="' . $taskTitle . '">🏠 Remote</span>';
                } elseif ($workMode === 'hybrid') {
                    $modeBadge = '<span class="badge" style="background:#f3e8ff; color:#7e22ce; padding:4px 8px; border-radius:6px; font-weight:700; font-size:11px;" title="Clocked in at home, clocked out at branch">🔄 Hybrid</span>';
                } else {
                    $modeBadge = '<span class="badge" style="background:#e0f2fe; color:#0369a1; padding:4px 8px; border-radius:6px; font-weight:700; font-size:11px;">🏢 Office</span>';
                }

                $myCommentParts = [];
                if (!empty(trim((string)($row['field_comment'] ?? '')))) {
                    $myCommentParts[] = '<span style="display:inline-block;background:#fef3c7;color:#92400e;border:1px solid #fcd34d;padding:2px 7px;border-radius:7px;font-size:11.5px;font-weight:700;">🏃 ' . htmlspecialchars($row['field_comment']) . '</span>';
                }
                if (!empty(trim((string)($row['wfh_task'] ?? '')))) {
                    $myCommentParts[] = '<span style="display:inline-block;background:#e0f2fe;color:#0369a1;border:1px solid #bae6fd;padding:2px 7px;border-radius:7px;font-size:11.5px;font-weight:600;">📝 ' . htmlspecialchars($row['wfh_task']) . '</span>';
                }
                $myCommentHtml = !empty($myCommentParts) ? implode('<br>', $myCommentParts) : '<span style="color:#94a3b8;">—</span>';
              ?>
              <tr>
                <td data-label="Date"><?php echo htmlspecialchars($date); ?></td>
                <td data-label="Work Mode"><?php echo $modeBadge; ?></td>
                <td data-label="Time In"><?php echo htmlspecialchars($timeIn); ?></td>
                <td data-label="Time Out"><?php echo htmlspecialchars($timeOut); ?></td>
                <td data-label="Status" class="status <?php echo htmlspecialchars($statusClass); ?>"><?php echo ($row['status'] === 'missed_out' ? 'missed(clockout)' : htmlspecialchars($row['status'] ?? 'in')); ?></td>
                <td data-label="Total Hours"><?php echo htmlspecialchars(number_format($hrs, 2)); ?> hrs</td>
                <td data-label="Comment / Reason"><?php echo $myCommentHtml; ?></td>
              </tr>
            <?php endforeach; ?>
          <?php else: ?>
            <tr><td colspan="7" style="text-align:center;">No attendance records found</td></tr>
          <?php endif; ?>
        </tbody>
      </table>
    </div>
  </div>

  <div class="footer">&copy; <?php echo date("Y"); ?> Attendance System | Powered by Solomon</div>
</div>

</body>
</html>
