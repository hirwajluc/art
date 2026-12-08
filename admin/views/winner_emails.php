<?php
// views/winner_emails.php
// Variables provided by index.php: $winnersByCategory, $certificateDir, $certificateCount, $csrfToken, $currentUser
//
// Emails go out only when the admin clicks "Send Emails" (or "Retry" on a failed email).
// Loading this page, selecting winners and previewing never send anything.

$totals = ['all' => 0, 'ready' => 0, 'sent' => 0, 'failed' => 0, 'blocked' => 0, 'cert_ok' => 0];
$winnersJson = [];
foreach ($winnersByCategory as $cat) {
    foreach ($cat['rows'] as $w) {
        $totals['all']++;
        if ($w['ready'])                                          { $totals['ready']++; }
        if ($w['status'] === 'sent')                              { $totals['sent']++; }
        if (in_array($w['status'], ['failed', 'interrupted'], true)) { $totals['failed']++; }
        if ($w['issues'] && $w['status'] !== 'sent')              { $totals['blocked']++; }
        if ($w['certificate']['status'] === 'ok')                 { $totals['cert_ok']++; }
        $winnersJson[$w['submission_id']] = WinnerNotification::publicWinner($w);
    }
}
$appDir     = realpath(dirname(__DIR__));
$certReal   = realpath($certificateDir);
$certLabel  = ($certReal && $appDir && strpos($certReal, $appDir . DIRECTORY_SEPARATOR) === 0)
    ? 'admin/' . substr($certReal, strlen($appDir) + 1)
    : $certificateDir;
