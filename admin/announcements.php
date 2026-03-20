<?php
/**
 * Gyanam Portal - Admin: Dashboard Banners
 * Manage global announcements (images) shown on ATC & DLC dashboards.
 */
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/notifications.php';

requireLogin(['Admin']);

$pdo = getDBConnection();
$message = '';
$error = '';

$uploadDir = __DIR__ . '/../uploads/announcements/';
if (!is_dir($uploadDir)) {
    @mkdir($uploadDir, 0777, true);
}

// Handle Forms
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    if ($action === 'upload') {
        $title = trim(sanitize($_POST['title'] ?? ''));
        $targetAudience = sanitize($_POST['target_audience'] ?? 'All');
        $status = sanitize($_POST['status'] ?? 'Active');
        
        if (empty($title)) {
            $error = 'Title is required.';
        } elseif (!isset($_FILES['banner_image']) || $_FILES['banner_image']['error'] !== UPLOAD_ERR_OK) {
            $error = 'Please select a valid image file.';
        } else {
            $fileInfo = pathinfo($_FILES['banner_image']['name']);
            $ext = strtolower($fileInfo['extension']);
            if (!in_array($ext, ['jpg', 'jpeg', 'png', 'gif', 'webp'])) {
                $error = 'Only JPG, PNG, GIF, and WEBP images are allowed.';
            } else {
                $uniqueName = 'banner_' . time() . '_' . uniqid() . '.' . $ext;
                $targetFile = $uploadDir . $uniqueName;
                
                if (move_uploaded_file($_FILES['banner_image']['tmp_name'], $targetFile)) {
                    $stmt = $pdo->prepare("INSERT INTO announcements (title, image_path, target_audience, status) VALUES (?, ?, ?, ?)");
                    if ($stmt->execute([$title, $uniqueName, $targetAudience, $status])) {
                        $message = 'Banner uploaded successfully!';
                    } else {
                        $error = 'Database error while saving banner info.';
                    }
                } else {
                    $error = 'Failed to copy uploaded file. Ensure uploads folder has correct permissions.';
                }
            }
        }
    } elseif ($action === 'toggle_status') {
        $id = (int)($_POST['banner_id'] ?? 0);
        $newStatus = sanitize($_POST['new_status'] ?? 'Active');
        if (in_array($newStatus, ['Active', 'Inactive'])) {
            $stmt = $pdo->prepare("UPDATE announcements SET status=? WHERE id=?");
            if ($stmt->execute([$newStatus, $id])) {
                $message = 'Banner status updated.';
            }
        }
    } elseif ($action === 'delete') {
        $id = (int)($_POST['banner_id'] ?? 0);
        $stmt = $pdo->prepare("SELECT image_path FROM announcements WHERE id=?");
        $stmt->execute([$id]);
        $file = $stmt->fetchColumn();
        if ($file && file_exists($uploadDir . $file)) {
            @unlink($uploadDir . $file);
        }
        $pdo->prepare("DELETE FROM announcements WHERE id=?")->execute([$id]);
        $message = 'Banner deleted completely.';
    }
}

// Fetch all banners
$stmt = $pdo->query("SELECT * FROM announcements ORDER BY created_at DESC");
$banners = $stmt->fetchAll(PDO::FETCH_ASSOC);

