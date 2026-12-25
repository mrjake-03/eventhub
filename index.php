<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/auth.php';

$isLoggedIn = is_logged_in();
$ctaUrl = app_url($isLoggedIn ? 'dashboard.php' : 'login.php');
$ctaLabel = $isLoggedIn ? 'Go to Dashboard' : 'Get Started';

// Pull live public counts & a few upcoming approved events for the homepage
$upcomingCount = 0;
$venueCount = 0;
$regCount = 0;
$upcomingEvents = [];

try {
    $upcomingCount = (int) $pdo->query("SELECT COUNT(*) FROM events WHERE status = 'approved' AND end_datetime >= NOW()")->fetchColumn();
    $venueCount = (int) $pdo->query('SELECT COUNT(*) FROM venues WHERE is_active = 1')->fetchColumn();
    $regCount = (int) $pdo->query("SELECT COUNT(*) FROM registrations WHERE status = 'registered'")->fetchColumn();
    $upcomingEvents = $pdo->query(
        "SELECT e.title, e.category, e.start_datetime, e.end_datetime, v.venue_name, v.location
         FROM events e
         LEFT JOIN venues v ON v.venue_id = e.venue_id
         WHERE e.status = 'approved' AND e.end_datetime >= NOW()
         ORDER BY e.start_datetime ASC
         LIMIT 3"
    )->fetchAll();
} catch (Throwable $ignored) {
    // Keep homepage accessible even if tables are still being set up.
}

$cssVer = (int) @filemtime(__DIR__ . '/assets/css/style.css');
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= e(APP_NAME) ?> — Campus Events, Approvals &amp; QR Attendance</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Bricolage+Grotesque:opsz,wght@12..96,600;12..96,700;12..96,800&family=Figtree:wght@400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="<?= e(app_url('assets/css/style.css')) ?>?v=<?= $cssVer ?>">
</head>
<body class="landing-body">

<header class="landing-nav">
    <div class="landing-wrap landing-nav-inner">
        <a class="landing-brand" href="<?= e(app_url('index.php')) ?>">
            <span class="brand-dot" aria-hidden="true"></span>
            <span>EventHub</span>
        </a>

        <nav class="landing-links" aria-label="Homepage sections">
            <a href="#features">Features</a>
            <a href="#how-it-works">How It Works</a>
            <a href="#roles">Who It's For</a>
            <?php if (!empty($upcomingEvents)): ?>
                <a href="#upcoming">Upcoming</a>
            <?php endif; ?>
        </nav>

        <div class="landing-nav-actions">
            <a class="btn btn-accent btn-sm btn-inline" href="<?= e($ctaUrl) ?>"><?= e($ctaLabel) ?></a>
        </div>
    </div>
</header>