$h = function ($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); };
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Winner Emails — GREATER Art Competition</title>
    <?php include 'views/includes/styles.php'; ?>
    <style>
        .we-header { display:flex; justify-content:space-between; align-items:flex-start; gap:16px; flex-wrap:wrap; margin-bottom:18px; }
        .we-header h1 { font-size:24px; font-weight:800; color:var(--dark); display:flex; align-items:center; gap:10px; }
        .we-header p { color:var(--gray); font-size:14px; margin-top:6px; max-width:760px; }

        .we-notice { display:flex; gap:12px; align-items:flex-start; background:#eef6ff; border:1px solid #cfe3ff; color:#1e3a5f; border-radius:10px; padding:14px 18px; font-size:14px; margin-bottom:22px; }
        .we-notice i { color:var(--primary); font-size:18px; margin-top:2px; }

        .we-stats { display:grid; grid-template-columns:repeat(auto-fit,minmax(150px,1fr)); gap:14px; margin-bottom:22px; }
        .we-stat { background:#fff; border-radius:12px; padding:16px 18px; box-shadow:0 3px 12px rgba(0,0,0,.07); border-left:4px solid var(--primary); }
        .we-stat .n { font-size:26px; font-weight:800; color:var(--dark); }
        .we-stat .l { font-size:12px; color:var(--gray); text-transform:uppercase; letter-spacing:.6px; font-weight:700; }
        .we-stat.ready { border-color:#1E90FF; } .we-stat.sent { border-color:#16a34a; }
        .we-stat.failed { border-color:#ef4444; } .we-stat.blocked { border-color:#f59e0b; }

        .we-panels { display:grid; grid-template-columns:1fr 1fr; gap:18px; margin-bottom:22px; }
        @media (max-width: 1000px) { .we-panels { grid-template-columns:1fr; } }
        .we-card { background:#fff; border-radius:12px; box-shadow:0 3px 12px rgba(0,0,0,.07); padding:18px 20px; }
        .we-card h3 { font-size:15px; font-weight:700; color:var(--dark); margin-bottom:10px; display:flex; align-items:center; gap:8px; }
        .we-card .help { font-size:12px; color:#6b7280; margin-top:6px; }
        .we-kv { font-size:13px; color:#374151; display:grid; grid-template-columns:110px 1fr; gap:6px 10px; }
        .we-kv b { color:#6b7280; font-weight:600; }
        .we-chips { display:flex; flex-wrap:wrap; gap:6px; margin-top:8px; min-height:4px; }
        .we-chip { background:#e8f0fe; color:#1e40af; border-radius:14px; padding:3px 10px; font-size:12px; font-weight:600; }
        .we-chip.bad { background:#fee2e2; color:#991b1b; }
        .we-upload { margin-top:12px; border-top:1px dashed #e5e7eb; padding-top:12px; display:none; }
        .we-upload.show { display:block; }
        .we-upload input[type=file] { font-size:13px; margin-bottom:8px; width:100%; }

        .we-toolbar { position:sticky; top:0; z-index:20; background:#fff; border-radius:12px; box-shadow:0 3px 12px rgba(0,0,0,.09); padding:12px 18px; margin-bottom:18px; display:flex; align-items:center; gap:16px; flex-wrap:wrap; }
        .we-toolbar label { display:flex; align-items:center; gap:8px; font-size:14px; font-weight:600; color:var(--dark); cursor:pointer; }
        .we-toolbar .count { font-size:13px; color:var(--gray); }
        .we-toolbar .spacer { flex:1; }
        .btn[disabled] { opacity:.5; cursor:not-allowed; transform:none; }
        .btn-send { background:#16a34a; color:#fff; font-weight:700; padding:10px 20px; font-size:15px; }
        .btn-light { background:#f3f4f6; color:#374151; }
        .btn-sm { padding:5px 10px; font-size:12px; }

        .we-progress { display:none; background:#fff; border-radius:12px; box-shadow:0 3px 12px rgba(0,0,0,.07); padding:14px 18px; margin-bottom:18px; }
        .we-progress.show { display:block; }
        .we-progress .bar { height:12px; background:#e5e7eb; border-radius:8px; overflow:hidden; margin-top:8px; }
        .we-progress .fill { height:100%; width:0; background:linear-gradient(90deg,#1E90FF,#16a34a); transition:width .3s ease; }
        .we-progress .txt { font-size:14px; font-weight:600; color:var(--dark); }

        .category-section { margin-bottom:34px; }
        .category-title { font-size:17px; font-weight:700; color:var(--primary); margin-bottom:12px; display:flex; align-items:center; gap:10px; padding-bottom:10px; border-bottom:2px solid #e8f0fe; flex-wrap:wrap; }
        .category-title .sub { font-weight:400; font-size:13px; color:var(--gray); }
        .category-title label { margin-left:auto; font-size:13px; font-weight:600; color:var(--dark); display:flex; gap:6px; align-items:center; cursor:pointer; }

        .we-table { width:100%; border-collapse:collapse; background:#fff; border-radius:12px; overflow:hidden; box-shadow:0 3px 12px rgba(0,0,0,.07); }
        .we-table th { background:#f8faff; font-size:11px; font-weight:700; color:var(--gray); text-transform:uppercase; letter-spacing:.6px; padding:11px 12px; text-align:left; border-bottom:1px solid #e5e7eb; }
        .we-table td { padding:12px; border-bottom:1px solid #f3f4f6; vertical-align:top; font-size:13.5px; color:var(--dark); }
        .we-table tr:last-child td { border-bottom:none; }
        .we-table tr.is-selected td { background:#f0f7ff; }
        .we-table input[type=checkbox] { width:17px; height:17px; cursor:pointer; }

        .rank-badge { width:32px; height:32px; border-radius:50%; display:inline-flex; align-items:center; justify-content:center; font-weight:800; font-size:13px; }
        .rank-1 { background:linear-gradient(135deg,#ffd700,#ffb300); color:#7a4e00; }
        .rank-2 { background:linear-gradient(135deg,#c0c0c0,#9e9e9e); color:#fff; }
        .rank-3 { background:linear-gradient(135deg,#cd7f32,#a0522d); color:#fff; }
        .rank-other { background:#e8f0fe; color:var(--primary); }
        .score { display:block; font-size:11px; color:#9ca3af; margin-top:4px; white-space:nowrap; }
        .code-badge { font-family:monospace; font-size:11px; font-weight:700; letter-spacing:1px; background:#f3f4f6; color:var(--gray); padding:2px 8px; border-radius:6px; }
        .muted { font-size:12px; color:#6b7280; margin-top:3px; }
        .email { overflow-wrap:anywhere; min-width:190px; }
        .warn { color:#b45309; font-size:12px; margin-top:4px; }
        .err  { color:#b91c1c; font-size:12px; margin-top:4px; }
        .cert-ok { color:#15803d; font-weight:600; text-decoration:none; white-space:nowrap; }
        .cert-ok:hover { text-decoration:underline; }
        .cert-bad { color:#b91c1c; font-weight:600; }

        .st { display:inline-flex; align-items:center; gap:6px; padding:3px 10px; border-radius:14px; font-size:11.5px; font-weight:700; text-transform:uppercase; letter-spacing:.4px; white-space:nowrap; }
        .st-ready { background:#e0efff; color:#1d4ed8; }
        .st-sent { background:#dcfce7; color:#166534; }
        .st-failed { background:#fee2e2; color:#991b1b; }
        .st-interrupted { background:#ffedd5; color:#9a3412; }
        .st-sending { background:#fef9c3; color:#854d0e; }
        .st-blocked { background:#f3f4f6; color:#4b5563; }
        .actions { display:flex; gap:6px; flex-wrap:wrap; }

        .pv { text-align:left; font-size:13.5px; }
        .pv .kv { display:grid; grid-template-columns:96px 1fr; gap:5px 10px; margin-bottom:12px; }
        .pv .kv b { color:#6b7280; font-weight:600; }
        .pv .kv span { word-break:break-all; }
        .pv-tabs { display:flex; gap:6px; margin-bottom:8px; }
        .pv-tab { border:1px solid #d1d5db; background:#fff; color:#374151; border-radius:16px; padding:5px 14px; font-size:12.5px; font-weight:600; cursor:pointer; }
        .pv-tab.active { background:var(--primary); border-color:var(--primary); color:#fff; }
        .pv-frame { display:block; width:100%; height:640px; border:1px solid #e5e7eb; border-radius:8px; background:#EEF3F8; }
        .pv pre { white-space:pre-wrap; word-wrap:break-word; font-family:Arial,Helvetica,sans-serif; font-size:14px; line-height:1.55; background:#f9fafb; border:1px solid #e5e7eb; border-radius:8px; padding:14px 16px; color:#111827; }
        .pv .att { display:flex; align-items:center; gap:10px; background:#f0fdf4; border:1px solid #bbf7d0; border-radius:8px; padding:10px 12px; margin-bottom:12px; }
        .pv .att.missing { background:#fef2f2; border-color:#fecaca; }
        .pv ul { margin:6px 0 0 18px; }
        .res-list { text-align:left; font-size:13px; max-height:40vh; overflow:auto; }
        .res-list li { margin:4px 0 4px 18px; }
    </style>
</head>
<body>
<div class="admin-container">
    <?php include 'views/includes/sidebar.php'; ?>
    <main class="main-content">
        <?php include 'views/includes/topbar.php'; ?>

        <div class="we-header">
            <div>
                <h1><i class="fas fa-envelope-open-text" style="color:var(--primary);"></i> Winner Congratulation Emails</h1>
                <p>Top <?php echo (int)WinnerNotification::TOP_N; ?> winners of each category, ranked as on the
                   <a href="?page=winners">Approved Winners</a> page (jury average score; equal scores are ordered by competition code).
                   Each email uses the approved text and carries the winner's certificate as a PDF attachment.</p>
            </div>
        </div>

        <div class="we-notice">
            <i class="fas fa-shield-alt"></i>
            <div>Nothing is sent automatically. Emails are sent only when you click <strong>Send Emails</strong> and confirm.
                 An email that was sent is never sent again; a failed one is sent again only if you click <strong>Retry</strong>.</div>
        </div>

        <div class="we-stats">
            <div class="we-stat"><div class="n"><?php echo $totals['all']; ?></div><div class="l">Winners</div></div>
            <div class="we-stat ready"><div class="n" id="statReady"><?php echo $totals['ready']; ?></div><div class="l">Ready to send</div></div>
            <div class="we-stat sent"><div class="n" id="statSent"><?php echo $totals['sent']; ?></div><div class="l">Sent</div></div>
            <div class="we-stat failed"><div class="n" id="statFailed"><?php echo $totals['failed']; ?></div><div class="l">Failed</div></div>
            <div class="we-stat blocked"><div class="n"><?php echo $totals['blocked']; ?></div><div class="l">Need attention</div></div>
        </div>

        <div class="we-panels">
            <div class="we-card">
                <h3><i class="fas fa-users"></i> CC addresses</h3>
                <input type="text" id="ccInput" class="form-input" placeholder="e.g. coordinator@example.org, office@example.org" autocomplete="off">
                <div class="we-chips" id="ccChips"></div>
                <div class="help">Optional. Separate several addresses with commas. Every email you send now is copied to these addresses
                     (up to <?php echo (int)WinnerNotification::MAX_CC; ?>).</div>
            </div>

            <div class="we-card">
                <h3><i class="fas fa-paperclip"></i> Email and certificates</h3>
                <div class="we-kv">
                    <b>Subject</b><span><?php echo $h(WinnerNotification::SUBJECT); ?></span>
                    <b>Attachment</b><span>The winner's certificate PDF, matched by category, place and name</span>
                    <b>Certificates</b><span><?php echo (int)$totals['cert_ok']; ?> of <?php echo (int)$totals['all']; ?> winners matched
                        · <?php echo (int)$certificateCount; ?> certificate file<?php echo $certificateCount === 1 ? '' : 's'; ?> in <code><?php echo $h($certLabel); ?></code></span>
                </div>
                <button type="button" class="btn btn-light btn-sm" style="margin-top:10px;" onclick="document.getElementById('uploadBox').classList.toggle('show')">
                    <i class="fas fa-upload"></i> Upload certificates
                </button>
                <div class="we-upload" id="uploadBox">
                    <form id="uploadForm">
                        <input type="file" name="certificates[]" id="uploadFiles" accept="application/pdf,.pdf" multiple>
                        <label style="display:flex; gap:6px; align-items:center; font-size:13px; margin-bottom:8px;">
                            <input type="checkbox" name="replace" value="1"> Replace files with the same name
                        </label>
                        <button type="submit" class="btn btn-primary btn-sm"><i class="fas fa-cloud-upload-alt"></i> Upload</button>
                    </form>
                    <div class="help">Upload the existing certificate PDFs as they are (file names like
                        <code>GREATER_Certificate_CatA_Photography-and-Paint_1st-Place_Name.pdf</code>). They are stored in a folder
                        that is closed to the public and shown only to admins.</div>
                </div>
            </div>
        </div>

        <div class="we-toolbar">
            <label><input type="checkbox" id="selectAll"> Select all ready winners</label>
            <span class="count" id="selCount">0 selected</span>
            <span class="spacer"></span>
            <button type="button" class="btn btn-send" id="btnSend" disabled><i class="fas fa-paper-plane"></i> Send Emails</button>
        </div>

        <div class="we-progress" id="progressBox">
            <div class="txt" id="progressText">Sending…</div>
            <div class="bar"><div class="fill" id="progressFill"></div></div>
        </div>

        <?php foreach ($winnersByCategory as $catKey => $cat): ?>
        <div class="category-section">
            <div class="category-title">
                <i class="fas fa-<?php echo $catKey === 'photography_paint' ? 'image' : 'film'; ?>"></i>
                <?php echo $h($cat['label']); ?>
                <span class="sub">· named “<?php echo $h($cat['email_label']); ?>” in the email, as on the certificates</span>
                <?php if (!empty($cat['rows'])): ?>
                <label><input type="checkbox" class="select-cat" data-cat="<?php echo $h($catKey); ?>"> Select ready in this category</label>
                <?php endif; ?>
            </div>

            <?php if (empty($cat['rows'])): ?>
                <div class="we-card" style="text-align:center; color:var(--gray);">No approved submissions in this category yet.</div>
            <?php else: ?>
            <table class="we-table">
                <thead>
                    <tr>
                        <th style="width:34px;"></th>
                        <th style="width:70px;">Place</th>
                        <th>Winner</th>
                        <th>Artwork title</th>
                        <th>Email</th>
                        <th style="width:150px;">Certificate</th>
                        <th style="width:190px;">Status</th>
                        <th style="width:150px;">Actions</th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($cat['rows'] as $w):
                    $p = $w['place'];
                    $rankClass = $p === 1 ? 'rank-1' : ($p === 2 ? 'rank-2' : ($p === 3 ? 'rank-3' : 'rank-other'));
                    $sameName  = ($w['registered_name'] === $w['full_name']);
                ?>
                <tr id="row-<?php echo (int)$w['submission_id']; ?>" data-id="<?php echo (int)$w['submission_id']; ?>" data-cat="<?php echo $h($catKey); ?>">
                    <td><input type="checkbox" class="we-select" value="<?php echo (int)$w['submission_id']; ?>" disabled></td>
                    <td>
                        <span class="rank-badge <?php echo $rankClass; ?>"><?php echo $h($w['place_label']); ?></span>
                        <span class="score"><?php echo $w['avg_score'] !== null ? $h($w['avg_score']) . ' avg' : 'not scored'; ?></span>
                    </td>
                    <td>
                        <strong><?php echo $h($w['full_name']); ?></strong>
                        <?php if (!$sameName): ?>
                            <div class="muted">Registered as: <?php echo $h($w['registered_name']); ?></div>
                        <?php endif; ?>
                        <div class="muted"><span class="code-badge"><?php echo $h($w['competition_code']); ?></span></div>
                    </td>
                    <td>
                        <a href="?page=submission_detail&id=<?php echo (int)$w['submission_id']; ?>" style="color:var(--dark); text-decoration:none; font-weight:600;">
                            <?php echo $h($w['art_topic']); ?>
                        </a>
                    </td>
                    <td class="email">
                        <?php echo $w['email'] !== '' ? $h($w['email']) : '<span class="err">missing</span>'; ?>
                        <?php if ($w['email'] !== '' && !$w['email_valid']): ?><div class="err">not a valid address</div><?php endif; ?>
                    </td>
                    <td>
                        <?php if ($w['certificate']['status'] === 'ok'): ?>
                            <a class="cert-ok" href="?page=winner_certificate&id=<?php echo (int)$w['submission_id']; ?>" target="_blank" rel="noopener"
                               title="<?php echo $h($w['certificate']['file']); ?>">
                                <i class="fas fa-file-pdf"></i> View PDF
                            </a>
                            <div class="muted"><?php echo $h(number_format($w['certificate']['size'] / 1024, 0)); ?> KB · matched</div>
                        <?php else: ?>
                            <span class="cert-bad"><i class="fas fa-exclamation-triangle"></i> Not matched</span>
                            <div class="err"><?php echo $h($w['certificate']['message']); ?></div>
                        <?php endif; ?>
                    </td>
                    <td class="status-cell"></td>
                    <td class="actions-cell"></td>
                </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            <?php endif; ?>
        </div>
        <?php endforeach; ?>
    </main>
</div>

<script>
(function () {
    const CSRF    = <?php echo json_encode($csrfToken); ?>;
    const API     = '?page=winner_emails_api&action=';
    const MAX_CC  = <?php echo (int)WinnerNotification::MAX_CC; ?>;
    const WINNERS = <?php echo json_encode((object)$winnersJson, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
    const CC_KEY  = 'greater_winner_emails_cc';
    let busy = false;

    const $  = (sel, el) => (el || document).querySelector(sel);
    const $$ = (sel, el) => Array.from((el || document).querySelectorAll(sel));
    const esc = s => String(s == null ? '' : s).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;').replace(/'/g,'&#39;');

    // ── CC addresses ────────────────────────────────────────────────────────
    const EMAIL_RE = /^[^\s@,;<>"]+@[^\s@,;<>"]+\.[^\s@,;<>"]+$/;
    function parseCc() {
        const parts = $('#ccInput').value.split(/[\s,;]+/).map(s => s.trim()).filter(Boolean);
        const valid = [], invalid = [], seen = {};
        parts.forEach(p => {
            if (!EMAIL_RE.test(p)) { invalid.push(p); return; }
            const k = p.toLowerCase();
            if (!seen[k]) { seen[k] = 1; valid.push(p); }
        });
        if (valid.length > MAX_CC) invalid.push('more than ' + MAX_CC + ' addresses');
        return { valid, invalid };
    }
    function renderCc() {
        const { valid, invalid } = parseCc();
        $('#ccChips').innerHTML =
            valid.map(a => '<span class="we-chip"><i class="fas fa-check"></i> ' + esc(a) + '</span>').join('') +
            invalid.map(a => '<span class="we-chip bad"><i class="fas fa-times"></i> ' + esc(a) + '</span>').join('');
        try { sessionStorage.setItem(CC_KEY, $('#ccInput').value); } catch (e) {}
    }
    try { $('#ccInput').value = sessionStorage.getItem(CC_KEY) || ''; } catch (e) {}
    $('#ccInput').addEventListener('input', renderCc);
    renderCc();

    // ── Rows ────────────────────────────────────────────────────────────────
    function statusHtml(w) {
        const when = w.sent_at || w.last_attempt_at || '';
        switch (w.status) {
            case 'sent':
                return '<span class="st st-sent"><i class="fas fa-check-circle"></i> Sent</span>' +
                       '<div class="muted">' + esc(w.sent_at) + (w.sent_by_name ? ' · ' + esc(w.sent_by_name) : '') + '</div>' +
                       (w.cc_emails ? '<div class="muted">CC: ' + esc(w.cc_emails) + '</div>' : '') +
                       (w.notes || []).map(n => '<div class="warn">' + esc(n) + '</div>').join('');
            case 'failed':
                return '<span class="st st-failed"><i class="fas fa-times-circle"></i> Failed</span>' +
                       '<div class="err">' + esc(w.last_error || 'Unknown error') + '</div>' +
                       '<div class="muted">' + esc(when) + ' · attempt ' + esc(w.attempts) + '</div>';
            case 'interrupted':
                return '<span class="st st-interrupted"><i class="fas fa-question-circle"></i> Interrupted</span>' +
                       '<div class="warn">Sending stopped before it finished; the email may or may not have been delivered.</div>' +
                       '<div class="muted">' + esc(when) + '</div>';
            case 'sending':
                return '<span class="st st-sending"><i class="fas fa-spinner fa-spin"></i> Sending…</span>';
            default:
                if (w.issues && w.issues.length) {
                    return '<span class="st st-blocked"><i class="fas fa-ban"></i> Cannot send</span>' +
                           w.issues.map(i => '<div class="warn">' + esc(i) + '</div>').join('');
                }
                return '<span class="st st-ready"><i class="fas fa-circle"></i> Not sent</span>';
        }
    }

    function renderRow(id) {
        const w = WINNERS[id], tr = document.getElementById('row-' + id);
        if (!w || !tr) return;
        $('.status-cell', tr).innerHTML = statusHtml(w);
        let actions = '<button type="button" class="btn btn-light btn-sm" data-preview="' + id + '"><i class="fas fa-eye"></i> Preview</button>';
        if (w.retryable) {
            actions += '<button type="button" class="btn btn-danger btn-sm" data-retry="' + id + '"><i class="fas fa-redo"></i> Retry</button>';
        }
        $('.actions-cell', tr).innerHTML = actions;
        const cb = $('.we-select', tr);
        cb.disabled = !w.ready || busy;
        if (!w.ready) cb.checked = false;
        tr.classList.toggle('is-selected', cb.checked);
    }

    function selectedIds() {
        return $$('.we-select').filter(cb => cb.checked && !cb.disabled).map(cb => cb.value);
    }

    function refreshToolbar() {
        const ids = selectedIds();
        $('#selCount').textContent = ids.length + ' selected';
        $('#btnSend').disabled = busy || ids.length === 0;
        const enabled = $$('.we-select').filter(cb => !cb.disabled);
        $('#selectAll').checked = enabled.length > 0 && enabled.every(cb => cb.checked);
        $('#selectAll').disabled = busy || enabled.length === 0;
        $$('.select-cat').forEach(c => {
            const boxes = $$('tr[data-cat="' + c.dataset.cat + '"] .we-select').filter(cb => !cb.disabled);
            c.checked = boxes.length > 0 && boxes.every(cb => cb.checked);
            c.disabled = busy || boxes.length === 0;
        });
        $$('.we-select').forEach(cb => cb.closest('tr').classList.toggle('is-selected', cb.checked));

        const all = Object.values(WINNERS);
        $('#statReady').textContent  = all.filter(w => w.ready).length;
        $('#statSent').textContent   = all.filter(w => w.status === 'sent').length;
        $('#statFailed').textContent = all.filter(w => w.status === 'failed' || w.status === 'interrupted').length;
    }

    Object.keys(WINNERS).forEach(renderRow);
    refreshToolbar();

    document.addEventListener('change', e => {
        if (e.target.classList.contains('we-select')) refreshToolbar();
        if (e.target.id === 'selectAll') {
            $$('.we-select').filter(cb => !cb.disabled).forEach(cb => { cb.checked = e.target.checked; });
            refreshToolbar();
        }
        if (e.target.classList.contains('select-cat')) {
            $$('tr[data-cat="' + e.target.dataset.cat + '"] .we-select').filter(cb => !cb.disabled)
                .forEach(cb => { cb.checked = e.target.checked; });
            refreshToolbar();
        }
    });

    // ── Server calls ────────────────────────────────────────────────────────
    async function api(action, payload) {
        const resp = await fetch(API + action, {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': CSRF },
            body: JSON.stringify(payload),
        });
        let data;
        try { data = await resp.json(); }
        catch (e) {
            throw new Error(resp.redirected ? 'Your login session has ended. Log in again, then reload this page.'
                                            : 'Unexpected server response (HTTP ' + resp.status + ').');
        }
        return data;
    }

    function setBusy(on) {
        busy = on;
        Object.keys(WINNERS).forEach(renderRow);
        $$('[data-preview],[data-retry]').forEach(b => { b.disabled = on; });
        $('#ccInput').disabled = on;
        refreshToolbar();
    }

    function setProgress(done, total, label) {
        $('#progressBox').classList.add('show');
        $('#progressFill').style.width = (total ? Math.round(done * 100 / total) : 0) + '%';
        $('#progressText').textContent = label;
    }

    window.addEventListener('beforeunload', e => { if (busy) { e.preventDefault(); e.returnValue = ''; } });

    // ── Preview ─────────────────────────────────────────────────────────────
    async function preview(id) {
        const { valid } = parseCc();
        let d;
        try { d = await api('preview', { submission_id: Number(id), cc: valid }); }
        catch (e) { return swalAlert('Preview failed', e.message, 'error'); }
        if (!d.success) return swalAlert('Preview failed', d.message || 'Unknown error', 'error');

        const att = d.attachment
            ? '<div class="att"><i class="fas fa-file-pdf" style="color:#dc2626;font-size:22px;"></i><div><strong>' + esc(d.attachment.file) +
              '</strong><div class="muted">' + Math.round(d.attachment.size / 1024) + ' KB · PDF · ' +
              '<a href="?page=winner_certificate&id=' + encodeURIComponent(id) + '" target="_blank" rel="noopener">Open the certificate</a></div></div></div>'
            : '<div class="att missing"><i class="fas fa-exclamation-triangle" style="color:#dc2626;"></i> No certificate matched — this email cannot be sent.</div>';
        const issues = (d.issues && d.issues.length)
            ? '<div class="err" style="margin-bottom:10px;"><strong>Cannot send yet:</strong><ul>' + d.issues.map(i => '<li>' + esc(i) + '</li>').join('') + '</ul></div>' : '';
        const ccBad = (d.cc_errors && d.cc_errors.length)
            ? '<div class="err">Ignored (not valid): ' + esc(d.cc_errors.join(', ')) + '</div>' : '';

        Swal.fire({
            title: 'Email preview',
            width: 780,
            confirmButtonColor: SWAL_PRIMARY,
            confirmButtonText: 'Close',
            html: '<div class="pv">' + issues +
                  '<div class="kv"><b>From</b><span>' + esc(d.from) + '</span>' +
                  '<b>Reply-To</b><span>' + esc(d.reply_to) + '</span>' +
                  '<b>To</b><span>' + esc(d.to) + '</span>' +
                  '<b>CC</b><span>' + (d.cc.length ? esc(d.cc.join(', ')) : '<i style="color:#9ca3af">none</i>') + ccBad + '</span>' +
                  '<b>Subject</b><span><strong>' + esc(d.subject) + '</strong></span></div>' +
                  att +
                  '<div class="pv-tabs"><button type="button" class="pv-tab active" data-view="html">Formatted email</button>' +
                  '<button type="button" class="pv-tab" data-view="text">Plain-text version</button></div>' +
                  // Sandboxed frame: the email's HTML is shown as recipients see it; no scripts can run in it.
                  '<iframe class="pv-frame" sandbox="allow-same-origin" title="Formatted email"></iframe>' +
                  '<pre style="display:none">' + esc(d.body) + '</pre></div>',
            didOpen: popup => {
                const frame = popup.querySelector('.pv-frame'), pre = popup.querySelector('.pv pre');
                frame.addEventListener('load', () => {
                    try { frame.style.height = frame.contentDocument.documentElement.scrollHeight + 'px'; } catch (e) {}
                });
                frame.srcdoc = d.html;
                popup.querySelectorAll('.pv-tab').forEach(t => t.addEventListener('click', () => {
                    popup.querySelectorAll('.pv-tab').forEach(x => x.classList.toggle('active', x === t));
                    frame.style.display = t.dataset.view === 'html' ? 'block' : 'none';
                    pre.style.display   = t.dataset.view === 'text' ? 'block' : 'none';
                }));
            },
        });
    }

    // ── Send ────────────────────────────────────────────────────────────────
    async function sendOne(id, cc, retry) {
        const w = WINNERS[id];
        const payload = {
            submission_id: Number(id), cc: cc, retry: !!retry,
            expect: { place: String(w.place), email: w.email, certificate_file: w.certificate_file || '' },
        };
        WINNERS[id] = Object.assign({}, w, { status: 'sending' });
        renderRow(id);
        try {
            const d = await api('send', payload);
            WINNERS[id] = d.winner ? d.winner : w;
            renderRow(id);
            return d;
        } catch (e) {
            WINNERS[id] = w;
            renderRow(id);
            return { success: false, code: 'network', message: e.message };
        }
    }

    $('#btnSend').addEventListener('click', async () => {
        const ids = selectedIds();
        if (!ids.length || busy) return;
        const { valid: cc, invalid } = parseCc();
        if (invalid.length) {
            return swalAlert('Check the CC addresses', 'These are not valid: ' + invalid.join(', '), 'error');
        }

        const list = ids.map(id => {
            const w = WINNERS[id];
            return '<li>' + esc(w.place_label) + ' · ' + esc(w.full_name) + ' — ' + esc(w.email) + '</li>';
        }).join('');
        const ok = await Swal.fire({
            title: 'Send ' + ids.length + ' email' + (ids.length === 1 ? '' : 's') + '?',
            icon: 'question',
            width: 640,
            html: '<div class="res-list"><ul>' + list + '</ul></div>' +
                  '<p style="margin-top:10px;font-size:13px;">CC: ' + (cc.length ? esc(cc.join(', ')) : 'none') + '</p>' +
                  '<p style="font-size:13px;color:#6b7280;">Each winner receives the congratulation email with their certificate attached. This cannot be undone.</p>',
            showCancelButton: true,
            confirmButtonText: 'Yes, send now',
            cancelButtonText: 'Cancel',
            confirmButtonColor: '#16a34a',
            cancelButtonColor: '#6b7280',
            reverseButtons: true,
        });
        if (!ok.isConfirmed) return;

        setBusy(true);
        const results = { sent: [], failed: [], skipped: [] };
        let stopped = '';
        for (let i = 0; i < ids.length; i++) {
            const w = WINNERS[ids[i]];
            setProgress(i, ids.length, 'Sending ' + (i + 1) + ' of ' + ids.length + ': ' + w.full_name + '…');
            const d = await sendOne(ids[i], cc, false);
            const label = w.place_label + ' · ' + w.full_name;
            if (d.success) {
                results.sent.push(label);
            } else if (['already_sent', 'in_progress', 'needs_retry', 'stale_page', 'not_ready', 'not_winner'].indexOf(d.code) !== -1) {
                results.skipped.push(label + ': ' + d.message);
            } else {
                results.failed.push(label + ': ' + d.message);
            }
            if (d.code === 'csrf' || d.code === 'network') { stopped = d.message; break; }
        }
        setProgress(ids.length, ids.length, 'Finished: ' + results.sent.length + ' sent, ' + results.failed.length + ' failed' +
                    (results.skipped.length ? ', ' + results.skipped.length + ' skipped' : '') + '.');
        setBusy(false);

        const section = (title, items, cls) => items.length
            ? '<p style="margin-top:10px;"><strong>' + title + '</strong></p><ul class="' + cls + '">' + items.map(t => '<li>' + esc(t) + '</li>').join('') + '</ul>' : '';
        Swal.fire({
            icon: results.failed.length || stopped ? 'error' : (results.skipped.length ? 'warning' : 'success'),
            title: results.sent.length + ' sent, ' + results.failed.length + ' failed',
            width: 640,
            confirmButtonColor: SWAL_PRIMARY,
            html: '<div class="res-list">' +
                  (stopped ? '<p class="err">Stopped: ' + esc(stopped) + '</p>' : '') +
                  section('Sent', results.sent, '') +
                  section('Failed — use Retry on the row to try again', results.failed, 'err') +
                  section('Not sent', results.skipped, 'warn') + '</div>',
        });
    });

    // ── Retry (failed or interrupted only) ──────────────────────────────────
    async function retry(id) {
        const w = WINNERS[id];
        const { valid: cc, invalid } = parseCc();
        if (invalid.length) {
            return swalAlert('Check the CC addresses', 'These are not valid: ' + invalid.join(', '), 'error');
        }
        const ok = await Swal.fire({
            title: 'Retry this email?',
            icon: 'warning',
            html: '<p>' + esc(w.place_label) + ' · <strong>' + esc(w.full_name) + '</strong><br>' + esc(w.email) + '</p>' +
                  (w.status === 'interrupted'
                      ? '<p class="warn" style="margin-top:8px;">The last attempt was interrupted. It may already have been delivered — check with the winner if you can.</p>' : '') +
                  '<p style="margin-top:8px;font-size:13px;">CC: ' + (cc.length ? esc(cc.join(', ')) : 'none') + '</p>',
            showCancelButton: true,
            confirmButtonText: 'Yes, retry',
            cancelButtonText: 'Cancel',
            confirmButtonColor: SWAL_DANGER,
            cancelButtonColor: '#6b7280',
            reverseButtons: true,
        });
        if (!ok.isConfirmed) return;
        setBusy(true);
        setProgress(0, 1, 'Retrying: ' + w.full_name + '…');
        const d = await sendOne(id, cc, true);
        setProgress(1, 1, d.success ? 'Sent to ' + w.full_name + '.' : 'Retry failed.');
        setBusy(false);
        if (d.success) swalToast('Email sent to ' + w.full_name);
        else swalAlert('Not sent', d.message || 'Unknown error', 'error');
    }

    document.addEventListener('click', e => {
        const p = e.target.closest('[data-preview]');
        if (p && !busy) return preview(p.dataset.preview);
        const r = e.target.closest('[data-retry]');
        if (r && !busy) return retry(r.dataset.retry);
    });

    // ── Upload certificates ─────────────────────────────────────────────────
    // One file per request, so each request stays under the server's upload size limits.
    $('#uploadForm').addEventListener('submit', async e => {
        e.preventDefault();
        if (busy) return;
        const files = Array.from($('#uploadFiles').files);
        if (!files.length) return swalAlert('No files chosen', 'Choose the certificate PDF files first.', 'info');
        const replace = e.target.elements.replace.checked;
        const results = [];
        setBusy(true);
        for (let i = 0; i < files.length; i++) {
            setProgress(i, files.length, 'Uploading ' + (i + 1) + ' of ' + files.length + ': ' + files[i].name);
            const fd = new FormData();
            fd.append('certificates[]', files[i], files[i].name);
            if (replace) fd.append('replace', '1');
            fd.append('csrf_token', CSRF);
            try {
                const resp = await fetch(API + 'upload', { method: 'POST', credentials: 'same-origin', body: fd });
                const d = await resp.json();
                if (d.success) results.push(...d.results);
                else results.push({ file: files[i].name, ok: false, message: d.message || 'Upload failed' });
            } catch (err) {
                results.push({ file: files[i].name, ok: false, message: 'Unexpected server response (the file may be larger than the server accepts)' });
            }
        }
        const okN = results.filter(r => r.ok).length;
        setProgress(files.length, files.length, 'Upload finished: ' + okN + ' of ' + files.length + ' saved.');
        setBusy(false);
        await Swal.fire({
            icon: okN === results.length ? 'success' : 'warning',
            title: okN + ' of ' + results.length + ' uploaded',
            width: 680,
            confirmButtonColor: SWAL_PRIMARY,
            html: '<ul class="res-list">' + results.map(r =>
                '<li class="' + (r.ok ? '' : 'err') + '">' + esc(r.file) + ' — ' + esc(r.message) + '</li>').join('') + '</ul>',
        });
        location.reload();
    });
})();
</script>
</body>
</html>
