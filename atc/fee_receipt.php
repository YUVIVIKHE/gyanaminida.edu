<?php
/**
 * Gyanam Portal — ATC: Professional Fee Receipt
 * Standalone printable receipt page
 */
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';

requireLogin(['ATC CENTER']);

$pdo = getDBConnection();
$atcId = $_SESSION['atc_id'] ?? null;

if (!$atcId) die('Unauthorized');

// Fetch by payment_id or receipt_no
$paymentId  = isset($_GET['payment_id'])  ? intval($_GET['payment_id'])             : null;
$receiptNo  = isset($_GET['receipt_no'])  ? sanitize($_GET['receipt_no'])            : null;

if (!$paymentId && !$receiptNo) die('No receipt specified.');

// --- Fetch Payment ---
if ($paymentId) {
    $stmt = $pdo->prepare("SELECT * FROM fee_payments WHERE id = ? AND atc_id = ?");
    $stmt->execute([$paymentId, $atcId]);
} else {
    $stmt = $pdo->prepare("SELECT * FROM fee_payments WHERE receipt_no = ? AND atc_id = ?");
    $stmt->execute([$receiptNo, $atcId]);
}
$payment = $stmt->fetch(PDO::FETCH_ASSOC);
if (!$payment) die('Receipt not found or access denied.');

$downloadMode = isset($_GET['download']) && $_GET['download'] === '1';
if ($downloadMode) {
    $safeReceiptNo = preg_replace('/[^A-Za-z0-9\-_]/', '', (string)($payment['receipt_no'] ?? ('payment-' . $payment['id'])));
    if ($safeReceiptNo === '') {
        $safeReceiptNo = 'receipt-' . date('YmdHis');
    }
    header('Content-Type: text/html; charset=utf-8');
    header('Content-Disposition: attachment; filename="fee-receipt-' . $safeReceiptNo . '.html"');
}

// --- Fetch Student (admission) ---
$stmt = $pdo->prepare("SELECT * FROM admissions WHERE id = ? AND atc_id = ?");
$stmt->execute([$payment['admission_id'], $atcId]);
$student = $stmt->fetch(PDO::FETCH_ASSOC);
if (!$student) die('Student record not found.');

// --- Fetch ATC Center details ---
$stmt = $pdo->prepare("SELECT atc.*, dlc.name as dlc_name FROM atc_centers atc LEFT JOIN dlc_offices dlc ON atc.dlc_id = dlc.id WHERE atc.id = ?");
$stmt->execute([$atcId]);
$atc = $stmt->fetch(PDO::FETCH_ASSOC);

// --- Derived values ---
$fullName       = trim($student['first_name'] . ' ' . ($student['middle_name'] ?? '') . ' ' . $student['last_name']);
$netPayable     = floatval($student['net_payable'] ?? $student['fees_total'] ?? 0);
$feesPaid       = floatval($student['fees_paid'] ?? 0);
$feesPending    = max(0, $netPayable - $feesPaid);
$paymentAmount  = floatval($payment['amount']);
$paymentDate    = date('d F Y, g:i A', strtotime($payment['payment_date']));
$installmentNo  = $payment['installment_no'] ?? 1;

// Count all payments for this student to show installment context
$stmt = $pdo->prepare("SELECT COUNT(*), SUM(amount) FROM fee_payments WHERE admission_id = ?");
$stmt->execute([$payment['admission_id']]);
[$totalInstallments, $totalPaidToDate] = $stmt->fetch(PDO::FETCH_NUM);

