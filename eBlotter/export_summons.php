<?php
// Suppress PHP warnings/notices from polluting the PDF binary stream
ini_set('display_errors', 0);
error_reporting(0);
ob_start(); // buffer any stray output so it doesn't corrupt the PDF

require_once __DIR__.'/auth.php';
requireRole(['chairperson','secretary']);
// ── PDF Export Password Gate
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

$case_id      = trim($_POST['case_id']      ?? $_GET['case_id']      ?? '');
$hearing_day  = trim($_POST['hearing_day']  ?? '');
$hearing_mo   = trim($_POST['hearing_mo']   ?? '');
$hearing_yr   = trim($_POST['hearing_yr']   ?? '');
$hearing_time = trim($_POST['hearing_time'] ?? '');
$this_day     = trim($_POST['this_day']     ?? '');
$this_mo      = trim($_POST['this_mo']      ?? '');
$this_yr      = trim($_POST['this_yr']      ?? '');
$to_name      = trim($_POST['to_name']      ?? '');

$case = null;
if ($case_id) {
    $stmt = $conn->prepare("SELECT * FROM blotter_cases WHERE case_id=?");
    $stmt->bind_param('s',$case_id); $stmt->execute();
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
if (empty($to_name)) $to_name = $rFull;
$disp  = $case ? $case['disposition'] : ''; 

require_once __DIR__ . '/barcode.php';

class SummonsPDF extends FPDF {
    public string $exportedBy='', $exportedAt='';
    function Header(){

        // Watermark
        $logo = __DIR__ . '/../eBlotter/images/Barangay_logo_409_1.png';

        if(file_exists($logo)){
            $pageW = $this->GetPageWidth();
            $pageH = $this->GetPageHeight();

            $size = 100;

            $x = ($pageW - $size) / 2;
            $y = ($pageH - $size) / 2;

            $this->Image($logo, $x, $y, $size);
        }

        $this->SetFont('Times', '', 10);
        $this->SetTextColor(0,0,0);
        $this->SetXY(38, 8);
        $this->Cell(134, 4.5, 'Republic of the Philippines', 0, 1, 'C');
        $this->SetX(38); $this->Cell(134, 4.5, 'City of Manila', 0, 1, 'C');
        $this->SetFont('Times', 'B', 10);
        $this->SetX(38); $this->Cell(134, 4.5, 'Barangay 409 Zone 42', 0, 1, 'C');
        $this->SetFont('Times', '', 10);
        $this->SetX(38); $this->Cell(134, 4.5, 'District IV', 0, 1, 'C');
        $this->Ln(3);
        $this->SetFont('Times', 'B', 13);
        $this->Cell(0, 6, 'OFFICE OF THE LUPONG TAGAPAMAYAPA', 0, 1, 'C');
        $this->Ln(1);
    }

    function Footer() {
        $this->SetY(-10);
        $this->SetFont('Times','I',7);
        $this->SetTextColor(130,130,130);
        $this->Cell(0,4,'Exported by: '.$this->exportedBy.' | '.$this->exportedAt.'',0,0,'C');

        // DIGITAL COPY
        $pageH  = $this->GetPageHeight();

        $stripX = 8;
        $stripW = 6;

        $this->SetFont('Times', 'B', 13);
        $this->SetTextColor(150, 150, 150);

        $label = 'DIGITAL COPY - NOT VALID IF NOT SIGNED';

        $k      = $this->k;
        $fontPt = 20;

        $textWidth = $this->GetStringWidth($label);

        $targetHeight = ($pageH - 4);

        // spacing
        $charCount = strlen($label) - 20;

        $charSpacing = (
            $targetHeight - $textWidth
        ) / $charCount;


        $sx = ($stripX + ($stripW / 2)) * $k;

        $totalHeight = (
            $textWidth +
            ($charSpacing * $charCount)
        ) * $k;

        $startY = 5 * $k;

        $this->_out('q');

        $this->_out(sprintf(
            '%.3F %.3F %.3F rg',
            200 / 255,
            200 / 255,
            200 / 255
        ));

        $this->_out('BT');

        $this->_out(sprintf(
            '/F%d %.4F Tf',
            $this->CurrentFont['i'],
            $fontPt
        ));

        $this->_out(sprintf(
            '%.2F Tc',
            $charSpacing
        ));

        // vertical rotation
        $this->_out(sprintf(
            '0 1 -1 0 %.4F %.4F Tm',
            $sx,
            $startY
        ));

        $this->_out(
            '(' . $this->_escape($label) . ') Tj'
        );

        $this->_out('ET');
        $this->_out('Q');

        $this->SetTextColor(200, 200, 200);
    }
}

$pdf = new SummonsPDF('P', 'mm', 'Legal');
$pdf->SetAutoPageBreak(true, 15);
$pdf->SetTitle('Summons - '.$case_id);
$pdf->SetMargins(20, 10, 14);
$pdf->AddPage();

// Helper: draw text in a cell with an underline beneath it
if (!function_exists('ul')) {
    function ul(FPDF $pdf, float $x, float $y, float $w, float $h, string $txt, string $align='C'): void {
        $pdf->SetXY($x, $y);
        $pdf->Cell($w, $h, $txt, 0, 0, $align);
        $pdf->Line($x, $y + $h, $x + $w, $y + $h);
    }
}


$ml = 20;
$pw = 176;

$pdf->SetFont('Times', '', 10);
$pdf->SetTextColor(0,0,0);

$colLw = 50;
$colRx = $ml + 104;
$colRw = 50;

$y = $pdf->GetY();

ul($pdf, $ml, $y+5, $colLw, 5, $cFull, 'C');
$pdf->SetXY($colRx, $y+5);
$pdf->Cell($colRw, 5, 'Barangay Case No.', 0, 0, 'L');
$y += 10;

$pdf->SetFont('Times', '', 10);
$pdf->SetXY($ml, $y);
$pdf->Cell($colLw, 5, 'Complainant/s', 0, 0, 'C');
$pdf->SetFont('Times', '', 10);
ul($pdf, $colRx, $y, $colRw, 4, $case_id, 'C');
$y += 10;

$pdf->SetFont('Times', 'I', 10);
$pdf->SetXY($ml, $y);
$pdf->Cell($colLw, 5, '-against-', 0, 0, 'C');
$pdf->SetFont('Times', '', 10);
$pdf->SetXY($colRx, $y);
$pdf->Cell($colRw, -2, 'For:', 0, 0, 'L');
$y += 10;

$pdf->SetFont('Times', '', 10);
ul($pdf, $ml, $y, $colLw, 5, $rFull, 'C');
ul($pdf, $colRx, $y-10, $colRw, 5, $disp, 'C');
$y += 5;

$pdf->SetFont('Times', '', 10);
$pdf->SetXY($ml, $y);
$pdf->Cell($colLw, 5, 'Respondent/s', 0, 1, 'C');

$pdf->Ln(6);

$pdf->SetFont('Times', 'B', 12);
$pdf->Cell(0, 6, 'S U M M O N S', 0, 1, 'C');
$pdf->Ln(3);

$pdf->SetFont('Times', '', 10);
$y = $pdf->GetY();
$pdf->SetXY($ml, $y);
$pdf->Cell(8, 5, 'To:', 0, 0, 'L');
$tx = $pdf->GetX();
$toW = 84;
$pdf->Cell($toW*0.7, 5, $to_name, 0, 1, 'C');
$pdf->Line($tx, $y+5, $tx+($toW*0.7), $y+5);
$pdf->Ln(8);

$pdf->SetFont('Times', 'B', 10);
$pdf->SetX($ml);
$pdf->Cell(0, 5, 'Respondent/s', 0, 1, 'C');
$pdf->Ln(3);

$pdf->SetFont('Times', '', 10);
$body1 = '                  You are hereby summoned to appear before me in person together with your witnesses, on the '
       . ($hearing_day ?: '______').' day of '.($hearing_mo ?: '____________')
       . ' 20'.($hearing_yr ?: '__').' at '.($hearing_time ?: '______')
       . ' am/pm, then and there to answer to a complaint made before me, copy of which is attached hereto, for mediation/conciliation of your dispute with complainant/s.';
$pdf->SetX($ml);
$pdf->MultiCell($pw, 5.5, $body1, 0, 'J');
$pdf->Ln(3);

$pdf->SetX($ml);
$pdf->MultiCell($pw, 5.5,
    '                  You are hereby warned that if you refuse or willfully fail to appear in obedience to this summons, you may be barred from filing any counterclaim arising from said complaint.',
    0, 'J');
$pdf->Ln(3);

$pdf->SetX($ml);
$pdf->Cell(0, 5, '                  FAIL NOT or else face punishment as for contempt of court.', 0, 1, 'L');
$pdf->Ln(5);

$pdf->SetFont('Times', '', 10);
$y = $pdf->GetY();
$pdf->SetXY($ml, $y);
$pdf->Write(5.5, '                  This ');
$t1x = $pdf->GetX(); $t1y = $pdf->GetY();
$pdf->Cell(22, 5.5, $this_day, 0, 0, 'C');
$pdf->Line($t1x, $t1y+5.5, $t1x+22, $t1y+5.5);
$pdf->Write(5.5, ' day of ');
$t2x = $pdf->GetX(); $t2y = $pdf->GetY();
$pdf->Cell(38, 5.5, $this_mo, 0, 0, 'C');
$pdf->Line($t2x, $t2y+5.5, $t2x+38, $t2y+5.5);
$pdf->Write(5.5, ', 20');
$t3x = $pdf->GetX(); $t3y = $pdf->GetY();
$pdf->Cell(14, 5.5, $this_yr, 0, 0, 'C');
$pdf->Line($t3x, $t3y+5.5, $t3x+14, $t3y+5.5);
$pdf->Write(5.5, '.');
$pdf->Ln(20);

$sigX = 110; $sigW = 80;
$sy = $pdf->GetY();
$pdf->Line($sigX, $sy, $sigX+$sigW, $sy);
$pdf->SetXY($sigX, $sy+1);
$pdf->SetFont('Times', 'B', 10);
$pdf->Cell($sigW, 5, strtoupper(getSignerName($conn)), 0, 1, 'C');
$pdf->SetXY($sigX, $sy+6);
$pdf->SetFont('Times', '', 9);
$pdf->Cell($sigW, 4, 'Punong Barangay', 0, 1, 'C');
$pdf->Ln(10);

$pdf->SetFont('Times', 'B', 11);
$pdf->Cell(0, 6, "OFFICER'S RETURN", 0, 1, 'C');
$pdf->Ln(2);

$pdf->SetFont('Times', '', 10);
$y = $pdf->GetY();
$pdf->SetXY($ml, $y);
$pdf->Write(8, '                  I         served         this         summons         upon         respondent  ');
$u1x = $pdf->GetX(); $u1y = $pdf->GetY();
$pdf->Cell(56, 8, '', 0, 0); $pdf->Line($u1x, $u1y+6, $u1x+56, $u1y+6);
$pdf->Write(8, ' on the');
$pdf->Ln(6);

$pdf->SetXY($ml, $pdf->GetY());
$r1x = $pdf->GetX(); $r1y = $pdf->GetY();
$pdf->Cell(16, 8, '', 0, 0); $pdf->Line($r1x, $r1y+6, $r1x+16, $r1y+6);
$pdf->Write(8, ' day of  ');
$r2x = $pdf->GetX(); $r2y = $pdf->GetY();
$pdf->Cell(42, 8, '', 0, 0); $pdf->Line($r2x, $r2y+6, $r2x+42, $r2y+6);
$pdf->Write(8, ', 20  ');
$r3x = $pdf->GetX(); $r3y = $pdf->GetY();
$pdf->Cell(14, 8, '', 0, 0); $pdf->Line($r3x, $r3y+6, $r3x+14, $r3y+6);
$pdf->Write(8, '.');
$pdf->Ln(16);

$opts = [
    '1. Handing to him/them said summons in person, or',
    '2. Handing to him/them said summons and he/they refused to received it, or',
    '3. Leaving said summons at his/their dwelling with ________________ (name) a person suitable age and discretion     residing therein, or',
    '4. Leaving said summons at his/their office/place of business with ________________ (name) a competent person       in charge thereof.',
];
foreach ($opts as $opt) {
    $y = $pdf->GetY();
    $pdf->SetXY($ml, $y);
    $lx = $pdf->GetX(); $ly = $pdf->GetY();
    $pdf->Cell(10, 5, '', 0, 0);
    $pdf->Line($lx, $ly+4, $lx+10, $ly+4);
    $pdf->MultiCell($pw-10, 5, $opt, 0, 'L');
    $pdf->Ln(1);
}
$pdf->Ln(10);

$osy = $pdf->GetY();
$pdf->Line($sigX, $osy, $sigX+$sigW, $osy);
$pdf->SetXY($sigX, $osy+1);
$pdf->SetFont('Times', '', 9);
$pdf->Cell($sigW, 4, 'Officer', 0, 1, 'C');

$pdf->Ln(5);
$pdf->SetFont('Times', '', 10);
$pdf->SetX($ml);
$pdf->Cell(0, 5, 'Received by Respondent/s representative/s:', 0, 1, 'L');
$pdf->Ln(10);

$s1x = $ml;
$s1w = 80;
$d1x = $ml + $pw - 70;
$d1w = 70;

$pdf->Line($s1x, $pdf->GetY(), $s1x+$s1w, $pdf->GetY());
$pdf->Line($d1x, $pdf->GetY(), $d1x+$d1w, $pdf->GetY());
$pdf->Ln(1);
$pdf->SetFont('Times', '', 9);
$pdf->SetX($s1x); $pdf->Cell($s1w, 4, 'Signature', 0, 0, 'C');
$pdf->SetX($d1x); $pdf->Cell($d1w, 4, 'Date',      0, 1, 'C');
$pdf->Ln(7);

$pdf->Line($s1x, $pdf->GetY(), $s1x+$s1w, $pdf->GetY());
$pdf->Line($d1x, $pdf->GetY(), $d1x+$d1w, $pdf->GetY());
$pdf->Ln(1);
$pdf->SetFont('Times', '', 9);
$pdf->SetX($s1x); $pdf->Cell($s1w, 4, 'Signature', 0, 0, 'C');
$pdf->SetX($d1x); $pdf->Cell($d1w, 4, 'Date',      0, 1, 'C');

$u = currentUser();
$pdf->exportedBy = $u ? $u['full_name'] : 'Unknown';
$pdf->exportedAt = date('M d, Y h:i A');
markExported($conn, $case_id, 'SUMMONS');

// 128 barcode using Case ID as value
if (!empty($case_id)) {
    $barcodeX    = 120;   // left margin (mm)
    $barcodeH    = 14;   // bar height (mm)
    $barcodeNarW = 0.30; // narrow module width (mm)
    // above the footer
    $barcodeY = $pdf->GetPageHeight() - 34;
    draw_code128($pdf, $case_id, $barcodeX, $barcodeY, $barcodeH, $barcodeNarW);
}

// Capture PDF string FIRST — only set flags if generation succeeds
$savedBy = currentUser() ? currentUser()['full_name'] : 'Unknown';

$or_respondent = $_POST['or_respondent'] ?? '';
$or_day        = $_POST['or_day']        ?? '';
$or_mo         = $_POST['or_mo']         ?? '';
$or_yr         = $_POST['or_yr']         ?? '';
$or_opt1       = $_POST['or_opt1']       ?? '';
$or_opt2       = $_POST['or_opt2']       ?? '';
$or_opt3       = $_POST['or_opt3']       ?? '';
$or_name3      = $_POST['or_name3']      ?? '';
$or_opt4       = $_POST['or_opt4']       ?? '';
$or_name4      = $_POST['or_name4']      ?? '';

$pdfString = $pdf->Output('S', 'brgy409_summons_'.preg_replace('/[^A-Za-z0-9\-]/','',$case_id).'.pdf');

if (!empty($pdfString)) {
    // Mark summons as done so workflow unlocks Notice of Hearing
    $stmtSumDone = $conn->prepare("UPDATE blotter_cases SET summons_done=1 WHERE case_id=? AND (summons_done IS NULL OR summons_done=0)");
    $stmtSumDone->bind_param('s', $case_id);
    $stmtSumDone->execute();
    // Auto-advance status to Ongoing when summons is exported
    $stmtOngoing = $conn->prepare("UPDATE blotter_cases SET status='Ongoing' WHERE case_id=? AND status='Pending'");
    $stmtOngoing->bind_param('s', $case_id);
    $stmtOngoing->execute();
    auditLog($conn,'EXPORT_SUMMONS',$case_id,'Summons PDF exported');

    $stmtSave = $conn->prepare("
        INSERT INTO case_summons
            (case_id, to_name, hearing_day, hearing_mo, hearing_yr, hearing_time,
             this_day, this_mo, this_yr,
             or_respondent, or_day, or_mo, or_yr,
             or_opt1, or_opt2, or_opt3, or_name3, or_opt4, or_name4,
             saved_by)
        VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)
        ON DUPLICATE KEY UPDATE
            to_name=VALUES(to_name), hearing_day=VALUES(hearing_day),
            hearing_mo=VALUES(hearing_mo), hearing_yr=VALUES(hearing_yr),
            hearing_time=VALUES(hearing_time),
            this_day=VALUES(this_day), this_mo=VALUES(this_mo), this_yr=VALUES(this_yr),
            or_respondent=VALUES(or_respondent), or_day=VALUES(or_day),
            or_mo=VALUES(or_mo), or_yr=VALUES(or_yr),
            or_opt1=VALUES(or_opt1), or_opt2=VALUES(or_opt2),
            or_opt3=VALUES(or_opt3), or_name3=VALUES(or_name3),
            or_opt4=VALUES(or_opt4), or_name4=VALUES(or_name4),
            saved_by=VALUES(saved_by), updated_at=NOW()
    ");
    $stmtSave->bind_param('ssssssssssssssssssss',
        $case_id, $to_name, $hearing_day, $hearing_mo, $hearing_yr, $hearing_time,
        $this_day, $this_mo, $this_yr,
        $or_respondent, $or_day, $or_mo, $or_yr,
        $or_opt1, $or_opt2, $or_opt3, $or_name3, $or_opt4, $or_name4,
        $savedBy
    );
    $stmtSave->execute();

    // Send the PDF to the browser
    ob_end_clean(); // discard any stray output before sending PDF headers
    header('Content-Type: application/pdf');
    $pdfFilename = 'brgy409_summons_' . preg_replace('/[^A-Za-z0-9\-]/', '', $case_id) . '.pdf';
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