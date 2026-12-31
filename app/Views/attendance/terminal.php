<?php
/**
 * QR Scan Terminal View
 * Document 2 Page 2, 9, 10 & Kavindu Role Guide:
 * - Real-time QR / Barcode Scan Terminal
 * - 5-Second Loud Alert Sound on Deactivated Account
 * - Modal Display: Account Deactivated Alert
 * - Marked with RED FLAG in Database
 */

$classes = $classes ?? [];
?>

<div class="page-header">
    <div>
        <h1 class="page-header__title"><?= te('QR Scan Entrance Terminal') ?></h1>
        <p class="text-sm text-muted"><?= te('Automated student gate & classroom attendance scanner') ?></p>
    </div>
    <div class="page-header__actions">
        <a href="<?= BASE_URL ?>/attendance" class="btn btn--ghost">
            &larr; <?= te('View Attendance Sheet') ?>
        </a>
    </div>
</div>

<style>
/* Scanner on the left, today's log on the right; stacked on a phone or
   small tablet, where a fixed 380px column ran off the screen. */
#terminalLayout > * { min-width: 0; }
@media (max-width: 900px) { #terminalLayout { grid-template-columns: minmax(0, 1fr) !important; } }
</style>
<div style="display:grid; grid-template-columns: 1fr 380px; gap:1.5rem;" id="terminalLayout">
    <!-- LEFT: SCANNER INTERFACE -->
    <div>
        <!-- Class Selector & Status Bar -->
        <div class="card mb-3" style="background:var(--surface); border:1px solid var(--border);">
            <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:1rem;">
                <div style="flex:1; min-width:240px;">
                    <label class="form-label text-xs" for="terminalClassSelector"><?= te('Active Classroom / Session:') ?></label>
                    <select id="terminalClassSelector" class="form-control form-control--sm">
                        <option value=""><?= te('-- All Active Classes / Entrance Gate --') ?></option>
                        <?php foreach ($classes as $c): ?>
                            <option value="<?= (int) $c['id'] ?>">
                                <?= te($c['class_name'] ?? '') ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="d-flex items-center gap-1">
                    <span id="scannerStatusBadge" class="badge badge--success" style="padding:0.4rem 0.8rem; font-size:0.8rem;">
                        &#9679; <?= te('Terminal Ready') ?>
                    </span>
                    <button type="button" class="btn btn--ghost btn--sm" id="testAudioBtn" onclick="testAlertAudio()" title="<?= te('Test 5s Loud Alert Sound') ?>">
                        &#128266; <?= te('Test Siren') ?>
                    </button>
                </div>
            </div>
        </div>

        <!-- Scanner Card -->
        <div class="card mb-3" style="text-align:center; padding:2rem 1.5rem; position:relative; overflow:hidden;">
            <!-- Barcode / Manual Input Bar -->
            <div style="max-width:540px; margin:0 auto 1.5rem auto;">
                <form id="scanInputForm" onsubmit="handleManualSubmit(event)">
                    <div style="display:flex; gap:0.5rem;">
                        <input 
                            type="text" 
                            id="scanInput" 
                            class="form-control" 
                            placeholder="<?= te('Scan QR Card or Enter Student ID (e.g. STU20260001)...') ?>" 
                            autofocus 
                            autocomplete="off"
                            style="font-size:1.1rem; font-family:monospace; padding:0.75rem 1rem;"
                        >
                        <button type="submit" class="btn btn--primary" style="padding:0 1.5rem; font-weight:700;">
                            <?= te('Verify') ?>
                        </button>
                    </div>
                </form>
                <div class="form-hint text-xs mt-1" style="color:var(--text-muted);">
                    <?= te('Scanner hardware will automatically trigger on barcode / QR swipe.') ?>
                    <strong id="scannerReady" style="margin-left:.4rem;"></strong>
                </div>
            </div>

            <!-- Virtual Scanner Target Graphic -->
            <div id="scannerTargetBox" style="width:260px; height:260px; margin:0 auto; border:3px dashed var(--primary); border-radius:16px; display:flex; flex-direction:column; align-items:center; justify-content:center; background:var(--surface-sunken); transition:all 0.3s ease;">
                <div style="font-size:3rem; margin-bottom:0.5rem;">&#128247;</div>
                <strong style="color:var(--text); font-size:0.95rem;"><?= te('Present QR Code') ?></strong>
                <span class="text-xs text-muted mt-1"><?= te('Ready for input') ?></span>
            </div>

            <?php /*
             * The camera, for a desk with no scanner gun. It is off
             * until someone turns it on -- a terminal that opens its
             * own camera every morning is a camera nobody asked for --
             * and the picture never leaves the browser: a frame is
             * read, the number is taken out of it, the frame is
             * dropped. Only the number is sent, the same one the
             * keyboard sends.
             */ ?>
            <div style="margin-top:1rem;">
                <button type="button" class="btn btn--ghost btn--sm" id="cameraToggle">
                    &#128247; <?= te('Use the camera instead') ?>
                </button>
                <div class="text-xs text-muted mt-1" id="cameraNote" style="display:none;"></div>
            </div>

            <div id="cameraBox" style="display:none; max-width:360px; margin:1rem auto 0 auto;">
                <video id="cameraFeed" playsinline muted
                       style="width:100%; border-radius:16px; background:#000; aspect-ratio:1; object-fit:cover;"></video>
                <div class="text-xs text-muted mt-1"><?= te('Hold the card inside the picture.') ?></div>
            </div>

            <!-- Last Scanned Result Overlay Card -->
            <div id="scanResultCard" style="display:none; max-width:480px; margin:1.5rem auto 0 auto; padding:1.25rem; border-radius:12px; animation:slideUp 0.3s ease;">
                <div style="display:flex; align-items:center; gap:1rem; text-align:left;">
                    <div id="resPhoto" style="width:64px; height:64px; border-radius:50%; background:#e2e8f0; color:#0F172A; display:flex; align-items:center; justify-content:center; font-size:1.5rem; font-weight:700; flex-shrink:0; overflow:hidden;">
                        S
                    </div>
                    <div style="flex:1;">
                        <div id="resStatusBadge" class="badge mb-1"></div>
                        <h3 id="resName" style="margin:0 0 0.2rem 0; font-size:1.15rem;"></h3>
                        <div id="resId" style="font-family:monospace; font-weight:700; font-size:0.875rem; color:var(--primary);">STU20260001</div>
                        <div id="resMsg" class="text-xs text-muted mt-1"></div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- RIGHT: LIVE SCAN LOGS PANEL -->
    <div class="card" style="display:flex; flex-direction:column; height:fit-content; max-height:650px;">
        <div class="d-flex justify-between items-center mb-2 pb-2" style="border-bottom:1px solid var(--border);">
            <h3 style="margin:0; font-size:1rem;"><?= te('Live Terminal Feed') ?></h3>
            <span class="text-xs text-muted" id="feedCount">0 <?= te('Scans') ?></span>
        </div>

        <div id="terminalFeedList" style="overflow-y:auto; display:flex; flex-direction:column; gap:0.6rem; padding-right:0.25rem; flex:1;">
            <div class="empty-state" id="emptyFeedState" style="padding:2rem 1rem;">
                <div class="empty-state__icon">&#128225;</div>
                <div class="empty-state__title" style="font-size:0.9rem;"><?= te('Waiting for scans...') ?></div>
                <div class="empty-state__text text-xs"><?= te('Student attendance scans will appear here live.') ?></div>
            </div>
        </div>
    </div>
</div>

<!-- ======================================================== -->
<!-- DEACTIVATED ACCOUNT RED ALERT MODAL (Document 2 Page 2, 9) -->
<!-- ======================================================== -->
<!-- Fee reminder. Amber, not red: the student has been checked in and
     is welcome; this is for the desk to mention the outstanding months
     while the family is still standing there. -->
<div id="feeOverdueModal" style="display:none; position:fixed; inset:0; background:rgba(180, 83, 9, 0.40); backdrop-filter:blur(6px); z-index:10000; align-items:center; justify-content:center; animation:fadeIn 0.2s ease;">
    <div style="background:#ffffff; color:#1C2538; border:3px solid #D97706; border-radius:16px; width:100%; max-width:540px; margin:1rem; padding:1.9rem; box-shadow:0 25px 50px -12px rgba(217,119,6,0.35);">
        <div style="text-align:center;">
            <div style="width:68px; height:68px; border-radius:50%; background:#FEF3C7; color:#B45309; display:flex; align-items:center; justify-content:center; font-size:2.2rem; margin:0 auto .9rem auto;">
                &#128181;
            </div>
            <h2 style="margin:0 0 .25rem; font-size:1.3rem; color:#B45309;"><?= te('Fee not paid') ?></h2>
            <p style="margin:0 0 1rem; color:#64748B; font-size:.9rem;"><?= te('The student has been checked in. Please mention this at the desk.') ?></p>
        </div>

        <div style="background:#FFFBEB; border:1px solid #FDE68A; border-radius:12px; padding:.9rem 1rem; margin-bottom:1rem;">
            <div style="font-weight:700; font-size:1.05rem; color:#1C2538;" id="feeStudentName"></div>
            <div style="font-family:ui-monospace,monospace; font-size:.85rem; color:#64748B;" id="feeStudentID"></div>
        </div>

        <p style="margin:0 0 .4rem; font-weight:600; font-size:.9rem; color:#1C2538;">
            <?= te('Unpaid months') ?> (<span id="feeMonthCount">0</span>)
        </p>
        <ul id="feeMonthList" style="list-style:none; margin:0 0 1rem; padding:0; max-height:190px; overflow:auto; border:1px solid #E2E8F0; border-radius:10px;"></ul>

        <div style="display:flex; justify-content:space-between; align-items:center; padding:.7rem .9rem; background:#FEF3C7; border-radius:10px; margin-bottom:1.2rem;">
            <span style="font-weight:600; color:#92400E;"><?= te('Total outstanding') ?></span>
            <strong style="font-size:1.15rem; color:#B45309;"><span id="feeTotal">0.00</span></strong>
        </div>

        <button type="button" onclick="closeFeeOverdueModal()"
                style="width:100%; padding:.8rem; border:0; border-radius:10px; background:#D97706; color:#fff; font-weight:700; font-size:1rem; cursor:pointer;">
            <?= te('Noted, continue scanning') ?>
        </button>
    </div>
</div>

<style>
    #feeMonthList li { display:flex; justify-content:space-between; gap:1rem; padding:.55rem .8rem; font-size:.88rem; border-bottom:1px solid #F1F5F9; }
    #feeMonthList li:last-child { border-bottom:0; }
    #feeMonthList li strong { color:#B45309; font-variant-numeric: tabular-nums; }
</style>

<div id="deactivatedAlertModal" style="display:none; position:fixed; inset:0; background:rgba(220, 38, 38, 0.45); backdrop-filter:blur(6px); z-index:10000; align-items:center; justify-content:center; animation:fadeIn 0.2s ease;">
    <div style="background:#ffffff; color:#1C2538; border:3px solid #dc2626; border-radius:16px; width:100%; max-width:540px; margin:1rem; padding:2rem; box-shadow:0 25px 50px -12px rgba(220,38,38,0.35); text-align:center;">
        <div style="width:72px; height:72px; border-radius:50%; background:#fee2e2; color:#dc2626; display:flex; align-items:center; justify-content:center; font-size:2.5rem; margin:0 auto 1rem auto; animation:bounce 1s infinite;">
            &#9888;
        </div>

        <h2 style="color:#b91c1c; font-size:1.5rem; margin:0 0 0.5rem 0;" id="deactModalHeader">
            <?= te('Account Deactivated') ?>
        </h2>

        <div id="deactStudentDetails" style="padding:0.75rem; background:#fef2f2; border-radius:8px; border:1px solid #fecaca; margin-bottom:1rem; display:inline-block; font-weight:700; color:#991b1b;">
            <span id="deactStudentName"><?= te('Student Name') ?></span> &bull; <code id="deactStudentID">STU20260001</code>
        </div>

        <p style="color:#4b5563; font-size:0.95rem; line-height:1.5; margin:0 0 1.5rem 0;" id="deactModalBody">
            <?= te('Your account has been automatically deactivated because the monthly fee was not received within the 21-day grace period. Please make a payment to reactivate your access.') ?>
        </p>

        <div style="padding:0.5rem; background:#fee2e2; border-radius:6px; color:#991b1b; font-weight:700; font-size:0.8125rem; margin-bottom:1.5rem;">
            &#9873; <?= te('Attendance Marked with RED FLAG in System Logs') ?>
        </div>

        <button type="button" class="btn btn--danger" style="padding:0.75rem 2rem; font-size:1rem; font-weight:700; width:100%;" onclick="closeDeactivatedModal()">
            <?= te('Acknowledge & Silence Siren') ?>
        </button>
    </div>
</div>

<div id="scanExpiredNote" style="display:none; margin:0 0 1rem; padding:.85rem 1rem; border-radius:10px;
     background:#FEF2F2; border:1px solid #FECACA; color:#B3261E; font-weight:600; text-align:center;">
    <?= te('This page has been open too long and scanning has stopped. Please reload the page to carry on.') ?>
    <button type="button" onclick="window.location.reload()"
            style="margin-left:.6rem; padding:.3rem .8rem; border-radius:8px; border:0; background:#B3261E; color:#fff; cursor:pointer; font-weight:600;">
        <?= te('Reload') ?>
    </button>
</div>

<script>
// Labels the JS below swaps in dynamically -- translated once here so the
// terminal reads correctly in Sinhala instead of hard-coded English.
var TL = <?= json_encode([
    'present'     => t('Present'),
    'redFlag'     => t('RED FLAG'),
    'scans'       => t('Scans'),
    'student'     => t('Student'),
    'scanError'   => t('Scan error.'),
    'sirenTest'   => t('5-Second Siren Test playing!'),
    'accountDeactivated' => t('Account Deactivated'),
], JSON_UNESCAPED_UNICODE) ?>;

// Web Audio API 5-Second Loud Siren Alert Generator
var audioCtx = null;
var sirenInterval = null;

function getAudioContext() {
    if (!audioCtx) {
        audioCtx = new (window.AudioContext || window.webkitAudioContext)();
    }
    if (audioCtx.state === 'suspended') {
        audioCtx.resume();
    }
    return audioCtx;
}

// 5-Second Continuous Loud Alarm Sound (Document 2 Page 2, 9 Requirement)
function playLoudDeactivatedAlertSound() {
    try {
        var ctx = getAudioContext();
        var startTime = ctx.currentTime;
        var duration = 5.0; // exactly 5 seconds

        var osc = ctx.createOscillator();
        var gain = ctx.createGain();

        osc.type = 'sawtooth';
        // Alternating frequency siren between 880Hz and 440Hz
        for (var t = 0; t < duration; t += 0.5) {
            osc.frequency.setValueAtTime(880, startTime + t);
            osc.frequency.setValueAtTime(440, startTime + t + 0.25);
        }

        gain.gain.setValueAtTime(0.5, startTime);
        gain.gain.exponentialRampToValueAtTime(0.01, startTime + duration);

        osc.connect(gain);
        gain.connect(ctx.destination);

        osc.start(startTime);
        osc.stop(startTime + duration);
    } catch (e) {
        console.error('Audio playback error:', e);
    }
}

// Pleasant Chime for Present / Valid Check-in
function playSuccessChime() {
    try {
        var ctx = getAudioContext();
        var now = ctx.currentTime;
        var osc = ctx.createOscillator();
        var gain = ctx.createGain();

        osc.type = 'sine';
        osc.frequency.setValueAtTime(523.25, now); // C5
        osc.frequency.setValueAtTime(659.25, now + 0.1); // E5
        osc.frequency.setValueAtTime(783.99, now + 0.2); // G5

        gain.gain.setValueAtTime(0.3, now);
        gain.gain.exponentialRampToValueAtTime(0.01, now + 0.6);

        osc.connect(gain);
        gain.connect(ctx.destination);

        osc.start(now);
        osc.stop(now + 0.6);
    } catch (e) {}
}

function testAlertAudio() {
    playLoudDeactivatedAlertSound();
    alert(TL.sirenTest);
}

// Handle Form Submission
function handleManualSubmit(e) {
    e.preventDefault();
    var input = document.getElementById('scanInput');
    var code = input.value.trim();
    if (!code) return;

    var classId = document.getElementById('terminalClassSelector').value;
    processScan(code, classId);
    input.value = '';
    input.focus();
}

// Process scan request via AJAX
function processScan(code, classId) {
    var box = document.getElementById('scannerTargetBox');
    box.style.borderColor = '#3b82f6';
    box.style.background = '#eff6ff';

    var csrfMetaTag = document.querySelector('meta[name="csrf-token"]');

    fetch('<?= BASE_URL ?>/attendance/scan', {
        method: 'POST',
        headers: {
            'Content-Type': 'application/json',
            'X-Requested-With': 'XMLHttpRequest',
            'X-CSRF-Token': csrfMetaTag ? csrfMetaTag.getAttribute('content') : ''
        },
        credentials: 'same-origin',
        body: JSON.stringify({ code: code, class_id: classId })
    })
    .then(function(res) {
        // A scan terminal is left open all day, and the CSRF token in the
        // page expires after an hour. Without this the scanner would just
        // stop working with no sign of why, so say so plainly instead.
        if (res.status === 403) {
            throw new Error('csrf_expired');
        }
        return res.json();
    })
    .then(function(data) {
        box.style.borderColor = 'var(--primary)';
        box.style.background = 'var(--surface-sunken)';

        if (data.is_deactivated || data.status === 'red_flag') {
            // TRIGGER 5-SEC LOUD ALERT SOUND AND MODAL
            playLoudDeactivatedAlertSound();
            showDeactivatedModal(data);
            addFeedItem(data, 'red_flag');
        } else if (data.success) {
            // The scan has already been recorded. An unpaid fee is a
            // reminder for the desk, never a refusal, so the student is
            // still checked in and the normal chime still plays.
            if (data.payment_due && data.payment_due.overdue) {
                playFeeOverdueSiren();
                showFeeOverdueModal(data);
            } else {
                playSuccessChime();
            }
            showScanSuccess(data);
            addFeedItem(data, 'present');
        } else {
            alert(data.message || TL.scanError);
        }
    })
    .catch(function(err) {
        console.error('Scan error:', err);
        box.style.borderColor = 'var(--danger)';

        if (err && err.message === 'csrf_expired') {
            var note = document.getElementById('scanExpiredNote');
            if (note) {
                note.style.display = 'block';
            }
        }
    });
}

// Fee reminder siren. Deliberately gentler than the deactivated-account
// alert -- two short rising notes rather than five seconds of wailing.
// A family that is simply late should not be announced to the whole
// hall as though something is wrong with them.
function playFeeOverdueSiren() {
    try {
        var ctx = getAudioContext();
        var t0 = ctx.currentTime;

        [0, 0.42].forEach(function (offset) {
            var osc = ctx.createOscillator();
            var gain = ctx.createGain();
            osc.type = 'triangle';
            osc.frequency.setValueAtTime(620, t0 + offset);
            osc.frequency.linearRampToValueAtTime(880, t0 + offset + 0.3);
            gain.gain.setValueAtTime(0.0001, t0 + offset);
            gain.gain.exponentialRampToValueAtTime(0.45, t0 + offset + 0.04);
            gain.gain.exponentialRampToValueAtTime(0.0001, t0 + offset + 0.34);
            osc.connect(gain);
            gain.connect(ctx.destination);
            osc.start(t0 + offset);
            osc.stop(t0 + offset + 0.36);
        });
    } catch (e) {
        console.error('Audio playback error:', e);
    }
}

function showFeeOverdueModal(data) {
    var modal = document.getElementById('feeOverdueModal');
    if (!modal) { return; }

    var s = data.student || {};
    var due = data.payment_due || {};

    document.getElementById('feeStudentName').textContent = s.full_name || TL.student;
    document.getElementById('feeStudentID').textContent = s.student_id_display || '';

    var list = document.getElementById('feeMonthList');
    list.innerHTML = '';
    (due.detail || []).forEach(function (d) {
        var li = document.createElement('li');
        var left = document.createElement('span');
        left.textContent = d.label + (d.class_name ? ' \u00b7 ' + d.class_name : '');
        var right = document.createElement('strong');
        right.textContent = Number(d.balance).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 });
        li.appendChild(left);
        li.appendChild(right);
        list.appendChild(li);
    });

    document.getElementById('feeTotal').textContent =
        Number(due.total || 0).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    document.getElementById('feeMonthCount').textContent = due.count || 0;

    modal.style.display = 'flex';
}

