<?php
/**
 * Gyanam Portal — ATC: Report Receipt
 */
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/notifications.php';

requireLogin(['ATC CENTER']);

$pdo = getDBConnection();
$userName = sanitize(getUserName());
$atcId = isset($_SESSION['atc_id']) ? $_SESSION['atc_id'] : null;

// Fetch all students to map IDs -> Roll No / Name
$studentMap = array();
try {
    $sq = $pdo->prepare("SELECT id, roll_no, first_name, middle_name, last_name, course FROM admissions WHERE atc_id = ?");
    $sq->execute(array($atcId));
    foreach ($sq->fetchAll(PDO::FETCH_ASSOC) as $s) {
        $name = trim($s['first_name'] . ' ' . ($s['middle_name'] ? $s['middle_name'] . ' ' : '') . $s['last_name']);
        $studentMap[$s['id']] = array(
            'roll_no' => $s['roll_no'],
            'name'    => $name,
            'course'  => $s['course']
        );
    }
} catch (Exception $e) {}

// Parse Filters
$filterFrom  = $_GET['from_date'] ?? '';
$filterTo    = $_GET['to_date'] ?? '';
$filterMonth = $_GET['month'] ?? ''; // Format: YYYY-MM

// Build Query
$sql = "SELECT * FROM share_payments WHERE atc_id = ? AND status = 'Completed'";
$params = [$atcId];

if ($filterFrom) {
    $sql .= " AND DATE(COALESCE(paid_at, created_at)) >= ?";
    $params[] = $filterFrom;
}
if ($filterTo) {
    $sql .= " AND DATE(COALESCE(paid_at, created_at)) <= ?";
    $params[] = $filterTo;
}
if ($filterMonth && $filterMonth !== '') {
    $sql .= " AND DATE_FORMAT(COALESCE(paid_at, created_at), '%Y-%m') = ?";
    $params[] = $filterMonth;
}

$sql .= " ORDER BY created_at DESC";