<main>
    <section class="landing-hero">
        <div class="landing-wrap landing-hero-grid">
            <div class="landing-hero-copy">
                <span class="landing-eyebrow">Campus Event Management Platform</span>
                <h1>Every campus event, approval, and check-in — in one hub.</h1>
                <p>
                    EventHub connects students, organizers, approvers, and administrators in one simple workflow.
                    Create event proposals, prevent venue double-bookings automatically, issue scannable QR tickets,
                    and track live attendance without paper sign-in sheets.
                </p>
                <div class="landing-hero-cta">
                    <a class="btn btn-accent btn-inline btn-lg" href="<?= e($ctaUrl) ?>">
                        <?= e($ctaLabel) ?> <span aria-hidden="true">&rarr;</span>
                    </a>
                    <a class="btn btn-ghost btn-inline btn-lg" href="#how-it-works">See How It Works</a>
                </div>

                <div class="landing-stats" aria-label="EventHub live overview">
                    <div>
                        <strong><?= $upcomingCount ?></strong>
                        <span>Upcoming Events</span>
                    </div>
                    <div>
                        <strong><?= $venueCount ?></strong>
                        <span>Active Venues</span>
                    </div>
                    <div>
                        <strong><?= $regCount ?></strong>
                        <span>Registrations</span>
                    </div>
                </div>
            </div>

            <div class="landing-hero-visual" aria-hidden="true">
                <div class="landing-ticket-glow"></div>
                <div class="ticket landing-ticket">
                    <div class="ticket-main">
                        <p class="ticket-label">EventHub &middot; Live Ticket</p>
                        <p class="ticket-title">Campus Tech Summit</p>
                        <p class="ticket-detail">Main Auditorium, 2nd Floor</p>
                        <p class="ticket-detail">Instant QR Check-In Ready</p>
                        <span class="landing-ticket-badge">Verified Registration</span>
                    </div>
                    <div class="ticket-stub">
                        <img src="<?= e(app_url('assets/img/qr-sample.svg')) ?>" alt="" width="86" height="86">
                        <div>
                            <p>Show this ticket at the entrance to check in within seconds.</p>
                            <div class="ticket-code-pill">EVH-SAMPLE01</div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </section>

    <section class="landing-section" id="features">
        <div class="landing-wrap">
            <div class="landing-section-head">
                <span class="section-kicker">Features</span>
                <h2>Built for smooth campus events from draft to check-in</h2>
                <p>No spreadsheets, no double-booked halls, and no lost attendance sheets.</p>
            </div>

            <div class="landing-feature-grid">
                <article class="landing-card">
                    <div class="landing-icon tone-navy"><?= nav_icon_svg('calendar') ?></div>
                    <h3>Smart Event Scheduling</h3>
                    <p>Organizers draft events with venue, capacity, and registration deadlines, then submit for approval in one click.</p>
                </article>

                <article class="landing-card">
                    <div class="landing-icon tone-marigold"><?= nav_icon_svg('check-square') ?></div>
                    <h3>Venue Conflict Checks</h3>
                    <p>Approvers automatically see overlapping approved or pending bookings and capacity warnings before approving any event.</p>
                </article>

                <article class="landing-card">
                    <div class="landing-icon tone-teal"><?= nav_icon_svg('ticket') ?></div>
                    <h3>Instant QR Tickets</h3>
                    <p>Registered students get a unique printable ticket with a scannable QR code — generated completely offline with zero delays.</p>
                </article>

                <article class="landing-card">
                    <div class="landing-icon tone-green"><?= nav_icon_svg('qr') ?></div>
                    <h3>Fast Door Scanning</h3>
                    <p>Scan tickets with any webcam, mobile camera, USB scanner, or uploaded image. Duplicate and wrong-event tickets are blocked automatically.</p>
                </article>

                <article class="landing-card">
                    <div class="landing-icon tone-navy"><?= nav_icon_svg('mail') ?></div>
                    <h3>Confirmations &amp; Reminders</h3>
                    <p>Automatic registration confirmations, approval feedback, password resets, and one-click 24-hour event reminder batches.</p>
                </article>

                <article class="landing-card">
                    <div class="landing-icon tone-marigold"><?= nav_icon_svg('bar-chart') ?></div>
                    <h3>Reports &amp; Audit Logs</h3>
                    <p>View live attendance rates, venue utilization, and category breakdowns — and export CSV reports or review full security logs anytime.</p>
                </article>
            </div>
        </div>
    </section>

    <section class="landing-section landing-section-alt" id="how-it-works">
        <div class="landing-wrap">
            <div class="landing-section-head">
                <span class="section-kicker">How It Works</span>
                <h2>Four steps from idea to verified attendance</h2>
            </div>

            <div class="landing-steps">
                <div class="landing-step">
                    <span class="step-num">1</span>
                    <h3>Create &amp; Submit</h3>
                    <p>An organizer sets the title, venue, date, and capacity, then submits the draft for review.</p>
                </div>
                <div class="landing-step">
                    <span class="step-num">2</span>
                    <h3>Verify &amp; Approve</h3>
                    <p>An approver checks venue conflicts and capacity, then approves or sends clear feedback.</p>
                </div>
                <div class="landing-step">
                    <span class="step-num">3</span>
                    <h3>Register &amp; Get QR</h3>
                    <p>Students browse the event calendar, reserve their spot, and receive a unique QR ticket.</p>
                </div>
                <div class="landing-step">
                    <span class="step-num">4</span>
                    <h3>Scan &amp; Report</h3>
                    <p>On event day, organizers scan QR codes for instant check-in and export clean attendance reports.</p>
                </div>
            </div>
        </div>
    </section>

    <section class="landing-section" id="roles">
        <div class="landing-wrap">
            <div class="landing-section-head">
                <span class="section-kicker">Role-Based Workspaces</span>
                <h2>A tailored dashboard for everyone on campus</h2>
            </div>

            <div class="landing-role-grid">
                <div class="landing-role-card">
                    <span class="role-pill role-student">Student</span>
                    <h3>Find events &amp; keep tickets handy</h3>
                    <p>Browse upcoming events in list or month-grid view, register in one click, and pull up your QR ticket anytime.</p>
                </div>
                <div class="landing-role-card">
                    <span class="role-pill role-organizer">Organizer</span>
                    <h3>Run events without the hassle</h3>
                    <p>Draft submissions, track seat fill, send reminders, scan attendees in live, and export attendance rosters.</p>
                </div>
                <div class="landing-role-card">
                    <span class="role-pill role-approver">Approver</span>
                    <h3>Approve with total confidence</h3>
                    <p>Review pending requests in one queue with automatic conflict detection and instant organizer notifications.</p>
                </div>
                <div class="landing-role-card">
                    <span class="role-pill role-admin">Admin</span>
                    <h3>Stay in full control</h3>
                    <p>Manage user accounts, unlock locked logins, maintain campus venues, inspect emails, and monitor audit logs.</p>
                </div>
            </div>
        </div>
    </section>

    <?php if (!empty($upcomingEvents)): ?>
        <section class="landing-section landing-section-alt" id="upcoming">
            <div class="landing-wrap">
                <div class="landing-section-head">
                    <span class="section-kicker">Happening Soon</span>
                    <h2>Upcoming approved campus events</h2>
                    <p>Log in as a student to reserve your spot and receive your QR ticket.</p>
                </div>

                <div class="grid-3">
                    <?php foreach ($upcomingEvents as $ev): ?>
                        <article class="event-card">
                            <div class="event-card-top">
                                <span class="badge badge-logged"><?= e($ev['category']) ?></span>
                                <span class="badge badge-approved">Open</span>
                            </div>
                            <h3><?= e($ev['title']) ?></h3>
                            <div class="event-meta">
                                <span><strong>When:</strong> <?= e(format_datetime($ev['start_datetime'])) ?></span>
                                <span><strong>Venue:</strong> <?= e($ev['venue_name'] ?? 'TBA') ?><?php if (!empty($ev['location'])): ?> (<?= e($ev['location']) ?>)<?php endif; ?></span>
                            </div>
                            <div class="event-card-foot">
                                <a class="btn btn-sm btn-inline" href="<?= e(app_url($isLoggedIn ? 'student/calendar.php' : 'login.php')) ?>">
                                    <?= $isLoggedIn ? 'View Calendar' : 'Get Started to Join' ?>
                                </a>
                            </div>
                        </article>
                    <?php endforeach; ?>
                </div>
            </div>
        </section>
    <?php endif; ?>

    <section class="landing-cta-band">
        <div class="landing-wrap landing-cta-inner">
            <div>
                <h2>Ready to manage your next campus event?</h2>
                <p>Sign in to access your role dashboard, event calendar, or QR scanner.</p>
            </div>
            <a class="btn btn-accent btn-inline btn-lg" href="<?= e($ctaUrl) ?>">
                <?= e($ctaLabel) ?> <span aria-hidden="true">&rarr;</span>
            </a>
        </div>
    </section>
</main>

<footer class="landing-footer">
    <div class="landing-wrap landing-footer-inner">
        <div class="landing-brand" style="font-size:1.1rem;">
            <span class="brand-dot" aria-hidden="true"></span>
            <span>EventHub</span>
        </div>
        <p class="mb-0 text-sm text-muted">Campus Events, Approvals &amp; QR Attendance System.</p>
        <a class="link text-sm" href="<?= e($ctaUrl) ?>"><?= e($ctaLabel) ?></a>
    </div>
</footer>

</body>
</html>
