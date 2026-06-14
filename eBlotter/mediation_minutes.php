<?php
require_once __DIR__.'/auth.php';
requireRole(['chairperson','secretary']); // documents: kagawad cannot access


$case_id = trim($_GET['case_id'] ?? '');

// auth.php; fallback for safety
if (!function_exists("verifyCurrentUserOrChairPassword")) {
    function verifyCurrentUserOrChairPassword(mysqli $conn, string $attempt): bool {
        // Chairperson and Super Admin verify their OWN password
        if (isChairperson() || isSuperAdmin()) {
            $uid = currentUser()['id'];
            $s = $conn->prepare("SELECT password FROM admins WHERE id=? LIMIT 1");
            if (!$s) return false;
            $s->bind_param('i', $uid); $s->execute();
            $row = $s->get_result()->fetch_assoc();
            return $row && password_verify($attempt, $row['password']);
        }
        // Secretary must use Chairperson's password
        return verifyChairpersonPassword($conn, $attempt);
    }
}
// Password gate
$_pwGateOk = false;
$docPwError = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['doc_pw'])) {
    $docPwAttempt = $_POST['doc_pw'] ?? '';
    if (verifyCurrentUserOrChairPassword($conn, $docPwAttempt)) {
        $_pwGateOk = true;
    } else {
        $docPwError = isSecretary() ? "Incorrect. Secretary must enter the Chairperson's password." : "Incorrect password.";
    }
}
$case = null;
if ($case_id) {
    $stmt = $conn->prepare("SELECT * FROM blotter_cases WHERE case_id=?");
    $stmt->bind_param('s',$case_id); $stmt->execute();
    $case = $stmt->get_result()->fetch_assoc();
}
$allCases = $conn->query("SELECT case_id, complainant_first, complainant_last FROM blotter_cases ORDER BY created_at DESC");
$today = date('F d, Y');
$cFull = $case ? trim($case['complainant_first'].' '.$case['complainant_middle'].' '.$case['complainant_last']) : '';
$rFull = $case ? trim($case['respondent_first'].' '.$case['respondent_middle'].' '.$case['respondent_last']) : '';
$signerName = getSignerName($conn);
// Load multiple parties — fall back to blotter_cases columns for old records
$_p    = getCaseParties($conn, $case_id);
$cFull = !empty($_p['complainant'])
    ? implode(', ', array_map('buildPartyName', $_p['complainant']))
    : trim(($case['complainant_first']??'').' '.($case['complainant_middle']??'').' '.($case['complainant_last']??''));
$rFull = !empty($_p['respondent'])
    ? implode(', ', array_map('buildPartyName', $_p['respondent']))
    : trim(($case['respondent_first']??'').' '.($case['respondent_middle']??'').' '.($case['respondent_last']??''));
// Load all parties (multiple complainants/respondents)
$_parties  = getCaseParties($conn, $case_id);
$cFull     = !empty($_parties['complainant'])
    ? implode(', ', array_map(fn($p) => trim($p['first_name'].' '.($p['middle_name']?$p['middle_name'].' ':'').$p['last_name']), $_parties['complainant']))
    : trim(($case['complainant_first']??'').' '.($case['complainant_middle']??'').' '.($case['complainant_last']??''));
$rFull     = !empty($_parties['respondent'])
    ? implode(', ', array_map(fn($p) => trim($p['first_name'].' '.($p['middle_name']?$p['middle_name'].' ':'').$p['last_name']), $_parties['respondent']))
    : trim(($case['respondent_first']??'').' '.($case['respondent_middle']??'').' '.($case['respondent_last']??''));
// Fetch secretary name dynamically
$_secStmt = $conn->prepare("SELECT full_name FROM barangay_officials WHERE role_key='secretary' LIMIT 1");
$_secStmt->execute();
$_secRow = $_secStmt->get_result()->fetch_assoc();
$secretaryName = (!empty($_secRow['full_name'])) ? htmlspecialchars(strtoupper(trim($_secRow['full_name']))) : 'BARANGAY SECRETARY';
$active_page = 'mediation';