function closeFeeOverdueModal() {
    var modal = document.getElementById('feeOverdueModal');
    if (modal) { modal.style.display = 'none'; }
    var input = document.getElementById('scanInput');
    if (input) { input.focus(); }
}

function showDeactivatedModal(data) {
    var modal = document.getElementById('deactivatedAlertModal');
    var s = data.student || {};
    document.getElementById('deactModalHeader').textContent = data.header || TL.accountDeactivated;
    document.getElementById('deactStudentName').textContent = s.full_name || TL.student;
    document.getElementById('deactStudentID').textContent = s.student_id_display || '';
    document.getElementById('deactModalBody').textContent = data.message || '';
    modal.style.display = 'flex';
}

function closeDeactivatedModal() {
    document.getElementById('deactivatedAlertModal').style.display = 'none';
    document.getElementById('scanInput').focus();
}

function showScanSuccess(data) {
    var card = document.getElementById('scanResultCard');
    var s = data.student || {};
    card.style.display = 'block';
    card.style.background = '#f0fdf4';
    card.style.border = '1px solid #bbf7d0';

    document.getElementById('resStatusBadge').className = 'badge badge--success';
    document.getElementById('resStatusBadge').textContent = TL.present + ' • ' + (data.check_in_time || '');
    document.getElementById('resName').textContent = s.full_name || TL.student;
    document.getElementById('resId').textContent = s.student_id_display || '';
    document.getElementById('resMsg').textContent = data.message || '';

    var photoEl = document.getElementById('resPhoto');
    if (s.profile_photo) {
        var img = document.createElement('img');
        img.src = s.profile_photo;
        img.alt = '';
        img.style.cssText = 'width:100%;height:100%;object-fit:cover;';
        photoEl.textContent = '';
        photoEl.appendChild(img);
    } else {
        photoEl.textContent = (s.full_name ? s.full_name.charAt(0).toUpperCase() : 'S');
    }
}