// Amount in words (simple)
function amountInWords(float $amount): string {
    $ones = ['','One','Two','Three','Four','Five','Six','Seven','Eight','Nine',
             'Ten','Eleven','Twelve','Thirteen','Fourteen','Fifteen','Sixteen',
             'Seventeen','Eighteen','Nineteen'];
    $tens = ['','','Twenty','Thirty','Forty','Fifty','Sixty','Seventy','Eighty','Ninety'];
    $n = intval($amount);
    if ($n === 0) return 'Zero';
    $words = '';
    if ($n >= 1000) { $words .= $ones[(int)($n/1000)] . ' Thousand '; $n %= 1000; }
    if ($n >= 100)  { $words .= $ones[(int)($n/100)]  . ' Hundred ';  $n %= 100; }
    if ($n >= 20)   { $words .= $tens[(int)($n/10)] . ' '; $n %= 10; }
    if ($n > 0)     { $words .= $ones[$n] . ' '; }
    $paise = round(($amount - intval($amount)) * 100);
    if ($paise > 0) { $words .= 'and ' . $ones[$paise] . ' Paise'; }
    return rtrim($words) . ' Only';
}
$amountWords = amountInWords($paymentAmount);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Fee Receipt — <?= htmlspecialchars($payment['receipt_no']) ?></title>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700;800&family=JetBrains+Mono:wght@500;600&display=swap" rel="stylesheet">
    <style>
        :root {
            --brand: #4361ee;
            --brand-dark: #3451d1;
            --brand-light: #eef1fd;
            --emerald: #10b981;
            --amber: #f59e0b;
            --rose: #f43f5e;
            --text: #111827;
            --text-2: #374151;
            --text-3: #6b7280;
            --border: #e5e7eb;
            --bg: #f3f4f6;
        }
        *, *::before, *::after { box-sizing: border-box; margin: 0; padding: 0; }
        body {
            font-family: 'Inter', sans-serif;
            background: var(--bg);
            color: var(--text);
            min-height: 100vh;
            display: flex;
            flex-direction: column;
            align-items: center;
            padding: 2rem 1rem 4rem;
        }

        /* Screen toolbar */
        .screen-toolbar {
            display: flex; gap: .75rem; margin-bottom: 1.5rem;
            align-items: center;
        }
        .btn-print {
            display: inline-flex; align-items: center; gap: .5rem;
            padding: .65rem 1.5rem;
            background: var(--brand); color: #fff;
            border: none; border-radius: 8px;
            font-size: .875rem; font-weight: 700;
            font-family: 'Inter', sans-serif;
            cursor: pointer; transition: background .2s;
        }
        .btn-print:hover { background: var(--brand-dark); }
        .btn-print svg { width: 16px; height: 16px; }
        .btn-back {
            display: inline-flex; align-items: center; gap: .5rem;
            padding: .65rem 1.25rem;
            background: #fff; color: var(--text-2);
            border: 1.5px solid var(--border); border-radius: 8px;
            font-size: .875rem; font-weight: 600;
            font-family: 'Inter', sans-serif;
            cursor: pointer; text-decoration: none; transition: all .2s;
        }
        .btn-back:hover { border-color: var(--brand); color: var(--brand); }

        /* RECEIPT CARD */
        .receipt-card {
            width: 100%;
            max-width: 720px;
            background: #fff;
            border-radius: 16px;
            box-shadow: 0 4px 24px rgba(0,0,0,.1);
            overflow: hidden;
        }

        /* Header band */
        .receipt-head {
            background: linear-gradient(135deg, #4361ee 0%, #3a0ca3 100%);
            padding: 2rem 2.5rem 1.75rem;
            display: flex; align-items: flex-start; justify-content: space-between; gap: 1rem;
            position: relative; overflow: hidden;
        }
        .receipt-head::before {
            content: ''; position: absolute;
            width: 300px; height: 300px; border-radius: 50%;
            background: rgba(255,255,255,.06);
            top: -120px; right: -80px;
        }
        .receipt-head-left .org-name {
            font-size: 1.35rem; font-weight: 800; color: #fff;
            letter-spacing: -.02em; line-height: 1.2;
        }
        .receipt-head-left .atc-name {
            font-size: .875rem; font-weight: 500; color: rgba(255,255,255,.75);
            margin-top: .3rem;
        }
        .receipt-head-left .atc-address {
            font-size: .75rem; color: rgba(255,255,255,.55);
            margin-top: .2rem; max-width: 320px; line-height: 1.4;
        }
        .receipt-head-right {
            text-align: right; flex-shrink: 0;
        }
        .receipt-head-right .receipt-label {
            font-size: .65rem; font-weight: 700; letter-spacing: .1em;
            text-transform: uppercase; color: rgba(255,255,255,.6);
        }
        .receipt-head-right .receipt-no-val {
            font-family: 'JetBrains Mono', monospace;
            font-size: .9rem; font-weight: 600; color: #fff;
            margin-top: .2rem;
        }
        .receipt-head-right .receipt-date {
            font-size: .73rem; color: rgba(255,255,255,.65);
            margin-top: .5rem;
        }

        /* Status pill */
        .status-strip {
            background: var(--brand-light);
            border-bottom: 1.5px solid #d1d9fc;
            padding: .65rem 2.5rem;
            display: flex; align-items: center; justify-content: space-between;
        }
        .status-strip .inst-label {
            font-size: .72rem; font-weight: 600; color: var(--brand-dark);
            letter-spacing: .05em; text-transform: uppercase;
        }
        .payment-status {
            padding: .25rem .75rem; border-radius: 999px;
            font-size: .72rem; font-weight: 700; letter-spacing: .04em;
        }
        .payment-status.paid   { background: #dcfce7; color: #15803d; }
        .payment-status.partial { background: #fef3c7; color: #d97706; }
        .payment-status.pending { background: #fee2e2; color: #dc2626; }

        /* Main body */
        .receipt-body { padding: 1.75rem 2.5rem; }

        /* Student + Amount row */
        .top-two-col {
            display: grid; grid-template-columns: 1fr auto; gap: 1.5rem;
            align-items: start; margin-bottom: 1.5rem;
        }
        .student-block .block-label {
            font-size: .67rem; font-weight: 700; letter-spacing: .08em;
            text-transform: uppercase; color: var(--text-3); margin-bottom: .35rem;
        }
        .student-block .student-name {
            font-size: 1.1rem; font-weight: 800; color: var(--text); line-height: 1.2;
        }
        .student-block .student-meta {
            font-size: .8rem; color: var(--text-3); margin-top: .25rem;
        }
        .student-block .student-roll {
            font-family: 'JetBrains Mono', monospace;
            font-size: .78rem; font-weight: 600; color: var(--brand);
            margin-top: .2rem;
        }

        .amount-block {
            background: linear-gradient(135deg, #f0fdf4, #dcfce7);
            border: 2px solid #86efac;
            border-radius: 12px;
            padding: 1rem 1.5rem;
            text-align: center; min-width: 160px;
        }
        .amount-block .amount-label {
            font-size: .65rem; font-weight: 700; letter-spacing: .1em;
            text-transform: uppercase; color: #15803d;
        }
        .amount-block .amount-value {
            font-size: 1.75rem; font-weight: 800; color: #166534;
            letter-spacing: -.03em; margin-top: .25rem; line-height: 1;
        }
        .amount-block .amount-words {
            font-size: .67rem; color: #15803d;
            margin-top: .4rem; font-style: italic; line-height: 1.3;
        }

        /* Detail rows */
        .section-title {
            font-size: .67rem; font-weight: 700; letter-spacing: .1em;
            text-transform: uppercase; color: var(--text-3);
            margin: 1.25rem 0 .75rem; padding-bottom: .4rem;
            border-bottom: 1.5px dashed var(--border);
        }
        .detail-grid {
            display: grid; grid-template-columns: 1fr 1fr; gap: .6rem .5rem;
        }
        .detail-row {
            display: flex; flex-direction: column; gap: .1rem;
        }
        .detail-row.full { grid-column: 1/-1; flex-direction: row; justify-content: space-between; align-items: center; }
        .detail-row .d-label {
            font-size: .72rem; font-weight: 600; color: var(--text-3);
        }
        .detail-row .d-value {
            font-size: .875rem; font-weight: 600; color: var(--text);
        }
        .detail-row.full .d-value { font-weight: 700; }

        /* Fee summary table */
        .fee-table {
            width: 100%; border-collapse: collapse; margin-top: .75rem;
            border-radius: 10px; overflow: hidden;
            border: 1.5px solid var(--border);
        }
        .fee-table th {
            background: #f9fafb; font-size: .7rem; font-weight: 700;
            letter-spacing: .07em; text-transform: uppercase; color: var(--text-3);
            padding: .6rem 1rem; text-align: left; border-bottom: 1.5px solid var(--border);
        }
        .fee-table td {
            padding: .65rem 1rem; font-size: .875rem; font-weight: 500;
            border-bottom: 1px solid #f3f4f6;
        }
        .fee-table tr:last-child td { border-bottom: none; }
        .fee-table .highlight td {
            background: var(--brand-light); font-weight: 700; color: var(--brand-dark);
        }
        .fee-table .highlight-green td {
            background: #f0fdf4; font-weight: 800; color: #166534;
        }
        .fee-table .pending-row td {
            background: #fffbeb; font-weight: 700; color: #92400e;
        }

        /* Footer */
        .receipt-footer {
            padding: 1.25rem 2.5rem 2rem;
            display: flex; align-items: flex-end; justify-content: space-between;
            border-top: 1.5px dashed var(--border); margin-top: .5rem;
        }
        .footer-left { font-size: .72rem; color: var(--text-3); line-height: 1.6; }
        .footer-right { text-align: center; }
        .signature-line {
            width: 140px; border-top: 1.5px solid var(--text-3);
            padding-top: .35rem; font-size: .72rem; color: var(--text-3);
        }

        /* Print styles (single page A4) */
        @media print {
            @page { size: A4 portrait; margin: 6mm; }

            body {
                background: #fff;
                padding: 0;
                margin: 0;
            }

            .screen-toolbar { display: none !important; }

            .receipt-card {
                width: 100%;
                max-width: 100%;
                border-radius: 0;
                box-shadow: none;
                page-break-inside: avoid;
                break-inside: avoid;
            }

            .receipt-head { padding: 1.1rem 1.25rem 1rem; }
            .receipt-head-left .org-name { font-size: 1.05rem; }
            .receipt-head-left .atc-name { font-size: .78rem; }
            .receipt-head-left .atc-address { font-size: .68rem; }
            .receipt-head-right .receipt-no-val { font-size: .78rem; }
            .receipt-head-right .receipt-date { font-size: .66rem; }

            .status-strip { padding: .45rem 1.25rem; }
            .status-strip .inst-label,
            .payment-status { font-size: .64rem; }

            .receipt-body { padding: .9rem 1.25rem; }
            .top-two-col { margin-bottom: .8rem; gap: .9rem; }
            .student-block .student-name { font-size: .95rem; }
            .student-block .student-meta,
            .student-block .student-roll { font-size: .72rem; }

            .amount-block { padding: .7rem 1rem; min-width: 130px; }
            .amount-block .amount-label { font-size: .55rem; }
            .amount-block .amount-value { font-size: 1.25rem; }
            .amount-block .amount-words { font-size: .58rem; }

            .section-title { margin: .75rem 0 .45rem; font-size: .58rem; }
            .detail-grid { gap: .35rem .45rem; }
            .detail-row .d-label { font-size: .62rem; }
            .detail-row .d-value { font-size: .75rem; }

            .fee-table { margin-top: .45rem; }
            .fee-table th { padding: .42rem .68rem; font-size: .62rem; }
            .fee-table td { padding: .42rem .68rem; font-size: .74rem; }
            .fee-table,
            .fee-table thead,
            .fee-table tbody,
            .fee-table tr { page-break-inside: avoid; break-inside: avoid; }

            .receipt-footer {
                padding: .75rem 1.25rem 1rem;
                margin-top: .2rem;
                page-break-inside: avoid;
                break-inside: avoid;
            }
            .footer-left,
            .signature-line { font-size: .62rem; }
        }
    </style>
</head>
<body>

<!-- Screen toolbar (hidden on print) -->
<div class="screen-toolbar">
    <a href="fees.php" class="btn-back">
        <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="15 18 9 12 15 6"/></svg>
        Back to Fees
    </a>
    <button class="btn-print" onclick="window.print()">
        <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="6 9 6 2 18 2 18 9"/><path d="M6 18H4a2 2 0 0 1-2-2v-5a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v5a2 2 0 0 1-2 2h-2"/><rect x="6" y="14" width="12" height="8"/></svg>
        Print / Save as PDF
    </button>
</div>

<!-- RECEIPT CARD -->
<div class="receipt-card">

    <!-- Header -->
    <div class="receipt-head">
        <div class="receipt-head-left">
            <div class="org-name">Gyanam India Educational Services</div>
            <div class="atc-name">📍 <?= htmlspecialchars($atc['name'] ?? 'ATC Center') ?></div>
            <?php
            $addrParts = array_filter([
                $atc['address'] ?? null,
                $atc['district'] ?? null,
                $atc['state'] ?? null,
                $atc['pin_code'] ?? null,
            ]);
            if ($addrParts): ?>
            <div class="atc-address"><?= htmlspecialchars(implode(', ', $addrParts)) ?></div>
            <?php endif; ?>
            <?php if (!empty($atc['mobile'])): ?>
            <div class="atc-address" style="margin-top:.25rem;">📞 <?= htmlspecialchars($atc['mobile']) ?></div>
            <?php endif; ?>
        </div>
        <div class="receipt-head-right">
            <div class="receipt-label">Receipt No.</div>
            <div class="receipt-no-val"><?= htmlspecialchars($payment['receipt_no']) ?></div>
            <div class="receipt-date"><?= $paymentDate ?></div>
            <?php if (!empty($atc['dlc_name'])): ?>
            <div class="receipt-date" style="margin-top:.4rem;">DLC: <?= htmlspecialchars($atc['dlc_name']) ?></div>
            <?php endif; ?>
        </div>
    </div>

    <!-- Status strip -->
    <div class="status-strip">
        <div class="inst-label">Installment #<?= $installmentNo ?> of <?= $totalInstallments ?></div>
        <?php
        $balAfter = max(0, $netPayable - floatval($totalPaidToDate));
        if ($balAfter <= 0):
        ?>
        <span class="payment-status paid">✅ Fully Paid</span>
        <?php elseif (floatval($totalPaidToDate) > 0): ?>
        <span class="payment-status partial">⏳ Partially Paid</span>
        <?php else: ?>
        <span class="payment-status pending">❗ Pending Balance</span>
        <?php endif; ?>
    </div>

    <!-- Body -->
    <div class="receipt-body">

        <!-- Student + Amount -->
        <div class="top-two-col">
            <div class="student-block">
                <div class="block-label">Student Details</div>
                <div class="student-name"><?= htmlspecialchars($fullName) ?></div>
                <div class="student-roll">Roll No: <?= htmlspecialchars($student['roll_no'] ?? '—') ?></div>
                <div class="student-meta">Course: <?= htmlspecialchars($student['course'] ?? '—') ?></div>
                <?php if (!empty($student['mobile'])): ?>
                <div class="student-meta">Mobile: <?= htmlspecialchars($student['mobile']) ?></div>
                <?php endif; ?>
            </div>
            <div class="amount-block">
                <div class="amount-label">Amount Paid</div>
                <div class="amount-value">₹<?= number_format($paymentAmount, 0) ?></div>
                <div class="amount-words"><?= $amountWords ?></div>
            </div>
        </div>

        <!-- Payment Info -->
        <div class="section-title">📋 Payment Information</div>
        <div class="detail-grid">
            <div class="detail-row">
                <span class="d-label">Payment Mode</span>
                <span class="d-value"><?= htmlspecialchars($payment['payment_mode']) ?></span>
            </div>
            <?php if (!empty($payment['transaction_ref'])): ?>
            <div class="detail-row">
                <span class="d-label">Transaction Ref</span>
                <span class="d-value" style="font-family:'JetBrains Mono',monospace;font-size:.8rem;"><?= htmlspecialchars($payment['transaction_ref']) ?></span>
            </div>
            <?php endif; ?>
            <div class="detail-row">
                <span class="d-label">Payment Date</span>
                <span class="d-value"><?= date('d M Y', strtotime($payment['payment_date'])) ?></span>
            </div>
            <?php if (!empty($payment['description']) || !empty($payment['remarks'])): ?>
            <div class="detail-row">
                <span class="d-label">Description</span>
                <span class="d-value"><?= htmlspecialchars($payment['description'] ?? $payment['remarks']) ?></span>
            </div>
            <?php endif; ?>
        </div>

        <!-- Fee Summary -->
        <div class="section-title">💰 Fee Summary</div>
        <table class="fee-table">
            <thead>
                <tr>
                    <th>Particulars</th>
                    <th style="text-align:right;">Amount (₹)</th>
                </tr>
            </thead>
            <tbody>
                <tr>
                    <td>Course Fees</td>
                    <td style="text-align:right; font-family:'JetBrains Mono',monospace;">₹<?= number_format(floatval($student['course_fees'] ?? $student['fees_total'] ?? 0), 2) ?></td>
                </tr>
                <?php if (floatval($student['discount_amount'] ?? 0) > 0): ?>
                <tr>
                    <td>Discount <?= !empty($student['discount_reason']) ? '(' . htmlspecialchars($student['discount_reason']) . ')' : '' ?></td>
                    <td style="text-align:right; color:#15803d; font-family:'JetBrains Mono',monospace;">- ₹<?= number_format(floatval($student['discount_amount']), 2) ?></td>
                </tr>
                <?php endif; ?>
                <tr class="highlight">
                    <td>Net Payable</td>
                    <td style="text-align:right; font-family:'JetBrains Mono',monospace;">₹<?= number_format($netPayable, 2) ?></td>
                </tr>
                <tr class="highlight-green">
                    <td>✅ This Payment (<?= htmlspecialchars($payment['payment_mode']) ?>)</td>
                    <td style="text-align:right; font-family:'JetBrains Mono',monospace;">₹<?= number_format($paymentAmount, 2) ?></td>
                </tr>
                <tr class="highlight-green">
                    <td>Total Paid to Date</td>
                    <td style="text-align:right; font-family:'JetBrains Mono',monospace;">₹<?= number_format(floatval($totalPaidToDate), 2) ?></td>
                </tr>
                <?php if ($balAfter > 0): ?>
                <tr class="pending-row">
                    <td>⏳ Balance Remaining</td>
                    <td style="text-align:right; font-family:'JetBrains Mono',monospace;">₹<?= number_format($balAfter, 2) ?></td>
                </tr>
                <?php else: ?>
                <tr style="background:#f0fdf4;">
                    <td style="color:#15803d; font-weight:700;">✅ Fees Fully Cleared</td>
                    <td style="text-align:right; color:#15803d; font-weight:700; font-family:'JetBrains Mono',monospace;">₹0.00</td>
                </tr>
                <?php endif; ?>
            </tbody>
        </table>

    </div>

    <!-- Footer -->
    <div class="receipt-footer">
        <div class="footer-left">
            <div>This is a computer-generated receipt.</div>
            <div>For queries: <?= htmlspecialchars($atc['email'] ?? 'contact@gyanamindia.com') ?></div>
            <div>Printed on: <?= date('d M Y, g:i A') ?></div>
        </div>
        <div class="footer-right">
            <div class="signature-line">Authorized Signature</div>
        </div>
    </div>

</div><!-- .receipt-card -->

<script>
    // Auto-open print dialog if ?print=1 is passed
    if (new URLSearchParams(location.search).get('print') === '1') {
        window.addEventListener('load', () => setTimeout(() => window.print(), 400));
    }
</script>
</body>
</html>
