<?php
declare(strict_types=1);

require_once __DIR__ . '/auth.php';

$pageTitle = $pageTitle ?? APP_NAME;
$activeNav = $activeNav ?? '';
$userRole  = current_user_role();
$userName  = current_user_name();
$menuItems = role_menu($userRole);
$flashes   = flash_get_all();
$extraHead = $extraHead ?? '';
$initials  = '';
foreach (preg_split('/\s+/', trim($userName)) ?: [] as $part) {
    if ($part !== '') {
        $initials .= strtoupper(mb_substr($part, 0, 1));
    }
    if (mb_strlen($initials) >= 2) {
        break;
    }
}
if ($initials === '') {
    $initials = 'U';
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= e($pageTitle) ?> | <?= e(APP_NAME) ?></title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Bricolage+Grotesque:opsz,wght@12..96,600;12..96,700;12..96,800&family=Figtree:wght@400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="<?= e(app_url('assets/css/style.css')) ?>?v=<?= (int) @filemtime(__DIR__ . '/../assets/css/style.css') ?>">
    <?= $extraHead ?>
</head>
<body class="app-body">
<div class="app-shell">
    <aside class="sidebar" id="sidebar" aria-label="Main navigation">
        <div class="sidebar-head">
            <a class="sidebar-brand" href="<?= e(app_url('dashboard.php')) ?>">
                <span class="brand-dot" aria-hidden="true"></span>
                <span><?= e(APP_NAME) ?></span>
            </a>
            <button type="button" class="sidebar-close" id="sidebarClose" aria-label="Close menu">&times;</button>
        </div>

        <nav class="sidebar-nav">
            <?php foreach ($menuItems as $item): ?>
                <a href="<?= e(app_url($item['url'])) ?>"
                   class="nav-link<?= $activeNav === $item['key'] ? ' is-active' : '' ?>">
                    <?= nav_icon_svg($item['icon']) ?>
                    <span><?= e($item['label']) ?></span>
                </a>
            <?php endforeach; ?>
        </nav>

        <div class="sidebar-foot">
            <div class="user-chip">
                <div class="avatar" aria-hidden="true"><?= e($initials) ?></div>
                <div class="user-meta">
                    <span class="user-name"><?= e($userName) ?></span>
                    <span class="user-role"><?= e(ucfirst($userRole)) ?></span>
                </div>
            </div>
            <a href="<?= e(app_url('logout.php')) ?>" class="nav-link nav-logout">
                <svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/><polyline points="16 17 21 12 16 7"/><line x1="21" y1="12" x2="9" y2="12"/></svg>
                <span>Log out</span>
            </a>
        </div>
    </aside>

    <div class="sidebar-backdrop" id="sidebarBackdrop"></div>

    <div class="app-main">
        <header class="topbar">
            <button type="button" class="menu-toggle" id="menuToggle" aria-label="Open menu">
                <svg viewBox="0 0 24 24" width="22" height="22" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><line x1="3" y1="6" x2="21" y2="6"/><line x1="3" y1="12" x2="21" y2="12"/><line x1="3" y1="18" x2="21" y2="18"/></svg>
            </button>
            <div class="topbar-title"><?= e($pageTitle) ?></div>
            <div class="topbar-right">
                <span class="role-pill role-<?= e($userRole) ?>"><?= e(ucfirst($userRole)) ?></span>
            </div>
        </header>

        <main class="app-content">
            <?php foreach ($flashes as $f): ?>
                <div class="alert alert-<?= e($f['type']) ?>" role="alert"><?= e($f['message']) ?></div>
            <?php endforeach; ?>