var scanCount = 0;
function addFeedItem(data, status) {
    var empty = document.getElementById('emptyFeedState');
    if (empty) empty.style.display = 'none';

    var list = document.getElementById('terminalFeedList');
    var s = data.student || {};
    scanCount++;
    document.getElementById('feedCount').textContent = scanCount + ' ' + TL.scans;

    var isRed = (status === 'red_flag');
    var item = document.createElement('div');
    item.style.padding = '0.5rem 0.75rem';
    item.style.borderRadius = '8px';
    item.style.borderLeft = isRed ? '4px solid #dc2626' : '4px solid #16a34a';
    item.style.background = isRed ? 'var(--danger-light)' : 'var(--surface-sunken)';
    item.style.fontSize = '0.8125rem';
    item.style.animation = 'slideUp 0.2s ease';

    // A student's name is whatever somebody typed on the enrolment form, so it
    // goes in as text. As HTML, a name holding a tag would run on this screen.
    item.innerHTML = `
        <div style="display:flex; justify-content:space-between; align-items:center;">
            <strong data-feed="name"></strong>
            <span class="badge ${isRed ? 'badge--danger' : 'badge--success'}" style="font-size:0.65rem;">
                ${isRed ? TL.redFlag : TL.present}
            </span>
        </div>
        <div class="text-xs text-muted" style="display:flex; justify-content:space-between; margin-top:0.2rem;">
            <span data-feed="id"></span>
            <span>${data.check_in_time || new Date().toLocaleTimeString()}</span>
        </div>
    `;
    item.querySelector('[data-feed="name"]').textContent = s.full_name || TL.student;
    item.querySelector('[data-feed="id"]').textContent = s.student_id_display || '';

    list.insertBefore(item, list.firstChild);
}

