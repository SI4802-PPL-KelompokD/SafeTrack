@php
    $user = Auth::user();
    $data = $dashboardData ?? null;
    $roleType = $data['role_type'] ?? ($user->isAdmin() ? 'admin' : ($user->department?->is_hse ? 'hse_employee' : 'employee'));
    $isAdmin = $roleType === 'admin';
    $isHseEmployee = $roleType === 'hse_employee';
    $periodLabel = $data['period_label'] ?? now()->locale('id')->translatedFormat('F Y');
    $summary = $data['summary'] ?? [];
    $chart = $data['activity_chart'] ?? ['days' => [], 'max_total' => 1, 'total_7_days' => 0];
    $latestHazards = $data['latest_hazards'] ?? collect();
    $latestInspections = $data['latest_inspections'] ?? collect();
    $sap = $data['sap'] ?? [];
    $sapConversions = $sap['conversions'] ?? ($sapSummary?->conversions ?? collect());
    $adminOverview = $data['admin_overview'] ?? null;
    $roleLabel = $user->role_label;
@endphp
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Ringkasan Workspace – SafeTrack</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    @if (file_exists(public_path('build/manifest.json')) || file_exists(public_path('hot')))
        @vite(['resources/css/app.css', 'resources/js/app.js'])
    @endif
    <style>
        :root {
            --font-main: 'Plus Jakarta Sans', system-ui, -apple-system, sans-serif;
            --bg-page: #f8fafc;
            --bg-surface: #ffffff;
            --border-light: #e2e8f0;
            --navy-dark: #0f2a4a;
            --navy-mid: #1e3a5f;
            --navy-btn: #102a45;
            --amber: #f59e0b;
            --amber-dark: #d97706;
            --amber-soft: #fffbeb;
            --emerald: #10b981;
            --emerald-dark: #047857;
            --emerald-soft: #ecfdf5;
            --blue: #2563eb;
            --blue-soft: #eff6ff;
            --red: #dc2626;
            --red-soft: #fef2f2;
            --text-heading: #0f172a;
            --text-body: #334155;
            --text-muted: #64748b;
            --sidebar-width: 260px;
            --radius-md: 12px;
            --radius-sm: 8px;
            --shadow-card: 0 1px 3px rgba(15, 23, 42, 0.05), 0 1px 2px rgba(15, 23, 42, 0.03);
        }

        *, *::before, *::after { box-sizing: border-box; margin: 0; padding: 0; }
        body {
            font-family: var(--font-main);
            background: var(--bg-page);
            color: var(--text-body);
            min-height: 100vh;
            -webkit-font-smoothing: antialiased;
        }
        a { color: inherit; }

        /* ── Layout Shell ── */
        .app-shell { display: flex; width: 100%; min-height: 100vh; }

        /* ── Sidebar ── */
        .app-sidebar {
            width: var(--sidebar-width);
            background: #ffffff;
            border-right: 1px solid var(--border-light);
            display: flex;
            flex-direction: column;
            position: fixed;
            top: 0; bottom: 0; left: 0;
            z-index: 40;
            overflow-y: auto;
            transition: transform 0.2s ease;
        }
        .brand-container {
            padding: 20px 20px 16px;
            display: flex;
            align-items: center;
            gap: 12px;
        }
        .brand-logo-icon {
            width: 36px; height: 36px;
            background: linear-gradient(135deg, #0f2a4a 0%, #1e3a5f 100%);
            border-radius: 9px;
            display: flex; align-items: center; justify-content: center;
            color: #f59e0b;
            flex-shrink: 0;
        }
        .brand-logo-icon svg { width: 20px; height: 20px; }
        .brand-title { font-size: 18px; font-weight: 800; color: #0f2a4a; letter-spacing: -0.02em; }
        .brand-title span { color: #d97706; }
        .brand-subtitle { font-size: 9.5px; font-weight: 700; color: var(--text-muted); text-transform: uppercase; letter-spacing: 0.08em; }

        .workspace-card {
            margin: 0 16px 14px;
            padding: 10px 12px;
            background: #f8fafc;
            border: 1px solid var(--border-light);
            border-radius: 10px;
        }
        .workspace-name { font-size: 12.5px; font-weight: 700; color: var(--text-heading); }
        .workspace-desc { font-size: 11px; color: #94a3b8; margin-top: 1px; }

        .nav-title { padding: 12px 20px 6px; font-size: 10.5px; font-weight: 700; color: #94a3b8; text-transform: uppercase; letter-spacing: 0.08em; }
        .menu-list { list-style: none; padding: 0 12px; margin-bottom: 6px; }
        .menu-link {
            display: flex; align-items: center; gap: 11px;
            padding: 9px 12px; font-size: 13.5px; font-weight: 500; color: #475569;
            text-decoration: none; border-radius: 7px; margin-bottom: 2px;
            transition: background 0.15s ease, color 0.15s ease;
        }
        .menu-link:hover { background: #f1f5f9; color: var(--text-heading); }
        .menu-link.active {
            background: var(--amber-soft);
            color: #92400e;
            font-weight: 700;
            border-left: 3.5px solid var(--amber);
            border-radius: 0 7px 7px 0;
        }
        .menu-link.active svg { color: var(--amber-dark); }
        .menu-link svg { width: 17px; height: 17px; color: #64748b; flex-shrink: 0; }

        .sidebar-footer {
            margin-top: auto; padding: 14px 16px; border-top: 1px solid var(--border-light);
            display: flex; align-items: center; justify-content: space-between; gap: 8px;
            background: #ffffff;
        }
        .user-avatar-badge {
            width: 34px; height: 34px; border-radius: 50%;
            background: #fef3c7; color: #92400e; display: flex; align-items: center; justify-content: center;
            font-size: 12px; font-weight: 700; text-decoration: none; overflow: hidden; flex-shrink: 0;
            transition: transform 0.15s ease, box-shadow 0.15s ease;
        }
        .user-avatar-badge:hover { transform: scale(1.06); box-shadow: 0 0 0 2px #f59e0b; }
        .btn-exit-form button {
            background: none; border: none; color: #94a3b8; cursor: pointer; padding: 5px;
            border-radius: 6px; display: flex; align-items: center; justify-content: center;
        }
        .btn-exit-form button:hover { color: #ef4444; background: #fef2f2; }

        /* ── Main Shell & Topbar ── */
        .app-main { flex: 1; margin-left: var(--sidebar-width); display: flex; flex-direction: column; min-width: 0; }
        .app-topbar {
            height: 64px; background: #ffffff; border-bottom: 1px solid var(--border-light);
            padding: 0 32px; display: flex; align-items: center; justify-content: space-between; gap: 16px;
            position: sticky; top: 0; z-index: 30;
        }
        .topbar-left { display: flex; align-items: center; gap: 12px; font-size: 13.5px; color: var(--text-muted); }
        .topbar-right { display: flex; align-items: center; gap: 12px; }
        .period-pill {
            display: inline-flex; align-items: center; gap: 6px;
            padding: 5px 11px; border-radius: 999px;
            background: #f1f5f9; color: #334155; font-size: 12px; font-weight: 600;
        }
        .mobile-menu-btn {
            display: none; border: 1px solid var(--border-light); background: #fff;
            width: 36px; height: 36px; border-radius: 8px; align-items: center; justify-content: center;
            cursor: pointer; color: #334155;
        }

        .content-area { padding: 28px 32px 40px; width: 100%; max-width: 1440px; margin: 0 auto; }

        /* ── Alerts ── */
        .alert-box {
            padding: 13px 16px; border-radius: 10px; margin-bottom: 20px; font-size: 13.5px;
            display: flex; align-items: center; justify-content: space-between; gap: 12px;
        }
        .alert-box.success { background: #ecfdf5; color: #065f46; border: 1px solid #a7f3d0; }
        .alert-box.error { background: #fef2f2; color: #991b1b; border: 1px solid #fecaca; }

        /* ── Error State Card ── */
        .error-state-card {
            background: #ffffff; border: 1px solid #fecaca; border-radius: var(--radius-md);
            padding: 40px 28px; text-align: center; box-shadow: var(--shadow-card);
        }
        .error-state-icon {
            width: 52px; height: 52px; border-radius: 14px; margin: 0 auto 14px;
            background: #fef2f2; color: #dc2626; display: flex; align-items: center; justify-content: center;
        }
        .error-state-card h2 { font-size: 18px; font-weight: 700; color: var(--text-heading); margin-bottom: 8px; }
        .error-state-card p { font-size: 14px; color: var(--text-muted); max-width: 480px; margin: 0 auto 20px; line-height: 1.6; }

        /* ── Hero Banner ── */
        .welcome-hero-card {
            background: linear-gradient(135deg, #0f2a4a 0%, #1b3d66 65%, #234c7d 100%);
            border-radius: 14px; padding: 26px 30px; color: #ffffff; margin-bottom: 24px;
            box-shadow: 0 8px 20px -6px rgba(15, 42, 74, 0.25);
            display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 20px;
            position: relative; overflow: hidden;
        }
        .welcome-hero-card::after {
            content: ''; position: absolute; right: -60px; top: -60px;
            width: 240px; height: 240px; border-radius: 50%;
            background: radial-gradient(circle, rgba(245, 158, 11, 0.18) 0%, transparent 70%);
            pointer-events: none;
        }
        .hero-badge {
            display: inline-flex; align-items: center; gap: 7px;
            padding: 4px 11px; border-radius: 999px;
            background: rgba(255, 255, 255, 0.12); border: 1px solid rgba(255, 255, 255, 0.2);
            font-size: 11px; font-weight: 700; letter-spacing: 0.04em; color: #fde68a;
            margin-bottom: 10px;
        }
        .welcome-hero-card h1 { font-size: 22px; font-weight: 800; margin-bottom: 6px; letter-spacing: -0.02em; }
        .welcome-hero-card p { font-size: 13.5px; color: #cbd5e1; max-width: 620px; line-height: 1.55; }
        .hero-actions { display: flex; flex-wrap: wrap; gap: 10px; position: relative; z-index: 2; }
        .btn-hero {
            display: inline-flex; align-items: center; gap: 7px;
            padding: 9px 15px; border-radius: 8px; font-size: 12.5px; font-weight: 600;
            text-decoration: none; transition: all 0.15s ease; border: 1px solid transparent;
        }
        .btn-hero-accent { background: var(--amber); color: #0f172a; }
        .btn-hero-accent:hover { background: #fbbf24; }
        .btn-hero-glass { background: rgba(255, 255, 255, 0.12); color: #ffffff; border-color: rgba(255, 255, 255, 0.22); }
        .btn-hero-glass:hover { background: rgba(255, 255, 255, 0.2); }

        /* ── Admin Strip ── */
        .admin-mini-strip {
            display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 14px;
            margin-bottom: 20px;
        }
        .mini-metric {
            background: #ffffff; border: 1px solid var(--border-light); border-radius: 10px;
            padding: 13px 16px; display: flex; align-items: center; justify-content: space-between;
            box-shadow: var(--shadow-card);
        }
        .mini-metric span { font-size: 12px; color: var(--text-muted); font-weight: 500; }
        .mini-metric strong { font-size: 18px; font-weight: 800; color: var(--text-heading); }
        .mini-metric.highlight { border-color: #fde68a; background: #fffdf5; }
        .mini-metric.highlight strong { color: #b45309; }

        /* ── KPI Summary Cards ── */
        .stats-row {
            display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 18px;
            margin-bottom: 24px;
        }
        .card-stat {
            background: #ffffff; border: 1px solid var(--border-light); border-radius: var(--radius-md);
            padding: 20px; box-shadow: var(--shadow-card); display: flex; flex-direction: column; justify-content: space-between;
        }
        .card-stat-top { display: flex; align-items: flex-start; justify-content: space-between; gap: 12px; margin-bottom: 12px; }
        .card-stat-label { font-size: 12.5px; font-weight: 600; color: var(--text-muted); }
        .card-stat-icon {
            width: 38px; height: 38px; border-radius: 10px;
            display: flex; align-items: center; justify-content: center; flex-shrink: 0;
        }
        .card-stat-icon svg { width: 20px; height: 20px; }
        .icon-amber { background: #fef3c7; color: #b45309; }
        .icon-navy { background: #e0e7ff; color: #1e3a8a; }
        .icon-emerald { background: #d1fae5; color: #047857; }
        .icon-blue { background: #dbeafe; color: #1d4ed8; }
        .card-stat-val { font-size: 30px; font-weight: 800; color: var(--text-heading); line-height: 1.1; letter-spacing: -0.02em; }
        .card-stat-sub { font-size: 12px; color: var(--text-muted); margin-top: 8px; display: flex; flex-wrap: wrap; gap: 6px; align-items: center; }

        /* ── Main Grid (Chart + SAP Panel) ── */
        .dashboard-grid {
            display: grid; grid-template-columns: minmax(0, 1.55fr) minmax(0, 1fr); gap: 20px;
            margin-bottom: 24px;
        }
        .panel-card {
            background: #ffffff; border: 1px solid var(--border-light); border-radius: var(--radius-md);
            box-shadow: var(--shadow-card); overflow: hidden; display: flex; flex-direction: column;
        }
        .panel-head {
            padding: 18px 22px; border-bottom: 1px solid #f1f5f9;
            display: flex; align-items: center; justify-content: space-between; gap: 12px; flex-wrap: wrap;
        }
        .panel-head h2 { font-size: 15.5px; font-weight: 700; color: var(--text-heading); }
        .panel-head p { font-size: 12px; color: var(--text-muted); margin-top: 2px; }
        .panel-body { padding: 20px 22px; flex: 1; }
        .panel-link {
            font-size: 12.5px; font-weight: 600; color: #1d4ed8; text-decoration: none;
            display: inline-flex; align-items: center; gap: 4px;
        }
        .panel-link:hover { text-decoration: underline; }

        /* ── 7-Day Activity Chart ── */
        .chart-legend { display: flex; flex-wrap: wrap; gap: 14px; font-size: 12px; color: #475569; margin-bottom: 16px; }
        .legend-item { display: inline-flex; align-items: center; gap: 6px; font-weight: 600; }
        .legend-dot { width: 10px; height: 10px; border-radius: 3px; display: inline-block; }
        .dot-hazard { background: #f59e0b; }
        .dot-inspection { background: #0f2a4a; }
        .dot-talk { background: #10b981; }

        .bar-chart-area {
            display: grid; grid-template-columns: repeat(7, minmax(0, 1fr)); gap: 12px;
            align-items: end; height: 220px; padding: 22px 6px 6px;
            border-bottom: 1px solid #e2e8f0;
            background: repeating-linear-gradient(to top, transparent, transparent 43px, #f8fafc 43px, #f8fafc 44px);
        }
        .bar-col {
            display: flex; flex-direction: column; align-items: center; height: 100%; justify-content: flex-end;
            position: relative;
        }
        .bar-total-num { font-size: 11px; font-weight: 700; color: #334155; margin-bottom: 5px; }
        .bar-stack {
            width: 100%; max-width: 38px; border-radius: 7px 7px 2px 2px; overflow: hidden;
            display: flex; flex-direction: column-reverse; background: #e2e8f0; min-height: 4px;
            transition: transform 0.15s ease;
        }
        .bar-col:hover .bar-stack { transform: translateY(-2px); }
        .bar-seg { width: 100%; transition: height 0.3s ease; }
        .seg-hazard { background: #f59e0b; }
        .seg-inspection { background: #0f2a4a; }
        .seg-talk { background: #10b981; }
        .bar-tooltip {
            display: none; position: absolute; bottom: calc(100% + 6px); left: 50%; transform: translateX(-50%);
            background: #0f172a; color: #ffffff; padding: 8px 10px; border-radius: 8px;
            font-size: 11px; line-height: 1.5; white-space: nowrap; z-index: 20;
            box-shadow: 0 10px 20px rgba(15, 23, 42, 0.25); pointer-events: none;
        }
        .bar-col:hover .bar-tooltip { display: block; }
        .bar-x-labels {
            display: grid; grid-template-columns: repeat(7, minmax(0, 1fr)); gap: 12px;
            padding: 10px 6px 0; text-align: center;
        }
        .bar-x-day { font-size: 11.5px; font-weight: 700; color: #334155; }
        .bar-x-date { font-size: 10.5px; color: #94a3b8; margin-top: 2px; }

        /* ── SAP & Target Progress ── */
        .sap-score-hero {
            background: linear-gradient(135deg, #f8fafc 0%, #eff6ff 100%);
            border: 1px solid #dbeafe; border-radius: 10px; padding: 16px;
            display: flex; align-items: center; justify-content: space-between; gap: 12px;
            margin-bottom: 16px;
        }
        .sap-score-num { font-size: 32px; font-weight: 800; color: var(--navy-dark); line-height: 1; }
        .sap-score-label { font-size: 12px; color: var(--text-muted); margin-top: 4px; }

        .sap-breakdown-grid {
            display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 10px;
            margin-bottom: 16px;
        }
        .sap-chip {
            background: #f8fafc; border: 1px solid var(--border-light); border-radius: 8px;
            padding: 10px 12px; display: flex; justify-content: space-between; align-items: center;
        }
        .sap-chip span { font-size: 12px; color: var(--text-muted); }
        .sap-chip strong { font-size: 14px; font-weight: 800; color: var(--text-heading); }

        .target-list { display: flex; flex-direction: column; gap: 12px; }
        .target-item-head { display: flex; justify-content: space-between; align-items: center; font-size: 12.5px; margin-bottom: 5px; }
        .target-item-head span { font-weight: 600; color: #334155; }
        .target-item-head strong { font-weight: 700; color: #0f172a; }
        .progress-track { width: 100%; height: 8px; background: #e2e8f0; border-radius: 999px; overflow: hidden; }
        .progress-fill { height: 100%; border-radius: 999px; transition: width 0.3s ease; }
        .fill-green { background: #10b981; }
        .fill-amber { background: #f59e0b; }
        .fill-navy { background: #0f2a4a; }

        /* ── Recent Lists Grid ── */
        .recent-grid { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 20px; }
        .list-table { width: 100%; border-collapse: collapse; font-size: 13px; }
        .list-table th {
            text-align: left; font-size: 11px; font-weight: 700; color: #64748b;
            text-transform: uppercase; letter-spacing: 0.04em;
            padding: 10px 16px; background: #f8fafc; border-bottom: 1px solid var(--border-light);
        }
        .list-table td { padding: 12px 16px; border-bottom: 1px solid #f1f5f9; vertical-align: middle; }
        .list-table tbody tr:last-child td { border-bottom: none; }
        .list-table tbody tr:hover { background: #fafbfc; }
        .row-title { font-weight: 700; color: var(--text-heading); text-decoration: none; display: block; }
        .row-title:hover { color: #1d4ed8; text-decoration: underline; }
        .row-sub { font-size: 11.5px; color: var(--text-muted); margin-top: 2px; }

        /* ── Badges ── */
        .badge {
            display: inline-flex; align-items: center; padding: 3px 9px;
            border-radius: 999px; font-size: 11px; font-weight: 700; white-space: nowrap;
        }
        .badge-green { background: #dcfce7; color: #166534; }
        .badge-amber { background: #fef3c7; color: #92400e; }
        .badge-red { background: #fee2e2; color: #991b1b; }
        .badge-blue { background: #dbeafe; color: #1e40af; }
        .badge-slate, .badge-gray { background: #f1f5f9; color: #475569; }

        /* ── Leaderboard ── */
        .leader-row {
            display: flex; align-items: center; justify-content: space-between; gap: 10px;
            padding: 9px 0; border-bottom: 1px solid #f1f5f9;
        }
        .leader-row:last-child { border-bottom: none; }
        .leader-rank {
            width: 24px; height: 24px; border-radius: 6px; background: #f1f5f9; color: #334155;
            font-size: 11.5px; font-weight: 800; display: flex; align-items: center; justify-content: center; flex-shrink: 0;
        }
        .leader-rank.top { background: #fef3c7; color: #92400e; }

        /* ── Empty State ── */
        .empty-box { padding: 32px 20px; text-align: center; color: var(--text-muted); font-size: 13px; }
        .empty-box strong { display: block; color: var(--text-heading); font-size: 14px; margin-bottom: 4px; }

        .btn-primary {
            display: inline-flex; align-items: center; gap: 6px;
            background: var(--navy-dark); color: #ffffff; border: none;
            padding: 9px 16px; border-radius: 8px; font-size: 13px; font-weight: 600;
            text-decoration: none; cursor: pointer;
        }
        .btn-primary:hover { background: var(--navy-mid); }

        .dash-footer {
            margin-top: 28px; padding-top: 16px; border-top: 1px solid var(--border-light);
            font-size: 11.5px; color: #94a3b8; display: flex; justify-content: space-between; flex-wrap: wrap; gap: 8px;
        }

        /* ── Responsive ── */
        @media (max-width: 1180px) {
            .stats-row { grid-template-columns: repeat(2, minmax(0, 1fr)); }
            .admin-mini-strip { grid-template-columns: repeat(2, minmax(0, 1fr)); }
            .dashboard-grid { grid-template-columns: 1fr; }
            .recent-grid { grid-template-columns: 1fr; }
        }
        @media (max-width: 820px) {
            .app-sidebar { transform: translateX(-100%); }
            .app-sidebar.open { transform: translateX(0); box-shadow: 0 20px 50px rgba(15, 23, 42, 0.25); }
            .app-main { margin-left: 0; }
            .mobile-menu-btn { display: inline-flex; }
            .app-topbar { padding: 0 16px; }
            .content-area { padding: 20px 16px 32px; }
            .stats-row { grid-template-columns: 1fr; }
            .admin-mini-strip { grid-template-columns: 1fr; }
        }
    </style>
    @include('partials.favicon')
</head>
<body>
<div class="app-shell">
    <aside class="app-sidebar" id="dashboardSidebar" role="navigation" aria-label="Navigasi SafeTrack">
        <div class="brand-container">
            <div class="brand-logo-icon">
                <svg viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
                    <path d="M12 2L4 5V11.5C4 16.5 7.4 21.1 12 22.3C16.6 21.1 20 16.5 20 11.5V5L12 2Z" fill="currentColor" fill-opacity="0.2" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/>
                    <path d="M9 12L11 14L15 9.5" stroke="#ffffff" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"/>
                </svg>
            </div>
            <div>
                <div class="brand-title">safe<span>Track</span></div>
                <div class="brand-subtitle">SAFETY MANAGEMENT</div>
            </div>
        </div>

        <div class="workspace-card">
            <div class="workspace-name">PT Sentra Industri</div>
            <div class="workspace-desc">Workspace demonstrasi</div>
        </div>

        @include('partials.sidebar-menu', ['linkClass' => 'menu-link', 'labelClass' => 'nav-title', 'listClass' => 'menu-list'])

        <div class="sidebar-footer">
            <div style="display:flex;align-items:center;gap:10px;min-width:0;">
                <a href="{{ route('profile.edit') }}" title="Kelola Profil" class="user-avatar-badge">
                    @if($user?->profile_photo_url)
                        <img src="{{ $user->profile_photo_url }}" alt="{{ $user->name }}" style="width:100%;height:100%;object-fit:cover;">
                    @else
                        {{ $user->initials }}
                    @endif
                </a>
                <div style="min-width:0;">
                    <div style="font-size:13px;font-weight:700;color:#0f172a;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;">{{ $user->name }}</div>
                    <div style="font-size:11px;color:#64748b;">{{ $roleLabel }}</div>
                </div>
            </div>
            <form method="POST" action="{{ route('logout') }}" class="btn-exit-form">
                @csrf
                <button type="submit" title="Keluar / Logout" id="btnLogoutDashboard">
                    <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.8" stroke="currentColor" style="width:18px;height:18px;">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M15.75 9V5.25A2.25 2.25 0 0013.5 3h-6a2.25 2.25 0 00-2.25 2.25v13.5A2.25 2.25 0 007.5 21h6a2.25 2.25 0 002.25-2.25V15M12 9l-3 3m0 0l3 3m-3-3h12.75" />
                    </svg>
                </button>
            </form>
        </div>
    </aside>

    <main class="app-main">
        <header class="app-topbar">
            <div class="topbar-left">
                <button type="button" class="mobile-menu-btn" id="btnToggleSidebar" aria-label="Buka menu navigasi">
                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M4 6h16M4 12h16M4 18h16"/>
                    </svg>
                </button>
                <span>Workspace</span>
                <span style="color:#cbd5e1;">&rsaquo;</span>
                <strong style="color:#0f172a;">Ringkasan</strong>
            </div>
            <div class="topbar-right">
                <span class="period-pill" aria-label="Periode aktif">Periode: {{ $periodLabel }}</span>
                <span style="font-size:12.5px;color:#64748b;">Halo, <strong>{{ $user->name }}</strong></span>
                <a href="{{ route('profile.edit') }}" title="Kelola Profil" class="user-avatar-badge" style="width:32px;height:32px;font-size:11px;">
                    @if($user?->profile_photo_url)
                        <img src="{{ $user->profile_photo_url }}" alt="{{ $user->name }}" style="width:100%;height:100%;object-fit:cover;">
                    @else
                        {{ $user->initials }}
                    @endif
                </a>
            </div>
        </header>

        <div class="content-area">
            @if (session('success'))
                <div class="alert-box success" role="alert">{{ session('success') }}</div>
            @endif
            @if (session('error'))
                <div class="alert-box error" role="alert">{{ session('error') }}</div>
            @endif

            {{-- UC-05 Error Situation: tampilkan pesan kesalahan dan data dashboard tidak ditampilkan --}}
            @if (! empty($dashboardError) || empty($data))
                <section class="error-state-card" role="alert" data-dashboard-error>
                    <div class="error-state-icon">
                        <svg width="26" height="26" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M12 9v3.75m9-.75a9 9 0 11-18 0 9 9 0 0118 0zm-9 3.75h.008v.008H12v-.008z" />
                        </svg>
                    </div>
                    <h2>Gagal Memuat Data Dashboard</h2>
                    <p>{{ $dashboardError ?? 'Data dashboard tidak dapat dimuat saat ini. Silakan coba lagi.' }}</p>
                    <a href="{{ route('dashboard') }}" class="btn-primary">Muat Ulang Dashboard</a>
                </section>
            @else
                {{-- Hero Banner Sesuai Role --}}
                <section class="welcome-hero-card" data-dashboard-role="{{ $roleType }}">
                    <div style="position:relative;z-index:2;">
                        <div class="hero-badge">
                            @if ($isAdmin)
                                RINGKASAN KESELURUHAN ORGANISASI &middot; {{ strtoupper($periodLabel) }}
                            @elseif ($isHseEmployee)
                                RINGKASAN PRIBADI &middot; KARYAWAN DEPARTEMEN HSE &middot; {{ strtoupper($periodLabel) }}
                            @else
                                RINGKASAN PRIBADI &middot; {{ strtoupper($user->department?->name ?? 'KARYAWAN') }} &middot; {{ strtoupper($periodLabel) }}
                            @endif
                        </div>
                        <h1>Selamat Datang, {{ $user->name }}!</h1>
                        <p>
                            @if ($isAdmin)
                                Pantau ringkasan keseluruhan laporan bahaya, inspeksi harian, safety talk, serta pencapaian SAP dari seluruh pengguna pada bulan {{ $periodLabel }}.
                            @elseif ($isHseEmployee)
                                Pantau ringkasan aktivitas keselamatan milik Anda beserta progres pencapaian terhadap target bulanan Departemen HSE pada bulan {{ $periodLabel }}.
                            @else
                                Pantau ringkasan laporan bahaya, inspeksi harian, safety talk, dan perolehan poin SAP K3 milik Anda pada bulan {{ $periodLabel }}.
                            @endif
                        </p>
                    </div>
                    <div class="hero-actions">
                        @if ($isAdmin)
                            <a href="{{ route('hazards.index') }}" class="btn-hero btn-hero-accent">Daftar Laporan Bahaya</a>
                            <a href="{{ route('sap.index') }}" class="btn-hero btn-hero-glass">Rekap SAP</a>
                            <a href="{{ route('admin.pengguna.index') }}" class="btn-hero btn-hero-glass">Kelola Karyawan</a>
                        @else
                            <a href="{{ route('daily-inspections.create') }}" class="btn-hero btn-hero-accent">+ Buat Inspeksi Harian</a>
                            <a href="{{ route('hazards.mine') }}" class="btn-hero btn-hero-glass">Laporan Saya</a>
                            <a href="{{ route('profile.edit') }}" class="btn-hero btn-hero-glass">Kelola Profil</a>
                        @endif
                    </div>
                </section>

                {{-- Ringkasan Operasional Khusus Admin --}}
                @if ($isAdmin && $adminOverview)
                    <section class="admin-mini-strip" aria-label="Ringkasan operasional organisasi">
                        <div class="mini-metric {{ $adminOverview['pending_verifications'] > 0 ? 'highlight' : '' }}">
                            <span>Menunggu Verifikasi</span>
                            <strong>{{ $adminOverview['pending_verifications'] }}</strong>
                        </div>
                        <div class="mini-metric">
                            <span>Karyawan Aktif</span>
                            <strong>{{ $adminOverview['active_employees'] }}</strong>
                        </div>
                        <div class="mini-metric">
                            <span>Departemen Aktif</span>
                            <strong>{{ $adminOverview['total_departments'] }}</strong>
                        </div>
                        <div class="mini-metric">
                            <span>Area Kerja Aktif</span>
                            <strong>{{ $adminOverview['active_work_areas'] }}</strong>
                        </div>
                    </section>
                @endif

                {{-- 4 Kartu Ringkasan Bulan Berjalan --}}
                <section class="stats-row" aria-label="Kartu ringkasan aktivitas bulan berjalan">
                    <article class="card-stat" data-stat-card="hazards">
                        <div class="card-stat-top">
                            <div class="card-stat-label">
                                {{ $isAdmin ? 'Total Laporan Bahaya' : 'Laporan Bahaya Saya' }}
                            </div>
                            <div class="card-stat-icon icon-amber">
                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M12 9v3.75m-9.303 3.376c-.866 1.5.217 3.374 1.948 3.374h14.71c1.73 0 2.813-1.874 1.948-3.374L13.949 3.378c-.866-1.5-3.032-1.5-3.898 0L2.697 16.126zM12 15.75h.007v.008H12v-.008z"/>
                                </svg>
                            </div>
                        </div>
                        <div class="card-stat-val">{{ $summary['hazards'] ?? 0 }}</div>
                        <div class="card-stat-sub">
                            <span class="badge badge-amber">Menunggu: {{ $summary['hazards_pending'] ?? 0 }}</span>
                            <span class="badge badge-blue">Proses: {{ $summary['hazards_in_progress'] ?? 0 }}</span>
                            <span class="badge badge-green">Close: {{ $summary['hazards_closed'] ?? 0 }}</span>
                        </div>
                    </article>

                    <article class="card-stat" data-stat-card="inspections">
                        <div class="card-stat-top">
                            <div class="card-stat-label">
                                {{ $isAdmin ? 'Total Inspeksi Harian' : 'Inspeksi Harian Saya' }}
                            </div>
                            <div class="card-stat-icon icon-navy">
                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M9 12h3.75M9 15h3.75M9 18h3.75m3 .75H18a2.25 2.25 0 002.25-2.25V6.108c0-1.135-.845-2.098-1.976-2.192a48.424 48.424 0 00-1.123-.08m-5.801 0c-.065.21-.1.433-.1.664 0 .414.336.75.75.75h4.5a.75.75 0 00.75-.75 2.25 2.25 0 00-.1-.664m-5.8 0A2.251 2.251 0 0113.5 2.25H15a2.25 2.25 0 012.15 1.586m-5.8 0c-.376.023-.75.05-1.124.08C9.095 4.01 8.25 4.973 8.25 6.108V19.5a2.25 2.25 0 002.25 2.25h.75"/>
                                </svg>
                            </div>
                        </div>
                        <div class="card-stat-val">{{ $summary['inspections'] ?? 0 }}</div>
                        <div class="card-stat-sub">
                            Bulan {{ $periodLabel }} &middot; {{ $isAdmin ? 'Seluruh area kerja' : 'Inspeksi tercatat' }}
                        </div>
                    </article>

                    <article class="card-stat" data-stat-card="safety-talks">
                        <div class="card-stat-top">
                            <div class="card-stat-label">
                                {{ $isAdmin ? 'Total Safety Talk' : 'Safety Talk Saya' }}
                            </div>
                            <div class="card-stat-icon icon-emerald">
                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M7.5 8.25h9m-9 3H12m-9.75 1.51c0 1.6 1.123 2.994 2.707 3.227 1.129.166 2.27.293 3.423.379.35.026.67.21.865.501L12 21l2.755-4.133a1.14 1.14 0 01.865-.501 48.172 48.172 0 003.423-.379c1.584-.233 2.707-1.626 2.707-3.228V6.741c0-1.602-1.123-2.995-2.707-3.228A48.394 48.394 0 0012 3c-2.392 0-4.744.175-7.043.513C3.373 3.746 2.25 5.14 2.25 6.741v6.018z"/>
                                </svg>
                            </div>
                        </div>
                        <div class="card-stat-val">{{ $summary['safety_talks'] ?? 0 }}</div>
                        <div class="card-stat-sub">
                            Bulan {{ $periodLabel }} &middot; {{ $isAdmin ? 'Seluruh materi & sesi' : 'Partisipasi Anda' }}
                        </div>
                    </article>

                    <article class="card-stat" data-stat-card="sap">
                        <div class="card-stat-top">
                            <div class="card-stat-label">
                                {{ $isAdmin ? 'Total Poin SAP K3' : 'Poin SAP K3' }}
                            </div>
                            <div class="card-stat-icon icon-blue">
                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M11.48 3.499a.562.562 0 011.04 0l2.125 5.111a.563.563 0 00.475.345l5.518.442c.499.04.701.663.321.988l-4.204 3.602a.563.563 0 00-.182.557l1.285 5.385a.562.562 0 01-.84.61l-4.725-2.885a.563.563 0 00-.586 0L6.982 20.54a.562.562 0 01-.84-.61l1.285-5.386a.562.562 0 00-.182-.557l-4.204-3.602a.563.563 0 01.321-.988l5.518-.442a.563.563 0 00.475-.345L11.48 3.5z"/>
                                </svg>
                            </div>
                        </div>
                        <div class="card-stat-val">{{ $sap['total_points'] ?? 0 }}</div>
                        <div class="card-stat-sub">
                            @if ($isAdmin)
                                Rata-rata {{ $sap['average_points'] ?? 0 }} poin &middot; {{ $sap['participating_employees'] ?? 0 }} aktif
                            @elseif ($isHseEmployee)
                                @if ($sapConversions->isNotEmpty() || ($sap['target_met'] ?? null) === true)
                                    <span class="badge badge-green">Target bulanan terpenuhi</span>
                                @elseif (($sap['target_met'] ?? null) === false)
                                    <span class="badge badge-amber">Target Belum Terpenuhi</span>
                                @else
                                    <span class="badge badge-slate">Belum Ada Target</span>
                                @endif
                            @else
                                @if ($sapConversions->isNotEmpty())
                                    @foreach ($sapConversions as $conversion)
                                        <span class="badge badge-green">{{ $conversion->keterangan }} ({{ $conversion->ambang_saat_konversi }} pts)</span>
                                    @endforeach
                                @elseif (($sap['reward_eligible'] ?? false) && ! empty($sap['eligible_reward']))
                                    <span class="badge badge-green">Reward: {{ $sap['eligible_reward']->name }}</span>
                                @else
                                    <span class="badge badge-slate">Progres Reward Bulan Ini</span>
                                @endif
                            @endif
                        </div>
                    </article>
                </section>

                {{-- Grid Utama: Grafik 7 Hari Terakhir + Panel Pencapaian SAP --}}
                <section class="dashboard-grid">
                    {{-- Grafik Aktivitas Keselamatan 7 Hari Terakhir --}}
                    <article class="panel-card" aria-label="Grafik aktivitas keselamatan 7 hari terakhir">
                        <div class="panel-head">
                            <div>
                                <h2>Grafik Aktivitas Keselamatan (7 Hari Terakhir)</h2>
                                <p>
                                    {{ $isAdmin ? 'Tren harian seluruh pengguna untuk Laporan Bahaya, Inspeksi Harian, dan Safety Talk.' : 'Tren kontribusi harian Anda dalam 7 hari terakhir.' }}
                                </p>
                            </div>
                            <span class="badge badge-blue">{{ $chart['total_7_days'] ?? 0 }} aktivitas</span>
                        </div>
                        <div class="panel-body">
                            <div class="chart-legend">
                                <span class="legend-item"><i class="legend-dot dot-hazard"></i> Laporan Bahaya</span>
                                <span class="legend-item"><i class="legend-dot dot-inspection"></i> Inspeksi Harian</span>
                                <span class="legend-item"><i class="legend-dot dot-talk"></i> Safety Talk</span>
                            </div>

                            @php $maxTotal = max(1, (int) ($chart['max_total'] ?? 1)); @endphp
                            <div class="bar-chart-area" data-chart="7-days">
                                @foreach ($chart['days'] as $day)
                                    @php
                                        $barHeightPx = $day['total'] > 0 ? max(10, (int) round(($day['total'] / $maxTotal) * 165)) : 4;
                                        $hazardPx = $day['total'] > 0 ? (int) round(($day['hazards'] / $day['total']) * $barHeightPx) : 0;
                                        $inspPx = $day['total'] > 0 ? (int) round(($day['inspections'] / $day['total']) * $barHeightPx) : 0;
                                        $talkPx = max(0, $barHeightPx - $hazardPx - $inspPx);
                                    @endphp
                                    <div class="bar-col" data-chart-date="{{ $day['date'] }}">
                                        <div class="bar-tooltip">
                                            <strong>{{ $day['full_label'] }}</strong><br>
                                            Laporan Bahaya: {{ $day['hazards'] }}<br>
                                            Inspeksi Harian: {{ $day['inspections'] }}<br>
                                            Safety Talk: {{ $day['safety_talks'] }}
                                        </div>
                                        <span class="bar-total-num">{{ $day['total'] }}</span>
                                        <div class="bar-stack" style="height: {{ $barHeightPx }}px;">
                                            @if ($day['total'] > 0)
                                                @if ($day['hazards'] > 0)
                                                    <div class="bar-seg seg-hazard" style="height: {{ max(3, $hazardPx) }}px;"></div>
                                                @endif
                                                @if ($day['inspections'] > 0)
                                                    <div class="bar-seg seg-inspection" style="height: {{ max(3, $inspPx) }}px;"></div>
                                                @endif
                                                @if ($day['safety_talks'] > 0)
                                                    <div class="bar-seg seg-talk" style="height: {{ max(3, $talkPx) }}px;"></div>
                                                @endif
                                            @endif
                                        </div>
                                    </div>
                                @endforeach
                            </div>
                            <div class="bar-x-labels">
                                @foreach ($chart['days'] as $day)
                                    <div>
                                        <div class="bar-x-day">{{ $day['day_label'] }}</div>
                                        <div class="bar-x-date">{{ $day['short_date'] }}</div>
                                    </div>
                                @endforeach
                            </div>
                        </div>
                    </article>

                    {{-- Panel Pencapaian SAP (Berbeda untuk Admin, Karyawan HSE, & Karyawan Non-HSE) --}}
                    <article class="panel-card" aria-label="Pencapaian SAP">
                        <div class="panel-head">
                            <div>
                                <h2>
                                    @if ($isAdmin)
                                        Pencapaian SAP Organisasi
                                    @elseif ($isHseEmployee)
                                        Pencapaian SAP &amp; Target Bulanan HSE
                                    @else
                                        Pencapaian SAP Pribadi
                                    @endif
                                </h2>
                                <p>Periode {{ $periodLabel }}</p>
                            </div>
                            @if ($isAdmin)
                                <a href="{{ route('sap.index') }}" class="panel-link">Detail SAP &rarr;</a>
                            @endif
                        </div>

                        <div class="panel-body">
                            @if ($isAdmin)
                                <div class="sap-score-hero">
                                    <div>
                                        <div class="sap-score-num">{{ $sap['total_points'] ?? 0 }}</div>
                                        <div class="sap-score-label">Akumulasi Poin SAP Seluruh Pengguna</div>
                                    </div>
                                    <span class="badge badge-blue">{{ $sap['total_recapped'] ?? 0 }} Karyawan</span>
                                </div>

                                <div class="sap-breakdown-grid">
                                    <div class="sap-chip">
                                        <span>Berpartisipasi</span>
                                        <strong>{{ $sap['participating_employees'] ?? 0 }}</strong>
                                    </div>
                                    <div class="sap-chip">
                                        <span>Rata-rata Poin</span>
                                        <strong>{{ $sap['average_points'] ?? 0 }}</strong>
                                    </div>
                                    <div class="sap-chip">
                                        <span>Target HSE Tercapai</span>
                                        <strong style="color:#047857;">{{ $sap['target_met_count'] ?? 0 }}</strong>
                                    </div>
                                    <div class="sap-chip">
                                        <span>Layak Reward</span>
                                        <strong style="color:#b45309;">{{ $sap['reward_eligible_count'] ?? 0 }}</strong>
                                    </div>
                                </div>

                                <div style="font-size:12px;font-weight:700;color:#475569;margin-bottom:8px;text-transform:uppercase;letter-spacing:0.04em;">
                                    Peringkat Poin Tertinggi Bulan Ini
                                </div>
                                @forelse ($sap['leaderboard'] ?? [] as $idx => $entry)
                                    <div class="leader-row">
                                        <div style="display:flex;align-items:center;gap:10px;min-width:0;">
                                            <span class="leader-rank {{ $idx === 0 ? 'top' : '' }}">{{ $idx + 1 }}</span>
                                            <div style="min-width:0;">
                                                <div style="font-size:13px;font-weight:700;color:#0f172a;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;">{{ $entry->user?->name ?? '-' }}</div>
                                                <div style="font-size:11px;color:#64748b;">{{ $entry->department?->name ?? '-' }}</div>
                                            </div>
                                        </div>
                                        <span class="badge badge-amber">{{ $entry->total_points }} poin</span>
                                    </div>
                                @empty
                                    <div class="empty-box" style="padding:18px 8px;">
                                        <strong>Belum ada rekap SAP</strong>
                                        Data rekapitulasi SAP bulan {{ $periodLabel }} belum tersedia.
                                    </div>
                                @endforelse
                            @else
                                <div class="sap-score-hero">
                                    <div>
                                        <div class="sap-score-num">{{ $sap['total_points'] ?? 0 }}</div>
                                        <div class="sap-score-label">Total Poin SAP Bulan {{ $periodLabel }}</div>
                                    </div>
                                    @if ($isHseEmployee)
                                        @if ($sapConversions->isNotEmpty() || ($sap['target_met'] ?? null) === true)
                                            <span class="badge badge-green">Target bulanan terpenuhi</span>
                                        @elseif (($sap['target_met'] ?? null) === false)
                                            <span class="badge badge-amber">Dalam Progres</span>
                                        @else
                                            <span class="badge badge-slate">Belum Ada Target</span>
                                        @endif
                                    @else
                                        @if ($sapConversions->isNotEmpty())
                                            <span class="badge badge-green">Hak Reward K3</span>
                                        @elseif (($sap['reward_eligible'] ?? false) && ! empty($sap['eligible_reward']))
                                            <span class="badge badge-green">{{ $sap['eligible_reward']->name }}</span>
                                        @else
                                            <span class="badge badge-blue">Karyawan</span>
                                        @endif
                                    @endif
                                </div>

                                <div class="sap-breakdown-grid">
                                    <div class="sap-chip">
                                        <span>Laporan Bahaya</span>
                                        <strong>{{ $sap['hazard_count'] ?? 0 }}</strong>
                                    </div>
                                    <div class="sap-chip">
                                        <span>Inspeksi Harian</span>
                                        <strong>{{ $sap['inspection_count'] ?? 0 }}</strong>
                                    </div>
                                    <div class="sap-chip">
                                        <span>Safety Talk</span>
                                        <strong>{{ $sap['safety_talk_count'] ?? 0 }}</strong>
                                    </div>
                                    <div class="sap-chip">
                                        <span>Resolusi Temuan</span>
                                        <strong>{{ $sap['resolution_count'] ?? 0 }}</strong>
                                    </div>
                                </div>

                                @if ($isHseEmployee)
                                    @if ($sapConversions->isNotEmpty())
                                        @php $hseConversion = $sapConversions->first(); @endphp
                                        <div style="margin-bottom:14px;padding:12px;border-radius:8px;background:#ecfdf5;border:1px solid #a7f3d0;" data-sap-hse-conversion>
                                            <div style="font-size:11.5px;font-weight:700;color:#047857;letter-spacing:0.02em;margin-bottom:4px;">
                                                Target K3 (HSE)
                                            </div>
                                            <div style="font-size:13px;font-weight:700;color:#065f46;">
                                                {{ $hseConversion->keterangan }}
                                            </div>
                                            <div style="font-size:12px;color:#047857;margin-top:2px;">
                                                Ambang {{ $hseConversion->ambang_saat_konversi }} pts (tercapai pada {{ $hseConversion->poin_saat_konversi }} pts)
                                            </div>
                                        </div>
                                    @elseif (($sap['target_met'] ?? null) !== null)
                                        <div style="margin-bottom:14px;padding:10px 12px;border-radius:8px;background:{{ $sap['target_met'] ? '#ecfdf5' : '#fef2f2' }};border:1px solid {{ $sap['target_met'] ? '#a7f3d0' : '#fecaca' }};">
                                            <div style="font-size:11.5px;font-weight:700;color:{{ $sap['target_met'] ? '#047857' : '#b91c1c' }};letter-spacing:0.02em;margin-bottom:2px;">
                                                Target K3 (HSE)
                                            </div>
                                            <div style="font-size:12.5px;font-weight:700;color:{{ $sap['target_met'] ? '#065f46' : '#991b1b' }};">
                                                {{ $sap['target_met'] ? 'Target bulanan terpenuhi' : 'Belum Terpenuhi' }}
                                            </div>
                                        </div>
                                    @endif

                                    <div style="font-size:12px;font-weight:700;color:#475569;margin-bottom:10px;text-transform:uppercase;letter-spacing:0.04em;">
                                        Pencapaian Terhadap Target Bulanan HSE
                                    </div>
                                    @if (! empty($sap['targets']))
                                        <div class="target-list" data-hse-targets>
                                            @foreach ($sap['targets'] as $item)
                                                <div>
                                                    <div class="target-item-head">
                                                        <span>{{ $item['label'] }}</span>
                                                        <strong>{{ $item['actual'] }} / {{ $item['target'] }} ({{ $item['percent'] }}%)</strong>
                                                    </div>
                                                    <div class="progress-track">
                                                        <div class="progress-fill {{ $item['met'] ? 'fill-green' : 'fill-amber' }}" style="width: {{ $item['percent'] }}%;"></div>
                                                    </div>
                                                </div>
                                            @endforeach
                                        </div>
                                    @else
                                        <div class="empty-box" style="padding:14px 10px;background:#f8fafc;border-radius:8px;border:1px dashed #cbd5e1;">
                                            Belum ada target bulanan yang ditetapkan untuk periode {{ $periodLabel }}.
                                        </div>
                                    @endif
                                @else
                                    <div style="font-size:12px;font-weight:700;color:#475569;margin-bottom:10px;text-transform:uppercase;letter-spacing:0.04em;">
                                        Hak Reward K3 &amp; Progres Reward Keselamatan
                                    </div>
                                    @if ($sapConversions->isNotEmpty())
                                        <div style="display:flex;flex-wrap:wrap;gap:6px;margin-bottom:12px;" data-sap-conversions>
                                            @foreach ($sapConversions as $conversion)
                                                <span class="badge badge-amber" style="padding:5px 10px;font-size:12px;">
                                                    {{ $conversion->keterangan }} ({{ $conversion->ambang_saat_konversi }} pts)
                                                </span>
                                            @endforeach
                                        </div>
                                    @elseif (($sap['reward_eligible'] ?? false) && ! empty($sap['eligible_reward']))
                                        <div style="padding:12px;border-radius:8px;background:#ecfdf5;border:1px solid #a7f3d0;font-size:12.5px;color:#065f46;margin-bottom:12px;">
                                            Selamat! Anda telah memenuhi syarat reward <strong>{{ $sap['eligible_reward']->name }}</strong> pada bulan ini.
                                        </div>
                                    @endif

                                    @if (! empty($sap['next_reward']))
                                        <div class="target-item-head">
                                            <span>Menuju: {{ $sap['next_reward']['name'] }}</span>
                                            <strong>{{ $sap['total_points'] ?? 0 }} / {{ $sap['next_reward']['required_points'] }} poin</strong>
                                        </div>
                                        <div class="progress-track" style="margin-bottom:8px;">
                                            <div class="progress-fill fill-navy" style="width: {{ $sap['next_reward']['percent'] }}%;"></div>
                                        </div>
                                        <div style="font-size:12px;color:#64748b;">
                                            Butuh <strong>{{ $sap['next_reward']['remaining_points'] }} poin</strong> lagi untuk mencapai reward berikutnya.
                                        </div>
                                    @elseif ($sapConversions->isEmpty() && ! (($sap['reward_eligible'] ?? false) && ! empty($sap['eligible_reward'])))
                                        <div style="font-size:12.5px;color:#64748b;line-height:1.55;">
                                            Belum Capai Ambang. Tingkatkan kontribusi laporan bahaya, inspeksi harian, dan safety talk Anda untuk mengumpulkan poin SAP bulanan.
                                        </div>
                                    @endif
                                @endif
                            @endif
                        </div>
                    </article>
                </section>

                {{-- Grid Bawah: Laporan Bahaya Terbaru & Inspeksi Harian Terbaru --}}
                <section class="recent-grid">
                    {{-- Laporan Bahaya Terbaru --}}
                    <article class="panel-card" aria-label="Laporan bahaya terbaru">
                        <div class="panel-head">
                            <div>
                                <h2>Laporan Bahaya Terbaru</h2>
                                <p>{{ $isAdmin ? '5 laporan bahaya terakhir dari seluruh pengguna.' : '5 laporan bahaya terakhir yang Anda kirimkan.' }}</p>
                            </div>
                            <a href="{{ $isAdmin ? route('hazards.index') : route('hazards.mine') }}" class="panel-link">Lihat semua &rarr;</a>
                        </div>
                        @if ($latestHazards->isEmpty())
                            <div class="empty-box">
                                <strong>Belum ada laporan bahaya</strong>
                                {{ $isAdmin ? 'Laporan bahaya dari karyawan akan tampil di sini.' : 'Laporan bahaya yang Anda buat akan tampil di sini.' }}
                            </div>
                        @else
                            <div style="overflow-x:auto;">
                                <table class="list-table">
                                    <thead>
                                        <tr>
                                            <th>Laporan</th>
                                            @if ($isAdmin)
                                                <th>Pelapor</th>
                                            @endif
                                            <th>Risiko</th>
                                            <th>Status</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        @foreach ($latestHazards as $report)
                                            <tr>
                                                <td>
                                                    <a href="{{ route('hazards.show', $report) }}" class="row-title">{{ $report->title }}</a>
                                                    <div class="row-sub">
                                                        {{ $report->code() }} &middot; {{ optional($report->reported_at)->locale('id')->translatedFormat('d M Y') }}
                                                    </div>
                                                </td>
                                                @if ($isAdmin)
                                                    <td>
                                                        <div style="font-weight:600;color:#0f172a;">{{ $report->reporter?->name ?? '-' }}</div>
                                                        <div class="row-sub">{{ $report->reporterDepartment?->name ?? '-' }}</div>
                                                    </td>
                                                @endif
                                                <td>
                                                    <span class="badge badge-{{ $report->riskBadge() }}">{{ $report->riskLabel() }}</span>
                                                </td>
                                                <td>
                                                    <span class="badge badge-{{ $report->statusBadge() }}">{{ $report->statusLabel() }}</span>
                                                </td>
                                            </tr>
                                        @endforeach
                                    </tbody>
                                </table>
                            </div>
                        @endif
                    </article>

                    {{-- Inspeksi Harian Terbaru --}}
                    <article class="panel-card" aria-label="Inspeksi harian terbaru">
                        <div class="panel-head">
                            <div>
                                <h2>Inspeksi Harian Terbaru</h2>
                                <p>{{ $isAdmin ? '5 inspeksi harian terakhir dari seluruh pengguna.' : '5 inspeksi harian terakhir yang Anda lakukan.' }}</p>
                            </div>
                            <a href="{{ route('daily-inspections.index') }}" class="panel-link">Lihat semua &rarr;</a>
                        </div>
                        @if ($latestInspections->isEmpty())
                            <div class="empty-box">
                                <strong>Belum ada inspeksi harian</strong>
                                {{ $isAdmin ? 'Inspeksi harian yang dikirim karyawan akan tampil di sini.' : 'Inspeksi harian yang Anda kirim akan tampil di sini.' }}
                            </div>
                        @else
                            <div style="overflow-x:auto;">
                                <table class="list-table">
                                    <thead>
                                        <tr>
                                            <th>Area &amp; Shift</th>
                                            @if ($isAdmin)
                                                <th>Inspektor</th>
                                            @endif
                                            <th>Tanggal</th>
                                            <th>Status</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        @foreach ($latestInspections as $inspection)
                                            <tr>
                                                <td>
                                                    <div style="font-weight:700;color:#0f172a;">{{ $inspection->workArea?->name ?? '-' }}</div>
                                                    <div class="row-sub">Shift {{ $inspection->shift?->name ?? '-' }}</div>
                                                </td>
                                                @if ($isAdmin)
                                                    <td style="font-weight:600;color:#334155;">{{ $inspection->inspector?->name ?? '-' }}</td>
                                                @endif
                                                <td style="white-space:nowrap;color:#475569;">
                                                    {{ \Carbon\Carbon::parse($inspection->inspection_date)->locale('id')->translatedFormat('d M Y') }}
                                                </td>
                                                <td>
                                                    @php
                                                        $inspStatus = (string) ($inspection->status ?? 'submitted');
                                                        $inspBadge = match ($inspStatus) {
                                                            'closed', 'reviewed' => 'green',
                                                            'submitted' => 'blue',
                                                            default => 'slate',
                                                        };
                                                        $inspLabel = match ($inspStatus) {
                                                            'submitted' => 'Terkirim',
                                                            'reviewed' => 'Ditinjau',
                                                            'closed' => 'Selesai',
                                                            default => ucfirst($inspStatus),
                                                        };
                                                    @endphp
                                                    <span class="badge badge-{{ $inspBadge }}">{{ $inspLabel }}</span>
                                                </td>
                                            </tr>
                                        @endforeach
                                    </tbody>
                                </table>
                            </div>
                        @endif
                    </article>
                </section>
            @endif

            <footer class="dash-footer">
                <span>&copy; {{ date('Y') }} SafeTrack Safety Management System.</span>
                <span>Data aktual bulan berjalan &middot; {{ $periodLabel }}</span>
            </footer>
        </div>
    </main>
</div>

<script>
    (function () {
        var btn = document.getElementById('btnToggleSidebar');
        var sidebar = document.getElementById('dashboardSidebar');
        if (btn && sidebar) {
            btn.addEventListener('click', function () {
                sidebar.classList.toggle('open');
            });
        }
    })();
</script>
</body>
</html>
