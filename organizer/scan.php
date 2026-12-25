<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_role(['organizer', 'admin']);

$userId  = current_user_id();
$isAdmin = current_user_role() === 'admin';

// Fetch approved + ended events this user can view/scan (active approved first)
$evSql = "SELECT e.event_id, e.title, e.start_datetime, e.end_datetime, e.registration_deadline,
                 e.capacity, e.status, v.venue_name
          FROM events e
          LEFT JOIN venues v ON v.venue_id = e.venue_id
          WHERE e.status IN ('approved', 'ended')";
$evParams = [];
if (!$isAdmin) {
    $evSql .= ' AND e.organizer_id = ?';
    $evParams[] = $userId;
}
$evSql .= " ORDER BY CASE WHEN e.status = 'approved' AND e.end_datetime > NOW() THEN 0 ELSE 1 END,
                     ABS(TIMESTAMPDIFF(SECOND, NOW(), e.start_datetime)) ASC";
$evStmt = $pdo->prepare($evSql);
$evStmt->execute($evParams);
$myEvents = $evStmt->fetchAll();

$selectedEventId = (int) ($_GET['event_id'] ?? $_POST['event_id'] ?? ($myEvents[0]['event_id'] ?? 0));
$selectedEvent = null;
foreach ($myEvents as $ev) {
    if ((int) $ev['event_id'] === $selectedEventId) {
        $selectedEvent = $ev;
        break;
    }
}

$eventEnded = false;
$deadlinePassed = false;
if ($selectedEvent) {
    $eventEnded = ($selectedEvent['status'] === 'ended' || strtotime((string) $selectedEvent['end_datetime']) <= time());
    $deadlinePassed = (!empty($selectedEvent['registration_deadline']) && strtotime((string) $selectedEvent['registration_deadline']) <= time());
}