/* ------------------------------------------------------------------
 * The scanner gun.
 *
 * A QR/barcode reader is a keyboard: it types the code and usually
 * presses Enter. Three things go wrong at a real desk, and all three
 * look to the person holding it like "the scanner is broken".
 *
 *  - Somebody clicks the page, the box loses focus, and the next scan
 *    types into nothing. So every keystroke on the page is pulled
 *    back into the box, unless the person is deliberately typing in
 *    another field.
 *  - Some readers send no Enter at all. So a code that has stopped
 *    arriving is sent by itself after a short pause.
 *  - A reader fires twice on one card. So the same code within three
 *    seconds is ignored rather than argued with.
 * ------------------------------------------------------------------ */
(function () {
    var input = document.getElementById('scanInput');
    var ready = document.getElementById('scannerReady');
    if (!input) { return; }

    var idleTimer = null;
    var lastSent = '';
    var lastAt = 0;

    function classOf() {
        var sel = document.getElementById('terminalClassSelector');
        return sel ? sel.value : '';
    }

    function send(code) {
        var now = Date.now();
        if (!code || (code === lastSent && now - lastAt < 3000)) {
            input.value = '';
            return;
        }
        lastSent = code;
        lastAt = now;
        processScan(code, classOf());
        input.value = '';
    }

    // A reader that sends no Enter: the code simply stops arriving.
    input.addEventListener('input', function () {
        if (idleTimer) { clearTimeout(idleTimer); }
        var value = input.value.trim();
        if (value.length < 6) { return; }
        idleTimer = setTimeout(function () {
            if (input.value.trim() === value) { send(value); }
        }, 180);
    });

    // Enter, the usual way, straight away.
    input.addEventListener('keydown', function (e) {
        if (e.key !== 'Enter') { return; }
        e.preventDefault();
        if (idleTimer) { clearTimeout(idleTimer); }
        send(input.value.trim());
    });

    // Keep the box listening, whatever else is clicked.
    function focusable(el) {
        if (!el || el === input) { return false; }
        var tag = (el.tagName || '').toLowerCase();
        return tag === 'input' || tag === 'textarea' || tag === 'select' || el.isContentEditable;
    }

    document.addEventListener('keydown', function (e) {
        if (focusable(document.activeElement)) { return; }
        if (e.ctrlKey || e.altKey || e.metaKey) { return; }
        if (document.activeElement !== input) { input.focus(); }
    });

    document.addEventListener('click', function (e) {
        if (focusable(e.target)) { return; }
        setTimeout(function () { input.focus(); }, 0);
    });

    function showReady() {
        if (!ready) { return; }
        var listening = document.activeElement === input;
        ready.textContent = listening
            ? <?= json_encode(t('Scanner ready'), JSON_UNESCAPED_UNICODE) ?>
            : <?= json_encode(t('Click the page once to wake the scanner box'), JSON_UNESCAPED_UNICODE) ?>;
        ready.style.color = listening ? 'var(--success, #16a34a)' : 'var(--danger, #dc2626)';
    }

    input.addEventListener('focus', showReady);
    input.addEventListener('blur', showReady);
    setInterval(showReady, 1000);
    showReady();
})();

