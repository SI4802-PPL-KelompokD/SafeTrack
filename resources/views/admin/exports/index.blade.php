<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Ekspor Laporan (.xlsx) – SafeTrack</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <style>
        :root {
            --font-main: 'Plus Jakarta Sans', system-ui, -apple-system, sans-serif;
            --bg-page: #f8fafc;
            --bg-surface: #ffffff;
            --border-light: #e2e8f0;
            --navy-dark: #0f2a4a;
            --navy-mid: #1e3a5f;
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

        .app-shell { display: flex; width: 100%; min-height: 100vh; }

        /* Sidebar */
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
        }
        .brand-container { padding: 20px 20px 16px; display: flex; align-items: center; gap: 12px; }
        .brand-logo-icon {
            width: 36px; height: 36px;
            background: linear-gradient(135deg, #0f2a4a 0%, #1e3a5f 100%);
            border-radius: 9px;
            display: flex; align-items: center; justify-content: center;
            color: #f59e0b; flex-shrink: 0;
        }
        .brand-logo-icon svg { width: 20px; height: 20px; }
        .brand-title { font-size: 18px; font-weight: 800; color: #0f2a4a; letter-spacing: -0.02em; }
        .brand-title span { color: #d97706; }
        .brand-subtitle { font-size: 9.5px; font-weight: 700; color: var(--text-muted); text-transform: uppercase; letter-spacing: 0.08em; }

        .workspace-card {
            margin: 0 16px 14px; padding: 10px 12px;
            background: #f8fafc; border: 1px solid var(--border-light); border-radius: 10px;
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
            background: var(--amber-soft); color: #92400e; font-weight: 700;
            border-left: 3.5px solid var(--amber); border-radius: 0 7px 7px 0;
        }
        .menu-link svg { width: 17px; height: 17px; color: #64748b; flex-shrink: 0; }
        .menu-link.active svg { color: var(--amber-dark); }

        .sidebar-footer {
            margin-top: auto; padding: 14px 16px; border-top: 1px solid var(--border-light);
            display: flex; align-items: center; justify-content: space-between; gap: 8px; background: #ffffff;
        }
        .user-avatar-badge {
            width: 34px; height: 34px; border-radius: 50%;
            background: #fef3c7; color: #92400e; display: flex; align-items: center; justify-content: center;
            font-size: 12px; font-weight: 700; text-decoration: none; overflow: hidden; flex-shrink: 0;
        }
        .user-avatar-badge img { width: 100%; height: 100%; object-fit: cover; }

        /* Main */
        .app-main {
            flex: 1; margin-left: var(--sidebar-width);
            min-width: 0; display: flex; flex-direction: column;
        }
        .app-topbar {
            height: 60px; background: #ffffff; border-bottom: 1px solid var(--border-light);
            display: flex; align-items: center; justify-content: space-between;
            padding: 0 28px; position: sticky; top: 0; z-index: 30;
        }
        .topbar-left { display: flex; align-items: center; gap: 8px; font-size: 13.5px; color: var(--text-muted); }
        .topbar-right { display: flex; align-items: center; gap: 12px; }
        .content-area { padding: 24px 28px 40px; max-width: 1360px; width: 100%; margin: 0 auto; }

        /* Hero */
        .hero-banner {
            background: linear-gradient(135deg, #0f2a4a 0%, #173a63 60%, #1e4b7a 100%);
            color: #ffffff;
            border-radius: 14px;
            padding: 22px 26px;
            margin-bottom: 22px;
            display: flex;
            flex-wrap: wrap;
            align-items: center;
            justify-content: space-between;
            gap: 16px;
            box-shadow: 0 6px 20px rgba(15, 42, 74, 0.14);
        }
        .hero-badge {
            display: inline-flex; align-items: center; gap: 6px;
            background: rgba(245, 158, 11, 0.18); color: #fcd34d;
            border: 1px solid rgba(245, 158, 11, 0.35);
            font-size: 11px; font-weight: 700; padding: 4px 10px; border-radius: 999px;
            text-transform: uppercase; letter-spacing: 0.05em; margin-bottom: 8px;
        }
        .hero-title { font-size: 21px; font-weight: 800; letter-spacing: -0.02em; }
        .hero-sub { font-size: 13px; color: rgba(255, 255, 255, 0.82); margin-top: 4px; max-width: 680px; }

        /* Alerts */
        .alert-box {
            border-radius: 10px;
            padding: 14px 16px;
            margin-bottom: 18px;
            display: flex;
            align-items: flex-start;
            gap: 12px;
            font-size: 13.5px;
            line-height: 1.5;
        }
        .alert-warning { background: #fffbeb; border: 1px solid #fcd34d; color: #92400e; }
        .alert-danger { background: #fef2f2; border: 1px solid #fecaca; color: #991b1b; }
        .alert-box strong { display: block; font-size: 14px; margin-bottom: 2px; }

        /* Type Selector Grid */
        .type-grid {
            display: grid;
            grid-template-columns: repeat(5, minmax(0, 1fr));
            gap: 12px;
            margin-bottom: 20px;
        }
        .type-card {
            background: #ffffff;
            border: 1.5px solid var(--border-light);
            border-radius: var(--radius-md);
            padding: 14px 14px;
            cursor: pointer;
            transition: border-color 0.15s ease, box-shadow 0.15s ease, transform 0.12s ease;
            text-align: left;
            display: flex;
            flex-direction: column;
            gap: 6px;
        }
        .type-card:hover { border-color: #94a3b8; transform: translateY(-1px); }
        .type-card.selected {
            border-color: var(--amber);
            background: #fffdf5;
            box-shadow: 0 0 0 3px rgba(245, 158, 11, 0.16);
        }
        .type-card-title { font-size: 13.5px; font-weight: 700; color: var(--text-heading); }
        .type-card-desc { font-size: 11.5px; color: var(--text-muted); line-height: 1.45; }

        /* Main Layout */
        .export-grid {
            display: grid;
            grid-template-columns: minmax(0, 1.55fr) minmax(0, 1fr);
            gap: 20px;
            align-items: start;
        }
        .panel-card {
            background: var(--bg-surface);
            border: 1px solid var(--border-light);
            border-radius: var(--radius-md);
            box-shadow: var(--shadow-card);
            overflow: hidden;
        }
        .panel-head {
            padding: 16px 20px;
            border-bottom: 1px solid #f1f5f9;
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 12px;
        }
        .panel-head h2 { font-size: 15px; font-weight: 700; color: var(--text-heading); }
        .panel-head p { font-size: 12px; color: var(--text-muted); margin-top: 2px; }
        .panel-body { padding: 20px; }

        /* Form */
        .form-grid {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 16px;
        }
        .form-group { display: flex; flex-direction: column; gap: 6px; }
        .form-group.full { grid-column: 1 / -1; }
        .form-label { font-size: 12.5px; font-weight: 700; color: #334155; }
        .form-control {
            width: 100%;
            padding: 10px 12px;
            border: 1px solid #cbd5e1;
            border-radius: var(--radius-sm);
            font-family: var(--font-main);
            font-size: 13.5px;
            color: var(--text-heading);
            background: #ffffff;
            transition: border-color 0.15s ease, box-shadow 0.15s ease;
        }
        .form-control:focus {
            outline: none;
            border-color: var(--navy-mid);
            box-shadow: 0 0 0 3px rgba(30, 58, 95, 0.12);
        }

        .action-bar {
            margin-top: 20px;
            padding-top: 16px;
            border-top: 1px solid #f1f5f9;
            display: flex;
            flex-wrap: wrap;
            align-items: center;
            justify-content: space-between;
            gap: 10px;
        }
        .btn-group { display: flex; flex-wrap: wrap; gap: 10px; }
        .btn {
            display: inline-flex; align-items: center; justify-content: center; gap: 8px;
            padding: 10px 16px; border-radius: var(--radius-sm);
            font-family: var(--font-main); font-size: 13.5px; font-weight: 700;
            text-decoration: none; cursor: pointer; border: 1px solid transparent;
            transition: all 0.15s ease;
        }
        .btn-excel { background: #047857; color: #ffffff; }
        .btn-excel:hover { background: #065f46; }
        .btn-navy { background: var(--navy-dark); color: #ffffff; }
        .btn-navy:hover { background: var(--navy-mid); }
        .btn-outline { background: #ffffff; color: #334155; border-color: #cbd5e1; }
        .btn-outline:hover { background: #f8fafc; border-color: #94a3b8; }

        /* Preview Summary Card */
        .preview-stat {
            background: linear-gradient(135deg, #f8fafc 0%, #eff6ff 100%);
            border: 1px solid #dbeafe;
            border-radius: 10px;
            padding: 18px;
            margin-bottom: 16px;
        }
        .preview-num { font-size: 36px; font-weight: 800; color: var(--navy-dark); line-height: 1.1; }
        .preview-label { font-size: 12.5px; color: var(--text-muted); margin-top: 4px; }
        .badge {
            display: inline-flex; align-items: center; gap: 4px;
            padding: 3px 9px; border-radius: 999px; font-size: 11.5px; font-weight: 700;
        }
        .badge-green { background: #dcfce7; color: #166534; }
        .badge-amber { background: #fef3c7; color: #92400e; }
        .badge-blue { background: #dbeafe; color: #1d4ed8; }
        .badge-slate { background: #f1f5f9; color: #475569; }

        .summary-list { list-style: none; display: flex; flex-direction: column; gap: 8px; font-size: 12.5px; }
        .summary-list li { display: flex; justify-content: space-between; gap: 10px; padding-bottom: 8px; border-bottom: 1px dashed #e2e8f0; }
        .summary-list li:last-child { border-bottom: none; padding-bottom: 0; }
        .summary-list span { color: var(--text-muted); }
        .summary-list strong { color: var(--text-heading); text-align: right; }

        .history-row {
            padding: 10px 0;
            border-bottom: 1px solid #f1f5f9;
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 10px;
            font-size: 12.5px;
        }
        .history-row:last-child { border-bottom: none; }

        @media (max-width: 1100px) {
            .type-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); }
            .export-grid { grid-template-columns: 1fr; }
        }
        @media (max-width: 820px) {
            .app-sidebar { display: none; }
            .app-main { margin-left: 0; }
            .form-grid { grid-template-columns: 1fr; }
        }
    </style>
</head>
<body>
@php
    $user = auth()->user();
    $initials = collect(explode(' ', trim($user->name)))
        ->filter()
        ->map(fn ($part) => mb_strtoupper(mb_substr($part, 0, 1)))
        ->take(2)
        ->implode('');
    $activeTypeMeta = $types[$selectedType];
    $selectedDeptName = $departments->firstWhere('id', (int) ($filters['department_id'] ?? 0))?->name ?? 'Semua Departemen';
    $selectedStatusLabel = ($filters['status'] ?? '') !== ''
        ? ($activeTypeMeta['statuses'][$filters['status']] ?? $filters['status'])
        : 'Semua Status';
@endphp

<div class="app-shell">
    <aside class="app-sidebar">
        <div class="brand-container">
            <div class="brand-logo-icon" aria-hidden="true">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M9 12.75L11.25 15 15 9.75m-3-7.036A11.959 11.959 0 013.598 6 11.99 11.99 0 003 9.749c0 5.592 3.824 10.29 9 11.623 5.176-1.332 9-6.03 9-11.622 0-1.31-.21-2.571-.598-3.751h-.152c-3.196 0-6.1-1.248-8.25-3.285z"/>
                </svg>
            </div>
            <div>
                <div class="brand-title">Safe<span>Track</span></div>
                <div class="brand-subtitle">Safety Management</div>
            </div>
        </div>

        <div class="workspace-card">
            <div class="workspace-name">Area Operasional K3</div>
            <div class="workspace-desc">{{ $user->department?->name ?? 'Administrasi SafeTrack' }}</div>
        </div>

        @include('partials.sidebar-menu', [
            'linkClass' => 'menu-link',
            'labelClass' => 'nav-title',
            'listClass' => 'menu-list',
        ])

        <div class="sidebar-footer">
            <div style="display:flex;align-items:center;gap:10px;min-width:0;">
                <a href="{{ route('profile.edit') }}" title="Kelola Profil" class="user-avatar-badge">
                    @if ($user->profile_photo_url)
                        <img src="{{ $user->profile_photo_url }}" alt="{{ $user->name }}">
                    @else
                        {{ $initials }}
                    @endif
                </a>
                <div style="min-width:0;">
                    <div style="font-size:12.5px;font-weight:700;color:#0f172a;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;">{{ $user->name }}</div>
                    <div style="font-size:11px;color:#64748b;">{{ $user->role_label }}</div>
                </div>
            </div>
            <form method="POST" action="{{ route('logout') }}">
                @csrf
                <button type="submit" title="Keluar" style="background:none;border:none;color:#64748b;cursor:pointer;padding:6px;">
                    <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M17 16l4-4m0 0l-4-4m4 4H7m6 4v1a3 3 0 01-3 3H6a3 3 0 01-3-3V7a3 3 0 013-3h4a3 3 0 013 3v1"/>
                    </svg>
                </button>
            </form>
        </div>
    </aside>

    <main class="app-main">
        <header class="app-topbar">
            <div class="topbar-left">
                <span>Administrasi</span>
                <span style="color:#cbd5e1;">&rsaquo;</span>
                <strong style="color:#0f172a;">Ekspor Laporan (.xlsx)</strong>
            </div>
            <div class="topbar-right">
                <span class="badge badge-blue">Format Microsoft Excel (.xlsx)</span>
            </div>
        </header>

        <div class="content-area">
            <section class="hero-banner">
                <div>
                    <div class="hero-badge">Administrasi &middot; PBI-28</div>
                    <h1 class="hero-title">Export Data Keselamatan Kerja ke Excel</h1>
                    <p class="hero-sub">
                        Pilih jenis data (Hazard Report, Daily Inspection, Safety Talk, Data Karyawan, atau Data SAP)
                        serta atur filter periode, departemen, dan status untuk mengunduh laporan dalam format <strong>.xlsx</strong>.
                    </p>
                </div>
            </section>

            {{-- Alur Alternatif 4': Pemberitahuan Data Kosong --}}
            @if (session('export_empty'))
                <div class="alert-box alert-warning" role="alert" data-export-empty>
                    <div>
                        <strong>Tidak Ada Data Sesuai Filter</strong>
                        <span>{{ session('export_empty') }}</span>
                    </div>
                </div>
            @endif

            {{-- Alur Alternatif 5': Pesan Kesalahan Pembuatan File / Sistem --}}
            @if (session('export_error'))
                <div class="alert-box alert-danger" role="alert" data-export-error>
                    <div>
                        <strong>Gagal Membuat File Excel</strong>
                        <span>{{ session('export_error') }}</span>
                    </div>
                </div>
            @endif

            {{-- Validasi Input Filter --}}
            @if ($errors->any() || $dateError)
                <div class="alert-box alert-danger" role="alert" data-export-validation-error>
                    <div>
                        <strong>Filter Tidak Valid</strong>
                        <span>{{ $dateError ?? $errors->first() }}</span>
                    </div>
                </div>
            @endif

            {{-- Pilihan 5 Jenis Data --}}
            <section class="type-grid" aria-label="Pilih jenis data ekspor">
                @foreach ($types as $typeKey => $meta)
                    <button type="button"
                            class="type-card {{ $selectedType === $typeKey ? 'selected' : '' }}"
                            data-type-card="{{ $typeKey }}"
                            onclick="selectExportType('{{ $typeKey }}')">
                        <div class="type-card-title">{{ $meta['short_label'] }}</div>
                        <div class="type-card-desc">{{ $meta['description'] }}</div>
                    </button>
                @endforeach
            </section>

            <section class="export-grid">
                {{-- Form Filter & Tombol Export --}}
                <article class="panel-card">
                    <div class="panel-head">
                        <div>
                            <h2>Konfigurasi Filter Ekspor</h2>
                            <p>Atur parameter periode, departemen, dan status sebelum mengunduh file .xlsx.</p>
                        </div>
                    </div>
                    <div class="panel-body">
                        <form id="exportForm" method="POST" action="{{ route('admin.exports.download') }}">
                            @csrf
                            <div class="form-grid">
                                <div class="form-group full">
                                    <label for="data_type" class="form-label">Jenis Data yang Diekspor</label>
                                    <select id="data_type" name="data_type" class="form-control">
                                        @foreach ($types as $typeKey => $meta)
                                            <option value="{{ $typeKey }}" @selected(old('data_type', $selectedType) === $typeKey)>
                                                {{ $meta['label'] }}
                                            </option>
                                        @endforeach
                                    </select>
                                </div>

                                <div class="form-group">
                                    <label for="start_date" class="form-label">Periode Mulai (Opsional)</label>
                                    <input type="date"
                                           id="start_date"
                                           name="start_date"
                                           value="{{ old('start_date', $filters['start_date']) }}"
                                           class="form-control">
                                </div>

                                <div class="form-group">
                                    <label for="end_date" class="form-label">Periode Akhir (Opsional)</label>
                                    <input type="date"
                                           id="end_date"
                                           name="end_date"
                                           value="{{ old('end_date', $filters['end_date']) }}"
                                           class="form-control">
                                </div>

                                <div class="form-group">
                                    <label for="department_id" class="form-label">Departemen</label>
                                    <select id="department_id" name="department_id" class="form-control">
                                        <option value="">Semua Departemen</option>
                                        @foreach ($departments as $department)
                                            <option value="{{ $department->id }}" @selected((string) old('department_id', $filters['department_id']) === (string) $department->id)>
                                                {{ $department->name }} ({{ $department->code }})
                                            </option>
                                        @endforeach
                                    </select>
                                </div>

                                <div class="form-group">
                                    <label for="status" class="form-label">Status Data</label>
                                    <select id="status" name="status" class="form-control">
                                        <option value="">Semua Status</option>
                                        @foreach ($activeTypeMeta['statuses'] as $statusKey => $statusLabel)
                                            <option value="{{ $statusKey }}" @selected((string) old('status', $filters['status']) === (string) $statusKey)>
                                                {{ $statusLabel }}
                                            </option>
                                        @endforeach
                                    </select>
                                </div>
                            </div>

                            <div class="action-bar">
                                <div class="btn-group">
                                    <button type="button" id="btnPreviewFilter" class="btn btn-navy" onclick="applyPreviewFilter()">
                                        Terapkan Filter
                                    </button>
                                    <a href="{{ route('admin.exports.index') }}" id="btnResetFilter" class="btn btn-outline">
                                        Reset Filter
                                    </a>
                                </div>
                                <button type="submit" id="btnExportXlsx" class="btn btn-excel">
                                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2">
                                        <path stroke-linecap="round" stroke-linejoin="round" d="M3 16.5v2.25A2.25 2.25 0 005.25 21h13.5A2.25 2.25 0 0021 18.75V16.5M16.5 12L12 16.5m0 0L7.5 12m4.5 4.5V3"/>
                                    </svg>
                                    Export ke Excel (.xlsx)
                                </button>
                            </div>
                        </form>
                    </div>
                </article>

                {{-- Panel Pratinjau & Riwayat Ekspor --}}
                <div style="display:flex;flex-direction:column;gap:18px;">
                    <article class="panel-card" data-export-preview>
                        <div class="panel-head">
                            <div>
                                <h2>Ringkasan Data Siap Ekspor</h2>
                                <p>Jumlah baris aktual di database sesuai filter aktif.</p>
                            </div>
                            @if ($matchingCount > 0)
                                <span class="badge badge-green">Siap Diunduh</span>
                            @else
                                <span class="badge badge-amber">Data Kosong</span>
                            @endif
                        </div>
                        <div class="panel-body">
                            <div class="preview-stat">
                                <div class="preview-num" data-matching-count>{{ $matchingCount }}</div>
                                <div class="preview-label">Baris data <strong>{{ $activeTypeMeta['short_label'] }}</strong> cocok dengan filter</div>
                            </div>

                            <ul class="summary-list">
                                <li>
                                    <span>Jenis Data</span>
                                    <strong>{{ $activeTypeMeta['short_label'] }}</strong>
                                </li>
                                <li>
                                    <span>Periode</span>
                                    <strong>
                                        @if ($filters['start_date'] || $filters['end_date'])
                                            {{ $filters['start_date'] ?: '...' }} s.d. {{ $filters['end_date'] ?: '...' }}
                                        @else
                                            Semua Periode
                                        @endif
                                    </strong>
                                </li>
                                <li>
                                    <span>Departemen</span>
                                    <strong>{{ $selectedDeptName }}</strong>
                                </li>
                                <li>
                                    <span>Status</span>
                                    <strong>{{ $selectedStatusLabel }}</strong>
                                </li>
                            </ul>
                        </div>
                    </article>

                    <article class="panel-card">
                        <div class="panel-head">
                            <div>
                                <h2>Riwayat Ekspor Terakhir</h2>
                                <p>Tercatat otomatis pada jejak audit sistem.</p>
                            </div>
                        </div>
                        <div class="panel-body" style="padding:12px 20px;">
                            @forelse ($recentExports as $item)
                                <div class="history-row">
                                    <div style="min-width:0;">
                                        <div style="font-weight:700;color:#0f172a;">{{ $item['type_label'] }}</div>
                                        <div style="font-size:11px;color:#64748b;">
                                            {{ $item['actor_name'] }} &middot; {{ \Carbon\Carbon::parse($item['created_at'])->format('d/m/Y H:i') }}
                                        </div>
                                    </div>
                                    <span class="badge badge-slate">{{ $item['row_count'] }} baris</span>
                                </div>
                            @empty
                                <p style="font-size:12.5px;color:#64748b;text-align:center;padding:12px 0;">
                                    Belum ada riwayat ekspor data.
                                </p>
                            @endforelse
                        </div>
                    </article>
                </div>
            </section>
        </div>
    </main>
</div>

<script>
    const EXPORT_STATUS_MAP = @json(collect($types)->mapWithKeys(fn ($meta, $key) => [$key => $meta['statuses']]));
    const EXPORT_INDEX_URL = @json(route('admin.exports.index'));

    function populateStatusOptions(typeKey, selectedValue = '') {
        const statusSelect = document.getElementById('status');
        if (!statusSelect) return;

        const options = EXPORT_STATUS_MAP[typeKey] || {};
        statusSelect.innerHTML = '<option value="">Semua Status</option>';

        Object.entries(options).forEach(([key, label]) => {
            const opt = document.createElement('option');
            opt.value = key;
            opt.textContent = label;
            if (key === selectedValue) {
                opt.selected = true;
            }
            statusSelect.appendChild(opt);
        });
    }

    function highlightTypeCard(typeKey) {
        document.querySelectorAll('[data-type-card]').forEach((card) => {
            card.classList.toggle('selected', card.getAttribute('data-type-card') === typeKey);
        });
    }

    function selectExportType(typeKey) {
        const select = document.getElementById('data_type');
        if (select) {
            select.value = typeKey;
        }
        highlightTypeCard(typeKey);
        populateStatusOptions(typeKey, '');
    }

    function applyPreviewFilter() {
        const params = new URLSearchParams();
        ['data_type', 'start_date', 'end_date', 'department_id', 'status'].forEach((id) => {
            const el = document.getElementById(id);
            if (el && el.value !== '') {
                params.set(id, el.value);
            }
        });
        window.location.href = EXPORT_INDEX_URL + (params.toString() ? '?' + params.toString() : '');
    }

    document.getElementById('data_type')?.addEventListener('change', function () {
        highlightTypeCard(this.value);
        populateStatusOptions(this.value, '');
    });
</script>
</body>
</html>