// Handle check-in POST (both AJAX JSON and standard form submit)
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $isAjax = (($_POST['ajax'] ?? '') === '1');
    $respond = function (bool $ok, string $status, string $message, array $extra = []) use ($isAjax, $selectedEventId): void {
        if ($isAjax) {
            header('Content-Type: application/json; charset=UTF-8');
            echo json_encode(array_merge(['ok' => $ok, 'status' => $status, 'message' => $message], $extra));
            exit;
        }
        $flashType = match ($status) {
            'checked_in'      => 'success',
            'checked_in_late', 'duplicate' => 'warning',
            default           => 'error',
        };
        flash_set($flashType, $message);
        redirect_to('organizer/scan.php?event_id=' . $selectedEventId);
    };

    if (!verify_csrf()) {
        $respond(false, 'error', 'Session expired. Reload the page and try again.');
    }
    if (!$selectedEvent) {
        $respond(false, 'error', 'Please select a valid event.');
    }
    if ($eventEnded) {
        $respond(false, 'ended', 'This event has ended (' . format_datetime($selectedEvent['end_datetime']) . '). QR check-in is closed.');
    }

    $rawCode = strtoupper(trim((string) ($_POST['ticket_code'] ?? '')));
    // Extract EVH-XXXXXXXXXX if the scanner read a full URL or extra whitespace/text
    if (preg_match('/EVH-[A-F0-9]{10}/', $rawCode, $codeMatch)) {
        $ticketCode = $codeMatch[0];
    } else {
        $ticketCode = $rawCode;
    }
    $method = (($_POST['method'] ?? 'qr') === 'manual') ? 'manual' : 'qr';
    $blockAfterDeadline = (($_POST['block_after_deadline'] ?? '0') === '1');

    if ($ticketCode === '') {
        $respond(false, 'error', 'Enter or scan a ticket code.');
    }

    $stmt = $pdo->prepare(
        "SELECT r.registration_id, r.event_id, r.student_id, r.ticket_code, r.status,
                e.status AS event_status, e.title AS event_title, e.end_datetime, e.registration_deadline,
                u.full_name, u.email, u.user_role, u.is_active,
                a.attendance_id, a.checked_in_at, a.attendance_status
         FROM registrations r
         JOIN events e ON e.event_id = r.event_id
         JOIN users u ON u.user_id = r.student_id
         LEFT JOIN attendance a ON a.registration_id = r.registration_id
         WHERE r.ticket_code = ?
         LIMIT 1"
    );
    $stmt->execute([$ticketCode]);
    $reg = $stmt->fetch();

    if (!$reg) {
        $respond(false, 'invalid', "Ticket code $ticketCode was not found. Only registered students can check in.");
    }
    if ($reg['user_role'] !== 'student') {
        $respond(false, 'invalid', "Ticket $ticketCode does not belong to a student account.");
    }
    if ((int) $reg['is_active'] !== 1) {
        $respond(false, 'invalid', "Student account for {$reg['full_name']} is deactivated.");
    }
    if ($reg['event_status'] === 'ended' || strtotime((string) $reg['end_datetime']) <= time()) {
        $respond(false, 'ended', "Event '{$reg['event_title']}' has ended. QR check-in is closed.");
    }
    if ($reg['event_status'] !== 'approved') {
        $respond(false, 'cancelled', "Event '{$reg['event_title']}' is not approved for check-in.");
    }
    if ((int) $reg['event_id'] !== $selectedEventId) {
        $respond(false, 'wrong_event', "Ticket $ticketCode belongs to a different event ({$reg['event_title']}), not {$selectedEvent['title']}.");
    }
    if ($reg['status'] !== 'registered') {
        $respond(false, 'cancelled', "Ticket $ticketCode for {$reg['full_name']} is cancelled and cannot be scanned.");
    }
    if (!empty($reg['attendance_id'])) {
        $prevTag = ($reg['attendance_status'] === 'late') ? ' (Late)' : '';
        $respond(false, 'duplicate', "{$reg['full_name']} already checked in at " . format_time($reg['checked_in_at']) . "{$prevTag}.", [
            'student_name' => $reg['full_name'],
            'checked_in_at' => format_datetime($reg['checked_in_at']),
        ]);
    }

    $isLate = (!empty($reg['registration_deadline']) && strtotime((string) $reg['registration_deadline']) <= time());
    if ($isLate && $blockAfterDeadline) {
        $respond(false, 'deadline_passed', 'Registration deadline (' . format_datetime($reg['registration_deadline']) . ') has passed. Check-in is closed (strict mode enabled).');
    }

    $attendanceStatus = $isLate ? 'late' : 'on_time';

    try {
        $pdo->prepare(
            'INSERT INTO attendance (registration_id, event_id, student_id, scanned_by, check_in_method, attendance_status)
             VALUES (?, ?, ?, ?, ?, ?)'
        )->execute([(int) $reg['registration_id'], $selectedEventId, (int) $reg['student_id'], $userId, $method, $attendanceStatus]);
    } catch (PDOException $ex) {
        if ((int) ($ex->errorInfo[1] ?? 0) === 1062) {
            $respond(false, 'duplicate', "{$reg['full_name']} has already been checked in.");
        }
        $respond(false, 'error', 'Could not save attendance right now. Please try again.');
    }

    log_action($pdo, $userId, 'attendance_checked_in', 'event', $selectedEventId, "{$reg['full_name']} ($ticketCode, $method, $attendanceStatus)");

    $statsStmt = $pdo->prepare(
        "SELECT
            (SELECT COUNT(*) FROM registrations r JOIN users u ON u.user_id = r.student_id WHERE r.event_id = ? AND r.status = 'registered' AND u.user_role = 'student') AS reg_count,
            (SELECT COUNT(*) FROM attendance WHERE event_id = ?) AS att_count,
            (SELECT COUNT(*) FROM attendance WHERE event_id = ? AND attendance_status = 'late') AS late_count"
    );
    $statsStmt->execute([$selectedEventId, $selectedEventId, $selectedEventId]);
    $counts = $statsStmt->fetch();

    $msg = $isLate
        ? "Checked in {$reg['full_name']} — marked as LATE (past deadline)."
        : "Checked in {$reg['full_name']}!";

    $respond(true, $isLate ? 'checked_in_late' : 'checked_in', $msg, [
        'student_name'      => $reg['full_name'],
        'student_email'     => $reg['email'],
        'ticket_code'       => $ticketCode,
        'method'            => $method,
        'attendance_status' => $attendanceStatus,
        'checked_in_at'     => date('M j, Y g:i A'),
        'reg_count'         => (int) $counts['reg_count'],
        'att_count'         => (int) $counts['att_count'],
        'late_count'        => (int) $counts['late_count'],
    ]);
}

