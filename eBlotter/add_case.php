<?php
require_once __DIR__.'/auth.php';
requireRole(); // all roles can add records

$errors  = [];
$success = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrf();
    $disp = trim($_POST['disposition'] ?? '');
    $today = date("Y-m-d");

    // ── Common incident fields (use _rec suffixed fields for Record type to avoid duplicate name collision)
    $inc_type = trim($_POST['incident_type'] ?? '');
    if ($disp === 'Record') {
        $bc    = trim($_POST['brief_case_rec']     ?? '');
        $when  = $_POST['when_incident_rec']       ?? '';
        $where = trim($_POST['where_incident_rec'] ?? '');
    } else {
        $bc    = trim($_POST['brief_case']      ?? '');
        $when  = $_POST['when_incident']        ?? '';
        $where = trim($_POST['where_incident']  ?? '');
    }

    // ── Complaint fields (supports multiple parties)
    $complainants = [];
    $respondents  = [];
    foreach ($_POST['complainant_first'] ?? [] as $i => $val) {
        $f = mb_substr(trim(preg_replace('/[0-9]/','', $val)), 0, 40);
        $l = mb_substr(trim(preg_replace('/[0-9]/','', $_POST['complainant_last'][$i] ?? '')), 0, 20);
        if ($f === '' && $l === '') continue;
        $complainants[] = [
            'first'  => $f,
            'middle' => trim($_POST['complainant_middle'][$i] ?? ''),
            'last'   => $l,
            'age'    => (int)($_POST['complainant_age'][$i] ?? 0),
            'address'=> trim($_POST['complainant_address'][$i] ?? ''),
        ];
    }
    foreach ($_POST['respondent_first'] ?? [] as $i => $val) {
        $f = mb_substr(trim(preg_replace('/[0-9]/','', $val)), 0, 40);
        $l = mb_substr(trim(preg_replace('/[0-9]/','', $_POST['respondent_last'][$i] ?? '')), 0, 20);
        if ($f === '' && $l === '') continue;
        $respondents[] = [
            'first'  => $f,
            'middle' => trim($_POST['respondent_middle'][$i] ?? ''),
            'last'   => $l,
            'address'=> trim($_POST['respondent_address'][$i] ?? ''),
        ];
    }
    // Primary party — for blotter_cases main columns (backward compat)
    $p1 = $complainants[0] ?? [];
    $cf = $p1['first'] ?? ''; $cm = $p1['middle'] ?? ''; $cl = $p1['last'] ?? '';
    $cage = $p1['age'] ?? 0; $caddr = $p1['address'] ?? '';
    $r1 = $respondents[0] ?? [];
    $rf = $r1['first'] ?? ''; $rm = $r1['middle'] ?? ''; $rl = $r1['last'] ?? ''; $raddr = $r1['address'] ?? '';

    // ── Record fields (resident info stored in complainant columns)
    $res_f    = mb_substr(trim(preg_replace('/[0-9]/','', $_POST['resident_first']   ?? '')), 0, 40);
    $res_m    = mb_substr(trim(preg_replace('/[0-9]/','', $_POST['resident_middle']  ?? '')), 0, 20);
    $res_l    = mb_substr(trim(preg_replace('/[0-9]/','', $_POST['resident_last']    ?? '')), 0, 20);
    $res_addr = mb_substr(trim($_POST['resident_address'] ?? ''), 0, 50);

    // ── Validation
    if ($disp === '') $errors[] = "Please select a record type.";

    if (empty($when))             $errors[] = "Incident date is required.";
    elseif (!strtotime($when))    $errors[] = "Incident date is not a valid date.";
    elseif ($when > $today)       $errors[] = "Incident date cannot be in the future.";
    if (empty($bc))               $errors[] = "Description is required.";
    if (empty($where))            $errors[] = "Location is required.";

    if ($disp === 'Complaint') {
        if (empty($complainants))
            $errors[] = "At least one complainant is required.";
        foreach ($complainants as $i => $cp) {
            $n = $i + 1;
            if ($cp['first']===''||$cp['last']==='') $errors[] = "Complainant #$n: first and last name required.";
            if (empty($cp['address']))               $errors[] = "Complainant #$n: address is required.";
            if ($cp['age'] < 18 || $cp['age'] > 130) $errors[] = "Complainant #$n: age must be 18-130.";
        }
        if (empty($respondents))
            $errors[] = "At least one respondent is required.";
        foreach ($respondents as $i => $rp) {
            $n = $i + 1;
            if ($rp['first']===''||$rp['last']==='') $errors[] = "Respondent #$n: first and last name required.";
        }
    }

    if ($disp === 'Record') {
        if ($res_f===''||$res_l==='') $errors[] = "Resident first and last name are required.";
        if (empty($res_addr))         $errors[] = "Resident address is required.";
        if (empty($inc_type))         $errors[] = "Please select an incident type.";
        // Map resident fields → complainant columns for storage
        $cf = $res_f; $cm = $res_m; $cl = $res_l;
        $caddr = $res_addr;
        $cage = 0;
        // No respondent for Record type
        $rf = ''; $rm = ''; $rl = ''; $raddr = '';
        // Prepend incident type to description for reference
        $bc = "[{$inc_type}] " . $bc;
    }

    if (empty($errors)) {
        $year  = date("Y");
        $uname = currentUser()['full_name'];
        $status = ($disp === "Record") ? "Open" : "Pending";

        $conn->query("
            CREATE TABLE IF NOT EXISTS eb_case_sequence (
                seq_year  CHAR(4)      NOT NULL,
                seq_next  INT UNSIGNED NOT NULL DEFAULT 1,
                PRIMARY KEY (seq_year)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");

        $conn->begin_transaction();
        $stmtIns = $conn->prepare("INSERT IGNORE INTO eb_case_sequence (seq_year, seq_next) VALUES (?, 1)");
        $stmtIns->bind_param('s', $year); $stmtIns->execute();
        $stmtSel = $conn->prepare("SELECT seq_next FROM eb_case_sequence WHERE seq_year=? FOR UPDATE");
        $stmtSel->bind_param('s', $year); $stmtSel->execute();
        $seqRes  = $stmtSel->get_result();
        $seqRow  = $seqRes ? $seqRes->fetch_assoc() : null;
        $seqNum  = $seqRow ? (int)$seqRow['seq_next'] : 1;
        $prefix  = defined('BLOTTER_CASE_PREFIX') ? BLOTTER_CASE_PREFIX : 'BRGY 409';
        $case_id = "$prefix - " . str_pad($seqNum, 4, '0', STR_PAD_LEFT) . "-$year";
        $stmtUpd = $conn->prepare("UPDATE eb_case_sequence SET seq_next=seq_next+1 WHERE seq_year=?");
        $stmtUpd->bind_param('s', $year); $stmtUpd->execute();

        $sql = "INSERT INTO blotter_cases
          (case_id, complainant_first, complainant_middle, complainant_last, complainant_age, complainant_address,
           respondent_first, respondent_middle, respondent_last, respondent_address,
           when_incident, where_incident, brief_case, disposition, status, created_by)
          VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)";
        $stmt = $conn->prepare($sql);
        $stmt->bind_param(
            'ssssisssssssssss',
            $case_id, $cf, $cm, $cl, $cage, $caddr,
            $rf, $rm, $rl, $raddr,
            $when, $where, $bc, $disp, $status, $uname
        );

        if ($stmt->execute()) {
            // Save all parties to blotter_parties
            foreach ([['complainant',$complainants],['respondent',$respondents]] as [$ptype,$plist]) {
                foreach ($plist as $idx => $p) {
                    $pf  = $conn->real_escape_string($p['first']);
                    $pm  = $conn->real_escape_string($p['middle'] ?? '');
                    $pl  = $conn->real_escape_string($p['last']);
                    $pa  = $conn->real_escape_string($p['address'] ?? '');
                    $pg  = (int)($p['age'] ?? 0);
                    $cid = $conn->real_escape_string($case_id);
                    $age_sql = $pg > 0 ? $pg : 'NULL';
                    $conn->query("INSERT INTO blotter_parties (case_id,party_type,sort_order,first_name,middle_name,last_name,age,address) VALUES ('$cid','$ptype',$idx,'$pf','$pm','$pl',$age_sql,'$pa')");
                }
            }
            $conn->commit();
            $success = "Record <strong>" . htmlspecialchars($case_id) . "</strong> saved successfully.";
            auditLog($conn,'ADD_CASE',$case_id,'Added by '.$uname);
        } else {
            $conn->rollback();
            $errors[] = "Error saving record: " . $conn->error;
        }
    }
}
$active_page = 'add';
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <title>Add Record - eBlotter</title>
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&family=Syne:wght@700;800&display=swap" rel="stylesheet">
  <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
  <link rel="stylesheet" href="../assets/css/main.css?v=<?=filemtime(dirname(__DIR__).'/assets/css/main.css')?>">
  <link rel="stylesheet" href="eblotter.css?v=<?=filemtime(__DIR__.'/eblotter.css')?>">
  <style>
    .disp-cards { display: flex; gap: 1rem; margin-top: .5rem; }
    .disp-card  { flex: 1; border: 2px solid var(--gray200); border-radius: 12px; padding: 1.25rem; cursor: pointer; transition: border-color .2s, background .2s; text-align: center; }
    .disp-card:hover { border-color: var(--accent); }
    .disp-card input[type=radio] { display: none; }
    .disp-card i { font-size: 1.8rem; margin-bottom: .5rem; color: var(--gray400); display: block; }
    .disp-card span { font-weight: 700; font-size: .95rem; color: var(--gray600); }
    .disp-card.selected { border-color: var(--accent); background: #eff6ff; }
    .disp-card.selected i, .disp-card.selected span { color: var(--accent); }

    .step-actions { display: flex; gap: .75rem; margin-top: 1.75rem; align-items: center; }
    .step-counter { font-size: .82rem; color: var(--gray400); margin-left: auto; }
    .name-row { display: grid; grid-template-columns: 1fr 1fr 1fr; gap: .75rem; }
    @media(max-width:600px) { .name-row { grid-template-columns: 1fr; } .disp-cards { flex-direction: column; } }

    .success-banner {
      background: #f0fdf4; border: 1.5px solid #bbf7d0;
      border-radius: 12px; padding: 1.25rem 1.5rem; margin-bottom: 1.5rem;
      display: flex; align-items: center; gap: 1rem;
    }
    .success-banner i { color: var(--green); font-size: 1.5rem; }
    .success-banner a { color: var(--accent); font-weight: 600; text-decoration: none; }
    input[name="complainant_age"] { max-width: 110px; }

    /* Dynamic tabs */
    #tabs-complaint { display: flex; }
    #tabs-record   { display: none; }
  </style>
</head>
<body>

<?php
$hero_mode   = true;
$hero_title  = 'Add Record';
$hero_active = 'add';
include '_eb_topbar.php';
include '_eb_hero.php';
?>
<main style="padding:1.5rem;max-width:1100px;margin:0 auto">
<div class="eb-form-card">

  <?php if ($errors): ?>
    <div class="eb-alert eb-alert-error">
      <i class="fas fa-exclamation-circle"></i>
      <?= implode('<br>', array_map('htmlspecialchars', $errors)) ?>
    </div>
  <?php endif; ?>

  <?php if ($success): ?>
    <div class="success-banner">
      <i class="fas fa-check-circle"></i>
      <div>
        <?= $success ?><br>
        <a href="add_case.php">Add another record</a> &nbsp;|&nbsp;
        <a href="view_cases.php">View all records</a>
      </div>
    </div>
  <?php endif; ?>

  <!-- COMPLAINT tabs (4 steps) -->
  <div class="eb-steps-bar" id="tabs-complaint">
    <div class="eb-step-tab active" id="ctab0">1. Type</div>
    <div class="eb-step-tab" id="ctab1">2. Complainant</div>
    <div class="eb-step-tab" id="ctab2">3. Respondent</div>
    <div class="eb-step-tab" id="ctab3">4. Incident</div>
  </div>

  <!-- RECORD tabs (3 steps) -->
  <div class="eb-steps-bar" id="tabs-record">
    <div class="eb-step-tab active" id="rtab0">1. Type</div>
    <div class="eb-step-tab" id="rtab1">2. Resident Info</div>
    <div class="eb-step-tab" id="rtab2">3. Incident</div>
  </div>

  <form method="post" id="caseForm">
    <?= csrfField() ?>

    <!-- ══════════════════════════════════════════ -->
    <!-- SHARED STEP 0 — Type Selection            -->
    <!-- ══════════════════════════════════════════ -->
    <div class="eb-step visible" id="step-type">
      <h2 style="font-family:'Syne',sans-serif;font-size:1.4rem;color:var(--navy);margin-bottom:1rem;">
        What type of record is this?
      </h2>
      <div class="disp-cards">
        <label class="disp-card" id="dc-complaint">
          <input type="radio" name="disposition" value="Complaint" id="radio-complaint">
          <i class="fas fa-exclamation-triangle"></i>
          <span>Complaint</span>
          <p style="font-size:.77rem;color:var(--gray400);margin-top:.25rem;">Formal complaint against a party</p>
        </label>
        <label class="disp-card" id="dc-record">
          <input type="radio" name="disposition" value="Record" id="radio-record">
          <i class="fas fa-book-open"></i>
          <span>Record</span>
          <p style="font-size:.77rem;color:var(--gray400);margin-top:.25rem;">For documentation purposes</p>
        </label>
      </div>
    </div>

    <!-- ══════════════════════════════════════════ -->
    <!-- COMPLAINT STEPS                            -->
    <!-- ══════════════════════════════════════════ -->

    <!-- Complainant Info -->
    <div class="eb-step" id="step-complainant">
      <h2 style="font-family:'Syne',sans-serif;font-size:1.1rem;color:var(--navy);margin-bottom:1rem;">
        <i class="fas fa-user" style="color:var(--accent)"></i> Complainant Information
      </h2>
      <div id="complainant-list"></div>
      <button type="button" id="add-complainant-btn"
        style="margin-top:.5rem;display:inline-flex;align-items:center;gap:.4rem;background:rgba(59,130,246,.08);border:1.5px dashed #93c5fd;color:#1d4ed8;border-radius:8px;padding:.45rem 1rem;font-size:.85rem;font-weight:600;cursor:pointer;transition:all .15s;">
        <i class="fas fa-plus"></i> Add Another Complainant
      </button>
    </div>

    <!-- Respondent Info -->
    <div class="eb-step" id="step-respondent">
      <h2 style="font-family:'Syne',sans-serif;font-size:1.1rem;color:var(--navy);margin-bottom:1rem;">
        <i class="fas fa-user-shield" style="color:var(--red)"></i> Respondent Information
      </h2>
      <div id="respondent-list"></div>
      <button type="button" id="add-respondent-btn"
        style="margin-top:.5rem;display:inline-flex;align-items:center;gap:.4rem;background:rgba(239,68,68,.06);border:1.5px dashed #fca5a5;color:#dc2626;border-radius:8px;padding:.45rem 1rem;font-size:.85rem;font-weight:600;cursor:pointer;transition:all .15s;">
        <i class="fas fa-plus"></i> Add Another Respondent
      </button>
    </div>

    <!-- Complaint: Incident -->
    <div class="eb-step" id="step-complaint-incident">
      <h2 style="font-family:'Syne',sans-serif;font-size:1.1rem;color:var(--navy);margin-bottom:1rem;">
        <i class="fas fa-file-alt" style="color:var(--gold)"></i> Description of Incident
      </h2>
      <div class="eb-row">
        <div class="eb-field">
          <label>Date of Incident *</label>
          <input type="date" name="when_incident" id="whenIncident">
        </div>
        <div class="eb-field">
          <label>Location / Saan *</label>
          <input type="text" name="where_incident" placeholder="Where did it happen?" maxlength="50">
        </div>
      </div>
      <div class="eb-field">
        <label>Brief Description *</label>
        <textarea name="brief_case" placeholder="Describe what happened in detail…" rows="5"></textarea>
      </div>
    </div>

    <!-- ══════════════════════════════════════════ -->
    <!-- RECORD STEPS                              -->
    <!-- ══════════════════════════════════════════ -->

    <!-- Resident Info -->
    <div class="eb-step" id="step-resident">
      <h2 style="font-family:'Syne',sans-serif;font-size:1.1rem;color:var(--navy);margin-bottom:1rem;">
        <i class="fas fa-user" style="color:var(--accent)"></i> Reporting Resident Information
      </h2>
      <div class="name-row">
        <div class="eb-field"><label>First Name *</label><input type="text" name="resident_first" placeholder="e.g. Juan" maxlength="40" autocomplete="off"></div>
        <div class="eb-field"><label>Middle Name</label><input type="text" name="resident_middle" placeholder="Optional" maxlength="20" autocomplete="off"></div>
        <div class="eb-field"><label>Last Name *</label><input type="text" name="resident_last" placeholder="e.g. dela Cruz" maxlength="20" autocomplete="off"></div>
      </div>
      <div class="eb-field"><label>Address *</label><input type="text" name="resident_address" placeholder="Full address" maxlength="50"></div>
    </div>

    <!-- Record: Incident -->
    <div class="eb-step" id="step-record-incident">
      <h2 style="font-family:'Syne',sans-serif;font-size:1.1rem;color:var(--navy);margin-bottom:1rem;">
        <i class="fas fa-file-alt" style="color:var(--gold)"></i> Incident Information
      </h2>
      <div class="eb-field">
        <label>What type of incident is being recorded? *</label>
        <select name="incident_type">
          <option value="">— Select incident type —</option>
          <option value="Noise Complaint">Noise Complaint</option>
          <option value="Property Dispute">Property Dispute</option>
          <option value="Physical Altercation">Physical Altercation</option>
          <option value="Theft">Theft</option>
          <option value="Vandalism">Vandalism</option>
          <option value="Disturbance">Disturbance</option>
          <option value="Trespassing">Trespassing</option>
          <option value="Domestic Incident">Domestic Incident</option>
          <option value="Other">Other</option>
        </select>
      </div>
      <div class="eb-row">
        <div class="eb-field">
          <label>Date of Incident *</label>
          <input type="date" name="when_incident_rec" id="whenIncidentRecord">
        </div>
        <div class="eb-field">
          <label>Location / Saan *</label>
          <input type="text" name="where_incident_rec" placeholder="Where did it happen?" maxlength="50">
        </div>
      </div>
      <div class="eb-field">
        <label>Brief Description *</label>
        <textarea name="brief_case_rec" placeholder="Describe what happened in detail…" rows="5"></textarea>
      </div>
    </div>

    <!-- Action buttons (shared) -->
    <div class="step-actions">
      <button type="button" class="btn btn-ghost" id="prevBtn" style="display:none;">
        <i class="fas fa-arrow-left"></i> Back
      </button>
      <button type="button" class="btn btn-primary" id="nextBtn">
        Next <i class="fas fa-arrow-right"></i>
      </button>
      <button type="submit" class="btn btn-accent" id="submitBtn" style="display:none;">
        <i class="fas fa-save"></i> Submit Record
      </button>
      <span class="step-counter" id="stepCounter"></span>
    </div>
  </form>
</div>
</main>

<script>
// ── Radio card selection visual
document.querySelectorAll('.disp-card input[type=radio]').forEach(radio => {
  radio.addEventListener('change', () => {
    document.querySelectorAll('.disp-card').forEach(c => c.classList.remove('selected'));
    radio.parentElement.classList.add('selected');
  });
});

// ── Date max
function setDateMax(id) {
  const el = document.getElementById(id);
  if (!el) return;
  const maxDate = new Date().toISOString().split('T')[0];
  el.setAttribute('max', maxDate);
  el.addEventListener('input', function(){
    if (this.value > maxDate) { alert('Future dates are not allowed.'); this.value = maxDate; }
  });
}
setDateMax('whenIncident');
setDateMax('whenIncidentRecord');

// ── Flow definitions
// Each flow: array of step element IDs in order, and corresponding tab IDs
const FLOWS = {
  Complaint: {
    steps: ['step-type','step-complainant','step-respondent','step-complaint-incident'],
    tabs:  ['ctab0','ctab1','ctab2','ctab3'],
    tabBar: 'tabs-complaint',
  },
  Record: {
    steps: ['step-type','step-resident','step-record-incident'],
    tabs:  ['rtab0','rtab1','rtab2'],
    tabBar: 'tabs-record',
  },
};

const prevBtn   = document.getElementById('prevBtn');
const nextBtn   = document.getElementById('nextBtn');
const submitBtn = document.getElementById('submitBtn');
const counter   = document.getElementById('stepCounter');

let currentFlow = null; // set when user picks type
let cur = 0;

function getFlow() {
  const checked = document.querySelector('input[name=disposition]:checked');
  return checked ? FLOWS[checked.value] : null;
}

function showStep(n) {
  // Init party cards when step becomes visible
  const _initStepId = currentFlow ? currentFlow.steps[n] : '';
  if (_initStepId === 'step-complainant') initPartyStep('complainant');
  if (_initStepId === 'step-respondent')  initPartyStep('respondent');
  const flow = currentFlow || getFlow();
  if (!flow) return;

  // Hide all steps
  Object.values(FLOWS).forEach(f => f.steps.forEach(id => {
    const el = document.getElementById(id);
    if (el) el.classList.remove('visible');
  }));

  // Show current step
  const stepId = flow.steps[n];
  const el = document.getElementById(stepId);
  if (el) el.classList.add('visible');

  // Tab bars
  document.getElementById('tabs-complaint').style.display = 'none';
  document.getElementById('tabs-record').style.display   = 'none';
  document.getElementById(flow.tabBar).style.display     = 'flex';

  // Update tabs
  flow.tabs.forEach((tid, i) => {
    const t = document.getElementById(tid);
    if (!t) return;
    t.classList.toggle('active', i === n);
    t.classList.toggle('done',   i < n);
  });

  // Buttons
  const last = flow.steps.length - 1;
  prevBtn.style.display   = n === 0 ? 'none' : '';
  nextBtn.style.display   = n === last ? 'none' : '';
  submitBtn.style.display = n === last ? '' : 'none';
  counter.textContent     = `Step ${n+1} of ${flow.steps.length}`;
}

function validate(n) {
  const flow = currentFlow;
  if (!flow) return false;
  const stepId = flow.steps[n];

  // Step 0 — type selection
  if (stepId === 'step-type') {
    if (!document.querySelector('input[name=disposition]:checked')) {
      alert('Please select a record type.'); return false;
    }
    // Lock in the flow based on selection
    currentFlow = getFlow();
    return true;
  }

  // Complainant step
  if (stepId === 'step-complainant') {
    const cards = document.querySelectorAll('#complainant-list .party-card');
    for (let i = 0; i < cards.length; i++) {
      const n = i + 1;
      const f = cards[i].querySelector('[name="complainant_first[]"]').value.trim();
      const l = cards[i].querySelector('[name="complainant_last[]"]').value.trim();
      const a = cards[i].querySelector('[name="complainant_address[]"]').value.trim();
      const age = parseInt(cards[i].querySelector('[name="complainant_age[]"]').value);
      if (!f || !l) { alert('Complainant #' + n + ': First and last name required.'); return false; }
      if (!a)       { alert('Complainant #' + n + ': Address is required.'); return false; }
      if (isNaN(age) || age < 18 || age > 130) { alert('Complainant #' + n + ': Age must be 18-130.'); return false; }
    }
    return true;
  }

  // Respondent step
  if (stepId === 'step-respondent') {
    const cards = document.querySelectorAll('#respondent-list .party-card');
    for (let i = 0; i < cards.length; i++) {
      const n = i + 1;
      const f = cards[i].querySelector('[name="respondent_first[]"]').value.trim();
      const l = cards[i].querySelector('[name="respondent_last[]"]').value.trim();
      if (!f || !l) { alert('Respondent #' + n + ': First and last name required.'); return false; }
    }
    return true;
  }

  // Resident step (Record)
  if (stepId === 'step-resident') {
    if (!document.querySelector('[name=resident_first]').value ||
        !document.querySelector('[name=resident_last]').value ||
        !document.querySelector('[name=resident_address]').value) {
      alert('Please complete all required resident fields.'); return false;
    }
    return true;
  }

  // Complaint incident step
  if (stepId === 'step-complaint-incident') {
    const dateVal = document.querySelector('#step-complaint-incident [name=when_incident]').value;
    const locVal  = document.querySelector('#step-complaint-incident [name=where_incident]').value;
    const descVal = document.querySelector('#step-complaint-incident [name=brief_case]').value;
    if (!dateVal) { alert('Incident date is required.'); return false; }
    if (!locVal)  { alert('Location is required.'); return false; }
    if (!descVal) { alert('Description is required.'); return false; }
    return true;
  }

  // Record incident step
  if (stepId === 'step-record-incident') {
    const incType = document.querySelector('[name=incident_type]').value;
    const dateVal = document.querySelector('[name=when_incident_rec]').value;
    const locVal  = document.querySelector('[name=where_incident_rec]').value;
    const descVal = document.querySelector('[name=brief_case_rec]').value;
    if (!incType)  { alert('Please select an incident type.'); return false; }
    if (!dateVal)  { alert('Incident date is required.'); return false; }
    if (!locVal)   { alert('Location is required.'); return false; }
    if (!descVal)  { alert('Description is required.'); return false; }
    return true;
  }

  return true;
}

// ── Party card helpers (CSP-safe: no innerHTML with expressions) ──────────
function el(tag, attrs, style) {
  const e = document.createElement(tag);
  if (attrs) Object.entries(attrs).forEach(([k,v]) => { if (k==='class') e.className=v; else e.setAttribute(k,v); });
  if (style) e.style.cssText = style;
  return e;
}
function lbl(text, style) {
  const l = el('label', {}, style || 'font-size:.75rem;font-weight:600;color:#64748b;display:block;margin-bottom:2px;');
  l.textContent = text;
  return l;
}
function inp(name, type, placeholder, val, style, extra) {
  const i = el('input', {type: type||'text', name: name, placeholder: placeholder||''},
    style || 'width:100%;padding:.45rem .6rem;border:1px solid #e2e8f0;border-radius:7px;font-size:.88rem;font-family:inherit;box-sizing:border-box;');
  i.className = 'party-input';
  if (val) i.value = val;
  if (extra) Object.entries(extra).forEach(([k,v]) => i.setAttribute(k,v));
  return i;
}
function fieldDiv(labelText, input) {
  const d = document.createElement('div');
  d.appendChild(lbl(labelText));
  d.appendChild(input);
  return d;
}

function makePartyCard(type, idx, data) {
  data = data || {};
  const isC = type === 'complainant';
  const accentColor = isC ? '#1d4ed8' : '#dc2626';
  const bgColor  = isC ? 'rgba(59,130,246,.04)' : 'rgba(239,68,68,.04)';
  const bdrColor = isC ? '#bfdbfe' : '#fecaca';

  const card = el('div', {'class':'party-card', 'data-type': type},
    'background:'+bgColor+';border:1px solid '+bdrColor+';border-radius:10px;padding:.9rem 1rem;margin-bottom:.65rem;');

  // Header row
  const head = el('div', {}, 'display:flex;align-items:center;justify-content:space-between;margin-bottom:.6rem;');
  const span = el('span', {'class':'party-label'},
    'font-size:.78rem;font-weight:700;color:'+accentColor+';text-transform:uppercase;letter-spacing:.06em;');
  const icon = el('i', {'class': isC ? 'fas fa-user' : 'fas fa-user-shield'});
  const numSpan = el('span', {'class':'party-num'});
  numSpan.textContent = String(idx + 1);
  span.appendChild(icon);
  span.appendChild(document.createTextNode(' ' + (isC ? 'Complainant' : 'Respondent') + ' '));
  span.appendChild(numSpan);

  const removeBtn = el('button', {'type':'button','class':'remove-party-btn'},
    'display:'+(idx===0?'none':'inline-flex')+';align-items:center;gap:.3rem;background:none;border:none;color:#ef4444;cursor:pointer;font-size:.8rem;font-weight:500;');
  const removeIcon = el('i', {'class':'fas fa-times-circle'});
  removeBtn.appendChild(removeIcon);
  removeBtn.appendChild(document.createTextNode(' Remove'));
  removeBtn.addEventListener('click', function() { removeParty(this); });

  head.appendChild(span);
  head.appendChild(removeBtn);
  card.appendChild(head);

  // Name row
  const nameRow = el('div', {}, 'display:grid;grid-template-columns:1fr 1fr 1fr;gap:.5rem;margin-bottom:.5rem;');
  const inpFirst  = inp(type+'_first[]',  'text', 'First name',  data.first);
  const inpMiddle = inp(type+'_middle[]', 'text', 'Optional',    data.middle);
  const inpLast   = inp(type+'_last[]',   'text', 'Last name',   data.last);
  inpFirst.setAttribute('maxlength', '40');
  inpMiddle.setAttribute('maxlength', '20');
  inpLast.setAttribute('maxlength', '20');
  [inpFirst, inpMiddle, inpLast].forEach(function(n, idx) {
    var limit = idx === 0 ? 40 : 20;
    n.addEventListener('input', function() {
      this.value = this.value.replace(/[0-9]/g, '').slice(0, limit);
    });
  });
  nameRow.appendChild(fieldDiv('First Name *', inpFirst));
  nameRow.appendChild(fieldDiv('Middle Name',  inpMiddle));
  nameRow.appendChild(fieldDiv('Last Name *',  inpLast));
  card.appendChild(nameRow);

  // Age + Address (complainant) or Address only (respondent)
  let addrInput;
  if (isC) {
    const ageRow = el('div', {}, 'display:grid;grid-template-columns:130px 1fr;gap:.5rem;margin-bottom:.5rem;');
    const inpAge = inp(type+'_age[]', 'number', 'Age', data.age, null, {min:'18',max:'130'});
    inpAge.addEventListener('input', function() { if (this.value.length > 3) this.value = this.value.slice(0,3); });
    addrInput = inp(type+'_address[]', 'text', 'Full address', data.address);
    addrInput.setAttribute('maxlength', '50');
    ageRow.appendChild(fieldDiv('Age * (18-130)', inpAge));
    ageRow.appendChild(fieldDiv('Address *', addrInput));
    card.appendChild(ageRow);
  } else {
    addrInput = inp(type+'_address[]', 'text', 'Full address', data.address);
    addrInput.setAttribute('maxlength', '50');
    card.appendChild(fieldDiv('Address', addrInput));
  }
  addrInput.classList.add('party-last-input');
  // Enter on address just lets the global handler advance the step
  addrInput.addEventListener('keydown', function(e) {
    if (e.key === 'Enter') { e.preventDefault(); }
  });

  return card;
}

function addParty(type, data) {
  const list = document.getElementById(type + '-list');
  const idx  = list.querySelectorAll('.party-card').length;
  const card = makePartyCard(type, idx, data);
  list.appendChild(card);
  renumberParties(type);
  // Focus first input of new card
  const first = card.querySelector('input');
  if (first) first.focus();
}

function removeParty(btn) {
  const card = btn.closest('.party-card');
  const type = card.dataset.type;
  card.remove();
  renumberParties(type);
}

function renumberParties(type) {
  document.querySelectorAll('#' + type + '-list .party-card').forEach((card, i) => {
    card.querySelector('.party-num').textContent = i + 1;
    const removeBtn = card.querySelector('.remove-party-btn');
    if (removeBtn) removeBtn.style.display = i === 0 ? 'none' : 'inline-flex';
  });
}

// Init first party cards when complainant/respondent step becomes visible
function initPartyStep(type) {
  const list = document.getElementById(type + '-list');
  if (list && list.querySelectorAll('.party-card').length === 0) {
    addParty(type);
  }
}

// Block numbers on resident name fields (Record flow)
[['resident_first',40],['resident_middle',20],['resident_last',20]].forEach(function(pair) {
  var inp = document.querySelector('[name="'+pair[0]+'"]');
  if (inp) inp.addEventListener('input', function() {
    this.value = this.value.replace(/[0-9]/g, '').slice(0, pair[1]);
  });
});

document.getElementById('add-complainant-btn').addEventListener('click', () => addParty('complainant'));
document.getElementById('add-respondent-btn').addEventListener('click', () => addParty('respondent'));

// ── Init — show step 0 with no flow yet (just show type step)
(function init() {
  // Hide all steps
  document.querySelectorAll('.eb-step').forEach(s => s.classList.remove('visible'));
  // Show type step
  document.getElementById('step-type').classList.add('visible');
  // Show complaint tabs by default (will switch when user picks)
  document.getElementById('tabs-complaint').style.display = 'flex';
  document.getElementById('tabs-record').style.display   = 'none';
  // Buttons
  prevBtn.style.display   = 'none';
  nextBtn.style.display   = '';
  submitBtn.style.display = 'none';
  counter.textContent     = 'Step 1 of 4';

  // When user picks type, update tab bar preview and counter
  document.querySelectorAll('input[name=disposition]').forEach(r => {
    r.addEventListener('change', () => {
      const flow = FLOWS[r.value];
      document.getElementById('tabs-complaint').style.display = r.value === 'Complaint' ? 'flex' : 'none';
      document.getElementById('tabs-record').style.display   = r.value === 'Record'   ? 'flex' : 'none';
      // Reset all tabs to step-0 active
      flow.tabs.forEach((tid, i) => {
        const t = document.getElementById(tid);
        if (!t) return;
        t.classList.toggle('active', i === 0);
        t.classList.remove('done');
      });
      counter.textContent = `Step 1 of ${flow.steps.length}`;
    });
  });
})();

nextBtn.addEventListener('click', () => {
  // On step 0, lock in the flow first
  if (cur === 0) {
    const picked = document.querySelector('input[name=disposition]:checked');
    if (!picked) { alert('Please select a record type.'); return; }
    currentFlow = FLOWS[picked.value];
  }
  if (!validate(cur)) return;
  cur++;
  showStep(cur);
});

prevBtn.addEventListener('click', () => {
  cur--;
  showStep(cur);
});

// ── Global Enter key → advance step (never raw-submit) ──────────────────
document.getElementById('caseForm').addEventListener('keydown', function(e) {
  if (e.key !== 'Enter') return;
  // Textarea: allow normal line breaks
  if (e.target.tagName === 'TEXTAREA') return;
  // Address autocomplete dropdown: let it handle its own Enter
  if (e.target.closest && e.target.closest('.addr-dropdown, .addr-suggestions, .autocomplete-results')) return;
  e.preventDefault();
  e.stopPropagation();
  const next = document.getElementById('nextBtn');
  const sub  = document.getElementById('submitBtn');
  if (next && next.offsetParent !== null && next.style.display !== 'none') {
    next.click();
  } else if (sub && sub.offsetParent !== null && sub.style.display !== 'none') {
    sub.click();
  }
}, true); // capture phase so it fires before any child handlers

// Block accidental native form submit (safety net)
document.getElementById('caseForm').addEventListener('submit', function(e) {
  const sub = document.getElementById('submitBtn');
  if (!sub || sub.style.display === 'none') e.preventDefault();
});
</script>
<?php include '_eb_footer.php'; ?>
</body>
</html>