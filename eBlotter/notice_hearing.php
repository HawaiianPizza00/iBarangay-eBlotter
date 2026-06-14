<?php
require_once __DIR__.'/auth.php';
requireRole(['chairperson','secretary']); // documents: kagawad cannot access

$case_id = trim($_GET['case_id'] ?? '');
$noticeExported = isset($_GET['exported']) && $_GET['exported'] === '1';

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
$cFull = $case ? trim($case['complainant_first'].' '.$case['complainant_middle'].' '.$case['complainant_last']) : '';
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
$active_page = 'notice';

// load previously saved notice data
$savedNotice = null;
if ($case_id) {
    $stmtSN = $conn->prepare("SELECT * FROM case_notice WHERE case_id=? LIMIT 1");
    $stmtSN->bind_param('s', $case_id);
    $stmtSN->execute();
    $savedNotice = $stmtSN->get_result()->fetch_assoc();
}
function sv_n($saved, $key, $fallback='') {
    return htmlspecialchars($saved[$key] ?? $fallback);
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <title>Notice of Hearing — eBlotter</title>
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&family=Syne:wght@700;800&display=swap" rel="stylesheet">
  <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
  <link rel="stylesheet" href="../assets/css/main.css?v=<?=filemtime(dirname(__DIR__).'/assets/css/main.css')?>">
  <link rel="stylesheet" href="eblotter.css?v=<?=filemtime(__DIR__.'/eblotter.css')?>">
  <style>
    .doc-container{max-width:680px;margin:2rem auto;border-radius:var(--radius);box-shadow:var(--shadow);overflow:hidden;}

    /* ── Toolbar: row 1 = dropdown + buttons, row 2 = saved label ── */
    .doc-toolbar{
      background:var(--navy) !important;
      padding:.55rem 1rem .4rem !important;
      display:flex !important;
      flex-direction:column !important;
      gap:.25rem !important;
    }
    .toolbar-row1{display:flex;gap:.5rem;align-items:center;}
    .toolbar-row2{display:flex;align-items:center;min-height:1.1rem;}
    .doc-toolbar select{
      flex:1;min-width:0;height:32px;border-radius:8px;border:none;
      padding:0 .75rem;font-family:inherit;font-size:.8rem;font-weight:500;
      color:#1e2a3b;background:#fff;outline:none;box-sizing:border-box;
    }
    .doc-toolbar .btn-sm{white-space:nowrap;flex-shrink:0;}
    #savedLabel{font-size:.72rem;color:#34d399;display:flex;align-items:center;gap:.35rem;white-space:nowrap;}

    .doc-body{font-family:'Times New Roman',Times,serif;}

    /* One half-page copy — matching physical form */
    .notice-copy{padding:1cm 1.6cm 0.6cm;}

    .notice-head{text-align:center;margin-bottom:0.3cm;}
    .notice-head p{font-size:9pt;line-height:1.4;margin:0;font-style:italic;}
    .notice-head .office-t{font-size:9.5pt;font-weight:700;text-transform:uppercase;margin:0.15cm 0 0;letter-spacing:0.01em;}
    .notice-head .main-t{font-size:15pt;font-weight:900;margin:0.2cm 0 0;}
    .notice-head .sub-t{font-size:12pt;font-weight:900;margin:0;}

    /* To: field — underline only, no box */
    .to-block{margin:0.3cm 0 0.15cm;font-size:10pt;}
    .to-row{display:flex;align-items:baseline;gap:0.2cm;}
    .to-name-wrap{display:inline-flex;flex-direction:column;align-items:center;}
    .to-line{
      border:none !important;border-bottom:1px solid #000 !important;
      border-radius:0 !important;background:transparent !important;
      box-shadow:none !important;font-family:'Times New Roman',Times,serif;
      font-size:10pt;outline:none;padding:0 0.5cm;
      min-width:3cm;white-space:nowrap;text-align:center;display:inline-block;
      cursor:text;
    }
    .to-sub{font-size:8.5pt;margin-top:0.05cm;display:block;text-align:center;}

    .notice-body{font-size:10pt;line-height:2.6;margin:0.25cm 0;}
    .il{
      border:none;border-bottom:1px solid #000;
      font-family:'Times New Roman',Times,serif;font-size:10pt;
      outline:none;padding:0 0.1cm;text-align:center;
      vertical-align:middle;display:inline-block;
      background:transparent;box-sizing:border-box;
    }

    .sig-right{text-align:center;margin-left:auto;width:6.5cm;margin-top:0.25cm;}
    .sig-right .sig-line{border-top:1px solid #000;margin-bottom:0.05cm;}
    .sig-right .sig-name{font-size:9.5pt;font-weight:700;text-decoration:underline;}
    .sig-right .sig-role{font-size:8.5pt;}

    .notif-line{font-size:10pt;margin-top:0.4cm;}

    .copy-sep{border:none;border-top:1px dashed #888;margin:0.2cm 0;}

   
  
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
$hero_title  = 'Notice of Hearing';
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

<?php if ($noticeExported): ?>
<div id="noticeSuccessBanner" style="
  background:linear-gradient(135deg,#16a34a,#15803d);
  color:#fff;border-radius:14px;padding:1.25rem 1.5rem;
  margin-bottom:1.5rem;display:flex;align-items:center;gap:1rem;
  box-shadow:0 4px 20px rgba(22,163,74,.3);
  animation:slideFadeIn .4s ease;">
  <div style="width:46px;height:46px;background:rgba(255,255,255,.2);border-radius:50%;display:flex;align-items:center;justify-content:center;flex-shrink:0;">
    <i class="fas fa-check-circle" style="font-size:1.5rem;"></i>
  </div>
  <div style="flex:1;">
    <div style="font-weight:700;font-size:1rem;margin-bottom:.2rem;">✅ Notice of Hearing exported successfully!</div>
    <div style="font-size:.84rem;opacity:.9;">
      The PDF has been generated and downloaded. Make sure to deliver the notice to the concerned parties.
      <?php if ($case_id): ?>
        <strong>Case: <?= htmlspecialchars($case_id) ?></strong>
      <?php endif; ?>
    </div>
  </div>
  <div style="display:flex;flex-direction:column;gap:.5rem;flex-shrink:0;">
    <a href="mediation_minutes.php?case_id=<?= urlencode($case_id) ?>" class="btn btn-ghost btn-sm" style="border-color:rgba(255,255,255,.4);color:#fff;white-space:nowrap;">
      <i class="fas fa-file-alt"></i> Next: Mediation Minutes
    </a>
    <button onclick="document.getElementById('noticeSuccessBanner').style.display='none'" style="background:none;border:none;color:rgba(255,255,255,.6);cursor:pointer;font-size:.75rem;">
      <i class="fas fa-times"></i> Dismiss
    </button>
  </div>
</div>
<style>
@keyframes slideFadeIn { from { opacity:0; transform:translateY(-12px); } to { opacity:1; transform:translateY(0); } }
</style>
<?php endif; ?>

<div class="doc-container">
  <div class="doc-toolbar no-print">
    <div class="toolbar-row1">
      <select onchange="if(this.value) window.location.href='notice_hearing.php?case_id='+encodeURIComponent(this.value)" style="border-radius:8px;border:none;padding:0 .75rem;font-family:inherit;font-size:.8rem;flex:1;min-width:180px;background:#fff;color:#1e2a3b;font-weight:500;cursor:pointer;height:32px;box-sizing:border-box;outline:none;box-shadow:none;align-self:center;overflow:hidden;">
        <option value="">— Select a Record —</option>
        <?php while($r=$allCases->fetch_assoc()): ?>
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
    <div class="toolbar-row2">
      <?php if (!empty($savedNotice)): ?>
      <span style="font-size:.73rem;color:#34d399;display:flex;align-items:center;gap:.35rem;" id="savedLabel">
        <i class="fas fa-check-circle"></i>
        Last saved by <?= htmlspecialchars($savedNotice['saved_by']) ?>
        &mdash; <?= date('M d, Y g:i A', strtotime($savedNotice['updated_at'])) ?>
      </span>
      <?php else: ?>
      <span style="font-size:.73rem;color:#94a3b8;display:none;align-items:center;gap:.35rem;" id="savedLabel">
        <i class="fas fa-check-circle" style="color:#34d399"></i> Draft saved
      </span>
      <?php endif; ?>
    </div>
  </div>

  <form id="draftForm" method="post" action="save_draft.php" style="display:none;">
    <input type="hidden" name="doc_type"  value="notice">
    <input type="hidden" name="case_id"   value="<?= htmlspecialchars($case_id) ?>">
    <input type="hidden" name="hear_day"  id="draftHDay">
    <input type="hidden" name="hear_mo"   id="draftHMo">
    <input type="hidden" name="hear_yr"   id="draftHYr">
    <input type="hidden" name="hear_time" id="draftHTime">
    <input type="hidden" name="notif_day" id="draftNDay">
    <input type="hidden" name="notif_mo"  id="draftNMo">
    <input type="hidden" name="notif_yr"  id="draftNYr">
  </form>

  <form id="pdfForm" method="post" action="export_notice.php" target="_blank" style="display:none;">
    <input type="hidden" name="case_id"   value="<?= htmlspecialchars($case_id) ?>">
    <input type="hidden" name="to_name"   id="toName">
    <input type="hidden" name="hear_day"  id="hDay">
    <input type="hidden" name="hear_mo"   id="hMo">
    <input type="hidden" name="hear_yr"   id="hYr">
    <input type="hidden" name="hear_time" id="hTime">
    <input type="hidden" name="notif_day" id="nDay">
    <input type="hidden" name="notif_mo"  id="nMo">
    <input type="hidden" name="notif_yr"  id="nYr">
  </form>

  <div class="doc-body">

    <?php for($copy=1;$copy<=2;$copy++): ?>
    <div class="notice-copy">
      <div class="notice-head">
        <p>Republic of the Philippines</p>
        <p>Province of Sampaloc</p>
        <p>City of Manila</p>
        <p><?= defined('BRGY_FULLNAME') ? htmlspecialchars(BRGY_FULLNAME) : 'Barangay 409 Zone 42' ?></p>
        <div class="office-t">Office of the Lupong Tagapamayapa</div>
        <div class="main-t">NOTICE OF HEARING</div>
        <div class="sub-t">(MEDIATION PROCEEDINGS)</div>
      </div>

      <div class="to-block">
        <div class="to-row">
          <span style="white-space:nowrap;">To:</span>&nbsp;
          <div class="to-name-wrap">
            <div class="to-line" contenteditable="<?= $copy===1?'true':'false' ?>" id="toField<?=$copy?>"
              data-saved="<?= sv_n($savedNotice,'to_name',$cFull) ?>"
              oninput="syncToName()"
              style="<?= $copy===2?'pointer-events:none;user-select:none;':'' ?>"
            ><?= sv_n($savedNotice,'to_name',$cFull) ?></div>
            <span class="to-sub">Complainant/s</span>
          </div>
        </div>
      </div>

      <div class="notice-body">
        &nbsp;&nbsp;&nbsp;&nbsp;You are hereby required to appear before me on the
        <input class="il" id="dayIn<?=$copy?>" autocomplete="off" data-saved="<?= sv_n($savedNotice,'hear_day') ?>" placeholder="______" style="width:1.8cm;" value="<?= sv_n($savedNotice,'hear_day') ?>" <?= $copy===2?'readonly tabindex="-1"':'' ?>>
        day of
        <input class="il" id="moIn<?=$copy?>" autocomplete="off" data-saved="<?= sv_n($savedNotice,'hear_mo') ?>" placeholder="____________" style="width:3.5cm;" value="<?= sv_n($savedNotice,'hear_mo') ?>" <?= $copy===2?'readonly tabindex="-1"':'' ?>>,
        <strong>20</strong><input class="il" id="yrIn<?=$copy?>" autocomplete="off" data-saved="<?= sv_n($savedNotice,'hear_yr') ?>" placeholder="__" style="width:0.9cm;" value="<?= sv_n($savedNotice,'hear_yr') ?>" <?= $copy===2?'readonly tabindex="-1"':'' ?>>
        at
        <input class="il" id="timeIn<?=$copy?>" autocomplete="off" data-saved="<?= sv_n($savedNotice,'hear_time') ?>" placeholder="______" style="width:1.5cm;" value="<?= sv_n($savedNotice,'hear_time') ?>" <?= $copy===2?'readonly tabindex="-1"':'' ?>>
        am/pm for the hearing of your complaint.
      </div>

      <div class="sig-right">
        <div class="sig-line"></div>
        <div class="sig-name"><?= htmlspecialchars($signerName) ?></div>
        <div class="sig-role">Barangay Chairman</div>
      </div>

      <div class="notif-line" style="font-size:10pt;margin-top:0.4cm;line-height:2.6;">
        Notified this
        <input class="il" id="notifDay<?=$copy?>" autocomplete="off" data-saved="<?= sv_n($savedNotice,'notif_day') ?>" placeholder="______" style="width:1.8cm;" value="<?= sv_n($savedNotice,'notif_day') ?>" <?= $copy===2?'readonly tabindex="-1"':'' ?>>
        day of
        <input class="il" id="notifMo<?=$copy?>" autocomplete="off" data-saved="<?= sv_n($savedNotice,'notif_mo') ?>" placeholder="____________" style="width:3.5cm;" value="<?= sv_n($savedNotice,'notif_mo') ?>" <?= $copy===2?'readonly tabindex="-1"':'' ?>>,
        20<input class="il" id="notifYr<?=$copy?>" autocomplete="off" data-saved="<?= sv_n($savedNotice,'notif_yr') ?>" placeholder="__" style="width:0.9cm;" value="<?= sv_n($savedNotice,'notif_yr') ?>" <?= $copy===2?'readonly tabindex="-1"':'' ?>>.
      </div>
    </div>
    <?php if($copy===1): ?><hr class="copy-sep"><?php endif; ?>
    <?php endfor; ?>
  </div>
</div>
</main>

<script>
// Anti-autofill: browser fills fields ~100ms after load.
// Wait 300ms then restore each field to its data-saved value.
// This beats browser password managers that inject "kagawad" etc.
var _antiAutofillIds = [
  'toField1','toField2',
  'dayIn1','dayIn2','moIn1','moIn2','yrIn1','yrIn2','timeIn1','timeIn2',
  'notifDay1','notifDay2','notifMo1','notifMo2','notifYr1','notifYr2'
];
function _restoreFields() {
  ['toField1','toField2'].forEach(function(id) {
    var el = document.getElementById(id);
    if (!el) return;
    el.textContent = el.getAttribute('data-saved') || '';
  });
  ['dayIn1','dayIn2','moIn1','moIn2','yrIn1','yrIn2','timeIn1','timeIn2',
   'notifDay1','notifDay2','notifMo1','notifMo2','notifYr1','notifYr2'].forEach(function(id) {
    var el = document.getElementById(id);
    if (!el) return;
    el.value = el.getAttribute('data-saved') || '';
  });
}
window.addEventListener('load', function() {
  setTimeout(_restoreFields, 300);
  setTimeout(_restoreFields, 800);
});

function saveDraft() {
  document.getElementById('draftHDay').value   = document.getElementById('dayIn1')?.value   || '';
  document.getElementById('draftHMo').value    = document.getElementById('moIn1')?.value    || '';
  document.getElementById('draftHYr').value    = document.getElementById('yrIn1')?.value    || '';
  document.getElementById('draftHTime').value  = document.getElementById('timeIn1')?.value  || '';
  document.getElementById('draftNDay').value   = document.getElementById('notifDay1')?.value || '';
  document.getElementById('draftNMo').value    = document.getElementById('notifMo1')?.value  || '';
  document.getElementById('draftNYr').value    = document.getElementById('notifYr1')?.value  || '';

  const btn = document.getElementById('saveDraftBtn');
  btn.disabled = true;
  btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Saving…';

  fetch('save_draft.php', {
    method: 'POST',
    body: new FormData(document.getElementById('draftForm'))
  }).then(r => r.json()).then(data => {
    btn.disabled = false;
    btn.innerHTML = '<i class="fas fa-save"></i> Save Draft';
    const lbl = document.getElementById('savedLabel');
    lbl.style.display = 'flex';
    lbl.innerHTML = '<i class="fas fa-check-circle" style="color:#34d399"></i> Draft saved — ' + data.saved_at;
  }).catch(() => {
    btn.disabled = false;
    btn.innerHTML = '<i class="fas fa-save"></i> Save Draft';
    alert('Save failed. Please try again.');
  });
}

function syncToName(){
  const e1=document.getElementById('toField1'), e2=document.getElementById('toField2');
  if(e1&&e2) e2.textContent=e1.textContent;
}
const pairs=[['dayIn','dayIn'],['moIn','moIn'],['yrIn','yrIn'],['timeIn','timeIn'],['notifDay','notifDay'],['notifMo','notifMo'],['notifYr','notifYr']];
pairs.forEach(([p])=>{
  const e1=document.getElementById(p+'1'), e2=document.getElementById(p+'2');
  if(e1&&e2) e1.addEventListener('input',()=>e2.value=e1.value);
});
function populateExportFields(){
  const g=id=>document.getElementById(id+'1')?.value||'';
  document.getElementById('toName').value = document.getElementById('toField1')?.textContent.trim()||'<?= addslashes($cFull) ?>';
  document.getElementById('hDay').value   = g('dayIn')    ||'______';
  document.getElementById('hMo').value    = g('moIn')     ||'____________';
  document.getElementById('hYr').value    = g('yrIn')     ||'__';
  document.getElementById('hTime').value  = g('timeIn')   ||'____';
  document.getElementById('nDay').value   = g('notifDay') ||'______';
  document.getElementById('nMo').value    = g('notifMo')  ||'____________';
  document.getElementById('nYr').value    = g('notifYr')  ||'__';
}

function openExportPwModal() {
  populateExportFields();
  document.getElementById('exportPwOverlay').classList.add('open');
  setTimeout(function(){
    var inp = document.getElementById('exportPwInput');
    inp.focus();
    inp.onkeydown = function(e){ if(e.key==='Enter'){ e.preventDefault(); confirmExportPw(); } };
  }, 100);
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
  // Set sessionStorage so update_case.php shows the celebration modal on return
  const caseId = '<?= addslashes($case_id) ?>';
  sessionStorage.setItem('noticeExporting', caseId);
  // Redirect back to update_case after (PDF opens in new tab)
  setTimeout(function(){
    window.location.href = 'update_case.php?case_id=' + encodeURIComponent(caseId) + '&notice_done=1';
  }, 1800);
}
document.addEventListener('keydown', function(e){ if(e.key==='Escape') closeExportPwModal(); });
document.getElementById('exportPwInput')?.addEventListener('keydown', function(e){ if(e.key==='Enter'){ e.preventDefault(); confirmExportPw(); } });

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