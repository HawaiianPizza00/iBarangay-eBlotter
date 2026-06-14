<?php
// Suppress PHP warnings/notices from polluting the PDF binary stream
ini_set('display_errors', 0);
error_reporting(0);
ob_start(); // buffer any stray output so it doesn't corrupt the PDF

require_once __DIR__.'/auth.php';
requireRole(['chairperson','secretary']);
// PDF Export Password Gate
if (!isset($_POST['export_pw']) || empty($_POST['export_pw'])) {
    http_response_code(403);
    header('Content-Type: text/html; charset=utf-8');
    echo '<!DOCTYPE html><html><body style="font-family:sans-serif;text-align:center;padding:3rem;"><h2 style="color:#991b1b;">&#128274; Password Required</h2><p>Please close this window and export with the correct password.</p></body></html>';
    exit();
}
$exportPwOk = verifyCurrentUserOrChairPassword($conn, $_POST['export_pw']);
if (!$exportPwOk) {
    http_response_code(403);
    header('Content-Type: text/html; charset=utf-8');
    echo '<!DOCTYPE html><html><body style="font-family:sans-serif;text-align:center;padding:3rem;"><h2 style="color:#991b1b;">&#128274; Incorrect Password</h2><p>PDF export was blocked. Please close this window and try again.</p></body></html>';
    exit();
}

require_once 'fpdf/fpdf.php';


$case_id   = trim($_POST['case_id']   ?? $_GET['case_id']   ?? '');
$to_name   = trim($_POST['to_name']   ?? '');
$hear_day  = trim($_POST['hear_day']  ?? '______');
$hear_mo   = trim($_POST['hear_mo']   ?? '____________');
$hear_yr   = trim($_POST['hear_yr']   ?? '__');
$hear_time = trim($_POST['hear_time'] ?? '____');
$notif_day = trim($_POST['notif_day'] ?? '______');
$notif_mo  = trim($_POST['notif_mo']  ?? '____________');
$notif_yr  = trim($_POST['notif_yr']  ?? '__');

$case = null;
if ($case_id) {
    $stmt = $conn->prepare("SELECT * FROM blotter_cases WHERE case_id=?");
    $stmt->bind_param('s', $case_id); $stmt->execute();
    $case = $stmt->get_result()->fetch_assoc();
}
// Multiple parties support
$_p    = ($case_id && function_exists('getCaseParties')) ? getCaseParties($conn, $case_id) : ['complainant'=>[],'respondent'=>[]];
$cFull = !empty($_p['complainant'])
    ? implode(', ', array_map('buildPartyName', $_p['complainant']))
    : ($case ? trim($case['complainant_first'].' '.$case['complainant_middle'].' '.$case['complainant_last']) : '');
$rFull = !empty($_p['respondent'])
    ? implode(', ', array_map('buildPartyName', $_p['respondent']))
    : ($case ? trim($case['respondent_first'].' '.$case['respondent_middle'].' '.$case['respondent_last']) : '');
if (empty($to_name)) $to_name = $cFull;

require_once __DIR__ . '/barcode.php';

