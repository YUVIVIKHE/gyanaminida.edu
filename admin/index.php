<?php
/**
 * Gyanam Portal — Head Office Dashboard
 * L — Major Revamp (L1: rename cards, L2: clickable admissions/inquiries, L3: reporting cards)
 */
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/notifications.php';

requireLogin(['Admin']);

$pdo = getDBConnection();
$userName = sanitize(getUserName());
$greeting = getGreeting();

try { checkBirthdayNotifications($pdo); } catch (Exception $e) {}

// ── Stats ─────────────────────────────────────────────────────────────────────
$totalUsers = $totalDLC = $totalATC = $totalInquiries = $totalAdmissions = 0;
$pendingExam = 0; $todayBirthdays = []; $expiringATCs = [];

try { $totalUsers      = $pdo->query("SELECT COUNT(*) FROM users")->fetchColumn(); }            catch (Exception $e) {}
try { $totalDLC        = $pdo->query("SELECT COUNT(*) FROM dlc_offices")->fetchColumn(); }     catch (Exception $e) {}
try { $totalATC        = $pdo->query("SELECT COUNT(*) FROM atc_centers")->fetchColumn(); }     catch (Exception $e) {}
try { $totalInquiries  = $pdo->query("SELECT COUNT(*) FROM inquiries")->fetchColumn(); }       catch (Exception $e) {}
try { $totalAdmissions = $pdo->query("SELECT COUNT(*) FROM admissions")->fetchColumn(); }      catch (Exception $e) {}

