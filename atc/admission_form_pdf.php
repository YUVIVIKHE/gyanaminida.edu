<?php
header("Content-Type: text/html; charset=utf-8");

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';

requireLogin(['ATC CENTER']);

$pdo = getDBConnection();
$atcId = $_SESSION['atc_id'] ?? null;
$admissionId = intval($_GET['admission_id'] ?? 0);
$autoDownload = isset($_GET['auto']) && $_GET['auto'] === '1';

if (!$atcId || $admissionId <= 0) {
    die('Invalid request.');
}

$stmt = $pdo->prepare("SELECT a.*, c.name as atc_name, c.center_type, c.address as atc_address, c.mobile as atc_mobile, c.email as atc_email FROM admissions a JOIN atc_centers c ON c.id = a.atc_id WHERE a.id = ? AND a.atc_id = ? LIMIT 1");
$stmt->execute([$admissionId, $atcId]);
$admission = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$admission) {
    die('Admission not found.');
}

$payments = [];
try {
    $payStmt = $pdo->prepare("SELECT installment_no, amount, payment_date, payment_mode, receipt_no FROM fee_payments WHERE admission_id = ? ORDER BY installment_no ASC, payment_date ASC, id ASC");
    $payStmt->execute([$admissionId]);
    $payments = $payStmt->fetchAll(PDO::FETCH_ASSOC);
} catch (Exception $e) {
    $payments = [];
}

$installments = max(1, intval($admission['installments'] ?? 1));
$netPayable = floatval($admission['net_payable'] ?? $admission['fees_total'] ?? 0);
$feesPaid = floatval($admission['fees_paid'] ?? 0);
$feesPending = floatval($admission['fees_pending'] ?? max(0, $netPayable - $feesPaid));

$baseInstallmentAmount = $installments > 0 ? round($netPayable / $installments, 2) : 0;
$paidByInstallment = [];
foreach ($payments as $payment) {
    $num = max(1, intval($payment['installment_no'] ?? 1));
    if (!isset($paidByInstallment[$num])) {
        $paidByInstallment[$num] = [
            'amount' => 0,
            'date' => '',
            'mode' => '',
            'receipt' => ''
        ];
    }
    $paidByInstallment[$num]['amount'] += floatval($payment['amount'] ?? 0);
    $paidByInstallment[$num]['date'] = !empty($payment['payment_date']) ? date('d-m-Y', strtotime($payment['payment_date'])) : '';
    $paidByInstallment[$num]['mode'] = (string)($payment['payment_mode'] ?? '');
    $paidByInstallment[$num]['receipt'] = (string)($payment['receipt_no'] ?? '');
}

$installmentRows = [];
for ($index = 1; $index <= $installments; $index++) {
    $dueAmount = $index === $installments
        ? round($netPayable - ($baseInstallmentAmount * ($installments - 1)), 2)
        : $baseInstallmentAmount;

    $paidInfo = $paidByInstallment[$index] ?? ['amount' => 0, 'date' => '', 'mode' => '', 'receipt' => ''];
    $paidAmount = round(floatval($paidInfo['amount']), 2);

    $status = 'Pending';
    if ($paidAmount >= $dueAmount && $dueAmount > 0) {
        $status = 'Paid';
    } elseif ($paidAmount > 0) {
        $status = 'Partial';
    }

    $installmentRows[] = [
        'installment_no' => $index,
        'due_amount' => $dueAmount,
        'paid_amount' => $paidAmount,
        'payment_date' => $paidInfo['date'],
        'payment_mode' => $paidInfo['mode'],
        'receipt_no' => $paidInfo['receipt'],
        'status' => $status
    ];
}

$photoDataUri = '';
if (!empty($admission['photo'])) {
    $photoPath = __DIR__ . '/../' . ltrim($admission['photo'], '/');
    if (is_file($photoPath)) {
        $photoRaw = @file_get_contents($photoPath);
        if ($photoRaw !== false) {
            $mimeType = @mime_content_type($photoPath);
            if (!$mimeType) {
                $mimeType = 'image/jpeg';
            }
            $photoDataUri = 'data:' . $mimeType . ';base64,' . base64_encode($photoRaw);
        }
    }
}