// ── half-page copy
function drawNoticeCopy(FPDF $pdf, float $startY,
    string $to_name, string $hear_day, string $hear_mo, string $hear_yr,
    string $hear_time, string $notif_day, string $notif_mo, string $notif_yr,
    bool $showRef = false, string $signerName = 'BRENDA S. PUERTOLLANO'): float
{
    $ml  = 22;
    $pw  = 166;

    $y = $startY;

    $pdf->SetFont('Times', 'I', 9);
    $pdf->SetTextColor(0, 0, 0);
    // $showRef reserved for future use (reference number removed)
    foreach (['Republic of the Philippines', 'Province of Sampaloc', 'City of Manila', 'Barangay 409 Zone 42'] as $line) {
        $pdf->SetXY($ml, $y);
        $pdf->Cell($pw, 4, $line, 0, 1, 'C');
        $y += 4;
    }

    $pdf->SetFont('Times', 'B', 9.5);
    $pdf->SetXY($ml, $y);
    $pdf->Cell($pw, 4.5, 'OFFICE OF THE LUPONG TAGAPAMAYAPA', 0, 1, 'C');
    $y += 5;

    $pdf->SetFont('Times', 'B', 15);
    $pdf->SetXY($ml, $y);
    $pdf->Cell($pw, 7, 'NOTICE OF HEARING', 0, 1, 'C');
    $y += 7;

    $pdf->SetFont('Times', 'B', 12);
    $pdf->SetXY($ml, $y);
    $pdf->Cell($pw, 6, '(MEDIATION PROCEEDINGS)', 0, 1, 'C');
    $y += 20;

    // To:
    $pdf->SetFont('Times', '', 10);
    $pdf->SetXY($ml, $y);
    $pdf->Cell(8, 5, 'To:', 0, 0);
    $tx = $pdf->GetX(); $ty = $y;
    $toW = 70;
    $pdf->Cell($toW, 5, $to_name, 0, 0, 'C');
    $pdf->Line($tx, $ty + 5, $tx + $toW, $ty + 5);
    $y += 6;
    $pdf->SetFont('Times', '', 10);
    $pdf->SetXY($ml+30, $y);
    $pdf->Cell(0, 4, 'Complainant/s', 0, 1, 'L');
    $y += 16;

    // Body paragraph
    $pdf->SetFont('Times', '', 10);
    $pdf->SetXY($ml, $y);
    $pdf->Cell(8, 5, '', 0, 0);
    $pdf->Write(5, 'You      are      hereby      required       to      appear     before     me     on      the     ');
    $u1x = $pdf->GetX(); $u1y = $pdf->GetY();
    $pdf->Cell(20, 5, $hear_day, 0, 0, 'C');
    $pdf->Line($u1x, $u1y + 5, $u1x + 20, $u1y + 5);
    $pdf->Write(5, '   day    of');
    $pdf->Ln();
    $pdf->SetX($ml);
    $u2x = $pdf->GetX(); $u2y = $pdf->GetY();
    $pdf->Cell(38, 5, $hear_mo, 0, 0, 'C');
    $pdf->Line($u2x, $u2y + 5, $u2x + 38, $u2y + 5);
    $pdf->Write(5, ', ');
    $pdf->SetFont('Times', 'B', 10);
    $pdf->Write(5, '   20    ');
    $pdf->SetFont('Times', '', 10);
    $u3x = $pdf->GetX(); $u3y = $pdf->GetY();
    $pdf->Cell(12, 5, $hear_yr, 0, 0, 'C');
    $pdf->Line($u3x, $u3y + 5, $u3x + 12, $u3y + 5);
    $pdf->Write(5, '  at    ');
    $u4x = $pdf->GetX(); $u4y = $pdf->GetY();
    $pdf->Cell(16, 5, $hear_time, 0, 0, 'C');
    $pdf->Line($u4x, $u4y + 5, $u4x + 16, $u4y + 5);
    $pdf->Write(5, '   am/pm  for  the    hearing   of    your    complaint.');
    $pdf->Ln();
    $y = $pdf->GetY() + 16;

    // Signature — right
    $sigX = $ml + $pw - 68;
    $sigW = 66;
    $pdf->Line($sigX, $y, $sigX + $sigW, $y);
    $y += 1;
    $pdf->SetFont('Times', 'B', 9.5);
    $pdf->SetXY($sigX, $y);
    $pdf->Cell($sigW, 4.5, $signerName, 0, 1, 'C');
    $y += 4.5;
    $pdf->SetFont('Times', '', 8.5);
    $pdf->SetXY($sigX, $y);
    $pdf->Cell($sigW, 4, 'Barangay Chairman', 0, 1, 'C');
    $y += 10;

    // Notified this …
    $pdf->SetFont('Times', '', 10);
    $pdf->SetXY($ml, $y);
    $pdf->Write(5, 'Notified this ');
    $n1x = $pdf->GetX(); $n1y = $pdf->GetY();
    $pdf->Cell(20, 5, $notif_day, 0, 0, 'C');
    $pdf->Line($n1x, $n1y + 5, $n1x + 20, $n1y + 5);
    $pdf->Write(5, ' day of ');
    $n2x = $pdf->GetX(); $n2y = $pdf->GetY();
    $pdf->Cell(38, 5, $notif_mo, 0, 0, 'C');
    $pdf->Line($n2x, $n2y + 5, $n2x + 38, $n2y + 5);
    $pdf->Write(5, ', 20');
    $n3x = $pdf->GetX(); $n3y = $pdf->GetY();
    $pdf->Cell(12, 5, $notif_yr, 0, 0, 'C');
    $pdf->Line($n3x, $n3y + 5, $n3x + 12, $n3y + 5);
    $pdf->Write(5, '.');
    $y = $pdf->GetY() + 6;

    return $y;
}
 