$roster = [];
$regCount = 0;
$attCount = 0;
$lateCount = 0;
if ($selectedEvent) {
    $rStmt = $pdo->prepare(
        "SELECT r.registration_id, r.ticket_code, u.full_name, u.email,
                a.checked_in_at, a.check_in_method, a.attendance_status
         FROM registrations r
         JOIN users u ON u.user_id = r.student_id
         LEFT JOIN attendance a ON a.registration_id = r.registration_id
         WHERE r.event_id = ? AND r.status = 'registered' AND u.user_role = 'student'
         ORDER BY a.checked_in_at IS NULL ASC, a.checked_in_at DESC, u.full_name ASC"
    );
    $rStmt->execute([$selectedEventId]);
    $roster = $rStmt->fetchAll();
    $regCount = count($roster);
    foreach ($roster as $r) {
        if (!empty($r['checked_in_at'])) {
            $attCount++;
            if (($r['attendance_status'] ?? 'on_time') === 'late') {
                $lateCount++;
            }
        }
    }
}

$pageTitle = 'QR Scanner & Attendance';
$activeNav = 'scan';
require __DIR__ . '/../includes/header.php';
?>
<div class="page-hero">
    <div>
        <h1>QR Scanner &amp; Attendance</h1>
        <p class="text-muted">Scan student QR tickets with your camera, a USB scanner, or manual ticket code entry.</p>
    </div>
    <?php if ($selectedEvent): ?>
        <div class="hero-actions">
            <a class="btn btn-secondary btn-inline" href="<?= e(app_url('organizer/event_view.php?id=' . $selectedEventId)) ?>">Event Details &amp; CSV</a>
        </div>
    <?php endif; ?>
</div>

<?php if (empty($myEvents)): ?>
    <section class="card">
        <div class="empty-state">
            <h2>No approved events yet</h2>
            <p>Once an event is approved, it will appear here for day-of QR check-in.</p>
            <a class="btn btn-inline" href="<?= e(app_url('organizer/events.php')) ?>">Go to My Events</a>
        </div>
    </section>