// load previously saved mediation data
$savedMediation = null;
if ($case_id) {
    $stmtSM = $conn->prepare("SELECT * FROM case_mediation WHERE case_id=? LIMIT 1");
    $stmtSM->bind_param('s', $case_id);
    $stmtSM->execute();
    $savedMediation = $stmtSM->get_result()->fetch_assoc();
}
function sv_m($saved, $key, $fallback='') {
    return htmlspecialchars($saved[$key] ?? $fallback);
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <title>Mediation Minutes - eBlotter</title>
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&family=Syne:wght@700;800&display=swap" rel="stylesheet">
  <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
  <link rel="stylesheet" href="../assets/css/main.css?v=<?=filemtime(dirname(__DIR__).'/assets/css/main.css')?>">
  <link rel="stylesheet" href="eblotter.css?v=<?=filemtime(__DIR__.'/eblotter.css')?>">
  <style>
    .doc-container{max-width:720px;margin:2rem auto;border-radius:var(--radius);box-shadow:var(--shadow);overflow:hidden;}
    .doc-toolbar{background:#1e2a3b;padding:.65rem 1rem .5rem;display:flex;flex-direction:column;gap:.3rem;}
    .doc-toolbar-row1{display:flex;gap:.5rem;align-items:center;}
    .doc-toolbar-row2{display:flex;align-items:center;}
    .doc-toolbar select{border-radius:8px;border:none;padding:0 .75rem;font-family:inherit;font-size:.8rem;flex:1;min-width:180px;background:#fff;color:#1e2a3b;font-weight:500;cursor:pointer;height:32px;box-sizing:border-box;line-height:32px;outline:none;}

    .doc-body{
      padding:1.5cm 2cm;
      font-family:'Times New Roman',Times,serif;
      background:#fff;
    }

    .med-header{text-align:center;margin-bottom:.5cm;}
    .med-header p{font-size:9pt;line-height:1.5;margin:0;}
    .med-header .office{font-size:11pt;font-weight:700;text-transform:uppercase;margin:.2cm 0 .05cm;}
    .med-header .address{font-size:9pt;}
    .med-header-rule{border:none;border-top:1.5px solid #000;margin:.25cm 0;}

    .med-title{font-size:14pt;font-weight:700;text-align:center;letter-spacing:.05em;text-transform:uppercase;margin:.2cm 0 .15cm;}

    /* Case No. — right-aligned, straight underline flush to right */
    .caseno-row{display:flex;justify-content:flex-end;align-items:baseline;margin-bottom:.2cm;font-size:9.5pt;}
    .caseno-row span{font-weight:700;white-space:nowrap;margin-right:.15cm;}
    .caseno-row input{border:none!important;border-bottom:1px solid #000!important;border-radius:0!important;box-shadow:none!important;width:5.5cm;font-family:inherit;font-size:9.5pt;outline:none;padding:0 .1cm;background:transparent!important;}

    /* DATE / COMPLAINANT / RESPONDENT */
    .field-row{display:flex;align-items:baseline;margin-bottom:.1cm;font-size:10pt;}
    .field-row .fl{font-weight:700;white-space:nowrap;margin-right:.2cm;font-size:10pt;}
    .field-row input{border:none!important;border-bottom:1px solid #000!important;border-radius:0!important;box-shadow:none!important;flex:1;font-family:inherit;font-size:10pt;outline:none;padding:0 .1cm;background:transparent!important;}

    /* Lined writing area */
    .writing-area{margin:.4cm 0;}
    .writing-area textarea{
      width:100%;
      font-family:'Times New Roman',Times,serif;
      font-size:10.5pt;
      border:none;
      outline:none;
      resize:none;
      background:transparent;
      line-height:2.05;
      min-height:11cm;
      /* ruled lines */
      background-image:repeating-linear-gradient(
        transparent,
        transparent calc(2.05em - 1px),
        #000 calc(2.05em - 1px),
        #000 2.05em
      );
      padding:0;
      overflow:hidden;
    }

    .sig-block{margin-top:.6cm;display:grid;grid-template-columns:1fr 1fr;gap:.5cm 1.5cm;}
    .sig-col{text-align:center;}
    .sig-line{border-top:1px solid #000;margin-bottom:.1cm;}
    .sig-label{font-size:8.5pt;}
    .sig-name{font-size:9pt;font-weight:700;text-decoration:underline;}
  
    .pw-gate-overlay {
      position: fixed; inset: 0; background: rgba(15,23,42,.65);
      z-index: 9000; display: flex; align-items: center; justify-content: center;
      backdrop-filter: blur(3px);
    }
    .pw-gate-modal {
      background: #fff; border-radius: 16px; padding: 2rem;
      width: 90%; max-width: 420px; box-shadow: 0 20px 60px rgba(0,0,0,.3);
      text-align: center;
    }
    .pw-gate-modal .lock-icon { font-size: 2.5rem; color: var(--navy); margin-bottom: 1rem; }
    .pw-gate-modal h3 { font-family: 'Syne',sans-serif; font-size: 1.25rem; color: var(--navy); margin-bottom: .35rem; }
    .pw-gate-modal p { font-size: .85rem; color: var(--gray400); margin-bottom: 1.25rem; }
    .pw-gate-modal input {
      width: 100%; border: 1.5px solid var(--gray200); border-radius: 9px;
      padding: .65rem 1rem; font-family: inherit; font-size: .92rem;
      outline: none; margin-bottom: .85rem;
    }
    .pw-gate-modal input:focus { border-color: var(--accent); box-shadow: 0 0 0 3px rgba(37,99,235,.12); }
    .pw-gate-err { background:#fef2f2;color:#991b1b;border:1px solid #fecaca;border-radius:8px;padding:.55rem .85rem;font-size:.82rem;margin-bottom:.75rem;display:none; }
  </style>
</head>
<body>
<?php
$hero_mode   = true;
$hero_title  = 'Mediation Minutes';
$hero_active = 'view';
include '_eb_topbar.php';
include '_eb_hero.php';
?>

<!-- PASSWORD GATE OVERLAY -->
<?php if (!$_pwGateOk): ?>
<div class="pw-gate-overlay" id="pwGateOverlay">
  <div class="pw-gate-modal">
    <div class="lock-icon"><i class="fas fa-lock"></i></div>
    <h3>Authorization Required</h3>
    <p><?= isSecretary() ? "Secretary must enter the <strong>Chairperson's password</strong> to access this document." : "Enter your password to continue." ?></p>
    <form method="post" id="pwGateForm">
      <?php if($docPwError): ?><div class="pw-gate-err" id="pwErr" style="display:block;"><?= htmlspecialchars($docPwError) ?></div><?php endif; ?>
      <input type="password" name="doc_pw" id="docPwInput" placeholder="Enter password" autocomplete="off" autofocus>
      <button type="submit" class="btn btn-accent" style="width:100%;justify-content:center;">
        <i class="fas fa-unlock"></i> Unlock
      </button>
    </form>
    <div style="margin-top:.85rem;">
      <a href="view_cases.php" class="btn btn-ghost btn-sm"><i class="fas fa-arrow-left"></i> Cancel</a>
    </div>
  </div>
</div>
<style>body { overflow: hidden; }</style>
<?php endif; ?>

<main style="padding:1.5rem;max-width:1100px;margin:0 auto">
<div class="doc-container">
  <div class="doc-toolbar">
    <div class="doc-toolbar-row1">
      <select onchange="if(this.value) window.location.href='mediation_minutes.php?case_id='+encodeURIComponent(this.value)" style="border-radius:8px;border:none;padding:0 .75rem;font-family:inherit;font-size:.8rem;flex:1;min-width:180px;background:#fff;color:#1e2a3b;font-weight:500;cursor:pointer;height:32px;box-sizing:border-box;outline:none;box-shadow:none;align-self:center;overflow:hidden;">
        <option value="">— Select a Record —</option>
        <?php while ($r=$allCases->fetch_assoc()): ?>
          <option value="<?= htmlspecialchars($r['case_id']) ?>" <?= $r['case_id']===$case_id?'selected':'' ?>>
            <?= htmlspecialchars($r['case_id']) ?> — <?= htmlspecialchars($r['complainant_last'].', '.$r['complainant_first']) ?>
          </option>
        <?php endwhile; ?>
      </select>
      <button type="button" onclick="openExportPwModal()" style="display:inline-flex;align-items:center;gap:.35rem;background:#2563eb;color:#fff;border:none;border-radius:999px;padding:0 .85rem;font-size:.8rem;font-weight:600;cursor:pointer;font-family:inherit;white-space:nowrap;height:32px;">
        <i class="fas fa-file-pdf"></i> Export PDF
      </button>
      <button type="button" id="saveDraftBtn" onclick="saveDraft()" style="display:inline-flex;align-items:center;gap:.35rem;background:#f1f5f9;color:#1e293b;border:1.5px solid #cbd5e1;border-radius:999px;padding:0 .85rem;font-size:.8rem;font-weight:600;cursor:pointer;font-family:inherit;white-space:nowrap;height:32px;">
        <i class="fas fa-floppy-disk"></i> Save Draft
      </button>
      <a href="view_cases.php" style="display:inline-flex;align-items:center;gap:.35rem;background:#2d3f55;color:#e2e8f0;border:1.5px solid #3d5068;border-radius:999px;padding:0 .85rem;font-size:.8rem;font-weight:600;cursor:pointer;font-family:inherit;white-space:nowrap;text-decoration:none;height:32px;"><i class="fas fa-arrow-left"></i> Back</a>
    </div>
    <div class="doc-toolbar-row2">
      <?php if (!empty($savedMediation)): ?>
      <span style="font-size:.73rem;color:#34d399;display:flex;align-items:center;gap:.35rem;" id="savedLabel">
        <i class="fas fa-check-circle"></i>
        Last saved by <?= htmlspecialchars($savedMediation['saved_by']) ?>
        &mdash; <?= date('M d, Y g:i A', strtotime($savedMediation['updated_at'])) ?>
      </span>
      <?php else: ?>
      <span style="font-size:.73rem;color:#94a3b8;display:none;align-items:center;gap:.35rem;" id="savedLabel">
        <i class="fas fa-check-circle" style="color:#34d399"></i> Draft saved
      </span>
      <?php endif; ?>
    </div>
  </div>

  <form id="draftForm" method="post" action="save_draft.php" style="display:none;">
    <input type="hidden" name="doc_type"        value="mediation">
    <input type="hidden" name="case_id"         value="<?= htmlspecialchars($case_id) ?>">
    <input type="hidden" name="agreement_text"  id="draftMedAgreement">
  </form>

  <form id="pdfForm" method="post" action="export_mediation.php" target="_blank" style="display:none;">
    <input type="hidden" name="case_id"          value="<?= htmlspecialchars($case_id) ?>">
    <input type="hidden" name="minutes"           id="minutesInput">
    <input type="hidden" name="agreement_text"    id="medAgreement"  value="<?= sv_m($savedMediation,'agreement_text') ?>">
  </form>

  <div class="doc-body">
    <div class="med-header">
      <p>Republic of the Philippines</p>
      <p>City of Manila</p>
      <p>District <?= defined('BRGY_DISTRICT') ? htmlspecialchars(BRGY_DISTRICT) : 'IV' ?></p>
      <div class="office">Office of Lupong Tagapamayapa</div>
      <div class="address">254 Sta. Teresita St. Sampaloc, Manila</div>
    </div>
    <hr class="med-header-rule">

    <!-- MEDIATION MINUTES centered on its own line -->
    <div class="med-title">Mediation Minutes</div>

    <!-- CASE NO. right-aligned, straight underline -->
    <div class="caseno-row">
      <span>CASE NO.</span>
      <input type="text" value="<?= htmlspecialchars($case_id) ?>">
    </div>

    <!-- DATE -->
    <div class="field-row">
      <span class="fl">DATE</span>
      <input type="text" value="<?= $today ?>">
    </div>

    <!-- COMPLAINANT/S -->
    <div class="field-row">
      <span class="fl">COMPLAINANT/S</span>
      <input type="text" value="<?= htmlspecialchars($cFull) ?>">
    </div>

    <!-- RESPONDENT/S -->
    <div class="field-row">
      <span class="fl">RESPONDENT/S</span>
      <input type="text" value="<?= htmlspecialchars($rFull) ?>">
    </div>

    <!-- LINED WRITING AREA -->
    <div class="writing-area">
      <textarea id="minutesArea"
        placeholder="Enter the minutes of the mediation proceedings here…"
        oninput="auto_grow(this)"><?= htmlspecialchars($savedMediation['agreement_text'] ?? '') ?></textarea>
    </div>

    <!-- SIGNATURE BLOCK — 4 columns matching physical form -->
    <div class="sig-block">
      <!-- Left column -->
      <div>
        <div class="sig-col" style="margin-bottom:.8cm;">
          <div class="sig-line"></div>
          <div class="sig-label">Complainant</div>
        </div>
        <div class="sig-col" style="margin-bottom:.8cm;">
          <div class="sig-line"></div>
          <div class="sig-label">Witness</div>
        </div>
        <div class="sig-col">
          <div class="sig-line"></div>
          <div class="sig-name"><?= htmlspecialchars($signerName) ?></div>
          <div class="sig-label">Lupon Chairman/Punong Barangay</div>
        </div>
      </div>
      <!-- Right column -->
      <div>
        <div class="sig-col" style="margin-bottom:.8cm;">
          <div class="sig-line"></div>
          <div class="sig-label">Respondent</div>
        </div>
        <div class="sig-col" style="margin-bottom:.8cm;">
          <div class="sig-line"></div>
          <div class="sig-label">Witness</div>
        </div>
        <div class="sig-col">
          <div class="sig-line"></div>
          <div class="sig-name"><?= $secretaryName ?></div>
          <div class="sig-label">Lupon Secretary/Barangay Secretary</div>
        </div>
      </div>
    </div>
  </div>
</div>
</main>

<script>
function auto_grow(el){ el.style.height='auto'; el.style.height=(el.scrollHeight)+'px'; }
document.addEventListener('DOMContentLoaded', function(){
  var ta = document.getElementById('minutesArea');
  if (ta) auto_grow(ta);
});

function saveDraft() {
  document.getElementById('draftMedAgreement').value =
    document.getElementById('minutesArea')?.value || '';

  const btn = document.getElementById('saveDraftBtn');
  btn.disabled = true;
  btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Saving...';

  fetch('save_draft.php', {
    method: 'POST',
    body: new FormData(document.getElementById('draftForm'))
  }).then(r => r.json()).then(data => {
    btn.disabled = false;
    btn.innerHTML = '<i class="fas fa-save"></i> Save Draft';

    if (!data.ok) {
      alert(data.error || 'Save failed.');
      return;
    }

    const lbl = document.getElementById('savedLabel');
    lbl.style.display = 'flex';
    lbl.innerHTML = '<i class="fas fa-check-circle" style="color:#34d399"></i> Draft saved - ' + data.saved_at;
  }).catch(() => {
    btn.disabled = false;
    btn.innerHTML = '<i class="fas fa-save"></i> Save Draft';
    alert('Save failed. Please try again.');
  });
}

function populateExportFields(){
  document.getElementById('minutesInput').value  = document.getElementById('minutesArea').value;
  document.getElementById('medAgreement').value  = document.getElementById('minutesArea').value;
}
function openExportPwModal() {
  populateExportFields();
  document.getElementById('exportPwOverlay').classList.add('open');
  setTimeout(()=>document.getElementById('exportPwInput').focus(), 100);
}

function closeExportPwModal() {
  document.getElementById('exportPwOverlay').classList.remove('open');
  document.getElementById('exportPwInput').value = '';
  document.getElementById('exportPwErr').style.display = 'none';
}
function confirmExportPw() {
  const pw = document.getElementById('exportPwInput').value;
  if (!pw) {
    document.getElementById('exportPwErr').textContent = 'Please enter your password.';
    document.getElementById('exportPwErr').style.display = 'block';
    return;
  }
  document.getElementById('exportPwErr').style.display = 'none';
  // Inject pw into the hidden form and submit
  let inp = document.getElementById('exportPwHidden');
  if (!inp) { inp = document.createElement('input'); inp.type='hidden'; inp.id='exportPwHidden'; inp.name='export_pw'; document.getElementById('pdfForm').appendChild(inp); }
  inp.value = pw;
  closeExportPwModal();
  document.getElementById('pdfForm').submit();
  // Set sessionStorage so update_case.php shows the mediation done modal on return
  const caseId = '<?= addslashes($case_id) ?>';
  sessionStorage.setItem('mediationExporting', caseId);
  // Redirect back to update_case after a moment (PDF opens in new tab/window)
  setTimeout(function(){
    window.location.href = 'update_case.php?case_id=' + encodeURIComponent(caseId) + '&mediation_done=1';
  }, 1800);
}
document.addEventListener('keydown', function(e){
  if(e.key==='Escape') closeExportPwModal();
  if(e.key==='Enter' && document.getElementById('exportPwOverlay').classList.contains('open')) confirmExportPw();
});

</script>

<!-- EXPORT PASSWORD MODAL -->
<div class="eb-modal-overlay" id="exportPwOverlay" style="z-index:9500;">
  <div class="eb-modal">
    <h3><i class="fas fa-lock" style="color:var(--accent);margin-right:.5rem;"></i>Confirm Export</h3>
    <p class="text-sm text-muted" style="margin-bottom:1rem;">Enter your password to authorize this PDF export.</p>
    <div class="eb-field">
      <label>Password</label>
      <input type="password" id="exportPwInput" placeholder="Enter password" autocomplete="off">
    </div>
    <div id="exportPwErr" class="eb-alert eb-alert-error" style="display:none;"></div>
    <div class="flex gap-1 mt-2">
      <button class="btn btn-accent" onclick="confirmExportPw()" style="flex:1;justify-content:center;">
        <i class="fas fa-file-pdf"></i> Export PDF
      </button>
      <button class="btn btn-ghost" onclick="closeExportPwModal()">Cancel</button>
    </div>
  </div>
</div>
<?php include '_eb_footer.php'; ?>
</body>
</html>