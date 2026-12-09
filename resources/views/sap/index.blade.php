<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>Pencapaian SAP - SafeTrack</title>

    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">

    @if (file_exists(public_path('build/manifest.json')) || file_exists(public_path('hot')))
        @vite(['resources/css/app.css', 'resources/js/app.js'])
    @endif

    <style>
        :root {
            --primary: #0f2a4a;
            --primary-hover: #1e3a5f;
            --accent: #f59e0b;
            --accent-dark: #d97706;
            --bg-body: #f8fafc;
            --bg-sidebar: #ffffff;
            --border-light: #e2e8f0;
            --border-dark: #cbd5e1;
            --text-heading: #0f172a;
            --text-body: #334155;
            --text-muted: #64748b;
            --text-light: #94a3b8;
            --danger-bg: #fef2f2;
            --danger-border: #fecaca;
            --sidebar-width: 260px;
            --radius-sm: 6px;
            --radius-md: 8px;
            --radius-lg: 12px;
            --shadow-sm: 0 1px 2px 0 rgba(0, 0, 0, 0.05);
        }

        * { box-sizing: border-box; margin: 0; padding: 0; }

        body {
            font-family: 'Inter', system-ui, -apple-system, sans-serif;
            background-color: var(--bg-body);
            color: var(--text-body);
            -webkit-font-smoothing: antialiased;
        }

        .app-layout { display: flex; min-height: 100vh; }

        /* ── Sidebar ── */
        .app-sidebar {
            width: var(--sidebar-width);
            background: var(--bg-sidebar);
            border-right: 1px solid var(--border-light);
            display: flex;
            flex-direction: column;
            position: fixed;
            top: 0; left: 0; bottom: 0;
            z-index: 40;
            overflow-y: auto;
        }
        .brand-container { padding: 20px 20px 16px; display: flex; align-items: center; gap: 12px; }
        .brand-logo-icon {
            width: 36px; height: 36px;
            background: linear-gradient(135deg, #0f2a4a 0%, #1e3a5f 100%);
            border-radius: 9px;
            display: flex; align-items: center; justify-content: center;
            flex-shrink: 0;
            box-shadow: 0 2px 4px rgba(15, 42, 74, 0.2);
        }
        .brand-logo-icon svg { width: 20px; height: 20px; color: #f59e0b; }
        .brand-text { display: flex; flex-direction: column; }
        .brand-title { font-size: 18px; font-weight: 800; line-height: 1.1; letter-spacing: -0.02em; color: #0f2a4a; }
        .brand-title span { color: #d97706; }
        .brand-subtitle { font-size: 9.5px; font-weight: 700; letter-spacing: 0.1em; color: var(--text-muted); text-transform: uppercase; margin-top: 2px; }

        .workspace-card {
            margin: 0 16px 16px; padding: 10px 12px;
            background: #ffffff; border: 1px solid var(--border-light); border-radius: var(--radius-md);
            display: flex; align-items: center; gap: 10px;
            box-shadow: 0 1px 2px rgba(0, 0, 0, 0.02);
        }
        .workspace-icon {
            width: 32px; height: 32px; background: #f1f5f9; border-radius: 7px;
            display: flex; align-items: center; justify-content: center; color: #475569; flex-shrink: 0;
        }
        .workspace-icon svg { width: 17px; height: 17px; }
        .workspace-info { display: flex; flex-direction: column; overflow: hidden; }
        .workspace-name { font-size: 12.5px; font-weight: 700; color: var(--text-heading); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
        .workspace-desc { font-size: 11px; color: var(--text-light); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }

        .nav-section-title { padding: 12px 20px 6px; font-size: 11px; font-weight: 700; color: #94a3b8; letter-spacing: 0.08em; text-transform: uppercase; }
        .sidebar-menu { list-style: none; padding: 0 12px; margin-bottom: 8px; }
        .sidebar-menu li { margin-bottom: 2px; }
        .sidebar-link {
            display: flex; align-items: center; gap: 11px; padding: 9px 12px;
            font-size: 13.5px; font-weight: 500; color: #475569; text-decoration: none;
            border-radius: var(--radius-sm); transition: all 0.15s ease;
        }
        .sidebar-link svg { width: 17px; height: 17px; flex-shrink: 0; color: #64748b; transition: color 0.15s ease; }
        .sidebar-link:hover { background-color: #f1f5f9; color: var(--text-heading); }
        .sidebar-link:hover svg { color: var(--text-heading); }
        .sidebar-link.active { background-color: #0f2a4a; color: #ffffff; font-weight: 600; box-shadow: 0 2px 4px rgba(15, 42, 74, 0.2); }
        .sidebar-link.active svg { color: #f59e0b; }

        .sidebar-footer {
            margin-top: auto; padding: 16px 20px; border-top: 1px solid var(--border-light);
            display: flex; align-items: center; justify-content: space-between; background: #ffffff;
        }
        .user-avatar {
            width: 34px; height: 34px; border-radius: 50%; background: #0f2a4a; color: #ffffff;
            display: flex; align-items: center; justify-content: center;
            font-size: 12px; font-weight: 700; border: 2px solid #e2e8f0;
        }
        .btn-exit-form button {
            background: transparent; border: none; color: #94a3b8; cursor: pointer; padding: 6px;
            border-radius: 6px; display: flex; align-items: center; justify-content: center; transition: all 0.15s;
        }
        .btn-exit-form button:hover { color: #ef4444; background: #fef2f2; }

        /* ── Main Area ── */
        .app-main { flex: 1; margin-left: var(--sidebar-width); display: flex; flex-direction: column; min-width: 0; }
        .app-topbar {
            height: 60px; background: #ffffff; border-bottom: 1px solid var(--border-light);
            display: flex; align-items: center; justify-content: space-between;
            padding: 0 28px; position: sticky; top: 0; z-index: 30;
        }
        .breadcrumb-item { font-size: 13.5px; color: var(--text-muted); text-decoration: none; }
        .breadcrumb-item.active { color: var(--text-heading); font-weight: 600; }
        .breadcrumb-sep { margin: 0 8px; color: var(--text-light); }
        .main-content { padding: 28px; width: 100%; }

        /* ── Alerts ── */
        .alert-box {
            padding: 14px 18px; border-radius: var(--radius-md); font-size: 13.5px; margin-bottom: 24px;
            display: flex; align-items: center; gap: 12px; animation: fadeIn 0.3s ease;
        }
        .alert-box.error { background-color: var(--danger-bg); border: 1px solid var(--danger-border); color: #991b1b; }

        /* ── Page Header ── */
        .page-header { display: flex; align-items: flex-start; justify-content: space-between; margin-bottom: 24px; gap: 20px; flex-wrap: wrap; }
        .page-tag {
            display: inline-block; font-size: 11px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.08em;
            color: #0f2a4a; background: #e0f2fe; padding: 4px 8px; border-radius: 4px; margin-bottom: 8px;
        }
        .page-title { font-size: 22px; font-weight: 800; color: var(--text-heading); letter-spacing: -0.02em; line-height: 1.2; }
        .page-desc { font-size: 13.5px; color: var(--text-muted); margin-top: 6px; }

        /* ── Filter Bar ── */
        .filter-action-card {
            background: #ffffff; border: 1px solid var(--border-light); border-radius: var(--radius-lg);
            padding: 16px 20px; margin-bottom: 24px; display: flex; align-items: center;
            justify-content: space-between; gap: 16px; flex-wrap: wrap; box-shadow: var(--shadow-sm);
        }
        .filter-group { display: flex; align-items: center; gap: 12px; flex-wrap: wrap; }
        .filter-label { font-size: 13px; font-weight: 600; color: var(--text-body); }
        .filter-select {
            padding: 8px 12px; border: 1px solid var(--border-dark); border-radius: var(--radius-sm);
            font-size: 13.5px; color: var(--text-heading); background-color: #ffffff; outline: none;
            transition: border-color 0.15s ease;
        }
        .filter-select:focus { border-color: var(--primary); }
        .filter-search-input {
            padding: 8px 14px; border: 1px solid var(--border-dark); border-radius: var(--radius-sm);
            font-size: 13.5px; width: 220px; outline: none; transition: border-color 0.15s ease;
        }
        .filter-search-input:focus { border-color: var(--primary); }
        .btn-filter {
            background: #f1f5f9; color: #334155; border: 1px solid var(--border-light);
            padding: 8px 14px; border-radius: var(--radius-sm); font-size: 13.5px; font-weight: 600;
            cursor: pointer; transition: all 0.15s;
        }
        .btn-filter:hover { background: #e2e8f0; color: #0f172a; }

        /* ── Employee SAP Cards ── */
        .employee-sap-grid { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 20px; margin-top: 24px; }
        .employee-sap-card {
            background: #ffffff; border: 1px solid var(--border-light); border-radius: var(--radius-lg);
            padding: 24px; box-shadow: var(--shadow-sm); min-height: 150px;
        }
        .employee-sap-label { font-size: 13px; font-weight: 600; color: var(--text-muted); margin-bottom: 14px; }
        .employee-sap-value { font-size: 30px; font-weight: 800; color: var(--text-heading); line-height: 1.2; }
        .employee-sap-value small { font-size: 16px; font-weight: 600; color: var(--text-muted); }
        .employee-sap-description { font-size: 12px; color: var(--text-muted); margin-top: 10px; }
        .employee-sap-period { font-size: 13px; color: var(--text-muted); margin-top: 8px; }
        .employee-sap-meta { font-size: 12.5px; color: var(--text-body); margin-top: 6px; font-weight: 600; }
        @media (max-width: 768px) { .employee-sap-grid { grid-template-columns: 1fr; } }

        /* ── Table ── */
        .table-card {
            background: #ffffff; border: 1px solid var(--border-light); border-radius: var(--radius-lg);
            box-shadow: var(--shadow-sm); overflow: hidden;
        }
        .table-header-bar {
            padding: 16px 20px; border-bottom: 1px solid var(--border-light);
            display: flex; align-items: center; justify-content: space-between;
        }
        .table-title { font-size: 15px; font-weight: 700; color: var(--text-heading); }
        .table-subtitle { font-size: 12.5px; color: var(--text-muted); margin-top: 2px; }
        .data-table { width: 100%; border-collapse: collapse; font-size: 13.5px; text-align: left; }
        .data-table th {
            background: #f8fafc; color: #475569; font-weight: 700; font-size: 11.5px;
            text-transform: uppercase; letter-spacing: 0.05em; padding: 12px 18px;
            border-bottom: 1px solid var(--border-light); white-space: nowrap;
        }
        .data-table td { padding: 14px 18px; border-bottom: 1px solid var(--border-light); color: var(--text-body); vertical-align: middle; }
        .data-table tbody tr:hover { background-color: #f8fafc; }
        .cell-sub { display: block; font-size: 11.5px; color: var(--text-muted); font-weight: 500; margin-top: 2px; }

        .user-cell { display: flex; align-items: center; gap: 12px; }
        .user-circle {
            width: 34px; height: 34px; border-radius: 8px; background: #0f2a4a; color: #ffffff;
            font-size: 12px; font-weight: 700; display: flex; align-items: center; justify-content: center; flex-shrink: 0;
        }
        .user-name-box { display: flex; flex-direction: column; }
        .user-full-name { font-weight: 700; color: var(--text-heading); }
        .user-nik { font-size: 11.5px; color: var(--text-muted); font-family: monospace; }
        .badge-dept { font-size: 12px; font-weight: 600; color: #334155; background: #f1f5f9; padding: 3px 8px; border-radius: 4px; }

        .empty-state { padding: 48px 24px; text-align: center; }
        .empty-title { font-size: 16px; font-weight: 700; color: var(--text-heading); margin-bottom: 6px; }

        @keyframes fadeIn {
            from { opacity: 0; transform: translateY(-4px); }
            to { opacity: 1; transform: translateY(0); }
        }
    </style>
    @include('partials.favicon')
</head>
<body>
<div class="app-layout">
    <!-- Sidebar -->
    <aside class="app-sidebar">
        <div class="brand-container">
            <div class="brand-logo-icon">
                <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M9 12.75L11.25 15 15 9.75m-3-7.036A11.959 11.959 0 013.598 6 11.99 11.99 0 003 9.749c0 5.592 3.824 10.29 9 11.623 5.176-1.332 9-6.03 9-11.622 0-1.31-.21-2.571-.598-3.751h-.152c-3.196 0-6.1-1.248-8.25-3.285z" />
                </svg>
            </div>
            <div class="brand-text">
                <div class="brand-title">safe<span>Track</span></div>
                <div class="brand-subtitle">Safety Management</div>
            </div>
        </div>

        <div class="workspace-card">
            <div class="workspace-icon">
                <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.8" stroke="currentColor">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M3.75 21h16.5M4.5 3h15M5.25 3v18m13.5-18v18M9 6.75h1.5m-1.5 3h1.5m-1.5 3h1.5m3-6H15m-1.5 3H15m-1.5 3H15M9 21v-3.375c0-.621.504-1.125 1.125-1.125h3.75c.621 0 1.125.504 1.125 1.125V21" />
                </svg>
            </div>
            <div class="workspace-info">
                <div class="workspace-name">SafeTrack Enterprise</div>
                <div class="workspace-desc">K3 Operation Workspace</div>
            </div>
        </div>

        @include('partials.sidebar-menu')

        <div class="sidebar-footer">
            <div style="display:flex;align-items:center;gap:10px;">
                <div class="user-avatar">{{ strtoupper(substr(Auth::user()->name ?? 'U', 0, 2)) }}</div>
                <div>
                    <div style="font-size:13px;font-weight:700;color:var(--text-heading);">{{ Auth::user()->name ?? 'Pengguna' }}</div>
                    <div style="font-size:11px;color:var(--text-muted);">
                        {{ Auth::user()->role === 'super_admin' ? 'Super Admin' : (Auth::user()->role === 'admin' ? 'Admin / HSE' : 'Karyawan') }}
                    </div>
                </div>
            </div>
            <form method="POST" action="{{ route('logout') }}" class="btn-exit-form">
                @csrf
                <button type="submit" title="Keluar / Logout" id="btnLogoutSap">
                    <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.8" stroke="currentColor" style="width:18px;height:18px;">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M15.75 9V5.25A2.25 2.25 0 0013.5 3h-6a2.25 2.25 0 00-2.25 2.25v13.5A2.25 2.25 0 007.5 21h6a2.25 2.25 0 002.25-2.25V15M12 9l-3 3m0 0l3 3m-3-3h12.75" />
                    </svg>
                </button>
            </form>
        </div>
    </aside>

    <!-- Main Content Area -->
    <main class="app-main">
        <header class="app-topbar">
            <div>
                <a href="{{ route('dashboard') }}" class="breadcrumb-item">Workspace</a>
                <span class="breadcrumb-sep">&gt;</span>
                <span class="breadcrumb-item active">Pencapaian SAP</span>
            </div>
            <div style="display:flex;align-items:center;gap:12px;">
                <span style="font-size:12.5px;color:var(--text-muted);">Halo, <strong>{{ Auth::user()->name ?? 'Admin' }}</strong></span>
                <div class="user-avatar" style="width:32px;height:32px;font-size:11.5px;">{{ strtoupper(substr(Auth::user()->name ?? 'A', 0, 2)) }}</div>
            </div>
        </header>

        <div class="main-content">

            {{-- Error Situation UC-24 --}}
            @if ($dataError)
                <div class="alert-box error" role="alert">
                    Data pencapaian SAP tidak dapat ditampilkan. Silakan coba lagi nanti.
                </div>
            @endif

            @if ($dataError)
                <div class="alert-box error" role="alert">Data pencapaian SAP gagal dimuat. Coba lagi.</div>
            @endif

            <!-- Page Header -->
            <div class="page-header">
                <div>
                    <span class="page-tag">Safety Achievement Points</span>
                    <h1 class="page-title">Pencapaian SAP Karyawan</h1>
                    <p class="page-desc">Rekapitulasi otomatis dan perhitungan poin keaktifan K3 bulanan dari Hazard Report, Inspeksi, Safety Talk, dan Resolusi.</p>
                </div>
                <div style="text-align:right;font-size:12.5px;color:var(--text-muted);margin-top:8px;">
                    <span style="font-weight:600;">Terakhir diperbarui:</span>
                    @if ($lastUpdatedAt)
                        <span id="lastUpdatedLabel" style="color:var(--text-heading);font-weight:700;">{{ $lastUpdatedAt->format('d/m/Y H:i') }}</span>
                    @else
                        <span id="lastUpdatedLabel" style="color:var(--text-light);font-style:italic;">belum pernah diperbarui</span>
                    @endif
                </div>
            </div>
            @if ($userIsAdmin)
                {{-- ════════════ ADMIN ════════════ --}}
                <div class="page-header">
                    <div>
                        <span class="page-tag">Safety Achievement Points</span>
                        <h1 class="page-title">Target HSE &amp; Top 3 Karyawan</h1>
                        <p class="page-desc">Admin memantau pencapaian tanpa memiliki target aktivitas pribadi.</p>
                    </div>
                </div>

                <div class="filter-action-card">
                    <form method="GET" action="{{ route('sap.index') }}" class="filter-group">
                        <span class="filter-label">Periode:</span>
                        <select name="month" class="filter-select" id="selectMonth">
                            @for ($m = 1; $m <= 12; $m++)
                                <option value="{{ $m }}" {{ $selectedMonth === $m ? 'selected' : '' }}>
                                    {{ Carbon\Carbon::create(null, $m, 1)->translatedFormat('F') }}
                                </option>
                            @endfor
                        </select>

                        <select name="year" class="filter-select" id="selectYear">
                            @for ($y = Carbon\Carbon::now()->year + 1; $y >= Carbon\Carbon::now()->year - 2; $y--)
                                <option value="{{ $y }}" {{ $selectedYear === $y ? 'selected' : '' }}>{{ $y }}</option>
                            @endfor
                        </select>

                        <input type="text" name="search" value="{{ $search }}" placeholder="Cari nama atau NIK..." class="filter-search-input" id="inputSearch">

                    <button type="submit" class="btn-filter" id="btnFilterSubmit">
                        Tampilkan
                    </button>
                    @if (request('search'))
                        <a href="{{ route('sap.index', ['month' => $selectedMonth, 'year' => $selectedYear]) }}" class="btn-filter" style="text-decoration:none;">Reset</a>
                    @endif
                </form>

                <!-- Trigger Hitung Ulang SAP (UC-28) -->
                <form method="POST" action="{{ route('sap.recalculate') }}" id="formRecalculateSap" onsubmit="return handleRecalculateSubmit();">
                    @csrf
                    <input type="hidden" name="month" value="{{ $selectedMonth }}">
                    <input type="hidden" name="year" value="{{ $selectedYear }}">
                    <button type="submit" class="btn-recalculate" id="btnRecalculateSap" title="Hitung Ulang SAP Bulanan">
                        <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" style="width:17px;height:17px;" id="recalcIcon">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M16.023 9.348h4.992v-.001M2.985 19.644v-4.992m0 0h4.992m-4.993 0l3.181 3.183a8.25 8.25 0 0013.803-3.7M4.031 9.865a8.25 8.25 0 0113.803-3.7l3.181 3.182m0-4.991v4.99" />
                        </svg>
                        <span id="recalcLabel">Hitung Ulang SAP</span>
                    </button>
                </form>
            </div>

            <!-- Stats Grid -->
            <div class="stats-grid">
                <div class="stat-card">
                    <div class="stat-icon points">
                        <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.8" stroke="currentColor">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M16.5 18.75h-9m9 0a3 3 0 013 3h-15a3 3 0 013-3m9 0v-3.375c0-.621-.504-1.125-1.125-1.125h-.871M7.5 18.75v-3.375c0-.621.504-1.125 1.125-1.125h.872m5.004 0A5.25 5.25 0 0018 9.75V7.5a2.25 2.25 0 00-2.25-2.25h-7.5A2.25 2.25 0 006 7.5v2.25a5.25 5.25 0 005.004 4.5m5.004 0h-5.004" />
                        </svg>
                    </div>
                    <div class="stat-info">
                        <span class="stat-label">Total Poin Terdistribusi</span>
                        <span class="stat-value" id="statTotalPoints">{{ number_format($totalPoints) }}</span>
                    </div>
                        <button type="submit" class="btn-filter" id="btnFilterSubmit">Tampilkan</button>
                        @if ($search !== '')
                            <a href="{{ route('sap.index', ['month' => $selectedMonth, 'year' => $selectedYear]) }}" class="btn-filter" style="text-decoration:none;">Reset</a>
                        @endif
                    </form>
                </div>

                {{-- Pencapaian Karyawan HSE --}}
                <div class="table-card">
                    <div class="table-header-bar">
                        <div>
                            <div class="table-title">Pencapaian Karyawan HSE: {{ $periodCarbon->translatedFormat('F Y') }}</div>
                            <div class="table-subtitle">Target bulanan: {{ $targetHazard }} laporan bahaya dan {{ $targetInspection }} inspeksi harian</div>
                        </div>
                    </div>

                    @if ($dataError)
                        <div class="empty-state"><h3 class="empty-title">Data pencapaian tidak tersedia</h3></div>
                    @elseif ($hseRows->isEmpty())
                        <div class="empty-state" id="hseHistoryEmpty">
                            <h3 class="empty-title">Belum terdapat data pencapaian HSE untuk periode ini</h3>
                        </div>
                    @else
                        <div style="overflow-x:auto;">
                            <table class="data-table" id="hseAchievementTable">
                                <thead>
                                    <tr>
                                        <th>Karyawan HSE</th>
                                        <th>Departemen</th>
                                        <th style="text-align:center;">Laporan Bahaya / Target</th>
                                        <th style="text-align:center;">Inspeksi / Target</th>
                                        <th style="text-align:center;">Safety Talk</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach ($hseRows as $row)
                                        <tr data-hse-name="{{ $row['name'] }}">
                                            <td><strong>{{ $row['name'] }}</strong></td>
                                            <td><span class="badge-dept">{{ $row['department'] }}</span></td>
                                            <td style="text-align:center;" data-col="hazard">
                                                <strong>{{ $row['hazard']['actual'] }} / {{ $row['hazard']['target'] }}</strong>
                                                <span class="cell-sub">{{ number_format($row['hazard']['percentage'] ?? 0, 1) }}% &middot; sisa {{ $row['hazard']['remaining'] }}</span>
                                            </td>
                                            <td style="text-align:center;" data-col="inspection">
                                                <strong>{{ $row['inspection']['actual'] }} / {{ $row['inspection']['target'] }}</strong>
                                                <span class="cell-sub">{{ number_format($row['inspection']['percentage'] ?? 0, 1) }}% &middot; sisa {{ $row['inspection']['remaining'] }}</span>
                                            </td>
                                            <td style="text-align:center;" data-col="safety-talk">
                                                <strong>{{ $row['safety_talk']['actual'] }}</strong>
                                            </td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                        @if ($hseRows instanceof \Illuminate\Contracts\Pagination\Paginator)
                            @include('partials.pager', ['paginator' => $hseRows])
                        @endif
                    @endif
                </div>

                {{-- Top 3 Non-HSE --}}
                <div class="table-card" style="margin-top:24px;">
                    <div class="table-header-bar">
                        <div>
                            <div class="table-title">Top 3 Kontribusi Karyawan Non-HSE: {{ $periodCarbon->translatedFormat('F Y') }}</div>
                            <div class="table-subtitle">Total kontribusi tertinggi dari laporan bahaya, inspeksi harian, dan Safety Talk</div>
                        </div>
                    </div>

                @if ($dataError)
                    <div class="empty-state">
                        <h3 class="empty-title">Data pencapaian tidak tersedia</h3>
                    </div>
                @elseif ($summaries->isEmpty())
                    <div class="empty-state">
                        <h3 class="empty-title">Belum ada kontribusi Non-HSE pada periode ini</h3>
                    </div>
                @else
                    <div style="overflow-x:auto;">
                        <table class="data-table">
                            <thead>
                                <tr>
                                    <th style="text-align:center;">Peringkat</th>
                                    <th>Karyawan</th>
                                    <th>Departemen</th>
                                    <th style="text-align:center;" title="Hazard Report Valid">Hazard</th>
                                    <th style="text-align:center;" title="Inspeksi Harian Selesai">Inspeksi</th>
                                    <th style="text-align:center;" title="Safety Talk Diikuti">Safety Talk</th>
                                    <th style="text-align:center;" title="Resolusi Bahaya Diterima">Resolusi</th>
                                    <th style="text-align:center;">Total Poin SAP</th>
                                    <th style="text-align:center;">Status Konversi (Target / Reward)</th>
                                    <th>Terakhir Dihitung</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($summaries as $summary)
                                    <tr data-rank="{{ $loop->iteration }}">
                                        <td style="text-align:center;font-weight:700;">#{{ $loop->iteration }}</td>
                                        <td>
                                            <div class="user-cell">
                                                <div class="user-circle">
                                                    {{ strtoupper(substr($summary->user?->name ?? 'K', 0, 2)) }}
                                                </div>
                                                <div class="user-name-box">
                                                    <span class="user-full-name">{{ $summary->user?->name ?? 'Karyawan' }}</span>
                                                    <span class="user-nik">NIK: {{ $summary->user?->employeeRegistry?->nik ?? '-' }}</span>
                                                </div>
                                            </div>
                                        </td>
                                        <td>
                                            <span class="badge-dept">{{ $summary->department?->name ?? '-' }}</span>
                                        </td>
                                        <td style="text-align:center;font-weight:600;">
                                            {{ $summary->hazard_count }}
                                        </td>
                                        <td style="text-align:center;font-weight:600;">
                                            {{ $summary->inspection_count }}
                                        </td>
                                        <td style="text-align:center;font-weight:600;">
                                            {{ $summary->safety_talk_count }}
                                        </td>
                                        <td style="text-align:center;font-weight:600;">
                                            {{ $summary->resolution_count }}
                                        </td>
                                        <td style="text-align:center;">
                                            <span class="badge-points">
                                                <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                                                    <path stroke-linecap="round" stroke-linejoin="round" d="M11.48 3.499a.562.562 0 011.04 0l2.125 5.111a.563.563 0 00.475.345l5.518.442c.499.04.701.663.321.988l-4.204 3.602a.563.563 0 00-.182.557l1.285 5.385a.562.562 0 01-.84.61l-4.725-2.885a.563.563 0 00-.586 0L6.982 20.54a.562.562 0 01-.84-.61l1.285-5.386a.562.562 0 00-.182-.557l-4.204-3.602a.563.563 0 01.321-.988l5.518-.442a.563.563 0 00.475-.345L11.48 3.5z" />
                                                </svg>
                                                {{ $summary->total_points }} pts
                                            </span>
                                        </td>
                                        <td style="text-align:center;">
                                            @php
                                                $summaryConversions = $summary->conversions ?? collect();
                                            @endphp
                                            @if ($summary->is_hse_snapshot)
                                                {{-- Karyawan Departemen HSE: Konversi Target Bulanan (KPI) --}}
                                                @if ($summaryConversions->isNotEmpty())
                                                    <div style="display:flex;flex-wrap:wrap;justify-content:center;gap:6px;">
                                                        @foreach ($summaryConversions as $conversion)
                                                            <span class="badge-target met" title="Tercapai pada {{ $conversion->poin_saat_konversi }} pts (ambang {{ $conversion->ambang_saat_konversi }} pts)">{{ $conversion->keterangan }} ({{ $conversion->ambang_saat_konversi }} pts)</span>
                                                        @endforeach
                                                    </div>
                                                @elseif ($summary->target_met === true)
                                                    <span class="badge-target met" title="KPI / Target Bulanan HSE Terpenuhi">Target Terpenuhi</span>
                                                @elseif ($summary->target_met === false)
                                                    <span class="badge-target unmet" title="Poin SAP belum mencapai ambang target HSE">Target Belum Terpenuhi</span>
                                                @else
                                                    <span class="badge-target none" title="Aturan konversi target HSE belum ditetapkan">-</span>
                                                @endif
                                            @else
                                                {{-- Karyawan Non-HSE: Konversi Reward --}}
                                                @if ($summaryConversions->isNotEmpty())
                                                    <div style="display:flex;flex-wrap:wrap;justify-content:center;gap:6px;">
                                                        @foreach ($summaryConversions as $conversion)
                                                            <span class="badge-reward eligible" title="Dikonversi pada {{ $conversion->poin_saat_konversi }} pts (ambang {{ $conversion->ambang_saat_konversi }} pts)">{{ $conversion->keterangan }} ({{ $conversion->ambang_saat_konversi }} pts)</span>
                                                        @endforeach
                                                    </div>
                                                @elseif ($summary->reward_eligible && $summary->eligibleReward)
                                                    <span class="badge-reward eligible" title="Berhak atas reward sesuai ambang poin">{{ $summary->eligibleReward->name }} ({{ $summary->eligibleReward->required_points }} pts)</span>
                                                @else
                                                    <span class="badge-reward not-eligible" title="Poin belum mencapai ambang reward aktif">Belum Mencapai Ambang</span>
                                                @endif
                                            @endif
                                        </td>
                                        <td style="font-size:12px;color:var(--text-muted);">
                                            {{ $summary->calculated_at ? $summary->calculated_at->format('d/m/Y H:i') : '-' }}
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>

                @endif
            </div>
                    @if ($dataError)
                        <div class="empty-state"><h3 class="empty-title">Data pencapaian tidak tersedia</h3></div>
                    @elseif ($summaries->isEmpty())
                        <div class="empty-state">
                            <h3 class="empty-title">Belum ada kontribusi Non-HSE pada periode ini</h3>
                        </div>
                    @else
                        <div style="overflow-x:auto;">
                            <table class="data-table" id="top3NonHseTable">
                                <thead>
                                    <tr>
                                        <th style="text-align:center;">Peringkat</th>
                                        <th>Karyawan</th>
                                        <th>Departemen</th>
                                        <th style="text-align:center;">Hazard</th>
                                        <th style="text-align:center;">Inspeksi</th>
                                        <th style="text-align:center;">Safety Talk</th>
                                        <th style="text-align:center;">Total Kontribusi</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach ($summaries as $summary)
                                        <tr data-rank="{{ $loop->iteration }}">
                                            <td style="text-align:center;font-weight:700;">#{{ $loop->iteration }}</td>
                                            <td>
                                                <div class="user-cell">
                                                    <div class="user-circle">{{ strtoupper(substr($summary->user?->name ?? 'K', 0, 2)) }}</div>
                                                    <div class="user-name-box">
                                                        <span class="user-full-name">{{ $summary->user?->name ?? 'Karyawan' }}</span>
                                                        <span class="user-nik">NIK: {{ $summary->user?->employeeRegistry?->nik ?? '-' }}</span>
                                                    </div>
                                                </div>
                                            </td>
                                            <td><span class="badge-dept">{{ $summary->department?->name ?? '-' }}</span></td>
                                            <td style="text-align:center;font-weight:600;">{{ $summary->hazard_count }}</td>
                                            <td style="text-align:center;font-weight:600;">{{ $summary->inspection_count }}</td>
                                            <td style="text-align:center;font-weight:600;">{{ $summary->safety_talk_count }}</td>
                                            <td style="text-align:center;font-weight:700;" data-col="total-contribution">{{ $summary->contribution_count }}</td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    @endif
                </div>

            @else
                {{-- ════════════ KARYAWAN ════════════ --}}
                <div class="page-header">
                    <div>
                        <span class="page-tag">Safety Achievement Points</span>

                        @if ($userIsHse)
                            <h1 class="page-title">Target Bulanan HSE</h1>
                            <p class="page-desc">Pantau pencapaian aktivitas keselamatan kerja kamu pada periode ini.</p>
                        @else
                            <h1 class="page-title">Kontribusi Keselamatan</h1>
                            <p class="page-desc">Pantau kontribusi aktivitas keselamatan kerja kamu pada periode ini.</p>
                        @endif

                        <p class="employee-sap-period">Periode: {{ $periodCarbon->translatedFormat('F Y') }}</p>
                    </div>
                </div>

                @if ($dataError)
                    <div class="empty-state"><h3 class="empty-title">Data pencapaian tidak tersedia</h3></div>
                @elseif (! $hasTargetData)
                    <div class="empty-state" id="sapTargetsEmpty">
                        <h3 class="empty-title">Belum terdapat data pencapaian untuk periode ini</h3>
                    </div>
                @elseif ($hseRows->isEmpty())
                    <div class="empty-state" id="hseHistoryEmpty">
                        <h3 class="empty-title">Belum ada data pencapaian HSE untuk periode ini</h3>
                    </div>
                @else
                    <div style="overflow-x:auto;">
                        <table class="data-table" id="hseAchievementTable">
                            <thead>
                                <tr>
                                    <th>Karyawan HSE</th>
                                    <th>Departemen</th>
                                    <th style="text-align:center;">Hazard (aktual / target)</th>
                                    <th style="text-align:center;">Inspeksi (aktual / target)</th>
                                    <th style="text-align:center;">Safety Talk (aktual / target)</th>
                                    <th style="text-align:center;">Total Poin SAP</th>
                                    <th style="text-align:center;">Status Target Bulanan</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($hseRows as $row)
                                    <tr data-hse-name="{{ $row['name'] }}">
                                        <td>{{ $row['name'] }}</td>
                                        <td>{{ $row['department'] }}</td>
                                        @foreach (['hazard', 'inspection', 'safety_talk'] as $activity)
                                            <td style="text-align:center;">
                                                <strong>{{ $row[$activity]['actual'] }} / {{ $row[$activity]['target'] ?? '-' }}</strong>
                                                <div style="font-size:12px;color:var(--text-muted);">
                                                    @if ($row[$activity]['percentage'] === null)
                                                        -
                                                    @else
                                                        {{ number_format($row[$activity]['percentage'], 1) }}%
                                                    @endif
                                                </div>
                                            </td>
                                        @endforeach
                                        <td style="text-align:center;">
                                            <span class="badge-points">{{ $row['total_points'] ?? 0 }} pts</span>
                                        </td>
                                        <td style="text-align:center;">
                                            @php
                                                $hseConversions = $row['conversions'] ?? collect();
                                            @endphp
                                            @if ($hseConversions->isNotEmpty())
                                                <div style="display:flex;flex-wrap:wrap;justify-content:center;gap:6px;">
                                                    @foreach ($hseConversions as $conversion)
                                                        <span class="badge-target met" title="Tercapai pada {{ $conversion->poin_saat_konversi }} pts (ambang {{ $conversion->ambang_saat_konversi }} pts)">{{ $conversion->keterangan }} ({{ $conversion->ambang_saat_konversi }} pts)</span>
                                                    @endforeach
                                                </div>
                                            @elseif (($row['target_met'] ?? null) === true)
                                                <span class="badge-target met" title="KPI / Target Bulanan HSE Terpenuhi">Target Terpenuhi</span>
                                            @elseif (($row['target_met'] ?? null) === false)
                                                <span class="badge-target unmet" title="Poin SAP belum mencapai ambang target HSE">Target Belum Terpenuhi</span>
                                            @else
                                                <span class="badge-target none" title="Aturan konversi target HSE belum ditetapkan">-</span>
                                            @endif
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
            </div>

            <!-- Riwayat Hasil Konversi Poin SAP (UC-26 / PBI-24) -->
            <div class="table-card" style="margin-top:24px;">
                <div class="table-header-bar">
                    <div>
                        <div class="table-title">Hasil Konversi Poin SAP: {{ $periodCarbon->translatedFormat('F Y') }}</div>
                        <div class="table-subtitle">Daftar reward Non-HSE dan pemenuhan target bulanan HSE hasil konversi otomatis sistem</div>
                    </div>
                </div>

                @if ($dataError)
                    <div class="empty-state"><h3 class="empty-title">Data pencapaian tidak tersedia</h3></div>
                @elseif ($conversionRecords->isEmpty())
                    <div class="empty-state" id="sapConversionsEmpty">
                        <h3 class="empty-title">Belum ada hasil konversi poin SAP pada periode ini</h3>
                    </div>
                @else
                    <div style="overflow-x:auto;">
                        <table class="data-table" id="sapConversionTable">
                            <thead>
                                <tr>
                                    <th>Karyawan</th>
                                    <th>Departemen / Kategori</th>
                                    <th style="text-align:center;">Poin Saat Konversi</th>
                                    <th style="text-align:center;">Ambang Poin</th>
                                    <th style="text-align:center;">Status Konversi (Reward / Target)</th>
                                    <th>Waktu Konversi</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($conversionRecords as $record)
                                    @php
                                        $rekap = $record->rekapSap;
                                        $recordIsHse = (bool) ($rekap?->is_hse_snapshot ?? ($record->aturanKonversi?->kategori === \App\Models\AturanKonversiPoin::KATEGORI_HSE));
                                    @endphp
                                    <tr>
                                        <td>
                                            <div class="user-cell">
                                                <div class="user-circle">
                                                    {{ strtoupper(substr($rekap?->user?->name ?? 'K', 0, 2)) }}
                                                </div>
                                                <div class="user-name-box">
                                                    <span class="user-full-name">{{ $rekap?->user?->name ?? 'Karyawan' }}</span>
                                                    <span class="user-nik">NIK: {{ $rekap?->user?->employeeRegistry?->nik ?? '-' }}</span>
                                                </div>
                                            </div>
                                        </td>
                                        <td>
                                            <span class="badge-dept">{{ $rekap?->department?->name ?? '-' }} ({{ $recordIsHse ? 'HSE' : 'Non-HSE' }})</span>
                                        </td>
                                        <td style="text-align:center;font-weight:700;">{{ $record->poin_saat_konversi }} pts</td>
                                        <td style="text-align:center;font-weight:600;color:var(--text-muted);">{{ $record->ambang_saat_konversi }} pts</td>
                                        <td style="text-align:center;">
                                            @if ($recordIsHse)
                                                <span class="badge-target met">{{ $record->keterangan }}</span>
                                            @else
                                                <span class="badge-reward eligible">{{ $record->keterangan }}</span>
                                            @endif
                                        </td>
                                        <td style="font-size:12px;color:var(--text-muted);">
                                            {{ $record->dikonversi_at ? $record->dikonversi_at->format('d/m/Y H:i') : '-' }}
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                {{-- UC-24 alternatif (4): karyawan HSE belum punya data --}}
                @if ($userIsHse && ! $dataError && ! $employeeSap['has_data'])
                    <p class="employee-sap-description" id="employeeSapEmpty">Belum terdapat data pencapaian untuk periode ini.</p>
                @endif

                @unless ($dataError)
                    <div class="employee-sap-grid">

                        @if ($userIsHse)
                            {{-- KARYAWAN HSE: target, realisasi, persentase, sisa target --}}
                            <div class="employee-sap-card">
                                <div class="employee-sap-label">Laporan Bahaya / Bulan</div>
                                <div class="employee-sap-value">
                                    {{ $employeeSap['hazard']['actual'] }}
                                    <small>/ {{ $employeeSap['hazard']['target'] }}</small>
                                </div>
                                <div class="employee-sap-meta">
                                    {{ number_format($employeeSap['hazard']['percentage'] ?? 0, 1) }}% &middot; sisa {{ $employeeSap['hazard']['remaining'] }}
                                </div>
                                <div class="employee-sap-description">Target laporan bahaya bulanan</div>
                            </div>

                            <div class="employee-sap-card">
                                <div class="employee-sap-label">Inspeksi Harian / Bulan</div>
                                <div class="employee-sap-value">
                                    {{ $employeeSap['inspection']['actual'] }}
                                    <small>/ {{ $employeeSap['inspection']['target'] }}</small>
                                </div>
                                <div class="employee-sap-meta">
                                    {{ number_format($employeeSap['inspection']['percentage'] ?? 0, 1) }}% &middot; sisa {{ $employeeSap['inspection']['remaining'] }}
                                </div>
                                <div class="employee-sap-description">Target inspeksi harian bulanan</div>
                            </div>

                            <div class="employee-sap-card">
                                <div class="employee-sap-label">Safety Talk / Bulan</div>
                                <div class="employee-sap-value">{{ $employeeSap['safety_talk'] }}</div>
                                <div class="employee-sap-description">Jumlah Safety Talk yang tercatat</div>
                            </div>
                        @else
                            {{-- KARYAWAN NON-HSE: akumulasi kontribusi (0 jika belum ada), tanpa target --}}
                            <div class="employee-sap-card">
                                <div class="employee-sap-label">Laporan Bahaya / Bulan</div>
                                <div class="employee-sap-value">{{ $employeeSap['hazard']['actual'] }}</div>
                                <div class="employee-sap-description">Jumlah laporan bahaya yang tercatat</div>
                            </div>

                            <div class="employee-sap-card">
                                <div class="employee-sap-label">Inspeksi Harian / Bulan</div>
                                <div class="employee-sap-value">{{ $employeeSap['inspection']['actual'] }}</div>
                                <div class="employee-sap-description">Jumlah inspeksi harian yang tercatat</div>
                            </div>

                            <div class="employee-sap-card">
                                <div class="employee-sap-label">Safety Talk / Bulan</div>
                                <div class="employee-sap-value">{{ $employeeSap['safety_talk'] }}</div>
                                <div class="employee-sap-description">Jumlah Safety Talk yang tercatat</div>
                            </div>

                            <div class="employee-sap-card">
                                <div class="employee-sap-label">Total Kontribusi / Bulan</div>
                                <div class="employee-sap-value">{{ $employeeSap['total_contribution'] }}</div>
                                <div class="employee-sap-description">Total laporan bahaya, inspeksi, dan Safety Talk</div>
                            </div>
                        @endif

                    </div>
                @endunless
            @endif
        </div>
    </main>
</div>

<script>
    // UC-28 P1: Tombol Refresh nonaktif dan berubah menjadi "Memperbarui..." saat proses berjalan
    function handleRecalculateSubmit() {
        var periodText = '{{ Carbon\Carbon::createFromDate($selectedYear, $selectedMonth, 1)->translatedFormat("F Y") }}';
        if (!confirm('Jalankan hitung ulang poin SAP untuk periode ' + periodText + '? Semua aktivitas valid akan disinkronkan ke ledger.')) {
            return false;
        }

        var btn = document.getElementById('btnRecalculateSap');
        var label = document.getElementById('recalcLabel');
        var icon = document.getElementById('recalcIcon');

        btn.disabled = true;
        btn.style.opacity = '0.6';
        btn.style.cursor = 'not-allowed';
        label.textContent = 'Memperbarui...';
        icon.style.animation = 'spin 1s linear infinite';

        return true;
    }
</script>

<style>
    @keyframes spin {
        from { transform: rotate(0deg); }
        to { transform: rotate(360deg); }
    }
</style>
</body>
</html>