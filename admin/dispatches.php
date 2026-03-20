<?php
/**
 * Gyanam Portal — Admin: Materials Dispatch Management
 */
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/notifications.php';

requireLogin(['Admin']);

$pdo      = getDBConnection();
$userName = sanitize(getUserName());

// ── AJAX handlers ────────────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    header('Content-Type: application/json');
    try {
        switch ($_POST['action']) {

            // Load pending students (With Material, never dispatched)
            case 'get_pending_students':
                $atcFilter = $_POST['atc_id'] ?? '';
                $sql = "
                    SELECT a.id, a.roll_no, a.registration_id,
                           TRIM(CONCAT(a.first_name,' ',COALESCE(a.middle_name,''),' ',a.last_name)) AS student_name,
                           a.course, a.material_type, a.material_language, a.admission_date,
                           ac.name AS atc_name, ac.id AS atc_id
                    FROM admissions a
                    JOIN atc_centers ac ON a.atc_id = ac.id
                    WHERE a.material_type = 'With Material'
                      AND a.id NOT IN (SELECT admission_id FROM material_dispatch_students)
                ";
                $params = [];
                if ($atcFilter) { $sql .= " AND a.atc_id = ?"; $params[] = $atcFilter; }
                $sql .= " ORDER BY ac.name, a.admission_date DESC";
                $stmt = $pdo->prepare($sql);
                $stmt->execute($params);
                echo json_encode(['success' => true, 'data' => $stmt->fetchAll(PDO::FETCH_ASSOC)]);
                exit;

            // Create dispatch
            case 'create_dispatch':
                $studentIds   = json_decode($_POST['student_ids'] ?? '[]', true);
                $atcId        = (int)$_POST['atc_id'];
                $postalSvc    = trim($_POST['postal_service']);
                $trackingId   = trim($_POST['tracking_id'] ?? '');
                $dispatchDate = $_POST['dispatch_date'];
                $notes        = trim($_POST['notes'] ?? '');

                if (empty($studentIds) || !$atcId || !$postalSvc || !$dispatchDate) {
                    echo json_encode(['success' => false, 'message' => 'Missing required fields']);
                    exit;
                }

                // Generate unique dispatch ID
                $prefix = 'DISP-' . date('Ymd') . '-';
                $last   = $pdo->query("SELECT dispatch_id FROM material_dispatches WHERE dispatch_id LIKE '{$prefix}%' ORDER BY id DESC LIMIT 1")->fetchColumn();
                $seq    = $last ? (intval(substr($last, -3)) + 1) : 1;
                $dispId = $prefix . str_pad($seq, 3, '0', STR_PAD_LEFT);

                $pdo->beginTransaction();
                $stmt = $pdo->prepare("
                    INSERT INTO material_dispatches (dispatch_id, atc_id, postal_service, tracking_id, dispatch_date, notes, status, created_by)
                    VALUES (?, ?, ?, ?, ?, ?, 'Dispatched', ?)
                ");
                $stmt->execute([$dispId, $atcId, $postalSvc, $trackingId ?: null, $dispatchDate, $notes ?: null, $_SESSION['user_id'] ?? null]);
                $dispPK = $pdo->lastInsertId();

                $ins = $pdo->prepare("INSERT INTO material_dispatch_students (dispatch_id, admission_id) VALUES (?, ?)");
                foreach ($studentIds as $sid) { $ins->execute([$dispPK, (int)$sid]); }
                $pdo->commit();

                echo json_encode(['success' => true, 'message' => "Dispatch {$dispId} created successfully", 'dispatch_id' => $dispId]);
                exit;

            // Update dispatch status
            case 'update_status':
                $stmt = $pdo->prepare("UPDATE material_dispatches SET status = ? WHERE id = ?");
                $stmt->execute([$_POST['status'], (int)$_POST['id']]);
                echo json_encode(['success' => true, 'message' => 'Status updated']);
                exit;

            // Get students in a dispatch
            case 'get_dispatch_students':
                $stmt = $pdo->prepare("
                    SELECT a.roll_no, a.registration_id,
                           TRIM(CONCAT(a.first_name,' ',COALESCE(a.middle_name,''),' ',a.last_name)) AS student_name,
                           a.course, a.material_language
                    FROM material_dispatch_students mds
                    JOIN admissions a ON mds.admission_id = a.id
                    WHERE mds.dispatch_id = ?
                ");
                $stmt->execute([(int)$_POST['id']]);
                echo json_encode(['success' => true, 'data' => $stmt->fetchAll(PDO::FETCH_ASSOC)]);
                exit;
        }
    } catch (Exception $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        echo json_encode(['success' => false, 'message' => $e->getMessage()]);
    }
    exit;
}

// ── Fetch dispatches list ────────────────────────────────────────────────────
$dispatches = [];
try {
    $dispatches = $pdo->query("
        SELECT d.*, ac.name AS atc_name,
               COUNT(mds.id) AS student_count
        FROM material_dispatches d
        JOIN atc_centers ac ON d.atc_id = ac.id
        LEFT JOIN material_dispatch_students mds ON mds.dispatch_id = d.id
        GROUP BY d.id
        ORDER BY d.created_at DESC
    ")->fetchAll(PDO::FETCH_ASSOC);
} catch (Exception $e) {}

// Fetch ATC list for filter/dropdown
$atcList = [];
try {
    $atcList = $pdo->query("SELECT id, name FROM atc_centers WHERE status='Active' ORDER BY name")->fetchAll(PDO::FETCH_ASSOC);
} catch (Exception $e) {}

// KPI counts
$kpiPending    = count(array_filter($dispatches, fn($d) => $d['status'] === 'Pending'));
$kpiDispatched = count(array_filter($dispatches, fn($d) => $d['status'] === 'Dispatched'));
$kpiDelivered  = count(array_filter($dispatches, fn($d) => $d['status'] === 'Delivered'));
$kpiTotal      = count($dispatches);

// Pending students count (With Material, not yet dispatched)
$pendingStudentCount = 0;
try {
    $pendingStudentCount = $pdo->query("
        SELECT COUNT(*) FROM admissions
        WHERE material_type = 'With Material'
          AND id NOT IN (SELECT admission_id FROM material_dispatch_students)
    ")->fetchColumn();
} catch (Exception $e) {}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Materials Dispatch — Head Office | Gyanam India</title>
    <link rel="stylesheet" href="../assets/css/global.css">
    <link rel="stylesheet" href="../assets/css/dashboard.css">
    <link rel="stylesheet" href="../assets/css/management.css">
    <link rel="stylesheet" href="../assets/css/notifications.css">
    <link rel="icon" href="data:image/svg+xml,<svg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 100 100'><text y='.9em' font-size='90'>📦</text></svg>">
    <style>
    .kpi-row{display:grid;grid-template-columns:repeat(auto-fit,minmax(180px,1fr));gap:1.25rem;margin-bottom:1.75rem}
    .kpi-card{background:var(--bg-surface);border:1.5px solid var(--border-color);border-radius:var(--radius-xl);padding:1.25rem 1.5rem;display:flex;align-items:center;gap:1rem;position:relative;overflow:hidden}
    .kpi-card::before{content:'';position:absolute;top:0;left:0;width:4px;height:100%}
    .kpi-card.blue::before{background:#3b82f6}.kpi-card.green::before{background:#10b981}
    .kpi-card.amber::before{background:#f59e0b}.kpi-card.purple::before{background:#8b5cf6}
    .kpi-card.orange::before{background:#f97316}
    .kpi-icon{width:42px;height:42px;border-radius:10px;display:flex;align-items:center;justify-content:center;flex-shrink:0}
    .kpi-icon svg{width:20px;height:20px}
    .kpi-card.blue .kpi-icon{background:#eff6ff;color:#3b82f6}
    .kpi-card.green .kpi-icon{background:#ecfdf5;color:#10b981}
    .kpi-card.amber .kpi-icon{background:#fffbeb;color:#f59e0b}
    .kpi-card.purple .kpi-icon{background:#f5f3ff;color:#8b5cf6}
    .kpi-card.orange .kpi-icon{background:#fff7ed;color:#f97316}
    .kpi-val{font-size:1.7rem;font-weight:800;color:var(--text-primary);line-height:1}
    .kpi-lbl{font-size:.72rem;font-weight:700;color:var(--text-muted);text-transform:uppercase;letter-spacing:.05em;margin-top:.2rem}
    .toolbar{display:flex;align-items:center;justify-content:space-between;gap:1rem;flex-wrap:wrap;margin-bottom:1.25rem}
    .btn{display:inline-flex;align-items:center;gap:.5rem;padding:.65rem 1.25rem;border:none;border-radius:var(--radius-lg);font-size:.85rem;font-weight:700;cursor:pointer;transition:all .2s}
    .btn-primary{background:linear-gradient(135deg,#3b82f6,#6366f1);color:#fff}
    .btn-primary:hover{transform:translateY(-1px);box-shadow:0 4px 12px rgba(99,102,241,.35)}
    .btn-secondary{background:var(--bg-surface);border:1.5px solid var(--border-color);color:var(--text-secondary)}
    .btn-sm{padding:.4rem .85rem;font-size:.78rem}
    .status-badge{display:inline-flex;align-items:center;gap:.3rem;padding:.25rem .7rem;border-radius:99px;font-size:.75rem;font-weight:700}
    .badge-pending{background:#fff7ed;color:#c2410c}
    .badge-dispatched{background:#eff6ff;color:#1d4ed8}
    .badge-delivered{background:#ecfdf5;color:#065f46}
    .tbl{width:100%;border-collapse:collapse;font-size:.855rem}
    .tbl th{padding:.75rem 1rem;text-align:left;font-size:.7rem;font-weight:700;text-transform:uppercase;letter-spacing:.05em;color:var(--text-muted);border-bottom:2px solid var(--border-color);background:var(--bg-subtle)}
    .tbl td{padding:.85rem 1rem;border-bottom:1px solid var(--border-color);vertical-align:middle;color:var(--text-secondary)}
    .tbl tr:last-child td{border-bottom:none}
    .tbl tr:hover td{background:var(--bg-subtle)}
    .dispatch-id{font-family:monospace;font-weight:700;color:var(--text-primary);font-size:.83rem}
    /* Modal */
    .modal-overlay{position:fixed;inset:0;background:rgba(0,0,0,.45);display:flex;align-items:center;justify-content:center;z-index:1000;display:none}
    .modal-overlay.open{display:flex}
    .modal{background:#fff;border-radius:20px;width:min(700px,95vw);max-height:90vh;overflow:hidden;display:flex;flex-direction:column;animation:slideUp .3s ease}
    @keyframes slideUp{from{transform:translateY(24px);opacity:0}to{transform:none;opacity:1}}
    .modal-header{padding:1.5rem 1.75rem;border-bottom:1.5px solid var(--border-color);display:flex;align-items:center;justify-content:space-between}
    .modal-header h3{font-size:1.1rem;font-weight:800;color:var(--text-primary);margin:0}
    .modal-body{padding:1.5rem 1.75rem;overflow-y:auto;flex:1}
    .modal-footer{padding:1.25rem 1.75rem;border-top:1.5px solid var(--border-color);display:flex;justify-content:flex-end;gap:.75rem}
    .form-row{display:grid;grid-template-columns:1fr 1fr;gap:1rem;margin-bottom:1rem}
    .form-row.full{grid-template-columns:1fr}
    .form-group{display:flex;flex-direction:column;gap:.4rem}
    .form-group label{font-size:.8rem;font-weight:700;color:var(--text-secondary)}
    .form-group input,.form-group select,.form-group textarea{padding:.65rem .9rem;border:1.5px solid var(--border-color);border-radius:10px;font-size:.875rem;outline:none;transition:border-color .2s}
    .form-group input:focus,.form-group select:focus,.form-group textarea:focus{border-color:#6366f1}
    .student-checkbox-list{max-height:260px;overflow-y:auto;border:1.5px solid var(--border-color);border-radius:10px}
    .stu-item{display:flex;align-items:center;gap:.75rem;padding:.65rem 1rem;border-bottom:1px solid var(--border-color);cursor:pointer;transition:background .15s}
    .stu-item:last-child{border-bottom:none}
    .stu-item:hover{background:var(--bg-subtle)}
    .stu-item input[type=checkbox]{width:16px;height:16px;accent-color:#6366f1;cursor:pointer;flex-shrink:0}
    .stu-name{font-weight:700;font-size:.85rem;color:var(--text-primary)}
    .stu-meta{font-size:.72rem;color:var(--text-muted)}
    .alert-empty{padding:1.5rem;text-align:center;color:var(--text-muted);font-size:.875rem}
    .sel-count{font-size:.8rem;font-weight:600;color:#6366f1;margin-bottom:.5rem}
    .section-card{background:var(--bg-surface);border:1.5px solid var(--border-color);border-radius:var(--radius-xl);overflow:hidden}
    </style>
</head>
<body>
<div class="dashboard-layout">
    <?php include __DIR__ . '/sidebar.php'; ?>

    <main class="main-content">
        <header class="top-header">
            <div class="header-left">
                <button class="hamburger" id="hamburgerBtn">
                    <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><line x1="3" y1="12" x2="21" y2="12"/><line x1="3" y1="6" x2="21" y2="6"/><line x1="3" y1="18" x2="21" y2="18"/></svg>
                </button>
                <div class="header-greeting">
                    <h2>📦 Materials Dispatch</h2>
                    <p>Manage and track material dispatches to ATC centers</p>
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
                    <div><div class="kpi-val"><?= $pendingStudentCount ?></div><div class="kpi-lbl">Students Awaiting Dispatch</div></div>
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

            <!-- Toolbar -->
            <div class="toolbar">
                <div style="display:flex;align-items:center;gap:.75rem;flex-wrap:wrap">
                    <select id="filterAtc" class="form-input" style="min-width:200px;padding:.55rem .9rem;border:1.5px solid var(--border-color);border-radius:10px;font-size:.875rem" onchange="applyFilter()">
                        <option value="">All ATC Centers</option>
                        <?php foreach ($atcList as $a): ?>
                        <option value="<?= $a['id'] ?>"><?= htmlspecialchars($a['name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <select id="filterStatus" class="form-input" style="min-width:160px;padding:.55rem .9rem;border:1.5px solid var(--border-color);border-radius:10px;font-size:.875rem" onchange="applyFilter()">
                        <option value="">All Statuses</option>
                        <option value="Pending">Pending</option>
                        <option value="Dispatched">Dispatched</option>
                        <option value="Delivered">Delivered</option>
                    </select>
                </div>
                <button class="btn btn-primary" onclick="openCreateModal()">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" width="16" height="16"><line x1="12" y1="5" x2="12" y2="19"/><line x1="5" y1="12" x2="19" y2="12"/></svg>
                    Create Dispatch
                </button>
            </div>

            <!-- Dispatches Table -->
            <div class="section-card">
                <div style="overflow-x:auto">
                <table class="tbl" id="dispatchTable">
                    <thead>
                        <tr>
                            <th>Dispatch ID</th>
                            <th>ATC Center</th>
                            <th>Students</th>
                            <th>Postal Service</th>
                            <th>Tracking ID</th>
                            <th>Dispatch Date</th>
                            <th>Status</th>
                            <th>Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php if (empty($dispatches)): ?>
                        <tr><td colspan="8" style="text-align:center;padding:2.5rem;color:var(--text-muted)">📦 No dispatches yet. Click <strong>Create Dispatch</strong> to get started.</td></tr>
                    <?php else: ?>
                    <?php foreach ($dispatches as $d): ?>
                    <tr data-atc="<?= $d['atc_id'] ?>" data-status="<?= $d['status'] ?>">
                        <td><span class="dispatch-id"><?= htmlspecialchars($d['dispatch_id']) ?></span></td>
                        <td><?= htmlspecialchars($d['atc_name']) ?></td>
                        <td><span style="font-weight:700"><?= $d['student_count'] ?></span> student(s)</td>
                        <td><?= htmlspecialchars($d['postal_service']) ?></td>
                        <td><?= $d['tracking_id'] ? '<code style="font-size:.78rem">'.htmlspecialchars($d['tracking_id']).'</code>' : '—' ?></td>
                        <td><?= date('d M Y', strtotime($d['dispatch_date'])) ?></td>
                        <td>
                            <select class="status-sel" data-id="<?= $d['id'] ?>" style="border:1.5px solid var(--border-color);border-radius:8px;padding:.3rem .6rem;font-size:.78rem;font-weight:700;cursor:pointer" onchange="updateStatus(this)">
                                <option <?= $d['status']==='Pending'?'selected':'' ?>>Pending</option>
                                <option <?= $d['status']==='Dispatched'?'selected':'' ?>>Dispatched</option>
                                <option <?= $d['status']==='Delivered'?'selected':'' ?>>Delivered</option>
                            </select>
                        </td>
                        <td>
                            <button class="btn btn-secondary btn-sm" onclick="viewStudents(<?= $d['id'] ?>, '<?= htmlspecialchars($d['dispatch_id']) ?>')">View Students</button>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                    <?php endif; ?>
                    </tbody>
                </table>
                </div>
            </div>

        </div><!-- /page-content -->
    </main>
</div>

<!-- ── Create Dispatch Modal ── -->
<div class="modal-overlay" id="createModal">
    <div class="modal">
        <div class="modal-header">
            <h3>📦 Create New Dispatch</h3>
            <button style="border:none;background:none;cursor:pointer;font-size:1.3rem;color:var(--text-muted)" onclick="closeModal('createModal')">✕</button>
        </div>
        <div class="modal-body">
            <div class="form-row">
                <div class="form-group">
                    <label>ATC Center *</label>
                    <select id="mdAtc" onchange="loadPendingStudents()">
                        <option value="">— Select ATC —</option>
                        <?php foreach ($atcList as $a): ?>
                        <option value="<?= $a['id'] ?>"><?= htmlspecialchars($a['name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="form-group">
                    <label>Dispatch Date *</label>
                    <input type="date" id="mdDate" value="<?= date('Y-m-d') ?>">
                </div>
            </div>
            <div class="form-row">
                <div class="form-group">
                    <label>Postal Service *</label>
                    <input type="text" id="mdPostal" placeholder="e.g. India Post, DTDC, BlueDart">
                </div>
                <div class="form-group">
                    <label>Tracking ID</label>
                    <input type="text" id="mdTracking" placeholder="Tracking number (optional)">
                </div>
            </div>
            <div class="form-row full">
                <div class="form-group">
                    <label>Notes</label>
                    <textarea id="mdNotes" rows="2" placeholder="Any additional notes..."></textarea>
                </div>
            </div>
            <div class="form-row full">
                <div class="form-group">
                    <label>Select Students *</label>
                    <div class="sel-count" id="selCount">0 selected</div>
                    <div class="student-checkbox-list" id="studentList">
                        <div class="alert-empty">Select an ATC center to load pending students</div>
                    </div>
                </div>
            </div>
        </div>
        <div class="modal-footer">
            <button class="btn btn-secondary" onclick="closeModal('createModal')">Cancel</button>
            <button class="btn btn-primary" onclick="createDispatch()">Create Dispatch</button>
        </div>
    </div>
</div>

<!-- ── View Students Modal ── -->
<div class="modal-overlay" id="stuModal">
    <div class="modal" style="max-width:520px">
        <div class="modal-header">
            <h3 id="stuModalTitle">Students in Dispatch</h3>
            <button style="border:none;background:none;cursor:pointer;font-size:1.3rem;color:var(--text-muted)" onclick="closeModal('stuModal')">✕</button>
        </div>
        <div class="modal-body" id="stuModalBody"></div>
        <div class="modal-footer">
            <button class="btn btn-secondary" onclick="closeModal('stuModal')">Close</button>
        </div>
    </div>
</div>

<script src="../assets/js/dashboard.js"></script>
<script>
function openCreateModal(){ document.getElementById('createModal').classList.add('open'); }
function closeModal(id){ document.getElementById(id).classList.remove('open'); }

function loadPendingStudents(){
    const atcId = document.getElementById('mdAtc').value;
    if(!atcId){ document.getElementById('studentList').innerHTML = '<div class="alert-empty">Select an ATC center to load pending students</div>'; return; }
    document.getElementById('studentList').innerHTML = '<div class="alert-empty">Loading...</div>';
    fetch('dispatches.php', {method:'POST', headers:{'Content-Type':'application/x-www-form-urlencoded'},
        body: 'action=get_pending_students&atc_id='+atcId})
    .then(r=>r.json()).then(res=>{
        if(!res.success||!res.data.length){
            document.getElementById('studentList').innerHTML = '<div class="alert-empty">No pending students for this ATC center</div>';
            return;
        }
        document.getElementById('studentList').innerHTML = res.data.map(s=>`
            <label class="stu-item">
                <input type="checkbox" value="${s.id}" onchange="updateSelCount()">
                <div>
                    <div class="stu-name">${s.student_name}</div>
                    <div class="stu-meta">${s.roll_no} · ${s.registration_id} · ${s.course} · ${s.material_language||''}</div>
                </div>
            </label>`).join('');
        updateSelCount();
    });
}

function updateSelCount(){
    const checked = document.querySelectorAll('#studentList input:checked').length;
    document.getElementById('selCount').textContent = checked + ' selected';
}

function createDispatch(){
    const atcId = document.getElementById('mdAtc').value;
    const date  = document.getElementById('mdDate').value;
    const postal= document.getElementById('mdPostal').value.trim();
    const ids   = [...document.querySelectorAll('#studentList input:checked')].map(c=>c.value);
    if(!atcId||!date||!postal||!ids.length){ alert('Please fill all required fields and select at least one student.'); return; }

    fetch('dispatches.php', {method:'POST', headers:{'Content-Type':'application/x-www-form-urlencoded'},
        body: `action=create_dispatch&atc_id=${atcId}&dispatch_date=${date}&postal_service=${encodeURIComponent(postal)}`+
              `&tracking_id=${encodeURIComponent(document.getElementById('mdTracking').value)}`+
              `&notes=${encodeURIComponent(document.getElementById('mdNotes').value)}`+
              `&student_ids=${encodeURIComponent(JSON.stringify(ids))}`})
    .then(r=>r.json()).then(res=>{
        if(res.success){ alert(res.message); location.reload(); }
        else alert('Error: '+res.message);
    });
}

function updateStatus(sel){
    fetch('dispatches.php', {method:'POST', headers:{'Content-Type':'application/x-www-form-urlencoded'},
        body: `action=update_status&id=${sel.dataset.id}&status=${sel.value}`})
    .then(r=>r.json()).then(res=>{ if(!res.success) alert('Error updating status'); });
}

function viewStudents(id, dispId){
    document.getElementById('stuModalTitle').textContent = 'Students in ' + dispId;
    document.getElementById('stuModalBody').innerHTML = 'Loading...';
    document.getElementById('stuModal').classList.add('open');
    fetch('dispatches.php', {method:'POST', headers:{'Content-Type':'application/x-www-form-urlencoded'},
        body: 'action=get_dispatch_students&id='+id})
    .then(r=>r.json()).then(res=>{
        if(!res.success||!res.data.length){ document.getElementById('stuModalBody').innerHTML='<p style="text-align:center;color:var(--text-muted)">No students found</p>'; return; }
        document.getElementById('stuModalBody').innerHTML = `
        <table style="width:100%;border-collapse:collapse;font-size:.855rem">
            <thead><tr style="border-bottom:2px solid var(--border-color)">
                <th style="padding:.6rem .8rem;text-align:left;font-size:.7rem;text-transform:uppercase;color:var(--text-muted)">Student</th>
                <th style="padding:.6rem .8rem;text-align:left;font-size:.7rem;text-transform:uppercase;color:var(--text-muted)">Course</th>
                <th style="padding:.6rem .8rem;text-align:left;font-size:.7rem;text-transform:uppercase;color:var(--text-muted)">Language</th>
            </tr></thead>
            <tbody>${res.data.map(s=>`
                <tr style="border-bottom:1px solid var(--border-color)">
                    <td style="padding:.7rem .8rem"><strong>${s.student_name}</strong><br><small style="color:var(--text-muted)">${s.roll_no} · ${s.registration_id}</small></td>
                    <td style="padding:.7rem .8rem;color:var(--text-secondary)">${s.course}</td>
                    <td style="padding:.7rem .8rem;color:var(--text-secondary)">${s.material_language||'—'}</td>
                </tr>`).join('')}
            </tbody>
        </table>`;
    });
}

function applyFilter(){
    const atc    = document.getElementById('filterAtc').value;
    const status = document.getElementById('filterStatus').value;
    document.querySelectorAll('#dispatchTable tbody tr[data-atc]').forEach(row=>{
        const matchAtc    = !atc    || row.dataset.atc    === atc;
        const matchStatus = !status || row.dataset.status === status;
        row.style.display = (matchAtc && matchStatus) ? '' : 'none';
    });
}
</script>
</body>
</html>