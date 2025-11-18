<?php
session_start();
require_once '../db.php'; // expects $conn (mysqli)

if (!isset($_SESSION['user']) || $_SESSION['user']['role'] !== 'Consumer') {
    header('Location: ../login.php');
    exit();
}

$user = $_SESSION['user'];
$userId = (int)$user['user_id'];
$username = $user['username'];
$role = $user['role'];

// --- Audit log (ISO-ready)
$ip = $_SERVER['REMOTE_ADDR'] ?? 'Unknown';
$userAgent = $_SERVER['HTTP_USER_AGENT'] ?? 'Unknown';
$actionType = 'View';
$actionDetail = 'Visited Consumer Dashboard (Admin-style final)';
$status = 'Success';

$auditStmt = $conn->prepare("
    INSERT INTO audit_logs 
    (user_id, username, role, ip_address, user_agent, action_type, action_detail, status)
    VALUES (?, ?, ?, ?, ?, ?, ?, ?)
");
if ($auditStmt) {
    $auditStmt->bind_param("isssssss", $userId, $username, $role, $ip, $userAgent, $actionType, $actionDetail, $status);
    $auditStmt->execute();
    $auditStmt->close();
}

/* --------------------- KPI QUERIES --------------------- */

// Total Consumption (m³)
$totalConsumption = 0;
if ($stmt = $conn->prepare("
    SELECT COALESCE(SUM(m.consumption),0) AS total
    FROM meter_readings m
    JOIN households h ON m.household_id = h.household_id
    WHERE h.user_id = ?
")) {
    $stmt->bind_param("i", $userId);
    $stmt->execute();
    $res = $stmt->get_result();
    $row = $res->fetch_assoc();
    $totalConsumption = (int)$row['total'];
    $stmt->close();
}

// Latest Bill (most recent)
$latestBill = null;
if ($stmt = $conn->prepare("
    SELECT b.*, h.meter_number
    FROM billings b
    JOIN households h ON b.household_id = h.household_id
    WHERE h.user_id = ?
    ORDER BY b.billing_date DESC
    LIMIT 1
")) {
    $stmt->bind_param("i", $userId);
    $stmt->execute();
    $res = $stmt->get_result();
    $latestBill = $res->fetch_assoc();
    $stmt->close();
}

// Next Due Date (nearest unpaid)
$nextDue = null;
if ($stmt = $conn->prepare("
    SELECT b.billing_id, b.due_date, b.amount_due
    FROM billings b
    JOIN households h ON b.household_id = h.household_id
    WHERE h.user_id = ? AND b.billing_status = 'Unpaid' AND b.due_date >= CURDATE()
    ORDER BY b.due_date ASC
    LIMIT 1
")) {
    $stmt->bind_param("i", $userId);
    $stmt->execute();
    $res = $stmt->get_result();
    $nextDue = $res->fetch_assoc();
    $stmt->close();
}

// Current Bill & Payment Status summary (aggregate info)
$paymentSummary = ['last_payment_date' => null, 'last_payment_amount' => 0.0, 'pending_payments' => 0];
if ($stmt = $conn->prepare("
    SELECT COALESCE(MAX(p.payment_date), NULL) AS last_payment_date, COALESCE(MAX(p.amount_paid),0) AS last_payment_amount
    FROM payments p
    JOIN billings b ON p.billing_id = b.billing_id
    JOIN households h ON b.household_id = h.household_id
    WHERE h.user_id = ?
")) {
    $stmt->bind_param("i", $userId);
    $stmt->execute();
    $res = $stmt->get_result();
    if ($r = $res->fetch_assoc()) {
        $paymentSummary['last_payment_date'] = $r['last_payment_date'];
        $paymentSummary['last_payment_amount'] = (float)$r['last_payment_amount'];
    }
    $stmt->close();
}
if ($stmt = $conn->prepare("
    SELECT COUNT(*) AS cnt
    FROM billings b
    JOIN households h ON b.household_id = h.household_id
    WHERE h.user_id = ? AND b.billing_status IN ('Unpaid','Overdue')
")) {
    $stmt->bind_param("i", $userId);
    $stmt->execute();
    $res = $stmt->get_result();
    $r = $res->fetch_assoc();
    $paymentSummary['pending_payments'] = (int)$r['cnt'];
    $stmt->close();
}

/* --------------------- ANALYTICS DATA --------------------- */

// Personal Water Consumption Trend (monthly last 12)
$consumptionMonths = [];
$consumptionValues = [];
if ($stmt = $conn->prepare("
    SELECT DATE_FORMAT(m.reading_date, '%Y-%m') AS mon, COALESCE(SUM(m.consumption),0) AS total
    FROM meter_readings m
    JOIN households h ON m.household_id = h.household_id
    WHERE h.user_id = ?
    GROUP BY mon
    ORDER BY mon DESC
    LIMIT 12
")) {
    $stmt->bind_param("i", $userId);
    $stmt->execute();
    $res = $stmt->get_result();
    while ($r = $res->fetch_assoc()) {
        $consumptionMonths[] = $r['mon'];
        $consumptionValues[] = (int)$r['total'];
    }
    $stmt->close();
}
$consumptionMonths = array_reverse($consumptionMonths);
$consumptionValues = array_reverse($consumptionValues);

// Billing History (monthly totals last 12)
$billingMonths = [];
$billingAmounts = [];
if ($stmt = $conn->prepare("
    SELECT DATE_FORMAT(b.billing_date,'%Y-%m') AS mon, COALESCE(SUM(b.amount_due),0) AS total_due
    FROM billings b
    JOIN households h ON b.household_id = h.household_id
    WHERE h.user_id = ?
    GROUP BY mon
    ORDER BY mon DESC
    LIMIT 12
")) {
    $stmt->bind_param("i", $userId);
    $stmt->execute();
    $res = $stmt->get_result();
    while ($r = $res->fetch_assoc()) {
        $billingMonths[] = $r['mon'];
        $billingAmounts[] = (float)$r['total_due'];
    }
    $stmt->close();
}
$billingMonths = array_reverse($billingMonths);
$billingAmounts = array_reverse($billingAmounts);

// Detailed billing table (last 24 bills)
$billingTable = [];
if ($stmt = $conn->prepare("
    SELECT b.billing_id, b.billing_date, b.due_date, b.total_consumption, b.amount_due, b.billing_status, b.base_charge, b.excess_cubic, b.excess_charge
    FROM billings b
    JOIN households h ON b.household_id = h.household_id
    WHERE h.user_id = ?
    ORDER BY b.billing_date DESC
    LIMIT 24
")) {
    $stmt->bind_param("i", $userId);
    $stmt->execute();
    $res = $stmt->get_result();
    while ($r = $res->fetch_assoc()) $billingTable[] = $r;
    $stmt->close();
}

// Forecasted Monthly Usage (predicted vs actual) - last 6
$forecastLabels = [];
$forecastPredicted = [];
$forecastActual = [];
if ($stmt = $conn->prepare("
    SELECT f.forecast_date, f.predicted_value, f.actual_value
    FROM forecasts f
    JOIN households h ON f.household_id = h.household_id
    WHERE h.user_id = ? AND f.forecast_type = 'Usage'
    ORDER BY f.forecast_date DESC
    LIMIT 6
")) {
    $stmt->bind_param("i", $userId);
    $stmt->execute();
    $res = $stmt->get_result();
    while ($r = $res->fetch_assoc()) {
        $forecastLabels[] = $r['forecast_date'];
        $forecastPredicted[] = (float)$r['predicted_value'];
        $forecastActual[] = isset($r['actual_value']) ? (float)$r['actual_value'] : null;
    }
    $stmt->close();
}
$forecastLabels = array_reverse($forecastLabels);
$forecastPredicted = array_reverse($forecastPredicted);
$forecastActual = array_reverse($forecastActual);

// Payment Method Summary (count & totals)
$paymentMethods = [];
$paymentCounts = [];
$paymentSums = [];
if ($stmt = $conn->prepare("
    SELECT COALESCE(p.payment_method,'Unknown') AS method, COUNT(*) AS cnt, COALESCE(SUM(p.amount_paid),0) AS total
    FROM payments p
    JOIN billings b ON p.billing_id = b.billing_id
    JOIN households h ON b.household_id = h.household_id
    WHERE h.user_id = ?
    GROUP BY method
    ORDER BY total DESC
")) {
    $stmt->bind_param("i", $userId);
    $stmt->execute();
    $res = $stmt->get_result();
    while ($r = $res->fetch_assoc()) {
        $paymentMethods[] = $r['method'];
        $paymentCounts[] = (int)$r['cnt'];
        $paymentSums[] = (float)$r['total'];
    }
    $stmt->close();
}

// Notifications & Alerts: Unpaid / Overdue (top 6)
$unpaidAlerts = [];
if ($stmt = $conn->prepare("
    SELECT b.billing_id, b.billing_date, b.due_date, b.amount_due, b.billing_status
    FROM billings b
    JOIN households h ON b.household_id = h.household_id
    WHERE h.user_id = ? AND b.billing_status IN ('Unpaid','Overdue')
    ORDER BY CASE WHEN b.billing_status='Overdue' THEN 0 ELSE 1 END, b.due_date ASC
    LIMIT 6
")) {
    $stmt->bind_param("i", $userId);
    $stmt->execute();
    $res = $stmt->get_result();
    while ($r = $res->fetch_assoc()) $unpaidAlerts[] = $r;
    $stmt->close();
}

// High usage detection (compare to avg)
$avgConsumption = 0;
$highUsageMonths = [];
if (count($consumptionValues) > 0) {
    $avgConsumption = array_sum($consumptionValues) / count($consumptionValues);
    foreach ($consumptionMonths as $i => $mon) {
        if ($consumptionValues[$i] > ($avgConsumption * 1.5)) {
            $highUsageMonths[] = ['mon' => $mon, 'value' => $consumptionValues[$i]];
        }
    }
}

$current_page = basename($_SERVER['PHP_SELF']);
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <title>Consumer Dashboard — BAWASA</title>
  <meta name="viewport" content="width=device-width,initial-scale=1">
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">
  <link href="https://fonts.googleapis.com/css2?family=Poppins:wght@300;400;600;700&display=swap" rel="stylesheet">
  <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.1/font/bootstrap-icons.css" rel="stylesheet">
  <script src="https://cdn.jsdelivr.net/npm/chart.js"></script>

  <style>
    :root{
      --bawasa-navy: #003B73;
      --bawasa-accent: #E63946;
      --bg-aqua: #E6FBFF;
      --card-bg: #FFFFFF;
      --card-shadow: 0 6px 18px rgba(0,59,115,0.06);
      --sidebar-collapsed:72px;
      --sidebar-expanded:240px;
    }
    body { font-family:'Poppins',sans-serif; background:var(--bg-aqua); margin:0; }
    /* Sidebar */
    .sidebar { position:fixed; inset:0 auto 0 0; width:var(--sidebar-collapsed); background:var(--bawasa-navy); color:#fff; min-height:100vh; transition:width .25s; overflow:hidden; z-index:1030; }
    .sidebar.expanded { width:var(--sidebar-expanded); }
    .sidebar .brand{ display:flex; align-items:center; justify-content:space-between; padding:.75rem; }
    .toggle-btn{ background:none; border:0; color:#fff; font-size:1.3rem; cursor:pointer; }
    .sidebar .nav-link{ color:#fff; display:flex; gap:.75rem; padding:.6rem .9rem; margin:.15rem .5rem; border-radius:.5rem; text-decoration:none; }
    .sidebar .nav-link.active{ background:rgba(255,255,255,.12); border-left:4px solid var(--bawasa-accent); padding-left:.65rem; }
    .sidebar:not(.expanded) .nav-link span, .sidebar:not(.expanded) .brand h4 { display:none; }
    /* content */
    .content { margin-left:var(--sidebar-collapsed); transition:margin-left .25s; padding:20px; }
    .content.full { margin-left:var(--sidebar-expanded); }
    @media (max-width:768px){ .sidebar{ transform:translateX(-100%); } .sidebar.active{ transform:translateX(0);} .content, .content.full{ margin-left:0; } }
    /* KPI card style (match Admin/Staff) */
    .kpi-card {
      background: linear-gradient(180deg,#fff,#fff);
      border-radius:12px;
      padding:16px;
      box-shadow: var(--card-shadow);
      display:flex;
      flex-direction:column;
      justify-content:space-between;
      min-height:92px;
      border-left:6px solid var(--bawasa-navy);
    }
    .kpi-title { color:#6E7D8B; font-size:0.95rem; margin-bottom:6px; }
    .kpi-value { color:var(--bawasa-navy); font-weight:700; font-size:1.45rem; }
    .kpi-sub { color:#6E7D8B; font-size:0.85rem; margin-top:6px; }
    .chart-card { background:var(--card-bg); border-radius:10px; padding:14px; box-shadow: var(--card-shadow); margin-bottom:16px; }
    .alert-card { background: #fff; border-left:4px solid var(--bawasa-accent); padding:12px; border-radius:8px; margin-bottom:10px; box-shadow: var(--card-shadow); }
    .small-muted { color:#6E7D8B; font-size:.9rem; }
    table.data-table tbody tr td { vertical-align: middle; }
  </style>
</head>
<body>
<div class="d-flex">
  <!-- Sidebar -->
  <aside id="sidebar" class="sidebar">
    <div class="brand">
      <h4>BAWASA</h4>
      <button id="toggleSidebar" class="toggle-btn" aria-label="Toggle sidebar"><i class="bi bi-list"></i></button>
    </div>
    <hr class="text-white-50 my-2" />
    <nav class="nav flex-column pb-3">
      <a href="consumerDashboard.php" class="nav-link <?= $current_page==='consumerDashboard.php' ? 'active':'' ?>">
        <i class="bi bi-speedometer2"></i><span>Dashboard</span>
      </a>
      <a href="consumerProfile.php" class="nav-link <?= $current_page==='consumerProfile.php' ? 'active':'' ?>">
        <i class="bi bi-person-circle"></i><span>Profile</span>
      </a>
      <a href="consumerReceipts.php" class="nav-link <?= $current_page==='consumerReceipts.php' ? 'active':'' ?>">
        <i class="bi bi-receipt"></i><span>Receipts</span>
      </a>
      <a href="consumerBillings.php" class="nav-link <?= $current_page==='consumerBillings.php' ? 'active':'' ?>">
        <i class="bi bi-file-earmark-text"></i><span>Billings</span>
      </a>
      <a href="consumerPayments.php" class="nav-link <?= $current_page==='consumerPayments.php' ? 'active':'' ?>">
        <i class="bi bi-credit-card"></i><span>Payments</span>
      </a>
      <a href="../logout.php" class="nav-link text-danger"><i class="bi bi-box-arrow-right"></i><span>Logout</span></a>
    </nav>
  </aside>

  <!-- Main content -->
  <div id="mainContent" class="content">
    <div class="d-flex align-items-center justify-content-between mb-3">
      <h2 style="color:var(--bawasa-navy)">Welcome, <?= htmlspecialchars($user['full_name']) ?></h2>
      <div class="small-muted">Consumer Dashboard — Real-time</div>
    </div>

    <!-- KPI Row (4 cards) -->
    <div class="row g-3 mb-3">
      <div class="col-md-3">
        <div class="kpi-card">
          <div>
            <div class="kpi-title">Total Consumption (m³)</div>
            <div class="kpi-value"><?= number_format($totalConsumption) ?></div>
          </div>
          <div class="kpi-sub">All-time total</div>
        </div>
      </div>

      <div class="col-md-3">
        <div class="kpi-card">
          <div>
            <div class="kpi-title">Current Bill</div>
            <div class="kpi-value"><?= $latestBill ? '₱'.number_format($latestBill['amount_due'],2) : '—' ?></div>
          </div>
          <div class="kpi-sub"><?= $latestBill ? 'Billed: '.htmlspecialchars($latestBill['billing_date']) : 'No bill yet' ?></div>
        </div>
      </div>

      <div class="col-md-3">
        <div class="kpi-card">
          <div>
            <div class="kpi-title">Next Due Date</div>
            <div class="kpi-value"><?= $nextDue ? htmlspecialchars($nextDue['due_date']) : 'No upcoming due' ?></div>
          </div>
          <div class="kpi-sub"><?= $nextDue ? '₱'.number_format($nextDue['amount_due'],2) : '' ?></div>
        </div>
      </div>

      <div class="col-md-3">
        <div class="kpi-card">
          <div>
            <div class="kpi-title">Current Bill & Payment Status</div>
            <div class="kpi-value">
              <?php
                if (!$latestBill) {
                    echo '—';
                } else {
                    echo htmlspecialchars($latestBill['billing_status']);
                }
              ?>
            </div>
          </div>
          <div class="kpi-sub">
            <?= $paymentSummary['pending_payments'] > 0 ? $paymentSummary['pending_payments'].' pending' : 'No pending payments' ?>
            <?php if ($paymentSummary['last_payment_date']): ?>
              · Last payment: <?= htmlspecialchars($paymentSummary['last_payment_date']) ?> (₱<?= number_format($paymentSummary['last_payment_amount'],2) ?>)
            <?php endif; ?>
          </div>
        </div>
      </div>
    </div>

    <!-- Analytics Section (charts + tables) -->
    <div class="row gy-3">
      <div class="col-lg-8">
        <div class="chart-card">
          <div class="d-flex justify-content-between align-items-center mb-2">
            <h5 class="mb-0">Personal Water Consumption Trend</h5>
            <small class="small-muted">Monthly (last 12)</small>
          </div>
          <canvas id="consumptionTrend" height="120"></canvas>
        </div>

        <div class="chart-card">
          <div class="d-flex justify-content-between align-items-center mb-2">
            <h5 class="mb-0">Forecasted Monthly Usage (Predicted vs Actual)</h5>
            <small class="small-muted">Last 6 forecasts</small>
          </div>
          <canvas id="forecastUsage" height="100"></canvas>
        </div>

        <div class="chart-card">
          <div class="d-flex justify-content-between align-items-center mb-2">
            <h5 class="mb-0">Billing History</h5>
            <small class="small-muted">Amount due (last 12 months) · Scroll for details</small>
          </div>
          <canvas id="billingHistory" height="80"></canvas>
          <div class="mt-3 table-responsive">
            <table class="table table-sm table-striped data-table">
              <thead>
                <tr>
                  <th>Date</th><th>Due</th><th>Consumption (m³)</th><th>Amount</th><th>Status</th>
                </tr>
              </thead>
              <tbody>
                <?php foreach ($billingTable as $b): ?>
                  <tr>
                    <td><?= htmlspecialchars($b['billing_date']) ?></td>
                    <td><?= htmlspecialchars($b['due_date']) ?></td>
                    <td><?= number_format($b['total_consumption'] ?? 0) ?></td>
                    <td>₱<?= number_format($b['amount_due'],2) ?></td>
                    <td>
                      <?php if ($b['billing_status']==='Paid'): ?>
                        <span class="badge bg-success">Paid</span>
                      <?php elseif ($b['billing_status']==='Overdue'): ?>
                        <span class="badge bg-danger">Overdue</span>
                      <?php else: ?>
                        <span class="badge bg-warning text-dark">Unpaid</span>
                      <?php endif; ?>
                    </td>
                  </tr>
                <?php endforeach; ?>
                <?php if(count($billingTable)===0): ?>
                  <tr><td colspan="5" class="text-center small-muted">No billing records yet.</td></tr>
                <?php endif; ?>
              </tbody>
            </table>
          </div>
        </div>
      </div>

      <div class="col-lg-4">
        <div class="chart-card mb-3">
          <div class="d-flex justify-content-between align-items-center mb-2">
            <h6 class="mb-0">Payment Method Summary</h6>
            <small class="small-muted">Count / Total</small>
          </div>
          <canvas id="paymentMethod" height="160"></canvas>
          <div class="mt-2">
            <?php if(count($paymentMethods)>0): ?>
              <?php for($i=0;$i<count($paymentMethods);$i++): ?>
                <div class="d-flex justify-content-between small-muted mb-1">
                  <div><?= htmlspecialchars($paymentMethods[$i]) ?></div>
                  <div>₱<?= number_format($paymentSums[$i],2) ?> · <?= $paymentCounts[$i] ?> tx</div>
                </div>
              <?php endfor; ?>
            <?php else: ?>
              <div class="small-muted">No payment records yet.</div>
            <?php endif; ?>
          </div>
        </div>

        <div class="chart-card mb-3">
          <h6 class="mb-0">Notifications & Alerts</h6>
          <div class="mt-2">
            <?php if(count($unpaidAlerts)===0): ?>
              <div class="alert-card">No unpaid or overdue bills. Good job!</div>
            <?php else: ?>
              <?php foreach($unpaidAlerts as $u): ?>
                <div class="alert-card">
                  <div class="d-flex justify-content-between">
                    <div>
                      <strong>Bill ₱<?= number_format($u['amount_due'],2) ?></strong>
                      <div class="small-muted">Billed: <?= htmlspecialchars($u['billing_date']) ?></div>
                      <div class="small-muted">Due: <?= htmlspecialchars($u['due_date']) ?></div>
                    </div>
                    <div class="text-end">
                      <?php if($u['billing_status']==='Overdue'): ?>
                        <div class="badge bg-danger">Overdue</div>
                      <?php else: ?>
                        <div class="badge bg-warning text-dark">Unpaid</div>
                      <?php endif; ?>
                    </div>
                  </div>
                </div>
              <?php endforeach; ?>
            <?php endif; ?>

            <?php if(count($highUsageMonths)>0): ?>
              <div class="mt-3">
                <h6 class="mb-2">High Usage Alerts</h6>
                <?php foreach($highUsageMonths as $h): ?>
                  <div class="alert-card" style="border-left-color:#f39c12">
                    <div>
                      <strong><?= htmlspecialchars($h['mon']) ?> — <?= number_format($h['value']) ?> m³</strong>
                      <div class="small-muted">Above average (<?= number_format($avgConsumption,2) ?> m³)</div>
                    </div>
                  </div>
                <?php endforeach; ?>
              </div>
            <?php endif; ?>
          </div>
        </div>

      </div>
    </div>

  </div>
</div>

<script>
  // Sidebar toggle
  const sidebar = document.getElementById('sidebar');
  const toggleBtn = document.getElementById('toggleSidebar');
  const content = document.getElementById('mainContent');
  toggleBtn.addEventListener('click', () => {
    sidebar.classList.toggle('expanded');
    content.classList.toggle('full');
  });

  // Consumption Trend
  const consumptionLabels = <?= json_encode($consumptionMonths) ?>;
  const consumptionData = <?= json_encode($consumptionValues) ?>;
  new Chart(document.getElementById('consumptionTrend'), {
    type: 'line',
    data: {
      labels: consumptionLabels,
      datasets: [{
        label: 'Monthly Consumption (m³)',
        data: consumptionData,
        fill: true,
        tension: 0.28,
        borderColor: '#003B73',
        backgroundColor: 'rgba(0,59,115,0.08)',
        pointRadius:4
      }]
    },
    options: {
      responsive:true,
      plugins:{ legend:{ display:false } },
      scales:{ y:{ beginAtZero:true } }
    }
  });

  // Forecasted Usage (predicted vs actual)
  const forecastLabels = <?= json_encode($forecastLabels) ?>;
  const forecastPred = <?= json_encode($forecastPredicted) ?>;
  const forecastAct = <?= json_encode($forecastActual) ?>;
  new Chart(document.getElementById('forecastUsage'), {
    type: 'line',
    data: {
      labels: forecastLabels,
      datasets: [
        { label:'Predicted', data: forecastPred, borderColor:'#003B73', backgroundColor:'rgba(0,59,115,0.08)', tension:0.28 },
        { label:'Actual', data: forecastAct, borderColor:'#E63946', backgroundColor:'rgba(230,57,70,0.08)', tension:0.28 }
      ]
    },
    options: { responsive:true, plugins:{legend:{position:'top'}}, scales:{ y:{ beginAtZero:true } } }
  });

  // Billing History (bar)
  const billingLabels = <?= json_encode($billingMonths) ?>;
  const billingVals = <?= json_encode($billingAmounts) ?>;
  new Chart(document.getElementById('billingHistory'), {
    type: 'bar',
    data: {
      labels: billingLabels,
      datasets: [{
        label: 'Amount Due (₱)',
        data: billingVals,
        borderWidth:1,
        borderColor:'#003B73',
        backgroundColor:'rgba(0,59,115,0.12)'
      }]
    },
    options: { responsive:true, plugins:{legend:{display:false}}, scales:{ y:{ beginAtZero:true } } }
  });

  // Payment Method (pie)
  const payLabels = <?= json_encode($paymentMethods) ?>;
  const payVals = <?= json_encode($paymentSums) ?>;
  new Chart(document.getElementById('paymentMethod'), {
    type: 'pie',
    data: {
      labels: payLabels,
      datasets: [{ data: payVals, backgroundColor: ['#003B73','#2a9d8f','#E63946','#6E7D8B'], borderWidth:0 }]
    },
    options: { responsive:true, plugins:{legend:{position:'bottom'}} }
  });
</script>
</body>
</html>