<?php else: ?>
    <section class="card">
        <form class="filter-bar" method="get" action="<?= e(app_url('organizer/scan.php')) ?>">
            <div class="field">
                <label for="event_id">Active Event</label>
                <select id="event_id" name="event_id" onchange="this.form.submit()">
                    <?php foreach ($myEvents as $ev): ?>
                        <?php $isEvEnded = ($ev['status'] === 'ended' || strtotime((string) $ev['end_datetime']) <= time()); ?>
                        <option value="<?= (int) $ev['event_id'] ?>" <?= (int) $ev['event_id'] === $selectedEventId ? 'selected' : '' ?>>
                            <?= e($ev['title']) ?><?= $isEvEnded ? ' [ENDED]' : '' ?> — <?= e(format_datetime($ev['start_datetime'])) ?> (<?= e($ev['venue_name'] ?? 'TBA') ?>)
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
        </form>

        <?php if ($eventEnded): ?>
            <div class="alert mb-0" style="margin-top:12px;">
                <strong>Event Ended — Check-In Closed.</strong>
                This event ended on <strong><?= e(format_datetime($selectedEvent['end_datetime'])) ?></strong>. QR scanning and manual check-ins are disabled, and unattended students are marked as <strong>Missed</strong>.
            </div>
        <?php elseif ($deadlinePassed): ?>
            <div class="alert alert-warning mb-0" style="margin-top:12px;">
                <strong>Registration deadline passed</strong> (<?= e(format_datetime($selectedEvent['registration_deadline'])) ?>).
                Registered students who scan now will be marked as <strong>Late</strong> (or check <em>Strict mode</em> below to block them completely).
            </div>
        <?php endif; ?>
    </section>

    <div class="stat-grid">
        <div class="stat-card">
            <span class="stat-value" id="attCount"><?= $attCount ?></span>
            <span class="stat-label">Checked In</span>
        </div>
        <div class="stat-card">
            <span class="stat-value" id="lateCount"><?= $lateCount ?></span>
            <span class="stat-label">Late</span>
        </div>
        <div class="stat-card">
            <span class="stat-value" id="regCount"><?= $regCount ?></span>
            <span class="stat-label">Total Registered</span>
        </div>
        <div class="stat-card">
            <span class="stat-value" id="attPct"><?= $regCount > 0 ? round(($attCount / $regCount) * 100) : 0 ?>%</span>
            <span class="stat-label">Attendance Rate</span>
        </div>
    </div>

    <div class="grid-2">
        <section class="card">
            <div class="card-head">
                <h2>Camera Scanner</h2>
                <div class="actions-cell">
                    <label class="btn btn-secondary btn-sm btn-inline<?= $eventEnded ? ' is-disabled' : '' ?>" for="qrImageInput" style="cursor:<?= $eventEnded ? 'not-allowed;opacity:.55' : 'pointer' ?>;">Scan Image</label>
                    <input type="file" id="qrImageInput" accept="image/*" style="display:none;" <?= $eventEnded ? 'disabled' : '' ?>>
                    <button type="button" class="btn btn-sm btn-inline" id="toggleCamBtn" <?= $eventEnded ? 'disabled' : '' ?>>Start Camera</button>
                </div>
            </div>
            <div class="scanner-box" id="scannerBox">
                <video id="camVideo" playsinline autoplay muted style="display:none;"></video>
                <div class="scanner-reticle" id="camReticle" style="display:none;" aria-hidden="true"></div>
                <canvas id="scanCanvas" style="display:none;"></canvas>
                <div id="camPlaceholder" style="padding:24px;text-align:center;">
                    <?php if ($eventEnded): ?>
                        <p style="margin:0 0 6px;font-weight:700;color:#F2B632;">Event Ended</p>
                        <p class="text-sm" style="margin:0;color:#9FB0CC;">QR scanning is closed for this finished event.</p>
                    <?php else: ?>
                        <p style="margin:0 0 6px;font-weight:600;">Camera is off</p>
                        <p class="text-sm" style="margin:0;color:#9FB0CC;">Click "Start Camera" to scan QR codes in any browser, or use "Scan Image" / manual entry.</p>
                    <?php endif; ?>
                </div>
            </div>
            <p class="text-sm text-muted" id="camStatus" style="margin:10px 0 0;"></p>
        </section>

        <section class="card">
            <div class="card-head">
                <h2>Scan / Enter Ticket Code</h2>
            </div>
            <form id="manualForm" method="post" action="<?= e(app_url('organizer/scan.php')) ?>">
                <?= csrf_field() ?>
                <input type="hidden" name="event_id" value="<?= $selectedEventId ?>">
                <input type="hidden" name="method" value="qr">
                <div class="field">
                    <label for="ticket_code">Ticket code (focus here for USB scanners)</label>
                    <input type="text" id="ticket_code" name="ticket_code" placeholder="EVH-XXXXXXXXXX" autocomplete="off" <?= $eventEnded ? 'disabled' : 'autofocus required' ?>>
                </div>
                <?php if ($deadlinePassed && !$eventEnded): ?>
                    <label style="display:flex;align-items:center;gap:8px;margin-bottom:14px;font-size:0.88rem;cursor:pointer;">
                        <input type="checkbox" id="blockAfterDeadline" name="block_after_deadline" value="1">
                        <span>Strict mode: block QR scans after registration deadline (leave unchecked to mark as Late)</span>
                    </label>
                <?php endif; ?>
                <button type="submit" class="btn" <?= $eventEnded ? 'disabled' : '' ?>><?= $eventEnded ? 'Check-In Closed (Event Ended)' : 'Check In Attendee' ?></button>
            </form>

            <div id="scanFeedback" style="margin-top:16px;"></div>
        </section>
    </div>

    <section class="card">
        <div class="card-head">
            <h2>Registered Roster (<?= $regCount ?>)</h2>
        </div>
        <?php if (empty($roster)): ?>
            <div class="empty-state"><p>No students registered for this event yet.</p></div>
        <?php else: ?>
            <div class="table-wrap">
                <table class="table" id="rosterTable">
                    <thead>
                        <tr>
                            <th>Student</th>
                            <th>Ticket Code</th>
                            <th>Status</th>
                            <th>Action</th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($roster as $r): ?>
                        <tr data-code="<?= e($r['ticket_code']) ?>">
                            <td>
                                <strong><?= e($r['full_name']) ?></strong>
                                <div class="text-sm text-muted"><?= e($r['email']) ?></div>
                            </td>
                            <td><code><?= e($r['ticket_code']) ?></code></td>
                            <td class="status-cell">
                                <?php if (!empty($r['checked_in_at'])): ?>
                                    <?php if (($r['attendance_status'] ?? 'on_time') === 'late'): ?>
                                        <span class="badge badge-late">Checked in (Late)</span>
                                    <?php else: ?>
                                        <span class="badge badge-approved">Checked in</span>
                                    <?php endif; ?>
                                    <div class="text-sm text-muted"><?= e(format_time($r['checked_in_at'])) ?> (<?= e($r['check_in_method']) ?>)</div>
                                <?php elseif ($eventEnded): ?>
                                    <span class="badge badge-missed">Missed</span>
                                    <div class="text-sm text-muted">Event ended</div>
                                <?php else: ?>
                                    <span class="badge badge-registered">Registered</span>
                                <?php endif; ?>
                            </td>
                            <td class="action-cell">
                                <?php if (empty($r['checked_in_at']) && !$eventEnded): ?>
                                    <form class="inline-form" method="post" action="<?= e(app_url('organizer/scan.php')) ?>">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="event_id" value="<?= $selectedEventId ?>">
                                        <input type="hidden" name="ticket_code" value="<?= e($r['ticket_code']) ?>">
                                        <input type="hidden" name="method" value="manual">
                                        <button type="submit" class="btn btn-secondary btn-sm btn-inline">Manual Check-In</button>
                                    </form>
                                <?php elseif ($eventEnded && empty($r['checked_in_at'])): ?>
                                    <span class="text-muted text-sm">Closed</span>
                                <?php else: ?>
                                    <span class="text-muted text-sm">Done</span>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </section>

    <?php
    $csrfVal = e(csrf_token());
    $scanUrl = e(app_url('organizer/scan.php'));
    $jsQrUrl = e(app_url('assets/js/jsQR.js')) . '?v=' . (int) @filemtime(__DIR__ . '/../assets/js/jsQR.js');
    $extraScripts = <<<HTML