// Fetch completed share payments
$receipts = array();
try {
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $receipts = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (Exception $e) {}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Report Receipt — ATC Center | Gyanam India</title>
    <link rel="stylesheet" href="../assets/css/global.css">
    <link rel="stylesheet" href="../assets/css/dashboard.css">
    <link rel="stylesheet" href="../assets/css/management.css">
    <link rel="stylesheet" href="../assets/css/notifications.css">
    <style>
        .page-content { padding: 1.75rem 2rem; }
        .tbl-wrap { background: #fff; border: 1px solid #e5e7eb; border-radius: 12px; overflow: hidden; }
        .rr-table { width: 100%; border-collapse: collapse; font-size: .875rem; }
        .rr-table thead th {
            padding: .75rem 1rem; text-align: left; font-size: .7rem; font-weight: 700;
            text-transform: uppercase; letter-spacing: .07em; color: #9ca3af;
            background: #f9fafb; border-bottom: 1px solid #e5e7eb;
        }
        .rr-table tbody tr { border-bottom: 1px solid #f9fafb; }
        .rr-table tbody tr:hover { background: #f0f4ff; }
        .rr-table tbody td { padding: .9rem 1rem; vertical-align: middle; }
        .tsn-badge { font-family: monospace; font-size: .8rem; color: #6b7280; background: #f3f4f6; padding: .2rem .5rem; border-radius: 4px; display: inline-block; max-width: 160px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; vertical-align: middle; }
        .amount-val { font-weight: 700; color: #4361ee; }
        .roll-list { font-size: .82rem; color: #374151; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; max-width: 200px; display: inline-block; }
        .roll-count { font-size: .72rem; color: #9ca3af; display: block; margin-top: 2px; }
        .btn-view { display: inline-flex; align-items: center; gap: .35rem; padding: .38rem .75rem; background: #eff6ff; color: #3b82f6; border-radius: 6px; font-size: .8rem; font-weight: 600; border: 1px solid #bfdbfe; cursor: pointer; font-family: inherit; }
        .btn-view:hover { background: #dbeafe; }
        .btn-pdf { display: inline-flex; align-items: center; gap: .35rem; padding: .38rem .75rem; background: #ecfdf5; color: #059669; border-radius: 6px; font-size: .8rem; font-weight: 600; border: 1px solid #a7f3d0; text-decoration: none; }
        .btn-pdf:hover { background: #d1fae5; }
        .empty-msg { text-align: center; padding: 3rem 1rem; color: #9ca3af; }
        .empty-msg p { margin: .75rem 0 0; }

        /* Modal */
        .modal-bg { display: none; position: fixed; inset: 0; background: rgba(0,0,0,.5); z-index: 9999; align-items: center; justify-content: center; }
        .modal-bg.open { display: flex; }
        .modal-box { background: #fff; width: 90%; max-width: 560px; border-radius: 14px; overflow: hidden; box-shadow: 0 20px 40px rgba(0,0,0,.2); }
        .modal-head { display: flex; justify-content: space-between; align-items: center; padding: 1.1rem 1.5rem; background: #f9fafb; border-bottom: 1px solid #e5e7eb; }
        .modal-head h3 { margin: 0; font-size: 1rem; color: #111827; }
        .modal-close { background: none; border: none; font-size: 1.4rem; cursor: pointer; color: #6b7280; line-height: 1; padding: 0; }
        .modal-body { padding: 1.25rem 1.5rem; max-height: 55vh; overflow-y: auto; }
        .stu-row { display: flex; flex-direction: column; padding: .65rem 0; border-bottom: 1px solid #f3f4f6; }
        .stu-row:last-child { border-bottom: none; }
        .stu-name { font-weight: 600; color: #111827; font-size: .9rem; }
        .stu-meta { font-size: .78rem; color: #6b7280; margin-top: 2px; }

        /* Filter Bar */
        .filter-bar { display: flex; gap: 1rem; align-items: flex-end; flex-wrap: wrap; margin-bottom: 1.5rem; background: #fff; padding: 1.25rem; border-radius: 12px; border: 1px solid #e5e7eb; }
        .filter-grp { display: flex; flex-direction: column; gap: 0.35rem; }
        .filter-grp label { font-size: 0.8rem; font-weight: 700; color: #374151; }
        .filter-grp input, .filter-grp select { height: 38px; padding: 0 0.75rem; border: 1.5px solid #e5e7eb; border-radius: 8px; font-family: inherit; font-size: 0.875rem; outline: none; transition: border-color .2s; }
        .filter-grp input:focus, .filter-grp select:focus { border-color: #4361ee; }
        .btn-filter { height: 38px; padding: 0 1.25rem; background: #4361ee; color: #fff; border: none; border-radius: 8px; font-weight: 700; cursor: pointer; font-family: inherit; transition: background .2s; }
        .btn-filter:hover { background: #3730a3; }
        .btn-reset { height: 38px; padding: 0 1.25rem; background: #f3f4f6; color: #4b5563; border: 1.5px solid #e5e7eb; border-radius: 8px; font-weight: 700; cursor: pointer; text-decoration: none; display: inline-flex; align-items: center; font-family: inherit; transition: background .2s; }
        .btn-reset:hover { background: #e5e7eb; }
        
        @media (max-width: 768px) {
            .filter-bar { flex-direction: column; align-items: stretch; }
            .filter-grp { width: 100%; }
            .filter-grp[style] { margin-left: 0 !important; padding-left: 0 !important; border-left: none !important; border-top: 1px solid #e5e7eb; padding-top: 1rem !important; margin-top: 0.5rem !important; }
        }
    </style>
</head>
<body>
<div class="dashboard-layout">
    <?php include __DIR__ . '/sidebar.php'; ?>

    <main class="main-content">
        <header class="top-header">
            <div class="header-left">
                <button class="hamburger" id="hamburgerBtn" aria-label="Toggle sidebar">
                    <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><line x1="3" y1="12" x2="21" y2="12"/><line x1="3" y1="6" x2="21" y2="6"/><line x1="3" y1="18" x2="21" y2="18"/></svg>
                </button>
                <div class="header-greeting">
                    <h2>Report Receipt</h2>
                    <p>View and download Pay Share fee receipts</p>
                </div>
            </div>
            <div class="header-right">
                <?php include __DIR__ . '/../includes/notification_bell.php'; ?>
                <?php include __DIR__ . '/../includes/profile_dropdown.php'; ?>
            </div>
        </header>

        <div class="page-content">
            <!-- Filter Bar -->
            <form method="GET" action="report_receipt.php" class="filter-bar">
                <div class="filter-grp">
                    <label>From Date</label>
                    <input type="date" name="from_date" value="<?php echo htmlspecialchars($filterFrom); ?>">
                </div>
                <div class="filter-grp">
                    <label>To Date</label>
                    <input type="date" name="to_date" value="<?php echo htmlspecialchars($filterTo); ?>">
                </div>
                <div class="filter-grp" style="margin-left: 0.5rem; padding-left: 1.25rem; border-left: 1px solid #e5e7eb;">
                    <label>Or select Month</label>
                    <input type="month" name="month" value="<?php echo htmlspecialchars($filterMonth); ?>">
                </div>
                <div class="filter-grp" style="flex-direction: row; align-items: flex-end; margin-left: auto;">
                    <button type="submit" class="btn-filter">Apply Filter</button>
                    <?php if ($filterFrom || $filterTo || $filterMonth): ?>
                        <a href="report_receipt.php" class="btn-reset">Reset</a>
                    <?php endif; ?>
                </div>
            </form>

            <div class="tbl-wrap">
                <table class="rr-table">
                    <thead>
                        <tr>
                            <th>Receipt No</th>
                            <th>TSN ID</th>
                            <th>Transaction Time</th>
                            <th>Roll Numbers</th>
                            <th>Amount</th>
                            <th style="text-align:center;">Action</th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php if (empty($receipts)): ?>
                        <tr>
                            <td colspan="6">
                                <div class="empty-msg">
                                    <svg xmlns="http://www.w3.org/2000/svg" width="40" height="40" viewBox="0 0 24 24" fill="none" stroke="#d1d5db" stroke-width="1.5"><rect x="3" y="4" width="18" height="18" rx="2"/><line x1="16" y1="2" x2="16" y2="6"/><line x1="8" y1="2" x2="8" y2="6"/><line x1="3" y1="10" x2="21" y2="10"/></svg>
                                    <p>No successful pay share receipts found.</p>
                                </div>
                            </td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($receipts as $r): ?>
                        <?php
                            $ids = json_decode($r['student_ids'], true);
                            if (!is_array($ids)) $ids = array();
                            $rolls = array();
                            $modalStudents = array();
                            foreach ($ids as $sid) {
                                if (isset($studentMap[$sid])) {
                                    $rolls[] = $studentMap[$sid]['roll_no'] ? $studentMap[$sid]['roll_no'] : 'N/A';
                                    $modalStudents[] = array(
                                        'name'   => $studentMap[$sid]['name'],
                                        'roll'   => $studentMap[$sid]['roll_no'] ? $studentMap[$sid]['roll_no'] : 'N/A',
                                        'course' => $studentMap[$sid]['course']
                                    );
                                } else {
                                    $rolls[] = 'Unknown';
                                    $modalStudents[] = array('name' => 'Unknown Student', 'roll' => 'Unknown', 'course' => '');
                                }
                            }
                            $rcptNo = 'SP-' . date('Y', strtotime($r['created_at'])) . '-' . str_pad($r['id'], 4, '0', STR_PAD_LEFT);
                            $modalJson = htmlspecialchars(json_encode($modalStudents), ENT_QUOTES, 'UTF-8');
                            $txnDate   = $r['paid_at'] ? $r['paid_at'] : $r['created_at'];
                        ?>
                        <tr>
                            <td><strong><?php echo htmlspecialchars($rcptNo); ?></strong></td>
                            <td><span class="tsn-badge" title="<?php echo htmlspecialchars($r['razorpay_payment_id']); ?>"><?php echo htmlspecialchars($r['razorpay_payment_id']); ?></span></td>
                            <td style="font-size:.85rem;color:#6b7280;"><?php echo date('d M Y, h:i A', strtotime($txnDate)); ?></td>
                            <td>
                                <span class="roll-list" title="<?php echo htmlspecialchars(implode(', ', $rolls)); ?>"><?php echo htmlspecialchars(implode(', ', $rolls)); ?></span>
                                <span class="roll-count"><?php echo count($rolls); ?> student(s)</span>
                            </td>
                            <td><span class="amount-val">&#8377;<?php echo number_format($r['total_amount'], 2); ?></span></td>
                            <td style="text-align:center;">
                                <div style="display:flex;gap:.5rem;justify-content:center;">
                                    <button type="button" class="btn-view" onclick="showModal('<?php echo htmlspecialchars($rcptNo, ENT_QUOTES); ?>', '<?php echo $modalJson; ?>')">
                                        <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/><circle cx="12" cy="12" r="3"/></svg>
                                        View
                                    </button>
                                    <a href="print_share_receipt.php?id=<?php echo $r['id']; ?>" target="_blank" class="btn-pdf">
                                        <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" y1="15" x2="12" y2="3"/></svg>
                                        PDF
                                    </a>
                                </div>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </main>
</div>

<!-- Detail popup modal -->
<div class="modal-bg" id="rcptModal">
    <div class="modal-box">
        <div class="modal-head">
            <h3 id="modalTitle">Receipt Details</h3>
            <button class="modal-close" onclick="closeModal()">&times;</button>
        </div>
        <div class="modal-body" id="modalBody"><!-- injected --></div>
    </div>
</div>

<script src="../assets/js/dashboard.js"></script>
<script>
function showModal(rcptNo, jsonStr) {
    document.getElementById('modalTitle').textContent = 'Receipt ' + rcptNo;
    var students = JSON.parse(jsonStr);
    var html = '';
    if (students.length === 0) {
        html = '<p style="color:#9ca3af;text-align:center;padding:1rem;">No student details.</p>';
    } else {
        for (var i = 0; i < students.length; i++) {
            var s = students[i];
            html += '<div class="stu-row">';
            html += '<span class="stu-name">' + (i + 1) + '. ' + s.name + '</span>';
            html += '<span class="stu-meta">Roll No: <strong>' + s.roll + '</strong> &bull; ' + s.course + '</span>';
            html += '</div>';
        }
    }
    document.getElementById('modalBody').innerHTML = html;
    document.getElementById('rcptModal').classList.add('open');
}

function closeModal() {
    document.getElementById('rcptModal').classList.remove('open');
}

window.addEventListener('click', function(e) {
    if (e.target === document.getElementById('rcptModal')) closeModal();
});
</script>
</body>
</html>
