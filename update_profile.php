<?php
/**
 * Gyanam Portal - Profile Update Handler
 */
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';

requireLogin(['Admin', 'DLC Office', 'ATC CENTER']);

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirect('/index.php');
}

$pdo = getDBConnection();
$userId = getUserId();
$userRole = getUserRole() ?? '';
$action = trim($_POST['action'] ?? '');

function getProfilePageByRole(string $role): string
{
    $map = [
        'Admin' => '/admin/profile.php',
        'DLC Office' => '/dlc/profile.php',
        'ATC CENTER' => '/atc/profile.php',
    ];

    return $map[$role] ?? '/index.php';
}

function verifyUserPassword(string $plainPassword, string $storedPassword): bool
{
    $passwordInfo = password_get_info($storedPassword);
    $isHashed = isset($passwordInfo['algo']) && $passwordInfo['algo'] !== null && $passwordInfo['algo'] !== 0;

    if ($isHashed) {
        return password_verify($plainPassword, $storedPassword);
    }

    // Legacy plaintext support for old seeded users.
    return hash_equals($storedPassword, $plainPassword);
}

$redirectUrl = getProfilePageByRole($userRole);

try {
    $stmt = $pdo->prepare('SELECT id, password, status FROM users WHERE id = ? LIMIT 1');
    $stmt->execute([$userId]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$user) {
        $_SESSION['profile_error'] = 'User not found.';
        redirect($redirectUrl);
    }

    if (($user['status'] ?? 'Active') !== 'Active') {
        $_SESSION['profile_error'] = 'Account is inactive. Contact administrator.';
        redirect($redirectUrl);
    }

    if ($action === 'update_profile') {
        $name = trim($_POST['name'] ?? '');
        $email = trim($_POST['email'] ?? '');
        $mobile = trim($_POST['mobile'] ?? '');

        if ($name === '') {
            $_SESSION['profile_error'] = 'Full name is required.';
            redirect($redirectUrl);
        }

        if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $_SESSION['profile_error'] = 'Please enter a valid email address.';
            redirect($redirectUrl);
        }

        $updateStmt = $pdo->prepare('UPDATE users SET name = ?, email = ?, mobile = ? WHERE id = ?');
        $updateStmt->execute([$name, $email !== '' ? $email : null, $mobile !== '' ? $mobile : null, $userId]);

        $_SESSION['user_name'] = $name;
        $_SESSION['user_email'] = $email;
        $_SESSION['user_mobile'] = $mobile;
        $_SESSION['profile_success'] = 'Profile information updated successfully.';
        redirect($redirectUrl);
    }

    if ($action === 'change_password') {
        $currentPassword = (string)($_POST['current_password'] ?? '');
        $newPassword = (string)($_POST['new_password'] ?? '');
        $confirmPassword = (string)($_POST['confirm_password'] ?? '');

        if ($currentPassword === '' || $newPassword === '' || $confirmPassword === '') {
            $_SESSION['profile_error'] = 'All password fields are required.';
            redirect($redirectUrl);
        }

        if (strlen($newPassword) < 6) {
            $_SESSION['profile_error'] = 'New password must be at least 6 characters.';
            redirect($redirectUrl);
        }

        if ($newPassword !== $confirmPassword) {
            $_SESSION['profile_error'] = 'New password and confirm password do not match.';
            redirect($redirectUrl);
        }

        if (!verifyUserPassword($currentPassword, (string)$user['password'])) {
            $_SESSION['profile_error'] = 'Current password is incorrect.';
            redirect($redirectUrl);
        }

        if (verifyUserPassword($newPassword, (string)$user['password'])) {
            $_SESSION['profile_error'] = 'New password must be different from current password.';
            redirect($redirectUrl);
        }

        $newPasswordHash = password_hash($newPassword, PASSWORD_DEFAULT);
        $updatePasswordStmt = $pdo->prepare('UPDATE users SET password = ? WHERE id = ?');
        $updatePasswordStmt->execute([$newPasswordHash, $userId]);

        $_SESSION['profile_success'] = 'Password updated successfully.';
        redirect($redirectUrl);
    }

    $_SESSION['profile_error'] = 'Invalid action.';
    redirect($redirectUrl);
} catch (PDOException $e) {
    error_log('Profile Update DB Error: ' . $e->getMessage());
    $_SESSION['profile_error'] = 'Database error while updating profile.';
    redirect($redirectUrl);
} catch (Throwable $e) {
    error_log('Profile Update Error: ' . $e->getMessage());
    $_SESSION['profile_error'] = 'Something went wrong. Please try again.';
    redirect($redirectUrl);
}
