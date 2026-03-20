<?php
/**
 * Gyanam Portal — ATC: Material Dispatches
 */
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/notifications.php';

requireLogin(['ATC CENTER']);

$pdo      = getDBConnection();
$userName = sanitize(getUserName());
$atcId    = $_SESSION['atc_id'] ?? null;

if (!$atcId) die('ATC ID not found. Please log in again.');

// AJAX: view students in a dispatch
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    header('Content-Type: application/json');
    if ($_POST['action'] === 'get_dispatch_students') {
        try {
            $stmt = $pdo->prepare("
                SELECT a.roll_no, a.registration_id,
                       TRIM(CONCAT(a.first_name,' ',COALESCE(a.middle_name,''),' ',a.last_name)) AS student_name,
                       a.course, a.material_language
                FROM material_dispatch_students mds
                JOIN admissions a ON mds.admission_id = a.id
                JOIN material_dispatches d ON mds.dispatch_id = d.id
                WHERE mds.dispatch_id = ? AND d.atc_id = ?
            ");
            $stmt->execute([(int)$_POST['id'], $atcId]);
            echo json_encode(['success' => true, 'data' => $stmt->fetchAll(PDO::FETCH_ASSOC)]);
        } catch (Exception $e) {
            echo json_encode(['success' => false, 'message' => $e->getMessage()]);
        }
    }
    exit;
}