$studentName = trim(($admission['first_name'] ?? '') . ' ' . ($admission['middle_name'] ?? '') . ' ' . ($admission['last_name'] ?? ''));
$pdfData = [
    'admission' => [
        'id' => $admissionId,
        'atc_name' => (string)($admission['atc_name'] ?? ''),
        'center_type' => (string)($admission['center_type'] ?? ''),
        'atc_address' => (string)($admission['atc_address'] ?? ''),
        'atc_mobile' => (string)($admission['atc_mobile'] ?? ''),
        'atc_email' => (string)($admission['atc_email'] ?? ''),
        'name' => $studentName,
        'roll_no' => (string)($admission['roll_no'] ?? ''),
        'registration_id' => (string)($admission['registration_id'] ?? ''),
        'admission_date' => !empty($admission['admission_date']) ? date('d-m-Y', strtotime($admission['admission_date'])) : '',
        'gender' => (string)($admission['gender'] ?? ''),
        'dob' => !empty($admission['dob']) ? date('d-m-Y', strtotime($admission['dob'])) : '',
        'category' => (string)($admission['category'] ?? ''),
        'father_name' => (string)($admission['father_name'] ?? ''),
        'mother_name' => (string)($admission['mother_name'] ?? ''),
        'qualification' => (string)($admission['qualification'] ?? ''),
        'course' => (string)($admission['course'] ?? ''),
        'uniform_size' => (string)($admission['uniform_size'] ?? ''),
        'material_type' => (string)($admission['material_type'] ?? ''),
        'material_language' => (string)($admission['material_language'] ?? ''),
        'mobile' => (string)($admission['mobile'] ?? ''),
        'phone' => (string)($admission['phone'] ?? ''),
        'email' => (string)($admission['email'] ?? ''),
        'referenced_by' => (string)($admission['referenced_by'] ?? ''),
        'address' => trim((string)($admission['address'] ?? '') . ', ' . (string)($admission['city'] ?? '') . ', ' . (string)($admission['state'] ?? '') . ' - ' . (string)($admission['pin_code'] ?? '')),
        'comment' => (string)($admission['comment'] ?? ''),
        'photo_data_uri' => $photoDataUri,
    ],
    'fees' => [
        'course_fees' => round(floatval($admission['course_fees'] ?? $admission['fees_total'] ?? 0), 2),
        'discount_amount' => round(floatval($admission['discount_amount'] ?? 0), 2),
        'discount_reason' => (string)($admission['discount_reason'] ?? ''),
        'net_payable' => round($netPayable, 2),
        'fees_paid' => round($feesPaid, 2),
        'fees_pending' => round($feesPending, 2),
        'installments' => $installments,
        'installment_rows' => $installmentRows
    ]
];
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Admission PDF - <?= htmlspecialchars((string)$admission['roll_no']) ?></title>
    <script src="https://cdnjs.cloudflare.com/ajax/libs/jspdf/2.5.1/jspdf.umd.min.js"></script>
    <style>
        body{font-family:Arial,sans-serif;background:#f3f4f6;padding:20px;color:#1f2937}
        .card{max-width:700px;margin:0 auto;background:#fff;border-radius:12px;padding:22px;box-shadow:0 10px 30px rgba(0,0,0,.08)}
        .btn{border:none;border-radius:10px;padding:10px 16px;font-weight:700;cursor:pointer}
        .btn-primary{background:#4361ee;color:#fff}
        .muted{color:#6b7280;font-size:14px}
    </style>
</head>
<body>
    <div class="card">
        <h2 style="margin:0 0 8px 0">Admission Form PDF</h2>
        <p class="muted" style="margin:0 0 16px 0">A 2-page PDF will be generated: Page 1 student details with photo, Page 2 fees and installments table.</p>
        <button class="btn btn-primary" onclick="generateAdmissionPdf(true)">Download PDF</button>
    </div>

<script>
const ADMISSION_PDF_DATA = <?= json_encode($pdfData, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?>;
const AUTO_DOWNLOAD = <?= $autoDownload ? 'true' : 'false' ?>;

function rupee(value) {
    const number = Number(value || 0);
    return '₹' + number.toLocaleString('en-IN', {minimumFractionDigits: 2, maximumFractionDigits: 2});
}

function drawKvRows(doc, rows, startY, leftX, valueX, lineHeight) {
    let y = startY;
    rows.forEach(([label, value]) => {
        doc.setFont('helvetica', 'bold');
        doc.text(String(label) + ':', leftX, y);
        doc.setFont('helvetica', 'normal');
        const wrapped = doc.splitTextToSize(String(value || '-'), 80);
        doc.text(wrapped, valueX, y);
        y += Math.max(lineHeight, wrapped.length * 4.5);
    });
    return y;
}

function drawTable(doc, headers, rows, startX, startY, colWidths, rowHeight) {
    let y = startY;

    doc.setFillColor(238, 241, 253);
    doc.rect(startX, y, colWidths.reduce((a,b)=>a+b,0), rowHeight, 'F');
    doc.setFont('helvetica', 'bold');
    let x = startX;
    headers.forEach((header, index) => {
        doc.text(String(header), x + 1.5, y + 4.5);
        x += colWidths[index];
    });

    y += rowHeight;
    doc.setFont('helvetica', 'normal');

    rows.forEach((row) => {
        let cellX = startX;
        for (let index = 0; index < row.length; index++) {
            const text = String(row[index] ?? '');
            const wrapped = doc.splitTextToSize(text, colWidths[index] - 3);
            doc.text(wrapped, cellX + 1.5, y + 4.5);
            cellX += colWidths[index];
        }

        doc.setDrawColor(220, 220, 220);
        doc.line(startX, y + rowHeight, startX + colWidths.reduce((a,b)=>a+b,0), y + rowHeight);
        y += rowHeight;
    });

    let lineX = startX;
    colWidths.forEach((width) => {
        doc.line(lineX, startY, lineX, y);
        lineX += width;
    });
    doc.line(lineX, startY, lineX, y);

    return y;
}

function addPhotoIfAvailable(doc, photoDataUri, x, y, width, height) {
    if (!photoDataUri) return;
    try {
        doc.addImage(photoDataUri, 'JPEG', x, y, width, height);
    } catch (err) {
        try {
            doc.addImage(photoDataUri, 'PNG', x, y, width, height);
        } catch (innerErr) {
            console.warn('Photo could not be added to PDF.');
        }
    }
}

function generateAdmissionPdf(autoCloseAfterDownload = false) {
    const data = ADMISSION_PDF_DATA;
    const admission = data.admission || {};
    const fees = data.fees || {};

    const { jsPDF } = window.jspdf;
    const doc = new jsPDF({ orientation: 'p', unit: 'mm', format: 'a4' });

    doc.setFont('helvetica', 'bold');
    doc.setFontSize(17);
    doc.text('GYANAM INDIA - ADMISSION FORM', 14, 14);

    doc.setFontSize(10);
    doc.setFont('helvetica', 'normal');
    doc.text((admission.atc_name || '') + (admission.center_type ? ' (' + admission.center_type + ')' : ''), 14, 20);
    doc.text(admission.atc_address || '', 14, 25);
    doc.text('Mobile: ' + (admission.atc_mobile || '-') + '   Email: ' + (admission.atc_email || '-'), 14, 30);

    doc.setDrawColor(200, 200, 200);
    doc.line(14, 33, 196, 33);

    addPhotoIfAvailable(doc, admission.photo_data_uri, 160, 38, 30, 38);
    doc.rect(160, 38, 30, 38);

    const leftRows = [
        ['Student Name', admission.name],
        ['Roll No', admission.roll_no],
        ['Registration ID', admission.registration_id],
        ['Admission Date', admission.admission_date],
        ['Course', admission.course],
        ['Qualification', admission.qualification],
        ['Gender', admission.gender],
        ['DOB', admission.dob],
        ['Category', admission.category]
    ];

    const rightRows = [
        ['Father Name', admission.father_name],
        ['Mother Name', admission.mother_name],
        ['Mobile', admission.mobile],
        ['Phone', admission.phone],
        ['Email', admission.email],
        ['T-Shirt Size', admission.uniform_size],
        ['Material Type', admission.material_type],
        ['Language', admission.material_language],
        ['Reference', admission.referenced_by]
    ];

    const leftBottom = drawKvRows(doc, leftRows, 41, 14, 52, 7);
    const rightBottom = drawKvRows(doc, rightRows, 84, 108, 140, 7);

    doc.setFont('helvetica', 'bold');
    doc.text('Address:', 14, Math.max(leftBottom, rightBottom) + 4);
    doc.setFont('helvetica', 'normal');
    const addr = doc.splitTextToSize(String(admission.address || '-'), 178);
    doc.text(addr, 14, Math.max(leftBottom, rightBottom) + 9);

    doc.setFont('helvetica', 'bold');
    doc.text('Remarks:', 14, Math.max(leftBottom, rightBottom) + 18);
    doc.setFont('helvetica', 'normal');
    const remarks = doc.splitTextToSize(String(admission.comment || '-'), 178);
    doc.text(remarks, 14, Math.max(leftBottom, rightBottom) + 23);

    doc.setFontSize(9);
    doc.setTextColor(90, 90, 90);
    doc.text('Page 1 of 2 - Student Details', 14, 290);

    doc.addPage();

    doc.setTextColor(0, 0, 0);
    doc.setFont('helvetica', 'bold');
    doc.setFontSize(17);
    doc.text('ADMISSION FEES DETAILS', 14, 14);

    doc.setFontSize(10);
    doc.setFont('helvetica', 'normal');
    doc.text('Student: ' + (admission.name || '-'), 14, 20);
    doc.text('Roll No: ' + (admission.roll_no || '-') + '    Registration ID: ' + (admission.registration_id || '-'), 14, 25);

    const feeSummaryRows = [
        ['Course Fees', rupee(fees.course_fees)],
        ['Discount', rupee(fees.discount_amount)],
        ['Discount Reason', fees.discount_reason || '-'],
        ['Net Payable', rupee(fees.net_payable)],
        ['Fees Paid', rupee(fees.fees_paid)],
        ['Fees Pending', rupee(fees.fees_pending)],
        ['Planned Installments', String(fees.installments || 1)]
    ];

    drawTable(doc, ['Particular', 'Value'], feeSummaryRows, 14, 31, [90, 92], 8);

    doc.setFont('helvetica', 'bold');
    doc.setFontSize(12);
    doc.text('Installments Section', 14, 100);

    const installmentRowsRaw = Array.isArray(fees.installment_rows) ? fees.installment_rows : [];
    const visibleRows = installmentRowsRaw.slice(0, 12);
    const installmentRows = visibleRows.map(row => [
        '#' + row.installment_no,
        rupee(row.due_amount),
        rupee(row.paid_amount),
        row.payment_date || '-',
        row.payment_mode || '-',
        row.receipt_no || '-',
        row.status || '-'
    ]);

    const tableEndY = drawTable(
        doc,
        ['Inst.', 'Due', 'Paid', 'Date', 'Mode', 'Receipt', 'Status'],
        installmentRows,
        14,
        105,
        [16, 26, 26, 24, 26, 34, 20],
        8
    );

    if (installmentRowsRaw.length > visibleRows.length) {
        doc.setFont('helvetica', 'normal');
        doc.setFontSize(9);
        doc.text('Note: Additional installments exist and are omitted to keep this document exactly 2 pages.', 14, tableEndY + 6);
    }

    doc.setFontSize(9);
    doc.setTextColor(90, 90, 90);
    doc.text('Page 2 of 2 - Fees & Installments', 14, 290);

    const fileName = `admission-form-${(admission.roll_no || admission.id || 'student')}.pdf`;
    doc.save(fileName);

    if (autoCloseAfterDownload) {
        setTimeout(() => {
            try { window.close(); } catch (err) {}
        }, 900);
    }
}

if (AUTO_DOWNLOAD) {
    window.addEventListener('load', () => generateAdmissionPdf(true));
}
</script>
</body>
</html>
