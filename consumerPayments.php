<?php 
session_start(); 
if (!isset($_SESSION['user']) || $_SESSION['user']['role'] !== 'Admin') {     
    header('Location: ../login.php');     
    exit(); 
} 

require '../db.php';  // expects $conn (mysqli)

// ----------------------
// Manual amount update via POST
// ----------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (isset($_POST['action']) && $_POST['action'] === 'update_amount' && isset($_POST['payment_id'])) {
        $paymentId = intval($_POST['payment_id']);
        $manualAmount = floatval($_POST['manual_amount']);
        $stmt = $conn->prepare("UPDATE payments SET amount_paid = ? WHERE payment_id = ?");
        $stmt->bind_param('di', $manualAmount, $paymentId);
        $stmt->execute();

        // Audit log
        $logStmt = $conn->prepare("INSERT INTO audit_logs (user_id, username, role, ip_address, user_agent, action_type, action_detail, affected_table, affected_id, status) VALUES (?, ?, ?, ?, ?, 'Update', ?, 'payments', ?, 'Success')");
        $detail = "Manual override: set amount_paid = {$manualAmount} for payment_id {$paymentId}";
        $ip = $_SERVER['REMOTE_ADDR'] ?? '';
        $ua = $_SERVER['HTTP_USER_AGENT'] ?? '';
        $userId = intval($_SESSION['user']['user_id']);
        $username = $_SESSION['user']['username'] ?? '';
        $role = $_SESSION['user']['role'] ?? '';
        $logStmt->bind_param('issssssi', $userId, $username, $role, $ip, $ua, $detail, $paymentId);
        $logStmt->execute();

        header("Location: " . $_SERVER['PHP_SELF']);
        exit();
    }
}