// Fetch dispatches for this ATC
$dispatches = [];
try {
    $stmt = $pdo->prepare("
        SELECT d.*, COUNT(mds.id) AS student_count
        FROM material_dispatches d
        LEFT JOIN material_dispatch_students mds ON mds.dispatch_id = d.id
        WHERE d.atc_id = ?
        GROUP BY d.id
        ORDER BY d.created_at DESC
    ");
    $stmt->execute([$atcId]);
    $dispatches = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (Exception $e) {}

// Pending students (With Material, not yet dispatched)
$pendingStudents = [];
try {
    $stmt = $pdo->prepare("
        SELECT roll_no, registration_id,
               TRIM(CONCAT(first_name,' ',COALESCE(middle_name,''),' ',last_name)) AS student_name,
               course, material_language, admission_date
        FROM admissions
        WHERE atc_id = ? AND material_type = 'With Material'
          AND id NOT IN (SELECT admission_id FROM material_dispatch_students)
        ORDER BY admission_date DESC
    ");
    $stmt->execute([$atcId]);
    $pendingStudents = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (Exception $e) {}

$kpiTotal      = count($dispatches);
$kpiDispatched = count(array_filter($dispatches, fn($d) => $d['status'] === 'Dispatched'));
$kpiDelivered  = count(array_filter($dispatches, fn($d) => $d['status'] === 'Delivered'));
$kpiPending    = count($pendingStudents);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Material Dispatches — ATC Center | Gyanam India</title>
    <link rel="stylesheet" href="../assets/css/global.css">
    <link rel="stylesheet" href="../assets/css/dashboard.css">
    <link rel="stylesheet" href="../assets/css/management.css">
    <link rel="stylesheet" href="../assets/css/notifications.css">
    <link rel="icon" href="data:image/svg+xml,<svg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 100 100'><text y='.9em' font-size='90'>📦</text></svg>">
    <style>
    .kpi-row{display:grid;grid-template-columns:repeat(auto-fit,minmax(160px,1fr));gap:1.1rem;margin-bottom:1.75rem}
    .kpi-card{background:var(--bg-surface);border:1.5px solid var(--border-color);border-radius:var(--radius-xl);padding:1.1rem 1.3rem;display:flex;align-items:center;gap:.85rem;position:relative;overflow:hidden}
    .kpi-card::before{content:'';position:absolute;top:0;left:0;width:4px;height:100%}
    .kpi-card.blue::before{background:#3b82f6}.kpi-card.green::before{background:#10b981}
    .kpi-card.amber::before{background:#f59e0b}.kpi-card.orange::before{background:#f97316}
    .kpi-icon{width:40px;height:40px;border-radius:10px;display:flex;align-items:center;justify-content:center;flex-shrink:0}
    .kpi-icon svg{width:18px;height:18px;stroke:currentColor}
    .kpi-card.blue .kpi-icon{background:#eff6ff;color:#3b82f6}
    .kpi-card.green .kpi-icon{background:#ecfdf5;color:#10b981}
    .kpi-card.amber .kpi-icon{background:#fffbeb;color:#f59e0b}
    .kpi-card.orange .kpi-icon{background:#fff7ed;color:#f97316}
    .kpi-val{font-size:1.6rem;font-weight:800;color:var(--text-primary);line-height:1}
    .kpi-lbl{font-size:.7rem;font-weight:700;color:var(--text-muted);text-transform:uppercase;letter-spacing:.05em;margin-top:.2rem}
    .section-card{background:var(--bg-surface);border:1.5px solid var(--border-color);border-radius:var(--radius-xl);overflow:hidden;margin-bottom:1.5rem}
    .section-head{padding:1rem 1.5rem;border-bottom:1.5px solid var(--border-color);display:flex;align-items:center;gap:.6rem;font-weight:800;font-size:.9rem;color:var(--text-primary)}
    .tbl{width:100%;border-collapse:collapse;font-size:.855rem}
    .tbl th{padding:.75rem 1rem;text-align:left;font-size:.7rem;font-weight:700;text-transform:uppercase;letter-spacing:.05em;color:var(--text-muted);border-bottom:2px solid var(--border-color);background:var(--bg-subtle)}
    .tbl td{padding:.85rem 1rem;border-bottom:1px solid var(--border-color);vertical-align:middle;color:var(--text-secondary)}
    .tbl tr:last-child td{border-bottom:none}
    .tbl tr:hover td{background:var(--bg-subtle)}
    .dispatch-id{font-family:monospace;font-weight:700;color:var(--text-primary);font-size:.83rem}
    .badge{display:inline-flex;align-items:center;gap:.3rem;padding:.25rem .7rem;border-radius:99px;font-size:.75rem;font-weight:700}
    .badge-pending{background:#fff7ed;color:#c2410c}
    .badge-dispatched{background:#eff6ff;color:#1d4ed8}
    .badge-delivered{background:#ecfdf5;color:#065f46}
    .btn-view{display:inline-flex;align-items:center;gap:.4rem;padding:.4rem .9rem;border:1.5px solid var(--border-color);border-radius:8px;font-size:.78rem;font-weight:700;cursor:pointer;background:var(--bg-surface);color:var(--text-secondary);transition:all .2s}
    .btn-view:hover{background:var(--bg-subtle);border-color:#6366f1;color:#6366f1}
    .pending-pill{display:inline-block;background:#fff7ed;color:#c2410c;padding:.2rem .65rem;border-radius:99px;font-size:.72rem;font-weight:700;margin-left:.5rem}
    .empty-state{padding:2.5rem;text-align:center;color:var(--text-muted);font-size:.875rem}
    /* Modal */
    .modal-overlay{position:fixed;inset:0;background:rgba(0,0,0,.45);display:none;align-items:center;justify-content:center;z-index:1000}
    .modal-overlay.open{display:flex}
    .modal{background:#fff;border-radius:20px;width:min(520px,95vw);max-height:90vh;overflow:hidden;display:flex;flex-direction:column;animation:slideUp .3s ease}
    @keyframes slideUp{from{transform:translateY(24px);opacity:0}to{transform:none;opacity:1}}
    .modal-hdr{padding:1.25rem 1.5rem;border-bottom:1.5px solid var(--border-color);display:flex;align-items:center;justify-content:space-between}
    .modal-hdr h3{font-size:1rem;font-weight:800;color:var(--text-primary);margin:0}
    .modal-bdy{padding:1.25rem 1.5rem;overflow-y:auto;flex:1}
    .modal-ftr{padding:1rem 1.5rem;border-top:1.5px solid var(--border-color);display:flex;justify-content:flex-end}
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
                    <h2>Material Dispatches</h2>
                    <p>Track materials dispatched to your center</p>
                </div>
            </div>
            <div class="header-right">
                <?php include __DIR__ . '/../includes/notification_bell.php'; ?>
                <?php include __DIR__ . '/../includes/profile_dropdown.php'; ?>
            </div>
        </header>

        <div class="page-content">

            <!-- KPI Row -->
            <div class="kpi-row">
                <div class="kpi-card orange">
                    <div class="kpi-icon"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"/><path d="M12 8v4l3 3"/></svg></div>
                    <div><div class="kpi-val"><?= $kpiPending ?></div><div class="kpi-lbl">Awaiting Dispatch</div></div>
                </div>
                <div class="kpi-card blue">
                    <div class="kpi-icon"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M21 16V8a2 2 0 0 0-1-1.73l-7-4a2 2 0 0 0-2 0l-7 4A2 2 0 0 0 3 8v8a2 2 0 0 0 1 1.73l7 4a2 2 0 0 0 2 0l7-4A2 2 0 0 0 21 16z"/></svg></div>
                    <div><div class="kpi-val"><?= $kpiTotal ?></div><div class="kpi-lbl">Total Dispatches</div></div>
                </div>
                <div class="kpi-card amber">
                    <div class="kpi-icon"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="1" y="3" width="15" height="13"/><path d="M16 8h4l3 3v5h-7V8z"/><circle cx="5.5" cy="18.5" r="2.5"/><circle cx="18.5" cy="18.5" r="2.5"/></svg></div>
                    <div><div class="kpi-val"><?= $kpiDispatched ?></div><div class="kpi-lbl">In Transit</div></div>
                </div>
                <div class="kpi-card green">
                    <div class="kpi-icon"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="20 6 9 17 4 12"/></svg></div>
                    <div><div class="kpi-val"><?= $kpiDelivered ?></div><div class="kpi-lbl">Delivered</div></div>
                </div>
            </div>

            <!-- Pending Students -->
            <?php if (!empty($pendingStudents)): ?>
            <div class="section-card">
                <div class="section-head">
                    Students Awaiting Dispatch
                    <span class="pending-pill"><?= count($pendingStudents) ?> pending</span>
                </div>
                <div style="overflow-x:auto">
                <table class="tbl">
                    <thead><tr>
                        <th>Roll No</th><th>Registration ID</th><th>Student Name</th><th>Course</th><th>Material Language</th><th>Admission Date</th>
                    </tr></thead>
                    <tbody>
                    <?php foreach ($pendingStudents as $s): ?>
                    <tr>
                        <td><?= htmlspecialchars($s['roll_no']) ?></td>
                        <td><code style="font-size:.78rem"><?= htmlspecialchars($s['registration_id']) ?></code></td>
                        <td style="font-weight:700;color:var(--text-primary)"><?= htmlspecialchars($s['student_name']) ?></td>
                        <td><?= htmlspecialchars($s['course']) ?></td>
                        <td><?= htmlspecialchars($s['material_language'] ?? '—') ?></td>
                        <td><?= date('d M Y', strtotime($s['admission_date'])) ?></td>
                    </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
                </div>
            </div>
            <?php endif; ?>

            <!-- Dispatch History -->
            <div class="section-card">
                <div class="section-head">Dispatch History</div>
                <?php if (empty($dispatches)): ?>
                    <div class="empty-state">No dispatches received yet. Head Office will dispatch materials here.</div>
                <?php else: ?>
                <div style="overflow-x:auto">
                <table class="tbl">
                    <thead><tr>
                        <th>Dispatch ID</th><th>Students</th><th>Postal Service</th><th>Tracking ID</th><th>Dispatch Date</th><th>Status</th><th>Details</th>
                    </tr></thead>
                    <tbody>
                    <?php foreach ($dispatches as $d):
                        $bc = ['Pending'=>'badge-pending','Dispatched'=>'badge-dispatched','Delivered'=>'badge-delivered'];
                        $ic = ['Pending'=>'','Dispatched'=>'','Delivered'=>''];
                    ?>
                    <tr>
                        <td><span class="dispatch-id"><?= htmlspecialchars($d['dispatch_id']) ?></span></td>
                        <td><strong><?= $d['student_count'] ?></strong> student(s)</td>
                        <td><?= htmlspecialchars($d['postal_service']) ?></td>
                        <td><?= $d['tracking_id'] ? '<code style="font-size:.78rem;background:var(--bg-subtle);padding:.15rem .5rem;border-radius:5px">'.htmlspecialchars($d['tracking_id']).'</code>' : '—' ?></td>
                        <td><?= date('d M Y', strtotime($d['dispatch_date'])) ?></td>
                        <td><span class="badge <?= $bc[$d['status']] ?? '' ?>"><?= $ic[$d['status']] ?? '' ?> <?= $d['status'] ?></span></td>
                        <td>
                            <button class="btn-view" onclick="viewStudents(<?= $d['id'] ?>, '<?= htmlspecialchars($d['dispatch_id']) ?>')">
                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" width="13" height="13"><circle cx="11" cy="11" r="8"/><path d="m21 21-4.35-4.35"/></svg>
                                View
                            </button>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
                </div>
                <?php endif; ?>
            </div>

        </div>
    </main>
</div>

<!-- Students Modal -->
<div class="modal-overlay" id="stuModal">
    <div class="modal">
        <div class="modal-hdr">
            <h3 id="stuModalTitle">Students in Dispatch</h3>
            <button style="border:none;background:none;cursor:pointer;font-size:1.3rem;color:var(--text-muted)" onclick="document.getElementById('stuModal').classList.remove('open')">×</button>
        </div>
        <div class="modal-bdy" id="stuModalBody">Loading...</div>
        <div class="modal-ftr">
            <button class="btn-view" onclick="document.getElementById('stuModal').classList.remove('open')">Close</button>
        </div>
    </div>
</div>

<script src="../assets/js/dashboard.js"></script>
<script>
function viewStudents(id, dispId) {
    document.getElementById('stuModalTitle').textContent = 'Students in ' + dispId;
    document.getElementById('stuModalBody').innerHTML = 'Loading...';
    document.getElementById('stuModal').classList.add('open');
    fetch('dispatches.php', {method:'POST', headers:{'Content-Type':'application/x-www-form-urlencoded'},
        body: 'action=get_dispatch_students&id=' + id})
    .then(r => r.json()).then(res => {
        if (!res.success || !res.data.length) {
            document.getElementById('stuModalBody').innerHTML = '<p style="text-align:center;padding:2rem;color:var(--text-muted)">No students found</p>';
            return;
        }
        document.getElementById('stuModalBody').innerHTML = `
        <table style="width:100%;border-collapse:collapse;font-size:.855rem">
            <thead><tr style="border-bottom:2px solid #e5e7eb">
                <th style="padding:.6rem .8rem;text-align:left;font-size:.7rem;text-transform:uppercase;color:#6b7280">Student</th>
                <th style="padding:.6rem .8rem;text-align:left;font-size:.7rem;text-transform:uppercase;color:#6b7280">Course</th>
                <th style="padding:.6rem .8rem;text-align:left;font-size:.7rem;text-transform:uppercase;color:#6b7280">Language</th>
            </tr></thead>
            <tbody>${res.data.map(s => `
                <tr style="border-bottom:1px solid #f3f4f6">
                    <td style="padding:.7rem .8rem"><strong>${s.student_name}</strong><br><small style="color:#9ca3af">${s.roll_no} · ${s.registration_id}</small></td>
                    <td style="padding:.7rem .8rem;color:#6b7280">${s.course}</td>
                    <td style="padding:.7rem .8rem;color:#6b7280">${s.material_language || '—'}</td>
                </tr>`).join('')}
            </tbody>
        </table>`;
    });
}
</script>
</body>
</html>

