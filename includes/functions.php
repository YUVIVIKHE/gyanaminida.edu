<?php
/**
 * Shared Utility Functions — Gyanam Portal
 */

function sanitize(?string $str): string {
    return htmlspecialchars($str ?? '', ENT_QUOTES, 'UTF-8');
}

function redirect(string $url): void {
    if (str_starts_with($url, 'http://') || str_starts_with($url, 'https://') || str_starts_with($url, '/')) {
        header('Location: ' . $url);
        exit;
    }
    $scheme   = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
    $host     = $_SERVER['HTTP_HOST'] ?? 'localhost';
    $basePath = rtrim(dirname($_SERVER['SCRIPT_NAME']), '/\\');
    header('Location: ' . $scheme . '://' . $host . $basePath . '/' . $url);
    exit;
}

function getGreeting(): string {
    $hour = (int) date('G');
    if ($hour < 12) return 'Good Morning';
    if ($hour < 17) return 'Good Afternoon';
    return 'Good Evening';
}

function formatDate(?string $date, string $format = 'd M Y'): string {
    if (!$date) return '—';
    return date($format, strtotime($date));
}

function baseURL(): string {
    return '';
}

// ─────────────────────────────────────────────────────────────────────────────
// STUDENT IDENTIFIER GENERATION
// ─────────────────────────────────────────────────────────────────────────────

/**
 * Generate the next globally unique Registration ID.
 *
 * New Format: GIES + [global sequence number]
 * Examples:  GIES1, GIES2, GIES100
 *
 * The sequence is global across all ATCs and center types.
 *
 * @param PDO    $pdo  Active PDO connection
 * @param string $centerType  Ignored — kept for backward compatibility
 * @return string e.g. "GIES15"
 */
function generateRegistrationId(PDO $pdo, string $centerType = ''): string {
    // Find the highest global sequence in both old (gi...) and new (GIES...) formats
    $stmt = $pdo->prepare(
        "SELECT COALESCE(MAX(
            CAST(
                CASE
                    WHEN registration_id REGEXP '^GIES[0-9]+$' THEN REGEXP_REPLACE(registration_id, '^GIES', '')
                    WHEN registration_id REGEXP '^gi[a-z]+[0-9]+$' THEN REGEXP_REPLACE(registration_id, '^gi[a-z]+', '')
                    ELSE '0'
                END
            AS UNSIGNED)
        ), 0)
        FROM admissions
        WHERE registration_id IS NOT NULL AND registration_id != ''"
    );
    $stmt->execute();
    $maxSeq  = (int) $stmt->fetchColumn();
    $nextSeq = $maxSeq + 1;

    return 'GIES' . $nextSeq;
}

/**
 * Generate the next Roll No for a student within a specific ATC.
 * Roll No is a simple integer: 1, 2, 3...
 * Unique within one ATC; may repeat across ATCs.
 *
 * @param PDO $pdo    Active PDO connection
 * @param int $atcId  The ATC center ID
 * @return string     e.g. "1", "2", "15"
 */
function generateNextRollNoSimple(PDO $pdo, int $atcId): string {
    $stmt = $pdo->prepare(
        "SELECT COALESCE(MAX(CAST(roll_no AS UNSIGNED)), 0)
         FROM admissions
         WHERE atc_id = ?
           AND roll_no REGEXP '^[0-9]+$'"
    );
    $stmt->execute([$atcId]);
    $maxRoll = (int) $stmt->fetchColumn();
    return (string) ($maxRoll + 1);
}