<script src="{$jsQrUrl}"></script>
<script>
(() => {
    const form = document.getElementById('manualForm');
    const input = document.getElementById('ticket_code');
    const feedback = document.getElementById('scanFeedback');
    const attCountEl = document.getElementById('attCount');
    const lateCountEl = document.getElementById('lateCount');
    const regCountEl = document.getElementById('regCount');
    const attPctEl = document.getElementById('attPct');
    const blockCb = document.getElementById('blockAfterDeadline');

    const camBtn = document.getElementById('toggleCamBtn');
    const camBox = document.getElementById('scannerBox');
    const camVideo = document.getElementById('camVideo');
    const camReticle = document.getElementById('camReticle');
    const camPlaceholder = document.getElementById('camPlaceholder');
    const camStatus = document.getElementById('camStatus');
    const scanCanvas = document.getElementById('scanCanvas');
    const scanCtx = scanCanvas.getContext('2d', { willReadFrequently: true });
    const qrImageInput = document.getElementById('qrImageInput');

    let stream = null;
    let scanTimerId = null;
    let isDecoding = false;
    let lastCode = '';
    let lastAt = 0;

    function extractTicketCode(raw) {
        const clean = (raw || '').trim().toUpperCase();
        const m = clean.match(/EVH-[A-F0-9]{10}/);
        return m ? m[0] : clean;
    }

    function playBeep(ok) {
        try {
            const Ctx = window.AudioContext || window.webkitAudioContext;
            if (!Ctx) return;
            const ctx = new Ctx();
            const osc = ctx.createOscillator();
            const gain = ctx.createGain();
            osc.type = 'sine';
            osc.frequency.value = ok ? 880 : 280;
            gain.gain.value = 0.08;
            osc.connect(gain);
            gain.connect(ctx.destination);
            osc.start();
            osc.stop(ctx.currentTime + (ok ? 0.14 : 0.28));
            setTimeout(() => ctx.close?.(), 400);
        } catch (_) {}
    }

    function showFeedback(type, msg) {
        const cls = type === 'checked_in'
            ? 'alert-success'
            : ((type === 'duplicate' || type === 'checked_in_late') ? 'alert-warning' : '');
        feedback.innerHTML = '';
        const div = document.createElement('div');
        div.className = 'alert ' + cls;
        div.setAttribute('role', 'alert');
        div.textContent = msg;
        feedback.appendChild(div);
    }

    function flashScanner(ok) {
        camBox.classList.remove('flash-ok', 'flash-err');
        void camBox.offsetWidth;
        camBox.classList.add(ok ? 'flash-ok' : 'flash-err');
        setTimeout(() => camBox.classList.remove('flash-ok', 'flash-err'), 650);
    }

    async function submitCode(rawCode, method = 'qr') {
        const code = extractTicketCode(rawCode);
        if (!code) return;

        const body = new URLSearchParams({
            csrf: '{$csrfVal}',
            event_id: '{$selectedEventId}',
            ticket_code: code,
            method: method,
            block_after_deadline: (blockCb && blockCb.checked) ? '1' : '0',
            ajax: '1'
        });
        try {
            const res = await fetch('{$scanUrl}', {
                method: 'POST',
                body,
                credentials: 'same-origin',
                headers: { 'Accept': 'application/json' }
            });
            const text = await res.text();
            let data;
            try {
                data = JSON.parse(text);
            } catch (_) {
                throw new Error('Unexpected server response (' + res.status + '). Reload the page and ensure you are logged in.');
            }
            showFeedback(data.status, data.message);
            flashScanner(Boolean(data.ok));
            playBeep(Boolean(data.ok));
            if (data.ok) {
                attCountEl.textContent = data.att_count;
                if (lateCountEl && typeof data.late_count !== 'undefined') lateCountEl.textContent = data.late_count;
                regCountEl.textContent = data.reg_count;
                attPctEl.textContent = (data.reg_count > 0 ? Math.round((data.att_count / data.reg_count) * 100) : 0) + '%';
                const row = document.querySelector('#rosterTable tr[data-code="' + CSS.escape(code) + '"]');
                if (row) {
                    const sCell = row.querySelector('.status-cell');
                    const aCell = row.querySelector('.action-cell');
                    const badgeHtml = data.attendance_status === 'late'
                        ? '<span class="badge badge-late">Checked in (Late)</span>'
                        : '<span class="badge badge-approved">Checked in</span>';
                    if (sCell) sCell.innerHTML = badgeHtml + '<div class="text-sm text-muted">Just now (' + method + ')</div>';
                    if (aCell) aCell.innerHTML = '<span class="text-muted text-sm">Done</span>';
                }
            }
        } catch (err) {
            showFeedback('error', err?.message || 'Network error while checking in. Please try again.');
            flashScanner(false);
            playBeep(false);
        }
    }

    form?.addEventListener('submit', async (e) => {
        e.preventDefault();
        const code = input.value;
        input.value = '';
        input.focus();
        await submitCode(code, 'qr');
    });

    function decodeRegion(source, sx, sy, sw, sh, maxDim) {
        if (!sw || !sh || typeof window.jsQR !== 'function') return null;
        const scale = Math.min(1, maxDim / Math.max(sw, sh));
        const cw = Math.max(1, Math.round(sw * scale));
        const ch = Math.max(1, Math.round(sh * scale));
        scanCanvas.width = cw;
        scanCanvas.height = ch;
        scanCtx.imageSmoothingEnabled = false;
        scanCtx.drawImage(source, sx, sy, sw, sh, 0, 0, cw, ch);
        const imageData = scanCtx.getImageData(0, 0, cw, ch);
        const result = window.jsQR(imageData.data, cw, ch, { inversionAttempts: 'attemptBoth' });
        return result && result.data ? extractTicketCode(result.data) : null;
    }

    function decodeFrame(source, w, h, isVideo = false) {
        if (!w || !h) return null;
        // Pass 1: for live video, decode the center reticle region at full native resolution
        if (isVideo) {
            const side = Math.round(Math.min(w, h) * 0.72);
            const sx = Math.round((w - side) / 2);
            const sy = Math.round((h - side) / 2);
            const hit = decodeRegion(source, sx, sy, side, side, 640);
            if (hit) return hit;
        }
        // Pass 2: full frame (handles off-center or uploaded ticket screenshots)
        return decodeRegion(source, 0, 0, w, h, 960);
    }

    function stopCamera() {
        if (scanTimerId) clearTimeout(scanTimerId);
        scanTimerId = null;
        isDecoding = false;
        if (stream) {
            stream.getTracks().forEach(t => t.stop());
            stream = null;
        }
        camVideo.srcObject = null;
        camVideo.style.display = 'none';
        camReticle.style.display = 'none';
        camPlaceholder.style.display = 'block';
        camBtn.textContent = 'Start Camera';
        camStatus.textContent = '';
    }

    function cameraErrorMessage(err) {
        const name = err?.name || '';
        if (name === 'NotAllowedError' || name === 'PermissionDeniedError') {
            return 'Camera permission was denied. Allow camera access in your browser address bar and try again.';
        }
        if (name === 'NotFoundError' || name === 'DevicesNotFoundError') {
            return 'No camera was found on this device. Use "Scan Image", a USB scanner, or manual entry.';
        }
        if (name === 'NotReadableError' || name === 'TrackStartError') {
            return 'Your camera is currently in use by another app or tab. Close it and try again.';
        }
        return 'Could not start camera: ' + (err?.message || name || 'Unknown error');
    }

    camBtn?.addEventListener('click', async () => {
        if (stream) {
            stopCamera();
            return;
        }
        if (!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) {
            camStatus.textContent = 'Camera access requires http://localhost or HTTPS in your browser.';
            return;
        }
        if (typeof window.jsQR !== 'function') {
            camStatus.textContent = 'QR decoder library (assets/js/jsQR.js) failed to load. Refresh the page.';
            return;
        }

        camStatus.textContent = 'Requesting camera access…';
        try {
            try {
                stream = await navigator.mediaDevices.getUserMedia({
                    video: { facingMode: { ideal: 'environment' }, width: { ideal: 1280 }, height: { ideal: 720 } },
                    audio: false
                });
            } catch (constraintErr) {
                if (constraintErr?.name === 'OverconstrainedError' || constraintErr?.name === 'NotFoundError') {
                    stream = await navigator.mediaDevices.getUserMedia({ video: true, audio: false });
                } else {
                    throw constraintErr;
                }
            }

            camVideo.srcObject = stream;
            camVideo.setAttribute('playsinline', 'true');
            await camVideo.play();
            camVideo.style.display = 'block';
            camReticle.style.display = 'block';
            camPlaceholder.style.display = 'none';
            camBtn.textContent = 'Stop Camera';
            camStatus.textContent = 'Scanning… hold the student QR code inside the yellow frame.';

            const nativeDetector = ('BarcodeDetector' in window)
                ? new BarcodeDetector({ formats: ['qr_code'] })
                : null;

            const scheduleNext = () => {
                if (!stream) return;
                scanTimerId = setTimeout(tick, 140);
            };

            const tick = async () => {
                if (!stream) return;
                if (isDecoding || camVideo.readyState < 2 || camVideo.videoWidth === 0) {
                    scheduleNext();
                    return;
                }
                isDecoding = true;
                try {
                    let raw = null;
                    if (nativeDetector) {
                        try {
                            const codes = await nativeDetector.detect(camVideo);
                            if (codes.length > 0 && codes[0].rawValue) {
                                raw = extractTicketCode(codes[0].rawValue);
                            }
                        } catch (_) {}
                    }
                    if (!raw) {
                        raw = decodeFrame(camVideo, camVideo.videoWidth, camVideo.videoHeight, true);
                    }
                    if (raw) {
                        const now = Date.now();
                        if (raw !== lastCode || now - lastAt > 3000) {
                            lastCode = raw;
                            lastAt = now;
                            camStatus.textContent = 'Detected: ' + raw;
                            await submitCode(raw, 'qr');
                        }
                    }
                } catch (_) {
                    // Continue scanning subsequent frames
                } finally {
                    isDecoding = false;
                    scheduleNext();
                }
            };
            tick();
        } catch (err) {
            stopCamera();
            camStatus.textContent = cameraErrorMessage(err);
        }
    });

    // Scan QR from an uploaded screenshot or photo
    qrImageInput?.addEventListener('change', (e) => {
        const file = e.target.files?.[0];
        if (!file) return;
        const img = new Image();
        const objectUrl = URL.createObjectURL(file);
        img.onload = async () => {
            const raw = decodeFrame(img, img.naturalWidth, img.naturalHeight, false);
            URL.revokeObjectURL(objectUrl);
            qrImageInput.value = '';
            if (raw) {
                camStatus.textContent = 'Decoded from image: ' + raw;
                await submitCode(raw, 'qr');
            } else {
                camStatus.textContent = 'No QR code found in that image. Try a clearer crop or enter the code manually.';
                flashScanner(false);
                playBeep(false);
            }
        };
        img.onerror = () => {
            URL.revokeObjectURL(objectUrl);
            qrImageInput.value = '';
            camStatus.textContent = 'Could not read that image file.';
        };
        img.src = objectUrl;
    });
})();
</script>
HTML;
    ?>
<?php endif; ?>
<?php require __DIR__ . '/../includes/footer.php'; ?>