class NoticePDF extends FPDF {
    public string $exportedBy='', $exportedAt='', $case_id='';

    function Header() { /* elements drawn per-copy manually */ }
    function Footer() { /* elements drawn per-copy manually */ }

    /** Watermark logo centered within this copy's half */
    function drawCopyLogo(float $startY, float $copyH): void {
        $logo = __DIR__ . '/../eBlotter/images/Barangay_logo_409_1.png';
        if (!file_exists($logo)) return;
        $size  = 100;
        $logoX = (210 - $size) / 2;
        $logoY = $startY + ($copyH - $size) / 2;
        $this->Image($logo, $logoX, $logoY, $size);
    }

    /** "DIGITAL COPY" rotated side strip scoped to this copy's vertical range */
    function drawCopyStrip(float $startY, float $copyH): void {
        $label   = 'DIGITAL COPY - NOT VALID IF NOT SIGNED';
        $fontPt  = 18;
        $stripX  = 8;
        $stripW  = 6;

        $this->SetFont('Times', 'B', $fontPt);
        $this->SetTextColor(150, 150, 150);

        $textWidth   = $this->GetStringWidth($label);
        $charCount   = strlen($label) - 1;
        $charSpacing = max(0, ($copyH - $textWidth) / max(1, $charCount));

        $k        = $this->k;
        $pageH    = $this->GetPageHeight();
        $sx       = ($stripX + $stripW / 2) * $k;
        // PDF coords: y=0 is bottom of page; startY is mm from top
        $startYpt = ($pageH - $startY - $copyH + 2) * $k;

        $this->_out('q');
        $this->_out(sprintf('%.3F %.3F %.3F rg', 200/255, 200/255, 200/255));
        $this->_out('BT');
        $this->_out(sprintf('/F%d %.4F Tf', $this->CurrentFont['i'], $fontPt));
        $this->_out(sprintf('%.2F Tc', $charSpacing));
        $this->_out(sprintf('0 1 -1 0 %.4F %.4F Tm', $sx, $startYpt));
        $this->_out('(' . $this->_escape($label) . ') Tj');
        $this->_out('ET');
        $this->_out('Q');
        $this->SetTextColor(0, 0, 0);
    }

    /** Barcode + "Exported by" at the bottom of this copy — original sizes */
    function drawCopyFooter(float $startY, float $copyH): void {
        // Barcode — original dimensions preserved
        if (!empty($this->case_id)) {
            $barcodeX    = 120;
            $barcodeH    = 14;    // original height
            $barcodeNarW = 0.30;  // original narrow bar width
            $barcodeY    = $startY + $copyH - 20;
            draw_code128($this, $this->case_id, $barcodeX, $barcodeY, $barcodeH, $barcodeNarW);
        }
        // "Exported by" line
        if (!empty($this->exportedBy)) {
            $this->SetFont('Times', 'I', 7);
            $this->SetTextColor(130, 130, 130);
            $this->SetXY(22, $startY + $copyH - 4);
            $this->Cell(166, 4, 'Exported by: ' . $this->exportedBy . '  |  ' . $this->exportedAt, 0, 0, 'C');
            $this->SetTextColor(0, 0, 0);
        }
    }
}

// ── Build PDF
$pdf = new NoticePDF('P', 'mm', 'A4');
$pdf->SetAutoPageBreak(false);
$pdf->SetTitle('Notice of Hearing - ' . $case_id);
$pdf->SetMargins(0, 0, 0);
$pdf->AddPage();

$u = currentUser();
$pdf->exportedBy = $u ? $u['full_name'] : 'Unknown';
$pdf->exportedAt = date('M d, Y h:i A');
$pdf->case_id    = $case_id;

// Each copy height — top copy starts at y=8, bottom copy starts at y=153 (after dashed line at 148)
$copy1Y = 8;
$copy1H = 140.0; // top copy height in mm
$sepY   = 148;
$copy2Y = $sepY + 5;
$copy2H = 140.0; // bottom copy height in mm