/* ------------------------------------------------------------------
 * The camera, for a desk with no scanner gun.
 *
 * The browser's own barcode reader does the work -- no library, no
 * upload. A frame is read, a number comes out, the frame is dropped;
 * only the number is sent, the same one the keyboard sends.
 *
 * Chrome, Edge and Android Chrome have that reader. Safari and
 * Firefox do not, so the button says so plainly rather than opening a
 * camera that will never read anything. A camera also needs a secure
 * page: https, or localhost at the desk.
 * ------------------------------------------------------------------ */
(function () {
    var toggle = document.getElementById('cameraToggle');
    var box = document.getElementById('cameraBox');
    var note = document.getElementById('cameraNote');
    var video = document.getElementById('cameraFeed');
    if (!toggle || !box || !video) { return; }

    var stream = null;
    var detector = null;
    var timer = null;
    var lastCode = '';
    var lastAt = 0;

    function say(message) {
        note.textContent = message;
        note.style.display = message ? 'block' : 'none';
    }

    function supported() {
        if (!('BarcodeDetector' in window)) {
            say(<?= json_encode(t('This browser cannot read a camera picture. Use Chrome or Edge, or a scanner.'), JSON_UNESCAPED_UNICODE) ?>);
            return false;
        }
        if (!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) {
            say(<?= json_encode(t('The camera is only available on a secure page (https).'), JSON_UNESCAPED_UNICODE) ?>);
            return false;
        }
        return true;
    }

    function stop() {
        if (timer) { clearInterval(timer); timer = null; }
        if (stream) {
            stream.getTracks().forEach(function (track) { track.stop(); });
            stream = null;
        }
        video.srcObject = null;
        box.style.display = 'none';
        toggle.innerHTML = '&#128247; ' + <?= json_encode(t('Use the camera instead'), JSON_UNESCAPED_UNICODE) ?>;
        var input = document.getElementById('scanInput');
        if (input) { input.focus(); }
    }

    function read() {
        if (!detector || video.readyState !== 4) { return; }
        detector.detect(video).then(function (found) {
            if (!found || !found.length) { return; }
            var code = (found[0].rawValue || '').trim();
            var now = Date.now();
            // One card, held in front of the lens, is one scan -- not
            // ten a second until it is taken away.
            if (!code || (code === lastCode && now - lastAt < 4000)) { return; }
            lastCode = code;
            lastAt = now;
            if (navigator.vibrate) { navigator.vibrate(60); }
            processScan(code, document.getElementById('terminalClassSelector').value);
        }).catch(function () { /* a frame that would not read is not news */ });
    }

    function start() {
        if (!supported()) { return; }
        try {
            detector = new window.BarcodeDetector({ formats: ['qr_code'] });
        } catch (e) {
            say(<?= json_encode(t('This browser cannot read a camera picture. Use Chrome or Edge, or a scanner.'), JSON_UNESCAPED_UNICODE) ?>);
            return;
        }
        navigator.mediaDevices.getUserMedia({ video: { facingMode: 'environment' } })
            .then(function (s) {
                stream = s;
                video.srcObject = s;
                video.play();
                box.style.display = 'block';
                say('');
                toggle.innerHTML = '&#10006; ' + <?= json_encode(t('Turn the camera off'), JSON_UNESCAPED_UNICODE) ?>;
                timer = setInterval(read, 350);
            })
            .catch(function () {
                say(<?= json_encode(t('The camera could not be opened. Check the permission for this page.'), JSON_UNESCAPED_UNICODE) ?>);
            });
    }

    toggle.addEventListener('click', function () {
        if (stream) { stop(); } else { start(); }
    });

    // Leaving the page with the camera still on is how a camera light
    // stays on all evening.
    window.addEventListener('pagehide', stop);
    document.addEventListener('visibilitychange', function () {
        if (document.hidden && stream) { stop(); }
    });
})();

// Auto-focus input on page load
window.addEventListener('load', function() {
    var input = document.getElementById('scanInput');
    if (input) input.focus();
});
</script>