$currentPage = basename($_SERVER['PHP_SELF']);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Dashboard Banners (Announcements) - Head Office | Gyanam</title>
    <!-- Fonts & Icons -->
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&family=Outfit:wght@500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="../assets/css/global.css">
    <link rel="stylesheet" href="../assets/css/dashboard.css">
    <link rel="icon" href="https://gyanam.edu.in/images/logo.png">
    <style>
        .page-header { display:flex; justify-content:space-between; align-items:center; margin-bottom:1.5rem; }
        .page-title h1 { font-family:'Outfit',sans-serif; font-size:1.5rem; font-weight:800; color:#1e293b; margin-bottom:0.25rem; }
        .page-title p { color:#64748b; font-size:0.875rem; }

        .dashboard-grid { display:grid; grid-template-columns: 350px 1fr; gap:1.5rem; align-items:start; }
        @media (max-width:992px) { .dashboard-grid { grid-template-columns: 1fr; } }
        
        .upload-card { background:#fff; border-radius:12px; box-shadow:0 4px 6px -1px rgba(0,0,0,0.05); border:1px solid #e2e8f0; padding:1.5rem; }
        .upload-card h3 { margin-bottom:1rem; font-size:1.1rem; color:#1e293b; font-weight:700; border-bottom:1px solid #e2e8f0; padding-bottom:0.5rem; }
        
        .form-group { margin-bottom:1rem; }
        .form-label { display:block; font-size:0.875rem; font-weight:600; color:#475569; margin-bottom:0.4rem; }
        .form-input { width:100%; padding:0.6rem 0.75rem; border:1px solid #cbd5e1; border-radius:8px; font-size:0.875rem; transition:all 0.2s; }
        .form-input:focus { border-color:#3b82f6; box-shadow:0 0 0 3px rgba(59,130,246,0.1); outline:none; }
        .form-file { font-size:0.85rem; padding:0.5rem; background:#f8fafc; border:1px dashed #cbd5e1; border-radius:8px; width:100%; cursor:pointer; }
        .btn-upload { background:linear-gradient(135deg, #3b82f6, #2563eb); color:#fff; width:100%; padding:0.75rem; border:none; border-radius:8px; font-weight:600; font-size:0.875rem; cursor:pointer; transition:transform 0.2s, box-shadow 0.2s; display:flex; justify-content:center; align-items:center; gap:0.5rem; }
        .btn-upload:hover { transform:translateY(-1px); box-shadow:0 4px 12px rgba(37,99,235,0.2); }

        .banners-grid { display:grid; grid-template-columns:repeat(auto-fill, minmax(280px, 1fr)); gap:1rem; }
        .banner-card { background:#fff; border-radius:12px; border:1px solid #e2e8f0; overflow:hidden; display:flex; flex-direction:column; }
        .banner-img-wrap { width:100%; height:140px; background:#f1f5f9; position:relative; overflow:hidden; }
        .banner-img { width:100%; height:100%; object-fit:cover; }
        
        .banner-info { padding:1rem; flex:1; display:flex; flex-direction:column; }
        .banner-title { font-weight:700; font-size:1rem; color:#1e293b; margin-bottom:0.25rem; white-space:nowrap; overflow:hidden; text-overflow:ellipsis; }
        .banner-meta { font-size:0.75rem; color:#64748b; margin-bottom:0.75rem; display:flex; flex-direction:column; gap:0.25rem; }
        .banner-badge { display:inline-block; padding:0.15rem 0.5rem; border-radius:999px; font-size:0.7rem; font-weight:700; background:#f1f5f9; color:#475569; border:1px solid #cbd5e1; }
        .badge-active { background:#dcfce3; color:#166534; border-color:#bbf7d0; }
        
        .banner-actions { display:flex; gap:0.5rem; margin-top:auto; padding-top:1rem; border-top:1px dashed #e2e8f0; }
        .btn-action { flex:1; padding:0.4rem; font-size:0.8rem; font-weight:600; border-radius:6px; cursor:pointer; border:1px solid transparent; text-align:center; transition:background 0.2s; }
        .btn-toggle { background:#f1f5f9; color:#475569; border-color:#cbd5e1; }
        .btn-toggle:hover { background:#e2e8f0; }
        .btn-delete { background:#fef2f2; color:#ef4444; border-color:#fecaca; }
        .btn-delete:hover { background:#fee2e2; }

        .alert { padding:0.75rem 1rem; border-radius:8px; margin-bottom:1.5rem; font-size:0.875rem; font-weight:500; display:flex; align-items:center; gap:0.5rem; }
        .alert-success { background:#dcfce3; border:1px solid #bbf7d0; color:#166534; }
        .alert-error { background:#fef2f2; border:1px solid #fecaca; color:#b91c1c; }
        
        .empty-state { text-align:center; padding:3rem; border:2px dashed #e2e8f0; border-radius:12px; color:#94a3b8; }
        .empty-state svg { width:48px; height:48px; margin-bottom:1rem; opacity:0.5; }
    </style>
</head>
<body>

<div class="dashboard-layout">
    <?php include __DIR__ . '/sidebar.php'; ?>
    
    <main class="main-content">
        <header class="top-header">
            <div class="header-left">
                <button class="hamburger" id="hamburgerBtn">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><line x1="3" y1="12" x2="21" y2="12"/><line x1="3" y1="6" x2="21" y2="6"/><line x1="3" y1="18" x2="21" y2="18"/></svg>
                </button>
                <div class="header-greeting">
                    <h2>Dashboard Banners</h2>
                    <p>Manage announcements shown on ATC and DLC dashboards</p>
                </div>
            </div>
            <div class="header-right">
                <?php include __DIR__ . '/../includes/notification_bell.php'; ?>
                <?php include __DIR__ . '/../includes/profile_dropdown.php'; ?>
            </div>
        </header>

        <div style="padding:1.5rem 2rem; max-width:1400px; margin:0 auto;">
            
            <?php if ($message): ?>
                <div class="alert alert-success">
                    <svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="2"><polyline points="20 6 9 17 4 12"/></svg>
                    <?= htmlspecialchars($message) ?>
                </div>
            <?php endif; ?>
            <?php if ($error): ?>
                <div class="alert alert-error">
                    <svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg>
                    <?= htmlspecialchars($error) ?>
                </div>
            <?php endif; ?>

            <div class="dashboard-grid">
                <!-- Upload Form -->
                <div>
                    <div class="upload-card">
                        <h3><svg style="width:18px;height:18px;display:inline;vertical-align:-3px;margin-right:6px;color:#3b82f6" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="3" y="3" width="18" height="18" rx="2" ry="2"/><circle cx="8.5" cy="8.5" r="1.5"/><polyline points="21 15 16 10 5 21"/></svg>Upload New Banner</h3>
                        <form method="POST" enctype="multipart/form-data">
                            <input type="hidden" name="action" value="upload">
                            
                            <div class="form-group">
                                <label class="form-label">Banner Image (JPG, PNG, WEBP)</label>
                                <input type="file" name="banner_image" class="form-file" accept="image/jpeg, image/png, image/webp" required>
                                <div style="font-size:0.7rem;color:#64748b;margin-top:0.25rem">Recommended ratio: 16:9 or 3:1 (Wide)</div>
                            </div>
                            
                            <div class="form-group">
                                <label class="form-label">Title / Event Name</label>
                                <input type="text" name="title" class="form-input" placeholder="e.g. Happy Diwali 2026" required>
                            </div>
                            
                            <div class="form-group">
                                <label class="form-label">Show to (Audience)</label>
                                <select name="target_audience" class="form-input">
                                    <option value="All">All (ATC & DLC)</option>
                                    <option value="ATC">ATC Centers Only</option>
                                    <option value="DLC">DLC Offices Only</option>
                                </select>
                            </div>
                            
                            <div class="form-group">
                                <label class="form-label">Initial Status</label>
                                <select name="status" class="form-input">
                                    <option value="Active">Active (Publish Immediately)</option>
                                    <option value="Inactive">Inactive (Save for Later)</option>
                                </select>
                            </div>
                            
                            <button type="submit" class="btn-upload">
                                <svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="17 8 12 3 7 8"/><line x1="12" y1="3" x2="12" y2="15"/></svg>
                                Upload Banner
                            </button>
                        </form>
                    </div>
                </div>

                <!-- Banners List -->
                <div>
                    <h2 style="font-size:1.25rem; font-weight:700; color:#1e293b; border-bottom:1px solid #e2e8f0; padding-bottom:0.75rem; margin-bottom:1rem;">Existing Banners</h2>
                    
                    <?php if (empty($banners)): ?>
                        <div class="empty-state">
                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="3" y="3" width="18" height="18" rx="2" ry="2"/><circle cx="8.5" cy="8.5" r="1.5"/><polyline points="21 15 16 10 5 21"/></svg>
                            <h3>No banners uploaded yet</h3>
                            <p>Use the form on the left to upload your first dashboard banner.</p>
                        </div>
                    <?php else: ?>
                        <div class="banners-grid">
                            <?php foreach ($banners as $b): 
                                $isActive = ($b['status'] === 'Active');
                                $imgUrl = '../uploads/announcements/' . htmlspecialchars($b['image_path']);
                            ?>
                                <div class="banner-card">
                                    <div class="banner-img-wrap">
                                        <!-- Overlay badge on image -->
                                        <div style="position:absolute; top:8px; right:8px; background:rgba(0,0,0,0.6); color:#fff; border-radius:4px; font-size:0.65rem; padding:0.15rem 0.4rem; font-weight:700; z-index:2;">
                                            <?= htmlspecialchars($b['target_audience']) ?>
                                        </div>
                                        <img src="<?= $imgUrl ?>" class="banner-img" alt="Banner" loading="lazy">
                                    </div>
                                    <div class="banner-info">
                                        <div class="banner-title" title="<?= htmlspecialchars($b['title']) ?>"><?= htmlspecialchars($b['title']) ?></div>
                                        <div class="banner-meta">
                                            <span>Uploaded: <?= date('d M Y', strtotime($b['created_at'])) ?></span>
                                            <div>
                                                Status: <span class="banner-badge <?= $isActive ? 'badge-active' : '' ?>"><?= $b['status'] ?></span>
                                            </div>
                                        </div>
                                        
                                        <div class="banner-actions">
                                            <!-- Toggle Form -->
                                            <form method="POST" style="flex:1;">
                                                <input type="hidden" name="action" value="toggle_status">
                                                <input type="hidden" name="banner_id" value="<?= $b['id'] ?>">
                                                <input type="hidden" name="new_status" value="<?= $isActive ? 'Inactive' : 'Active' ?>">
                                                <button type="submit" class="btn-action btn-toggle" title="<?= $isActive ? 'Turn Off' : 'Turn On' ?>">
                                                    <?= $isActive ? 'Hide' : 'Publish' ?>
                                                </button>
                                            </form>
                                            <!-- Delete Form -->
                                            <form method="POST" style="flex:1;" onsubmit="return confirm('Are you sure you want to permanently delete this banner?');">
                                                <input type="hidden" name="action" value="delete">
                                                <input type="hidden" name="banner_id" value="<?= $b['id'] ?>">
                                                <button type="submit" class="btn-action btn-delete">
                                                    Delete
                                                </button>
                                            </form>
                                        </div>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                </div>

            </div> <!-- /dashboard-grid -->
            
        </div>
    </main>
</div>

<script src="../assets/js/dashboard.js"></script>
</body>
</html>
