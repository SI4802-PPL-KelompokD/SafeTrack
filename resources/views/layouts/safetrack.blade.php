<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>@yield('title', 'SafeTrack') – SafeTrack</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    @if (file_exists(public_path('build/manifest.json')) || file_exists(public_path('hot')))
        @vite(['resources/css/app.css', 'resources/js/app.js'])
    @endif
    <style>
        :root {
            --font-main: 'Plus Jakarta Sans', system-ui, -apple-system, sans-serif;
            --bg-page: #f8fafc; --bg-surface: #ffffff; --border-light: #e2e8f0;
            --navy-dark: #0f2a4a; --text-heading: #0f172a; --text-body: #334155; --text-muted: #64748b;
            --sidebar-width: 260px; --radius-md: 10px;
        }
        *, *::before, *::after { box-sizing: border-box; margin: 0; padding: 0; }
        body { font-family: var(--font-main); background: var(--bg-page); color: var(--text-body); min-height: 100vh; display: flex; font-size: 14px; }
        a { color: inherit; }
        .app-shell { display: flex; width: 100%; min-height: 100vh; }
        .app-sidebar { width: var(--sidebar-width); background: #fff; border-right: 1px solid var(--border-light); display: flex; flex-direction: column; position: fixed; top: 0; bottom: 0; left: 0; z-index: 40; overflow-y: auto; }
        .brand-container { padding: 20px 20px 16px; display: flex; align-items: center; gap: 12px; }
        .brand-logo-icon { width: 36px; height: 36px; background: linear-gradient(135deg, #0f2a4a 0%, #1e3a5f 100%); border-radius: 9px; display: flex; align-items: center; justify-content: center; color: #f59e0b; }
        .brand-logo-icon svg { width: 20px; height: 20px; }
        .brand-title { font-size: 18px; font-weight: 800; color: #0f2a4a; }
        .brand-title span { color: #d97706; }
        .brand-subtitle { font-size: 9.5px; font-weight: 700; color: var(--text-muted); text-transform: uppercase; }
        .nav-title { padding: 12px 20px 6px; font-size: 11px; font-weight: 700; color: #94a3b8; text-transform: uppercase; }
        .menu-list { list-style: none; padding: 0 12px; }
        .menu-link { display: flex; align-items: center; gap: 11px; padding: 9px 12px; font-size: 13.5px; font-weight: 500; color: #475569; text-decoration: none; border-radius: 6px; }
        .menu-link:hover { background: #f1f5f9; color: var(--text-heading); }
        .menu-link.active { background: #0f2a4a; color: #fff; font-weight: 600; }
        .menu-link.active svg { color: #fff; }
        .menu-link svg { width: 17px; height: 17px; color: #64748b; flex-shrink: 0; }
        .sidebar-footer { margin-top: auto; padding: 14px 16px; border-top: 1px solid var(--border-light); display: flex; align-items: center; justify-content: space-between; }
        .user-avatar-badge { width: 34px; height: 34px; border-radius: 50%; background: #fef3c7; color: #92400e; display: flex; align-items: center; justify-content: center; font-size: 12px; font-weight: 700; }
        .btn-exit-form button { background: none; border: none; color: #94a3b8; cursor: pointer; padding: 4px; display: flex; }
        .btn-exit-form button:hover { color: #ef4444; }
        .app-main { flex: 1; margin-left: var(--sidebar-width); display: flex; flex-direction: column; min-width: 0; }
        .app-topbar { height: 64px; background: #fff; border-bottom: 1px solid var(--border-light); padding: 0 32px; display: flex; align-items: center; justify-content: space-between; }
        .content-area { padding: 28px 36px; width: 100%; max-width: 1280px; }

        .alert-box { padding: 12px 16px; border-radius: 8px; margin-bottom: 18px; font-size: 13.5px; }
        .alert-box.success { background: #ecfdf5; color: #065f46; border: 1px solid #a7f3d0; }
        .alert-box.error { background: #fef2f2; color: #991b1b; border: 1px solid #fecaca; }

        .page-head { display: flex; justify-content: space-between; align-items: flex-end; gap: 16px; margin-bottom: 20px; flex-wrap: wrap; }
        .kicker { font-size: 11px; font-weight: 700; letter-spacing: .06em; color: #d97706; text-transform: uppercase; margin-bottom: 4px; }
        .page-head h1 { font-size: 24px; font-weight: 800; color: var(--text-heading); }
        .page-head p { color: var(--text-muted); margin-top: 4px; max-width: 640px; }
        .panel { background: #fff; border: 1px solid var(--border-light); border-radius: 12px; padding: 20px; margin-bottom: 20px; }
        .panel h2 { font-size: 15px; font-weight: 700; color: var(--text-heading); margin-bottom: 12px; }
        .stats-row { display: grid; grid-template-columns: repeat(auto-fit, minmax(180px, 1fr)); gap: 16px; margin-bottom: 20px; }
        .card-stat { background: #fff; border: 1px solid var(--border-light); border-radius: 10px; padding: 16px 18px; }
        .card-stat-label { font-size: 12.5px; color: var(--text-muted); margin-bottom: 4px; }
        .card-stat-val { font-size: 26px; font-weight: 800; color: var(--text-heading); }

        .tabs { display: flex; gap: 6px; margin-bottom: 14px; }
        .tab { padding: 7px 14px; border-radius: 999px; border: 1px solid var(--border-light); text-decoration: none; font-weight: 600; font-size: 13px; color: #475569; }
        .tab.active { background: #0f2a4a; color: #fff; border-color: #0f2a4a; }

        .toolbar { display: flex; flex-wrap: wrap; gap: 10px; align-items: flex-end; margin-bottom: 16px; }
        .toolbar .field { min-width: 140px; }
        .toolbar .field.grow { flex: 1; min-width: 200px; }
        .field { display: flex; flex-direction: column; gap: 4px; }
        .field > span, .field > label { font-size: 12px; font-weight: 600; color: #475569; }
        .input, .select, .textarea { font: inherit; padding: 9px 11px; border: 1px solid #cbd5e1; border-radius: 8px; background: #fff; color: var(--text-heading); width: 100%; }
        .input:focus, .select:focus, .textarea:focus { outline: 2px solid #bfdbfe; border-color: #3b82f6; }
        .input[readonly] { background: #f1f5f9; color: #475569; }
        .textarea { min-height: 120px; resize: vertical; }
        .field-error { color: #b91c1c; font-size: 12.5px; }
        .hint { color: var(--text-muted); font-size: 12.5px; }

        .btn { display: inline-flex; align-items: center; gap: 6px; padding: 9px 16px; border-radius: 8px; border: 1px solid transparent; font: inherit; font-weight: 600; cursor: pointer; text-decoration: none; }
        .btn-primary { background: #0f2a4a; color: #fff; }
        .btn-primary:hover { background: #1e3a5f; }
        .btn-accent { background: #f59e0b; color: #1f2937; }
        .btn-ghost { background: #fff; color: #334155; border-color: #cbd5e1; }
        .btn-danger { background: #b91c1c; color: #fff; }
        .btn-sm { padding: 6px 11px; font-size: 12.5px; }

        .table-wrap { overflow-x: auto; }
        table.data-table { width: 100%; border-collapse: collapse; }
        .data-table th { text-align: left; font-size: 11.5px; text-transform: uppercase; letter-spacing: .04em; color: #64748b; padding: 10px 12px; border-bottom: 1px solid var(--border-light); white-space: nowrap; }
        .data-table td { padding: 12px; border-bottom: 1px solid #f1f5f9; vertical-align: top; }
        .data-table tr:hover td { background: #f8fafc; }
        .cell-title { font-weight: 700; color: var(--text-heading); text-decoration: none; }
        .cell-title:hover { text-decoration: underline; }
        .muted { color: var(--text-muted); font-size: 12.5px; }
        .table-foot { display: flex; justify-content: space-between; align-items: center; margin-top: 14px; color: var(--text-muted); font-size: 12.5px; flex-wrap: wrap; gap: 8px; }

        .badge { display: inline-block; padding: 3px 10px; border-radius: 999px; font-size: 11.5px; font-weight: 700; white-space: nowrap; }
        .badge-green { background: #dcfce7; color: #166534; }
        .badge-amber { background: #fef3c7; color: #92400e; }
        .badge-blue { background: #dbeafe; color: #1e40af; }
        .badge-red { background: #fee2e2; color: #991b1b; }
        .badge-slate { background: #e2e8f0; color: #334155; }
        .badge-gray { background: #f1f5f9; color: #64748b; }

        .empty { text-align: center; padding: 48px 16px; color: var(--text-muted); }
        .empty strong { display: block; color: var(--text-heading); font-size: 16px; margin-bottom: 4px; }

        .detail-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(220px, 1fr)); gap: 16px 24px; }
        .detail-item dt { font-size: 11.5px; font-weight: 700; text-transform: uppercase; color: #94a3b8; letter-spacing: .04em; }
        .detail-item dd { margin-top: 3px; color: var(--text-heading); font-weight: 500; }
        .prose { white-space: pre-line; line-height: 1.6; }
        .photo-grid { display: flex; flex-wrap: wrap; gap: 12px; }
        .photo-grid img { width: 220px; height: 160px; object-fit: cover; border-radius: 8px; border: 1px solid var(--border-light); background: #f1f5f9; }
        .timeline { list-style: none; border-left: 2px solid var(--border-light); margin-left: 6px; }
        .timeline li { position: relative; padding: 0 0 16px 18px; }
        .timeline li::before { content: ''; position: absolute; left: -7px; top: 4px; width: 12px; height: 12px; border-radius: 50%; background: #0f2a4a; border: 2px solid #fff; }
        .timeline .when { font-size: 12px; color: var(--text-muted); }
        .form-grid { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 16px; }
        .form-grid .full { grid-column: 1 / -1; }
        .action-box { border: 1px solid var(--border-light); border-radius: 10px; padding: 14px 16px; margin-top: 12px; background: #f8fafc; }
        details.action-box > summary { cursor: pointer; font-weight: 700; color: var(--text-heading); }
        details.action-box form { margin-top: 12px; display: grid; gap: 12px; }
        .pager { display: flex; gap: 8px; align-items: center; }
        .back-link { display: inline-block; margin-bottom: 14px; color: var(--text-muted); text-decoration: none; font-weight: 600; }

        @media (max-width: 900px) {
            .app-sidebar { position: static; width: 100%; }
            .app-shell { flex-direction: column; }
            .app-main { margin-left: 0; }
            .content-area { padding: 20px 16px; }
            .form-grid { grid-template-columns: 1fr; }
        }
    </style>
    @stack('head')
</head>
<body>
@php
    $authUser = auth()->user();
    $isAdminUser = $authUser?->isAdmin() ?? false;
    $menu = [
        ['Ringkasan', route('dashboard'), request()->routeIs('dashboard'),
            'M3.75 6A2.25 2.25 0 016 3.75h2.25A2.25 2.25 0 0110.5 6v2.25a2.25 2.25 0 01-2.25 2.25H6a2.25 2.25 0 01-2.25-2.25V6zM3.75 15.75A2.25 2.25 0 016 13.5h2.25a2.25 2.25 0 012.25 2.25V18a2.25 2.25 0 01-2.25 2.25H6A2.25 2.25 0 013.75 18v-2.25zM13.5 6a2.25 2.25 0 012.25-2.25H18A2.25 2.25 0 0120.25 6v2.25A2.25 2.25 0 0118 10.5h-2.25a2.25 2.25 0 01-2.25-2.25V6zM13.5 15.75a2.25 2.25 0 012.25-2.25H18a2.25 2.25 0 012.25 2.25V18A2.25 2.25 0 0118 20.25h-2.25A2.25 2.25 0 0113.5 18v-2.25z'],
        ['Laporan Saya', route('hazards.mine'), request()->routeIs('hazards.mine'),
            'M19.5 14.25v-2.625a3.375 3.375 0 00-3.375-3.375h-1.5A1.125 1.125 0 0113.5 7.125v-1.5a3.375 3.375 0 00-3.375-3.375H8.25m0 12.75h7.5m-7.5 3H12M10.5 2.25H5.625c-.621 0-1.125.504-1.125 1.125v17.25c0 .621.504 1.125 1.125 1.125h12.75c.621 0 1.125-.504 1.125-1.125V11.25a9 9 0 00-9-9z'],
        ['Laporan Bahaya', route('hazards.index'), request()->routeIs('hazards.index', 'hazards.show'),
            'M12 9v3.75m-9.303 3.376c-.866 1.5.217 3.374 1.948 3.374h14.71c1.73 0 2.813-1.874 1.948-3.374L13.949 3.378c-.866-1.5-3.032-1.5-3.898 0L2.697 16.126zM12 15.75h.007v.008H12v-.008z'],
        ['Inspeksi Harian', '#', false,
            'M9 12h3.75M9 15h3.75M9 18h3.75m3 .75H18a2.25 2.25 0 002.25-2.25V6.108c0-1.135-.845-2.098-1.976-2.192a48.424 48.424 0 00-1.123-.08m-5.801 0c-.065.21-.1.433-.1.664 0 .414.336.75.75.75h4.5a.75.75 0 00.75-.75 2.25 2.25 0 00-.1-.664m-5.8 0A2.251 2.251 0 0113.5 2.25H15a2.25 2.25 0 012.15 1.586m-5.8 0c-.376.023-.75.05-1.124.08C9.095 4.01 8.25 4.973 8.25 6.108V19.5a2.25 2.25 0 002.25 2.25h.75'],
        ['Safety Talk', route('safety-talks.index'), request()->routeIs('safety-talks.*'),
            'M7.5 8.25h9m-9 3H12m-9.75 1.51c0 1.6 1.123 2.994 2.707 3.227 1.129.166 2.27.293 3.423.379.35.026.67.21.865.501L12 21l2.755-4.133a1.14 1.14 0 01.865-.501 48.172 48.172 0 003.423-.379c1.584-.233 2.707-1.626 2.707-3.228V6.741c0-1.602-1.123-2.995-2.707-3.228A48.394 48.394 0 0012 3c-2.392 0-4.744.175-7.043.513C3.373 3.746 2.25 5.14 2.25 6.741v6.018z'],
        ['Pencapaian SAP', $isAdminUser ? route('sap.index') : '#', request()->routeIs('sap.*'),
            'M15.042 21.672L13.684 16.6m0 0l-2.51 2.225.569-9.47 5.227 7.917-3.286-.672zM12 2.25V4.5m5.834.166l-1.591 1.591M20.25 10.5H18M7.757 14.757l-1.59 1.59M6 10.5H3.75m4.007-4.243l-1.59-1.59'],
    ];
@endphp
<div class="app-shell">
    <aside class="app-sidebar">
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

        <div class="nav-title">Utama</div>
        <ul class="menu-list">
            @foreach ($menu as [$label, $href, $active, $icon])
                <li>
                    <a href="{{ $href }}" class="menu-link {{ $active ? 'active' : '' }}">
                        <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.8" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="{{ $icon }}"/></svg>
                        <span>{{ $label }}</span>
                    </a>
                </li>
            @endforeach
        </ul>

        @if ($isAdminUser)
            <div class="nav-title">Administrasi</div>
            <ul class="menu-list">
                <li>
                    <a href="{{ route('shifts.index') }}" class="menu-link">
                        <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.8" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="M20.25 6.375c0 2.278-3.694 4.125-8.25 4.125S3.75 8.653 3.75 6.375m16.5 0c0-2.278-3.694-4.125-8.25-4.125S3.75 4.097 3.75 6.375m16.5 0v11.25c0 2.278-3.694 4.125-8.25 4.125s-8.25-1.847-8.25-4.125V6.375m16.5 5.625c0 2.278-3.694 4.125-8.25 4.125s-8.25-1.847-8.25-4.125m16.5 5.625c0 2.278-3.694 4.125-8.25 4.125s-8.25-1.847-8.25-4.125"/></svg>
                        <span>Data Master</span>
                    </a>
                </li>
            </ul>
        @endif

        <div class="sidebar-footer">
            <div style="display:flex;align-items:center;gap:10px;">
                <div class="user-avatar-badge">{{ strtoupper(substr($authUser->name ?? 'U', 0, 2)) }}</div>
                <div>
                    <div style="font-size:13px;font-weight:700;color:#0f172a;">{{ $authUser->name ?? 'Pengguna' }}</div>
                    <div style="font-size:11px;color:#64748b;">
                        {{ $authUser?->role === 'super_admin' ? 'Super Admin' : ($authUser?->role === 'admin' ? 'Admin / HSE' : 'Karyawan') }}
                    </div>
                </div>
            </div>
            <form method="POST" action="{{ route('logout') }}" class="btn-exit-form">
                @csrf
                <button type="submit" title="Keluar / Logout">
                    <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.8" stroke="currentColor" style="width:18px;height:18px;"><path stroke-linecap="round" stroke-linejoin="round" d="M15.75 9V5.25A2.25 2.25 0 0013.5 3h-6a2.25 2.25 0 00-2.25 2.25v13.5A2.25 2.25 0 007.5 21h6a2.25 2.25 0 002.25-2.25V15M12 9l-3 3m0 0l3 3m-3-3h12.75"/></svg>
                </button>
            </form>
        </div>
    </aside>

    <main class="app-main">
        <header class="app-topbar">
            <div style="font-size:13.5px;color:#64748b;">
                Workspace &gt; <strong style="color:#0f172a;">@yield('title', 'SafeTrack')</strong>
            </div>
            <div style="font-size:12.5px;color:#64748b;">Halo, <strong>{{ $authUser->name ?? 'Pengguna' }}</strong></div>
        </header>

        <div class="content-area">
            @if (session('success'))
                <div class="alert-box success">{{ session('success') }}</div>
            @endif
            @if (session('error'))
                <div class="alert-box error">{{ session('error') }}</div>
            @endif
            @if ($errors->any())
                <div class="alert-box error">
                    @foreach ($errors->all() as $message)
                        <div>{{ $message }}</div>
                    @endforeach
                </div>
            @endif

            @yield('content')
        </div>
    </main>
</div>
@stack('scripts')
</body>
</html>