// ----------------------
// Fetch billing + payment data
// ----------------------
$bills = [];
$result = $conn->query("SELECT 
    b.billing_id,
    h.tap_number,
    u.full_name,
    b.due_date,
    b.amount_due,
    b.billing_status,
    p.payment_id,
    p.amount_paid,
    p.payment_method,
    p.transaction_reference,
    p.status AS payment_status,
    p.payment_date,
    p.sent_to 
FROM billings b
JOIN meter_readings mr ON mr.reading_id = b.reading_id
JOIN households h ON h.household_id = mr.household_id
JOIN users u ON u.user_id = h.user_id
LEFT JOIN payments p ON p.billing_id = b.billing_id
WHERE b.billing_status IN ('Unpaid', 'Overdue')
ORDER BY u.user_id ASC");

if ($result && $result->num_rows > 0) {
    while ($row = $result->fetch_assoc()) {
        $bills[] = $row;
    }
}

$current_page = basename($_SERVER['PHP_SELF']); 
?>


<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<title>Admin | Payments</title>
<meta name="viewport" content="width=device-width, initial-scale=1.0">

<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">
<link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.1/font/bootstrap-icons.css" rel="stylesheet">
<link href="https://fonts.googleapis.com/css2?family=Poppins:wght@300;400;600;700&display=swap" rel="stylesheet">

<style>
:root {
  --primary-bg: #E6FBFF;
  --navy: #003B73;
  --accent: #E63946;
  --shadow: 0 8px 25px rgba(0,0,0,0.08);
}
body {
  font-family: 'Poppins', sans-serif;
  background: var(--primary-bg);
  margin: 0;
  overflow-x: hidden;
}
.sidebar {
  position: fixed; top:0; left:0;
  height:100vh; width:72px;
  background: var(--navy);
  color:#fff;
  overflow:hidden;
  transition:all 0.3s ease;
  z-index:1000;
}
.sidebar.expanded { width:240px; }
.sidebar .brand { display:flex; justify-content:space-between; align-items:center; padding:1rem; }
.sidebar .brand h4 { font-weight:700; margin:0; }
.toggle-btn { background:none; border:none; color:#fff; font-size:1.6rem; cursor:pointer; }
.sidebar .nav-link {
  color:#fff; padding:.8rem 1rem; margin:.15rem .75rem; border-radius:.6rem;
  display:flex; align-items:center; gap:.85rem; text-decoration:none; transition:0.3s;
}
.sidebar .nav-link:hover { background:rgba(255,255,255,0.1); }
.sidebar .nav-link.active { background:rgba(255,255,255,0.2); border-left:4px solid var(--accent); padding-left:.7rem; }
.sidebar:not(.expanded) .nav-link span, .sidebar:not(.expanded) .brand h4 { display:none; }

.content { margin-left:72px; transition:margin-left 0.3s ease; padding:30px; }
.content.full { margin-left:240px; }

.page-title {
  color:var(--navy);font-weight:700;font-size:1.8rem;margin-bottom:10px;}
.btn-bawasa {background:var(--navy);color:#fff;border:none;border-radius:6px;padding:6px 14px; font-weight:600;transition:background .2s ease;
}
.btn-bawasa:hover { background:#c82333; }

.table-container {background:#fff;
  padding:20px;
  border-radius:12px;
  box-shadow:var(--shadow);
  overflow-x:auto;
}
.table thead th {
  background:#E0F3FA;
  color:var(--navy);
  text-align:center;
  vertical-align:middle;
  font-weight:600;
  text-transform:uppercase;
  font-size:13px;
}
.table td {
  text-align:center;
  vertical-align:middle;
  font-size:13px;
  color:#002B50;
}
.table-hover tbody tr:hover { background:#F6FCFF; }

.badge { font-size:12px; }
.proof-img { max-width:100%; border-radius:10px; box-shadow:var(--shadow); }

@media(max-width:768px){
  .page-title { font-size:1.5rem; text-align:center; }
  .table { font-size:0.85rem; }
}
</style>
</head>

<body>
<!-- Sidebar -->
<aside id="sidebar" class="sidebar">
  <div class="brand">
    <h4>BAWASA</h4>
    <button id="toggleSidebar" class="toggle-btn"><i class="bi bi-list"></i></button>
  </div>
  <hr class="text-white-50 my-2">
  <nav class="nav flex-column pb-3">
    <a href="adminDashboard.php" class="nav-link"><i class="bi bi-speedometer2"></i><span>Dashboard</span></a>
    <a href="adminManageReceipts.php" class="nav-link"><i class="bi bi-receipt"></i><span>Receipts</span></a>
    <a href="adminManageUsers.php" class="nav-link"><i class="bi bi-people"></i><span>Users</span></a>
    <a href="adminPayment.php" class="nav-link active"><i class="bi bi-credit-card"></i><span>Payments</span></a>
    <a href="adminReports.php" class="nav-link"><i class="bi bi-bar-chart"></i><span>Reports</span></a>
    <a href="adminAuditLogs.php" class="nav-link"><i class="bi bi-clipboard-data"></i><span>Audit Logs</span></a>
    <a href="adminProfile.php" class="nav-link"><i class="bi bi-person-circle"></i><span>Profile</span></a>
    <a href="../logout.php" class="nav-link text-danger"><i class="bi bi-box-arrow-right"></i><span>Logout</span></a>
  </nav>
</aside>

<!-- Main Content -->
<main id="mainContent" class="content">
    <div class="d-flex justify-content-between align-items-center mb-3">
        <h2 class="page-title">Consumer Payments</h2>

        <div class="d-flex gap-2">
            <button type="button" class="btn-bawasa" onclick="window.location.href='adminGcashPayment.php'">
                <i class="bi bi-qr-code"></i> GCash Settings
            </button>
            <button type="button" class="btn-bawasa" style="background: var(--accent);" onclick="window.location.href='adminCashPayment.php'">
                <i class="bi bi-cash-stack"></i> Cash Payment
            </button>
            <button type="button" class="btn-bawasa" onclick="window.location.href='adminPaymentHistory.php'">
                <i class="bi bi-clock-history"></i> Payment History
            </button>
        </div>
    </div>

    <div class="table-container">
        <div class="table-responsive">
            <table class="table table-bordered table-hover align-middle" id="paymentsTable">
                <thead>
                    <tr>
                        <th>Tap Number</th>
                        <th>Consumer Name</th>
                        <th>Payment Date</th>
                        <th>Due Date</th>
                        <th>Reference No.</th>
                        <th>Amount Paid</th>
                        <th>Balance</th>
                        <th>Payment Method</th>
                        <th>Sent To</th>
                        <th>Billing Status</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($bills)): ?>
                        <tr><td colspan="10" class="text-center text-muted">No billing records found.</td></tr>
                    <?php else: foreach ($bills as $bill): 
                        $amountPaid = floatval($bill['amount_paid'] ?? 0);
                        $balance = floatval($bill['amount_due']) - $amountPaid;
                        $paymentId = intval($bill['payment_id'] ?? 0);
                    ?>
                        <tr id="row-payment-<?= $paymentId ?>">
                            <td><?= htmlspecialchars($bill['tap_number']) ?></td>
                            <td><?= htmlspecialchars($bill['full_name']) ?></td>
                            <td><?= $bill['payment_date'] ? date('M j, Y', strtotime($bill['payment_date'])) : '—' ?></td>
                            <td><?= date('M j, Y', strtotime($bill['due_date'])) ?></td>
                            <td><?= htmlspecialchars($bill['transaction_reference'] ?? '—') ?></td>
                            <td><?= $amountPaid ? '₱' . number_format($amountPaid, 2) : '—' ?></td>
                            <td>₱<?= number_format(max($balance, 0), 2) ?></td>
                            <td><?= htmlspecialchars($bill['payment_method'] ?? '—') ?></td>
                            <td><?= htmlspecialchars($bill['sent_to'] ?? '—') ?></td>
                            <td class="td-billing-status">
                                <?php if ($bill['billing_status'] === 'Unpaid'): ?>
                                    <!-- Accept/Reject Buttons -->
                                    <button class="btn btn-success btn-sm accept-btn" data-payment-id="<?= $paymentId ?>" data-action="accept">Accept</button>
                                    <button class="btn btn-danger btn-sm reject-btn" data-payment-id="<?= $paymentId ?>" data-action="reject">Reject</button>
                                <?php else: ?>
                                    <span class="badge <?= ($bill['billing_status'] === 'Paid') ? 'text-danger' : 'bg-warning text-dark' ?>">
                                        <?= htmlspecialchars($bill['billing_status']) ?>
                                    </span>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</main>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/js/bootstrap.bundle.min.js"></script>
<script src="https://code.jquery.com/jquery-3.6.0.min.js"></script>

<script>
$(document).ready(function() {
    $('.accept-btn, .reject-btn').click(function() {
        var paymentId = $(this).data('payment-id');
        var action = $(this).data('action');

        $.ajax({
            url: 'updatePaymentStatus.php',  // The PHP file that handles the action
            method: 'POST',
            data: {
                payment_id: paymentId,
                action: action
            },
            success: function(response) {
                // Update the UI after success
                if (action === 'accept') {
                    $('#row-payment-' + paymentId).find('.td-billing-status').html('<span class="badge bg-success">Accepted</span>');
                } else if (action === 'reject') {
                    $('#row-payment-' + paymentId).find('.td-billing-status').html('<span class="badge bg-danger">Rejected</span>');
                }
            },
            error: function() {
                alert('Error processing the request');
            }
        });
    });
});
</script>

</body>
</html>