try {
    $pendingExam = $pdo->query("
        SELECT COUNT(*) FROM admissions
        WHERE status = 'Active'
          AND (exam_date IS NULL OR exam_date >= CURDATE())
    ")->fetchColumn();
} catch (Exception $e) {}

// ── L3: Reporting stats ───────────────────────────────────────────────────────
$reportedStudents = $pendingReporting = 0;
$reportedList = $pendingList = [];

try {
    // Reported = share has been paid (ho_share_paid = 1 or share_payment_date is set)
    $rStmt = $pdo->query("
        SELECT a.id, CONCAT(a.first_name,' ',a.last_name) AS name,
               a.course, a.roll_no, a.photo,
               atc.name AS atc_name
        FROM admissions a
        JOIN atc_centers atc ON atc.id = a.atc_id
        WHERE a.status = 'Active'
          AND a.ho_share_paid = 1
        ORDER BY a.first_name ASC
        LIMIT 100
    ");
    $reportedList     = $rStmt->fetchAll(PDO::FETCH_ASSOC);
    $reportedStudents = count($reportedList);
} catch (Exception $e) {
    // Try alternative column names
    try {
        $rStmt = $pdo->query("
            SELECT a.id, CONCAT(a.first_name,' ',a.last_name) AS name,
                   a.course, a.roll_no, a.photo,
                   atc.name AS atc_name
            FROM admissions a
            JOIN atc_centers atc ON atc.id = a.atc_id
            WHERE a.status = 'Active'
              AND EXISTS (
                  SELECT 1 FROM share_payments sp WHERE sp.admission_id = a.id
              )
            ORDER BY a.first_name ASC LIMIT 100
        ");
        $reportedList     = $rStmt->fetchAll(PDO::FETCH_ASSOC);
        $reportedStudents = count($reportedList);
    } catch (Exception $e2) {}
}

try {
    $pStmt = $pdo->query("
        SELECT a.id, CONCAT(a.first_name,' ',a.last_name) AS name,
               a.course, a.roll_no, a.photo,
               atc.name AS atc_name
        FROM admissions a
        JOIN atc_centers atc ON atc.id = a.atc_id
        WHERE a.status = 'Active'
          AND (a.ho_share_paid = 0 OR a.ho_share_paid IS NULL)
        ORDER BY atc.name ASC, a.first_name ASC
        LIMIT 100
    ");
    $pendingList      = $pStmt->fetchAll(PDO::FETCH_ASSOC);
    $pendingReporting = count($pendingList);
} catch (Exception $e) {
    try {
        $pStmt = $pdo->query("
            SELECT a.id, CONCAT(a.first_name,' ',a.last_name) AS name,
                   a.course, a.roll_no, a.photo,
                   atc.name AS atc_name
            FROM admissions a
            JOIN atc_centers atc ON atc.id = a.atc_id
            WHERE a.status = 'Active'
              AND NOT EXISTS (
                  SELECT 1 FROM share_payments sp WHERE sp.admission_id = a.id
              )
            ORDER BY atc.name ASC, a.first_name ASC LIMIT 100
        ");
        $pendingList      = $pStmt->fetchAll(PDO::FETCH_ASSOC);
        $pendingReporting = count($pendingList);
    } catch (Exception $e2) {}
}

// ── L2: Admissions + Inquiries detail lists ───────────────────────────────────
$admissionsList  = $inquiriesList = [];
try {
    $s = $pdo->query("
        SELECT a.id, CONCAT(a.first_name,' ',a.last_name) AS name,
               a.roll_no, a.course, a.photo, atc.name AS atc_name, a.admission_date
        FROM admissions a
        JOIN atc_centers atc ON atc.id = a.atc_id
        ORDER BY a.admission_date DESC LIMIT 200
    ");
    $admissionsList = $s->fetchAll(PDO::FETCH_ASSOC);
} catch (Exception $e) {}

try {
    $s = $pdo->query("
        SELECT i.id, CONCAT(i.first_name,' ',i.last_name) AS name,
               i.interested_course AS course, i.mobile,
               atc.name AS atc_name, i.created_at, i.status
        FROM inquiries i
        JOIN atc_centers atc ON atc.id = i.atc_id
        ORDER BY i.created_at DESC LIMIT 200
    ");
    $inquiriesList = $s->fetchAll(PDO::FETCH_ASSOC);
} catch (Exception $e) {}

// ── Birthdays ─────────────────────────────────────────────────────────────────
try {
    $todayMD = date('m-d');
    $todayBirthdays = [];
    $aStmt = $pdo->query("
        SELECT COALESCE(NULLIF(TRIM(contact_person),''), name) AS name,
               dob, 'ATC Center' AS type, IFNULL(district,'') AS location
        FROM atc_centers
        WHERE DATE_FORMAT(dob, '%m-%d') = '$todayMD' AND status = 'Active' AND dob IS NOT NULL
        ORDER BY name ASC
    ");
    $todayBirthdays = array_merge($todayBirthdays, $aStmt->fetchAll(PDO::FETCH_ASSOC));

    $dStmt = $pdo->query("
        SELECT COALESCE(NULLIF(TRIM(contact_person),''), name) AS name,
               dob, 'DLC Login' AS type, IFNULL(district,'') AS location
        FROM dlc_offices
        WHERE DATE_FORMAT(dob, '%m-%d') = '$todayMD' AND status = 'Active' AND dob IS NOT NULL
        ORDER BY name ASC
    ");
    $todayBirthdays = array_merge($todayBirthdays, $dStmt->fetchAll(PDO::FETCH_ASSOC));
} catch (Exception $e) {}

// ── Expiring ATCs ─────────────────────────────────────────────────────────────
try {
    $expiringATCs = $pdo->query("
        SELECT id, name, district, state, authorization_expires_at,
               DATEDIFF(authorization_expires_at, CURDATE()) AS days_left
        FROM atc_centers
        WHERE authorization_expires_at IS NOT NULL
          AND authorization_expires_at <= DATE_ADD(CURDATE(), INTERVAL 30 DAY)
          AND status = 'Active'
        ORDER BY authorization_expires_at ASC LIMIT 20
    ")->fetchAll(PDO::FETCH_ASSOC);
} catch (Exception $e) {}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Dashboard — Head Office | Gyanam India</title>
    <link rel="stylesheet" href="../assets/css/global.css">
    <link rel="stylesheet" href="../assets/css/dashboard.css">
    <link rel="stylesheet" href="../assets/css/notifications.css">
    <link rel="icon" href="data:image/svg+xml,<svg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 100 100'><text y='.9em' font-size='90'>📚</text></svg>">
    <style>
    :root {
        --border: var(--border-color);
        --text: var(--text-primary);
        --text-3: var(--text-muted);
        --surface-2: var(--gray-50);
        --surface-3: var(--gray-100);
        --brand: var(--primary-600);
    }

    .stat-card.sky { --accent: #0ea5e9; }
    .stat-card.sky::after { background: var(--accent); }
    .stat-card.clickable { cursor: pointer; }
    .stat-card.clickable:hover { transform: translateY(-4px) !important; box-shadow: 0 14px 36px rgba(0,0,0,.12) !important; }

    /* Birthday Panel */
    .bday-panel { background:#fff; border:1px solid var(--border); border-radius:16px; overflow:hidden; box-shadow:0 2px 12px rgba(0,0,0,.05); margin-bottom:1.5rem; }
    .bday-panel-header { display:flex; align-items:center; justify-content:space-between; padding:1rem 1.5rem; border-bottom:1px solid var(--border); background:var(--surface-2); }
    .bday-panel-title { display:flex; align-items:center; gap:.5rem; font-weight:700; font-size:.95rem; color:var(--text); }
    .bday-panel-title svg { width:18px; height:18px; color:var(--brand); }
    .bday-date { font-size:.8rem; color:var(--text-3); }
    .bday-panel-body { padding:.5rem 0; max-height:320px; overflow-y:auto; }
    .bday-empty { display:flex; flex-direction:column; align-items:center; gap:.5rem; padding:2rem; color:var(--text-3); }
    .bday-empty svg { width:40px; height:40px; opacity:.4; }
    .bday-empty p { font-size:.9rem; }
    .bday-row { display:flex; align-items:center; gap:1rem; padding:.75rem 1.5rem; border-bottom:1px solid var(--border); transition:background .15s; }
    .bday-row:last-child { border-bottom:none; }
    .bday-row:hover { background:var(--surface-2); }
    .bday-avatar { width:38px; height:38px; border-radius:50%; flex-shrink:0; background:linear-gradient(135deg,#6366f1,#8b5cf6); color:#fff; display:flex; align-items:center; justify-content:center; font-size:1rem; font-weight:700; }
    .bday-name { font-weight:600; font-size:.875rem; color:var(--text); }
    .bday-tag { display:inline-block; margin-top:.2rem; font-size:.72rem; font-weight:600; background:var(--surface-3); color:var(--text-3); padding:.1rem .5rem; border-radius:99px; }
    .bday-wish { margin-left:auto; font-size:1.3rem; }

    /* Detail modal */
    .detail-modal-list { display:grid; grid-template-columns:repeat(auto-fill,minmax(200px,1fr)); gap:1rem; padding:1.25rem 1.5rem; max-height:60vh; overflow-y:auto; }
    .detail-card { background:var(--gray-50,#f9fafb); border:1.5px solid var(--border-color,#e5e7eb); border-radius:14px; padding:1rem; display:flex; flex-direction:column; align-items:center; gap:.5rem; text-align:center; }
    .detail-avatar { width:56px; height:56px; border-radius:50%; background:linear-gradient(135deg,#4361ee,#8b5cf6); display:flex; align-items:center; justify-content:center; font-size:1.2rem; font-weight:800; color:#fff; }
    .detail-photo { width:56px; height:56px; border-radius:50%; object-fit:cover; border:2px solid var(--border-color,#e5e7eb); }
    .detail-name { font-size:.82rem; font-weight:800; color:var(--text-primary,#1f2937); line-height:1.3; }
    .detail-meta { font-size:.72rem; color:var(--text-muted,#9ca3af); }
    .detail-atc  { font-size:.7rem; font-weight:700; color:#4361ee; background:#eef2ff; padding:.15rem .5rem; border-radius:999px; }

    /* Pending grouped by ATC */
    .pending-list { padding:.75rem 1.5rem; max-height:60vh; overflow-y:auto; }
    .pending-atc-group { margin-bottom:1rem; }
    .pending-atc-header { font-size:.78rem; font-weight:800; color:#374151; background:#f3f4f6; padding:.5rem .75rem; border-radius:8px; margin-bottom:.4rem; display:flex; justify-content:space-between; }
    .pending-atc-count { background:#fbbf24; color:#78350f; font-size:.68rem; font-weight:800; padding:.15rem .5rem; border-radius:999px; }
    .pending-student-row { display:flex; align-items:center; gap:.6rem; padding:.4rem .5rem; border-bottom:1px solid #f3f4f6; font-size:.8rem; }
    .pending-student-row:last-child { border-bottom:none; }

    /* Dashboard detail modal */
    .modal-overlay {
        position: fixed;
        inset: 0;
        background: rgba(15, 23, 42, 0.45);
        backdrop-filter: blur(6px);
        -webkit-backdrop-filter: blur(6px);
        display: none;
        align-items: center;
        justify-content: center;
        z-index: 1200;
        padding: 1rem;
    }
    .modal-overlay.active { display: flex; }
    .modal-card {
        width: 100%;
        max-height: 92vh;
        overflow: hidden;
        border-radius: 16px;
        background: var(--bg-surface);
        border: 1px solid var(--border-color);
        box-shadow: var(--shadow-2xl);
        display: flex;
        flex-direction: column;
    }
    .modal-header {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 1rem;
        padding: .95rem 1.2rem;
        border-bottom: 1px solid var(--border-color);
    }
    .modal-header h3 {
        display: flex;
        align-items: center;
        flex-wrap: wrap;
        gap: .45rem;
        margin: 0;
        font-size: .95rem;
        font-weight: 800;
    }
    .modal-header.gradient {
        background: linear-gradient(135deg, var(--primary-600), var(--accent-600));
        border-bottom: 0;
        color: #fff;
    }
    .modal-close {
        width: 34px;
        height: 34px;
        border: 0;
        border-radius: 10px;
        background: rgba(255,255,255,.22);
        color: inherit;
        cursor: pointer;
        display: inline-flex;
        align-items: center;
        justify-content: center;
    }
    .modal-close svg { width: 18px; height: 18px; }
    .modal-footer {
        padding: .8rem 1.2rem;
        border-top: 1px solid var(--border-color);
        background: var(--gray-50);
    }
    .btn-secondary {
        border: 1px solid var(--border-color);
        background: #fff;
        color: var(--text-primary);
        border-radius: 10px;
        padding: .5rem .9rem;
        font-size: .82rem;
        font-weight: 700;
        cursor: pointer;
    }

    @media (max-width: 768px) {
        .bday-row { flex-wrap: wrap; align-items: flex-start; }
        .bday-info { min-width: 0; }
        .bday-name { word-break: break-word; }
        .bday-wish { margin-left: 0; }
        .modal-header h3 { font-size: .88rem; }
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
                    <h2><?= $greeting ?>, <?= $userName ?>!</h2>
                    <p><?= date('l, d F Y') ?></p>
                </div>
            </div>
            <div class="header-right">
                <?php include __DIR__ . '/../includes/notification_bell.php'; ?>
                <?php include __DIR__ . '/../includes/profile_dropdown.php'; ?>
            </div>
        </header>

        <div class="page-content">

            <!-- ═══ OVERVIEW CARDS ═══ -->
            <div class="stats-grid">
                <!-- L1: Renamed "Total Users" → "Total Logins" -->
                <div class="stat-card purple">
                    <div class="stat-icon">
                        <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/><circle cx="12" cy="7" r="4"/></svg>
                    </div>
                    <div class="stat-info">
                        <div class="stat-label">Total Logins</div>
                        <div class="stat-value" data-count="<?= $totalUsers ?>">0</div>
                    </div>
                </div>
                <div class="stat-card blue">
                    <div class="stat-icon">
                        <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M3 21h18"/><path d="M5 21V5a2 2 0 0 1 2-2h10a2 2 0 0 1 2 2v16"/></svg>
                    </div>
                    <div class="stat-info">
                        <div class="stat-label">DLC Logins</div>
                        <div class="stat-value" data-count="<?= $totalDLC ?>">0</div>
                    </div>
                </div>
                <!-- L1: Renamed "ATC Centers" → "ATC Logins" -->
                <div class="stat-card green">
                    <div class="stat-icon">
                        <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M22 10v6M2 10l10-5 10 5-10 5z"/><path d="M6 12v5c0 2 2 3 6 3s6-1 6-3v-5"/></svg>
                    </div>
                    <div class="stat-info">
                        <div class="stat-label">ATC Logins</div>
                        <div class="stat-value" data-count="<?= $totalATC ?>">0</div>
                    </div>
                </div>
                <!-- L2: Clickable Inquiries -->
                <div class="stat-card amber clickable" onclick="openDetailModal('inquiries')" title="Click to view all inquiries">
                    <div class="stat-icon">
                        <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M21 11.5a8.38 8.38 0 0 1-.9 3.8 8.5 8.5 0 0 1-7.6 4.7 8.38 8.38 0 0 1-3.8-.9L3 21l1.9-5.7a8.38 8.38 0 0 1-.9-3.8 8.5 8.5 0 0 1 4.7-7.6 8.38 8.38 0 0 1 3.8-.9h.5a8.48 8.48 0 0 1 8 8v.5z"/></svg>
                    </div>
                    <div class="stat-info">
                        <div class="stat-label">Inquiries</div>
                        <div class="stat-value" data-count="<?= $totalInquiries ?>">0</div>
                    </div>
                </div>
                <!-- L2: Clickable Admissions -->
                <div class="stat-card rose clickable" onclick="openDetailModal('admissions')" title="Click to view all admissions">
                    <div class="stat-icon">
                        <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M22 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/></svg>
                    </div>
                    <div class="stat-info">
                        <div class="stat-label">Admissions</div>
                        <div class="stat-value" data-count="<?= $totalAdmissions ?>">0</div>
                    </div>
                </div>
                <div class="stat-card sky">
                    <div class="stat-icon">
                        <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="3" y="4" width="18" height="18" rx="2" ry="2"/><line x1="16" y1="2" x2="16" y2="6"/><line x1="8" y1="2" x2="8" y2="6"/><line x1="3" y1="10" x2="21" y2="10"/></svg>
                    </div>
                    <div class="stat-info">
                        <div class="stat-label">Pending Exam</div>
                        <div class="stat-value" data-count="<?= $pendingExam ?>">0</div>
                    </div>
                </div>
            </div>

            <!-- ═══ L3: GYANAM HEAD OFFICE REPORTING CARDS ═══ -->
            <div style="font-size:.68rem;font-weight:800;letter-spacing:1px;text-transform:uppercase;color:var(--text-muted,#9ca3af);margin:1.5rem 0 .75rem;padding-bottom:.5rem;border-bottom:1px solid var(--border-color,#e5e7eb)">
                Gyanam Head Office — Reporting
            </div>
            <div class="stats-grid" style="grid-template-columns:repeat(auto-fit,minmax(220px,1fr))">
                <div class="stat-card green clickable" onclick="openDetailModal('reported')" title="Click to view reported students">
                    <div class="stat-icon">
                        <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="20 6 9 17 4 12"/></svg>
                    </div>
                    <div class="stat-info">
                        <div class="stat-label">Reported Students</div>
                        <div class="stat-value"><?= $reportedStudents ?></div>
                        <div style="font-size:.72rem;color:var(--text-muted,#9ca3af);margin-top:.3rem">Share paid to HO</div>
                    </div>
                </div>
                <div class="stat-card amber clickable" onclick="openDetailModal('pending_report')" title="Click to view pending reports grouped by ATC">
                    <div class="stat-icon">
                        <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/></svg>
                    </div>
                    <div class="stat-info">
                        <div class="stat-label">Pending Reports</div>
                        <div class="stat-value"><?= $pendingReporting ?></div>
                        <div style="font-size:.72rem;color:var(--text-muted,#9ca3af);margin-top:.3rem">Share not yet paid</div>
                    </div>
                </div>
            </div>

            <!-- ═══ Authorization Expiry Alert Panel ═══ -->
            <?php if (!empty($expiringATCs)): ?>
            <div class="bday-panel" style="margin-top:1.5rem; border-color:#fcd34d;">
                <div class="bday-panel-header" style="background:#fffbeb; border-color:#fcd34d;">
                    <div class="bday-panel-title" style="color:#92400e;">
                        <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" style="color:#d97706"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg>
                        ⚠️ Authorization Expiry Alerts
                    </div>
                    <span class="bday-date"><?= count($expiringATCs) ?> center(s) need attention</span>
                </div>
                <div class="bday-panel-body">
                    <?php foreach ($expiringATCs as $e): ?>
                    <div class="bday-row">
                        <div class="bday-avatar" style="background:linear-gradient(135deg,#f59e0b,#d97706);">
                            <?= mb_strtoupper(mb_substr($e['name'], 0, 1)) ?>
                        </div>
                        <div class="bday-info">
                            <div class="bday-name"><?= htmlspecialchars($e['name']) ?></div>
                            <div class="bday-tag"><?= htmlspecialchars($e['district'] . ', ' . $e['state']) ?></div>
                        </div>
                        <div style="margin-left:auto; display:flex; align-items:center; gap:.75rem;">
                            <?php if ($e['days_left'] < 0): ?>
                                <span style="font-size:.75rem;font-weight:700;color:#dc2626;background:#fee2e2;padding:.2rem .6rem;border-radius:99px;">Expired <?= abs($e['days_left']) ?> days ago</span>
                            <?php else: ?>
                                <span style="font-size:.75rem;font-weight:700;color:#d97706;background:#fef3c7;padding:.2rem .6rem;border-radius:99px;"><?= $e['days_left'] === '0' ? 'Expires today!' : "Expires in {$e['days_left']} days" ?></span>
                            <?php endif; ?>
                            <a href="atc_centers.php?highlight=<?= $e['id'] ?>" style="font-size:.78rem;font-weight:700;color:#2563eb;text-decoration:none;white-space:nowrap;">Renew Now →</a>
                        </div>
                    </div>
                    <?php endforeach; ?>
                </div>
            </div>
            <?php endif; ?>

            <!-- ═══ Birthdays ═══ -->
            <div class="bday-panel" style="margin-top:1.5rem;">
                <div class="bday-panel-header">
                    <div class="bday-panel-title">
                        <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="3" y="4" width="18" height="18" rx="2" ry="2"/><line x1="16" y1="2" x2="16" y2="6"/><line x1="8" y1="2" x2="8" y2="6"/><line x1="3" y1="10" x2="21" y2="10"/></svg>
                        🎂 Today's Birthdays — ATC & DLC Users
                    </div>
                    <span class="bday-date"><?= date('d F Y') ?></span>
                </div>
                <div class="bday-panel-body">
                <?php if (empty($todayBirthdays)): ?>
                    <div class="bday-empty">
                        <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5"><circle cx="12" cy="12" r="10"/><path d="M8 14s1.5 2 4 2 4-2 4-2"/><line x1="9" y1="9" x2="9.01" y2="9"/><line x1="15" y1="9" x2="15.01" y2="9"/></svg>
                        <p>No birthdays today</p>
                    </div>
                <?php else: ?>
                    <?php foreach ($todayBirthdays as $b): ?>
                    <div class="bday-row">
                        <div class="bday-avatar"><?= mb_strtoupper(mb_substr($b['name'], 0, 1)) ?></div>
                        <div class="bday-info">
                            <div class="bday-name"><?= htmlspecialchars($b['name']) ?></div>
                            <div class="bday-tag"><?= htmlspecialchars($b['type']) ?></div>
                        </div>
                        <div class="bday-wish">🎉</div>
                    </div>
                    <?php endforeach; ?>
                <?php endif; ?>
                </div>
            </div>

            <!-- ═══ Quick Actions ═══ -->
            <div class="section-header">
                <h3>Quick Actions</h3>
            </div>
            <div class="actions-grid">
                <a href="/admin/dlc_offices.php" class="action-card">
                    <div class="action-icon"><svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M3 21h18"/><path d="M5 21V5a2 2 0 0 1 2-2h10a2 2 0 0 1 2 2v16"/></svg></div>
                    <h4>Manage DLCs</h4><p>View and manage DLC offices</p>
                </a>
                <a href="atc_centers.php" class="action-card">
                    <div class="action-icon"><svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M22 10v6M2 10l10-5 10 5-10 5z"/><path d="M6 12v5c0 2 2 3 6 3s6-1 6-3v-5"/></svg></div>
                    <h4>Manage ATCs</h4><p>View and manage ATC centers</p>
                </a>
                <a href="admissions.php" class="action-card">
                    <div class="action-icon"><svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><line x1="19" y1="8" x2="19" y2="14"/><line x1="22" y1="11" x2="16" y2="11"/></svg></div>
                    <h4>Admissions</h4><p>All student admissions</p>
                </a>
                <a href="#" class="action-card">
                    <div class="action-icon"><svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><line x1="18" y1="20" x2="18" y2="10"/><line x1="12" y1="20" x2="12" y2="4"/><line x1="6" y1="20" x2="6" y2="14"/></svg></div>
                    <h4>View Reports</h4><p>Analytics and reporting</p>
                </a>
            </div>

        </div>
    </main>
</div>

<!-- ═══ DETAIL MODAL (L2 + L3) ═══ -->
<div class="modal-overlay" id="detailModal">
    <div class="modal-card" style="max-width:780px">
        <div class="modal-header gradient">
            <h3>
                <svg class="modal-header-icon" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/></svg>
                <span id="detailModalTitle">Details</span>
                <span id="detailModalCount" style="font-size:.75rem;font-weight:700;background:rgba(255,255,255,.2);padding:.2rem .6rem;border-radius:999px;margin-left:.5rem"></span>
            </h3>
            <button type="button" class="modal-close" onclick="closeDetailModal()" aria-label="Close">
                <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg>
            </button>
        </div>
        <div id="detailModalBody"></div>
        <div class="modal-footer" style="text-align:right">
            <button type="button" class="btn-secondary" onclick="closeDetailModal()">Close</button>
        </div>
    </div>
</div>

<script src="../assets/js/dashboard.js"></script>
<script>
const DATA = {
    admissions: <?= json_encode($admissionsList, JSON_HEX_TAG) ?>,
    inquiries:  <?= json_encode($inquiriesList,  JSON_HEX_TAG) ?>,
    reported:   <?= json_encode($reportedList,   JSON_HEX_TAG) ?>,
    pending_report: <?= json_encode($pendingList, JSON_HEX_TAG) ?>,
};
const MODAL_TITLES = {
    admissions:     'All Admissions',
    inquiries:      'All Inquiries',
    reported:       'Reported Students (Share Paid to HO)',
    pending_report: 'Pending Reports — Grouped by ATC',
};

function openDetailModal(type) {
    const items = DATA[type] || [];
    document.getElementById('detailModalTitle').textContent = MODAL_TITLES[type];
    document.getElementById('detailModalCount').textContent = items.length + ' record(s)';

    let html = '';

    if (type === 'pending_report' || type === 'reported') {
        // Grouped list view by ATC
        const groups = {};
        items.forEach(s => {
            const k = s.atc_name || 'Unknown';
            if (!groups[k]) groups[k] = [];
            groups[k].push(s);
        });
        html = '<div class="pending-list">';
        if (!items.length) {
            html += '<p style="text-align:center;padding:2rem;color:#9ca3af">No students found.</p>';
        } else {
            Object.entries(groups).forEach(([atc, students]) => {
                const badge = type === 'pending_report' ? 'pending' : 'reported';
                html += `<div class="pending-atc-group">
                    <div class="pending-atc-header">
                        <span>${atc}</span>
                        <span class="pending-atc-count">${students.length} ${badge}</span>
                    </div>`;
                students.forEach(s => {
                    const init = (s.name||'?')[0].toUpperCase();
                    html += `<div class="pending-student-row">
                        <div class="bday-avatar" style="width:30px;height:30px;font-size:.75rem">${init}</div>
                        <span style="font-weight:600">${s.name}</span>
                        <span style="color:#9ca3af;margin-left:auto">${s.course||'—'}</span>
                    </div>`;
                });
                html += '</div>';
            });
        }
        html += '</div>';

    } else {
        // TABLE format for admissions & inquiries
        if (!items.length) {
            html = '<p style="text-align:center;padding:2.5rem;color:#9ca3af;font-weight:600">No records found.</p>';
        } else {
            const isInq = type === 'inquiries';
            const cols  = isInq
                ? ['Student', 'Mobile', 'Course Interested', 'ATC Center', 'Status', 'Date']
                : ['Student', 'Roll No', 'Course', 'ATC Center', 'Date'];

            const ths = cols.map(c =>
                `<th style="padding:.65rem 1rem;text-align:left;font-size:.7rem;font-weight:800;text-transform:uppercase;letter-spacing:.06em;color:#6b7280;border-bottom:2px solid #e5e7eb;white-space:nowrap;background:#f9fafb">${c}</th>`
            ).join('');

            html = `<div style="overflow-x:auto;max-height:62vh;overflow-y:auto">
                <table style="width:100%;border-collapse:collapse;font-size:.84rem">
                <thead><tr>${ths}</tr></thead><tbody>`;

            items.forEach((s, i) => {
                const init = (s.name||'?').split(' ').filter(Boolean).map(w=>w[0]).slice(0,2).join('').toUpperCase();
                const bg   = i % 2 === 0 ? '#fff' : '#f9fafb';

                // Avatar / photo
                const avatar = s.photo
                    ? `<img src="../${s.photo}" style="width:32px;height:32px;border-radius:50%;object-fit:cover;border:1.5px solid #e5e7eb;vertical-align:middle;margin-right:.6rem" onerror="this.style.display='none'">`
                    : ``;
                const initSpan = `<span style="display:inline-flex;width:32px;height:32px;border-radius:50%;background:linear-gradient(135deg,#4361ee,#8b5cf6);color:#fff;font-size:.7rem;font-weight:800;align-items:center;justify-content:center;vertical-align:middle;margin-right:.6rem;flex-shrink:0">${init}</span>`;
                const photoCell = (s.photo ? avatar : '') + initSpan;

                const rowStyle = `background:${bg};border-bottom:1px solid #f3f4f6;transition:background .12s`;
                const nameCell = `<td style="padding:.65rem 1rem;vertical-align:middle"><span style="display:inline-flex;align-items:center">${photoCell}<strong style="color:#111827">${s.name}</strong></span></td>`;
                const atcBadge = `<span style="background:#eef2ff;color:#4338ca;font-size:.72rem;font-weight:700;padding:.2rem .6rem;border-radius:999px">${s.atc_name||'—'}</span>`;
                const td = (v, extra='') => `<td style="padding:.65rem 1rem;color:#4b5563${extra}">${v}</td>`;

                if (isInq) {
                    const sc = s.status === 'Converted' ? '#10b981' : s.status === 'Hot' ? '#ef4444' : '#6b7280';
                    const dt = s.created_at ? new Date(s.created_at).toLocaleDateString('en-IN',{day:'2-digit',month:'short',year:'numeric'}) : '—';
                    html += `<tr style="${rowStyle}">${nameCell}${td(s.mobile||'—')}${td(s.course||'—')}<td style="padding:.65rem 1rem">${atcBadge}</td>${td(`<span style="color:${sc};font-weight:700">${s.status||'—'}</span>`)}${td(dt,';white-space:nowrap;color:#9ca3af')}</tr>`;
                } else {
                    const dt = s.admission_date ? new Date(s.admission_date+'T00:00:00').toLocaleDateString('en-IN',{day:'2-digit',month:'short',year:'numeric'}) : '—';
                    html += `<tr style="${rowStyle}">${nameCell}${td(s.roll_no||'—', ';font-family:monospace')}${td(s.course||'—')}<td style="padding:.65rem 1rem">${atcBadge}</td>${td(dt,';white-space:nowrap;color:#9ca3af')}</tr>`;
                }
            });

            html += '</tbody></table></div>';
        }
    }

    document.getElementById('detailModalBody').innerHTML = html;
    document.getElementById('detailModal').classList.add('active');
}

function closeDetailModal() {
    document.getElementById('detailModal').classList.remove('active');
}
</script>
</body>
</html>