// ── Copy 1 (top half) ──
$pdf->drawCopyLogo($copy1Y, $copy1H);
$pdf->drawCopyStrip($copy1Y, $copy1H);
drawNoticeCopy(
    $pdf, $copy1Y,
    $to_name, $hear_day, $hear_mo, $hear_yr, $hear_time,
    $notif_day, $notif_mo, $notif_yr, true,
    getSignerName($conn)
);
$pdf->drawCopyFooter($copy1Y, $copy1H);

// Dashed separator
$pdf->SetDrawColor(140, 140, 140);
$pdf->SetLineWidth(0.3);
$x = 10;
while ($x < 200) {
    $pdf->Line($x, $sepY, min($x + 4, 200), $sepY);
    $x += 7;
}

// ── Copy 2 (bottom half) ──
$pdf->drawCopyLogo($copy2Y, $copy2H);
$pdf->drawCopyStrip($copy2Y, $copy2H);
drawNoticeCopy(
    $pdf, $copy2Y,
    $to_name, $hear_day, $hear_mo, $hear_yr, $hear_time,
    $notif_day, $notif_mo, $notif_yr, false,
    getSignerName($conn)
);
$pdf->drawCopyFooter($copy2Y, $copy2H);

markExported($conn, $case_id, 'NOTICE_OF_HEARING');

// Capture PDF string FIRST — only set flags if generation succeeds
$savedBy = $u ? $u['full_name'] : 'Unknown';

$p_hear_day  = $_POST['hear_day']  ?? '';
$p_hear_mo   = $_POST['hear_mo']   ?? '';
$p_hear_yr   = $_POST['hear_yr']   ?? '';
$p_hear_time = $_POST['hear_time'] ?? '';
$p_notif_day = $_POST['notif_day'] ?? '';
$p_notif_mo  = $_POST['notif_mo']  ?? '';
$p_notif_yr  = $_POST['notif_yr']  ?? '';

$pdfString = $pdf->Output('S', 'brgy409_notice_hearing_'.preg_replace('/[^A-Za-z0-9\-]/','',$case_id).'.pdf');

if (!empty($pdfString)) {
    // Mark notice as done so workflow unlocks Mediation Minutes
    $stmtNotice = $conn->prepare("UPDATE blotter_cases SET notice_done=1 WHERE case_id=? AND (notice_done IS NULL OR notice_done=0)");
    $stmtNotice->bind_param('s', $case_id);
    $stmtNotice->execute();
    auditLog($conn, 'EXPORT_NOTICE', $case_id, 'Notice of Hearing PDF exported');

    $stmtSave = $conn->prepare("
        INSERT INTO case_notice
            (case_id, hear_day, hear_mo, hear_yr, hear_time,
             notif_day, notif_mo, notif_yr, saved_by)
        VALUES (?,?,?,?,?,?,?,?,?)
        ON DUPLICATE KEY UPDATE
            hear_day=VALUES(hear_day), hear_mo=VALUES(hear_mo),
            hear_yr=VALUES(hear_yr), hear_time=VALUES(hear_time),
            notif_day=VALUES(notif_day), notif_mo=VALUES(notif_mo),
            notif_yr=VALUES(notif_yr),
            saved_by=VALUES(saved_by), updated_at=NOW()
    ");
    $stmtSave->bind_param('sssssssss',
        $case_id,
        $p_hear_day, $p_hear_mo, $p_hear_yr, $p_hear_time,
        $p_notif_day, $p_notif_mo, $p_notif_yr,
        $savedBy
    );
    $stmtSave->execute();

    // Send the PDF to the browser
    ob_end_clean(); // discard any stray output before sending PDF headers
    header('Content-Type: application/pdf');
    $pdfFilename = 'brgy409_notice_hearing_' . preg_replace('/[^A-Za-z0-9\-]/', '', $case_id) . '.pdf';
    header('Content-Disposition: inline; filename=' . $pdfFilename);
    header('Content-Length: ' . strlen($pdfString));
    echo $pdfString;
} else {
    http_response_code(500);
    header('Content-Type: text/html; charset=utf-8');
    echo '<!DOCTYPE html><html><body style="font-family:sans-serif;text-align:center;padding:3rem;">
    <h2 style="color:#991b1b;">&#9888; PDF Generation Failed</h2>
    <p>The PDF could not be generated. No workflow flags were changed.</p>
    <p><a href="javascript:history.back()">Go back</a></p></body></html>';
}
exit;