<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <meta name="description" content="Kelola data karyawan, departemen, status kepegawaian, dan akses akun pengguna SafeTrack.">
    <title>Kelola Karyawan – SafeTrack</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&family=JetBrains+Mono:wght@500;600;700&display=swap" rel="stylesheet">
    @if (file_exists(public_path('build/manifest.json')) || file_exists(public_path('hot')))
        @vite(['resources/css/app.css', 'resources/js/app.js'])
    @endif
    <style>
        /* ── Design Tokens SafeTrack System ── */
        :root {
            --font-main: 'Plus Jakarta Sans', system-ui, -apple-system, sans-serif;
            --font-mono: 'JetBrains Mono', monospace;
            --bg-page: #f8fafc;
            --bg-surface: #ffffff;
            --bg-sidebar: #ffffff;
            --border-light: #e2e8f0;
            --border-focus: #2563eb;
            --navy-dark: #0f2a4a;
            --navy-deep: #0a1c32;
            --navy-btn: #102a45;
            --navy-btn-hover: #163a66;
            --amber-accent: #f59e0b;
            --amber-pale: #fef3c7;
            --amber-active-bg: #fffbeb;
            --amber-border: #f59e0b;
            --amber-text: #92400e;
            --text-heading: #0f172a;
            --text-body: #334155;
            --text-muted: #64748b;
            --text-light: #94a3b8;
            --status-green-bg: #dcfce7;
            --status-green-text: #15803d;
            --status-green-dot: #16a34a;
            --status-red-bg: #fee2e2;
            --status-red-text: #b91c1c;
            --status-red-dot: #dc2626;
            --sidebar-width: 260px;
            --topbar-height: 64px;
            --radius-sm: 6px;
            --radius-md: 10px;
            --radius-lg: 14px;
            --radius-xl: 18px;
            --shadow-subtle: 0 1px 3px 0 rgba(0, 0, 0, 0.04), 0 1px 2px -1px rgba(0, 0, 0, 0.04);
            --shadow-card: 0 4px 6px -1px rgba(0, 0, 0, 0.03), 0 2px 4px -2px rgba(0, 0, 0, 0.03);
            --shadow-modal: 0 20px 25px -5px rgba(15, 23, 42, 0.15), 0 8px 10px -6px rgba(15, 23, 42, 0.1);
        }

        *, *::before, *::after { box-sizing: border-box; margin: 0; padding: 0; }
        body {
            font-family: var(--font-main);
            background-color: var(--bg-page);
            color: var(--text-body);
            font-size: 14px;
            line-height: 1.5;
            min-height: 100vh;
            display: flex;
            -webkit-font-smoothing: antialiased;
        }

        :focus-visible {
            outline: 2px solid var(--border-focus);
            outline-offset: 2px;
        }

        .app-shell { display: flex; width: 100%; min-height: 100vh; }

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
            flex-shrink: 0;
            box-shadow: 0 2px 4px rgba(15, 42, 74, 0.2);
        }
        .brand-logo-icon svg { width: 20px; height: 20px; color: #f59e0b; }
        .brand-text { display: flex; flex-direction: column; }
        .brand-title {
            font-size: 18px;
            font-weight: 800;
            line-height: 1.1;
            letter-spacing: -0.02em;
            color: #0f2a4a;
        }
        .brand-title span { color: #d97706; }
        .brand-subtitle {
            font-size: 9.5px;
            font-weight: 700;
            color: #94a3b8;
            letter-spacing: 0.12em;
            margin-top: 1px;
        }

        /* Workspace Card */
        .workspace-card {
            margin: 0 12px 16px;
            padding: 10px 12px;
            background: #f8fafc;
            border: 1px solid var(--border-light);
            border-radius: var(--radius-md);
            display: flex;
            align-items: center;
            gap: 10px;
        }
        .workspace-icon {
            width: 28px; height: 28px;
            background: #ffffff;
            border: 1px solid var(--border-light);
            border-radius: var(--radius-sm);
            display: flex; align-items: center; justify-content: center;
            color: #475569;
            flex-shrink: 0;
        }
        .workspace-icon svg { width: 16px; height: 16px; }
        .workspace-info {
            display: flex;
            flex-direction: column;
            overflow: hidden;
        }
        .workspace-name {
            font-size: 12.5px;
            font-weight: 700;
            color: var(--text-heading);
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
        }
        .workspace-desc {
            font-size: 11px;
            color: var(--text-light);
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
        }

        /* Navigation */
        .nav-section-title {
            padding: 12px 20px 6px;
            font-size: 11px;
            font-weight: 700;
            color: #94a3b8;
            letter-spacing: 0.08em;
            text-transform: uppercase;
        }
        .sidebar-menu {
            list-style: none;
            padding: 0 12px;
            margin-bottom: 8px;
        }
        .sidebar-menu li { margin-bottom: 2px; }
        .sidebar-link {
            display: flex;
            align-items: center;
            gap: 11px;
            padding: 9px 12px;
            font-size: 13.5px;
            font-weight: 500;
            color: #475569;
            text-decoration: none;
            border-radius: var(--radius-sm);
            transition: all 0.15s ease;
        }
        .sidebar-link svg {
            width: 19px; height: 19px;
            color: #64748b;
            flex-shrink: 0;
        }
        .sidebar-link:hover {
            background-color: #f1f5f9;
            color: var(--text-heading);
        }
        .sidebar-link:hover svg { color: var(--text-heading); }
        .sidebar-link.active-amber {
            background-color: var(--amber-active-bg);
            color: var(--amber-text);
            font-weight: 700;
            border-left: 3px solid var(--amber-border);
        }
        .sidebar-link.active-amber svg { color: #d97706; }

        /* Bottom User Footer */
        .sidebar-user-footer {
            margin-top: auto;
            padding: 16px;
            border-top: 1px solid var(--border-light);
            display: flex;
            align-items: center;
            justify-content: space-between;
        }
        .user-meta-wrap {
            display: flex;
            align-items: center;
            gap: 10px;
            overflow: hidden;
        }
        .user-avatar-badge {
            width: 32px; height: 32px;
            background: #e2e8f0;
            color: #475569;
            border-radius: 50%;
            display: flex; align-items: center; justify-content: center;
            font-weight: 700;
            font-size: 11.5px;
            flex-shrink: 0;
        }
        .user-name-title {
            display: flex;
            flex-direction: column;
            overflow: hidden;
        }
        .user-full-name {
            font-size: 13px;
            font-weight: 700;
            color: var(--text-heading);
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
        }
        .user-role-label {
            font-size: 11px;
            color: var(--text-muted);
            white-space: nowrap;
        }
        .btn-user-exit {
            background: none;
            border: none;
            color: #94a3b8;
            cursor: pointer;
            padding: 6px;
            border-radius: var(--radius-sm);
            display: flex; align-items: center; justify-content: center;
            transition: color 0.15s ease, background-color 0.15s ease;
        }
        .btn-user-exit:hover {
            color: #dc2626;
            background-color: #fee2e2;
        }

        /* ── Main Content Area ── */
        .app-main {
            flex: 1;
            margin-left: var(--sidebar-width);
            display: flex;
            flex-direction: column;
            min-height: 100vh;
        }

        /* Topbar */
        .app-topbar {
            height: var(--topbar-height);
            background: #ffffff;
            border-bottom: 1px solid var(--border-light);
            display: flex;
            align-items: center;
            justify-content: space-between;
            padding: 0 32px;
            position: sticky;
            top: 0;
            z-index: 30;
        }
        .topbar-breadcrumb {
            display: flex;
            align-items: center;
            gap: 8px;
            font-size: 13px;
            color: var(--text-muted);
        }
        .topbar-breadcrumb .current {
            color: var(--text-heading);
            font-weight: 600;
        }
        .topbar-actions {
            display: flex;
            align-items: center;
            gap: 16px;
        }
        .topbar-search-input {
            padding: 6px 12px 6px 32px;
            font-size: 13px;
            border: 1px solid var(--border-light);
            border-radius: 20px;
            background: #f8fafc;
            color: var(--text-body);
            width: 190px;
        }
        .topbar-account-pill {
            display: flex;
            align-items: center;
            gap: 8px;
            background: #f8fafc;
            border: 1px solid var(--border-light);
            padding: 5px 12px;
            border-radius: 20px;
            font-size: 12px;
            font-weight: 600;
            color: var(--text-body);
        }

        .content-container {
            padding: 32px 32px 48px;
            max-width: 1240px;
            width: 100%;
            margin: 0 auto;
        }

        /* Page Headers */
        .page-badge-label {
            font-size: 11px;
            font-weight: 800;
            color: #64748b;
            letter-spacing: 0.1em;
            text-transform: uppercase;
            margin-bottom: 4px;
        }
        .page-title {
            font-size: 26px;
            font-weight: 800;
            color: var(--text-heading);
            letter-spacing: -0.02em;
            line-height: 1.2;
            margin-bottom: 4px;
        }
        .page-subtitle {
            font-size: 14px;
            color: var(--text-muted);
            margin-bottom: 24px;
        }

        /* ── 3 Summary Cards ── */
        .summary-grid {
            display: grid;
            grid-template-columns: repeat(3, 1fr);
            gap: 16px;
            margin-bottom: 24px;
        }
        .summary-card {
            background: #ffffff;
            border: 1px solid var(--border-light);
            border-radius: var(--radius-md);
            padding: 20px 24px;
            box-shadow: var(--shadow-subtle);
        }
        .summary-card-title {
            font-size: 13px;
            font-weight: 600;
            color: var(--text-muted);
            margin-bottom: 8px;
        }
        .summary-card-val {
            font-size: 32px;
            font-weight: 800;
            color: var(--text-heading);
            line-height: 1;
        }

        /* ── Table Card ── */
        .table-card {
            background: #ffffff;
            border: 1px solid var(--border-light);
            border-radius: var(--radius-lg);
            overflow: hidden;
            box-shadow: var(--shadow-subtle);
        }

        /* Toolbar: Search & Filters */
        .table-toolbar {
            padding: 16px 20px;
            border-bottom: 1px solid var(--border-light);
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 16px;
            flex-wrap: wrap;
            background: #ffffff;
        }
        .search-field-wrap {
            position: relative;
            flex: 1;
            min-width: 260px;
            max-width: 380px;
        }
        .search-icon-svg {
            position: absolute;
            left: 12px;
            top: 50%;
            transform: translateY(-50%);
            width: 17px;
            height: 17px;
            color: #94a3b8;
            pointer-events: none;
        }
        .search-input {
            width: 100%;
            padding: 9px 14px 9px 38px;
            font-size: 13.5px;
            font-family: inherit;
            color: var(--text-heading);
            background: #ffffff;
            border: 1px solid var(--border-light);
            border-radius: var(--radius-sm);
            transition: all 0.15s ease;
        }
        .search-input:focus {
            border-color: var(--border-focus);
            outline: none;
            box-shadow: 0 0 0 3px rgba(37, 99, 235, 0.1);
        }
        .filter-group-wrap {
            display: flex;
            align-items: center;
            gap: 10px;
            flex-wrap: wrap;
        }
        .select-filter {
            padding: 9px 14px;
            font-size: 13.5px;
            font-family: inherit;
            color: var(--text-body);
            background: #ffffff;
            border: 1px solid var(--border-light);
            border-radius: var(--radius-sm);
            cursor: pointer;
            transition: border-color 0.15s ease;
        }
        .select-filter:focus {
            border-color: var(--border-focus);
            outline: none;
        }
        .btn-filter-reset {
            padding: 9px 14px;
            font-size: 13px;
            font-weight: 600;
            color: var(--text-muted);
            background: #f1f5f9;
            border: 1px solid var(--border-light);
            border-radius: var(--radius-sm);
            text-decoration: none;
            display: inline-flex; align-items: center; gap: 6px;
            transition: all 0.15s ease;
        }
        .btn-filter-reset:hover {
            background: #e2e8f0; color: var(--text-heading);
        }

        /* ── Table Styling ── */
        .table-responsive {
            width: 100%;
            overflow-x: auto;
            -webkit-overflow-scrolling: touch;
        }
        .safetrack-table {
            width: 100%;
            border-collapse: collapse;
            text-align: left;
        }
        .safetrack-table thead th {
            background: #ffffff;
            color: #64748b;
            font-size: 12px;
            font-weight: 600;
            padding: 14px 20px;
            border-bottom: 1px solid var(--border-light);
            white-space: nowrap;
        }
        .safetrack-table tbody td {
            padding: 16px 20px;
            font-size: 13.5px;
            color: #334155;
            border-bottom: 1px solid #f1f5f9;
            vertical-align: middle;
        }
        .safetrack-table tbody tr:last-child td { border-bottom: none; }
        .safetrack-table tbody tr:hover { background-color: #fafbfc; }

        .employee-info-cell {
            display: flex;
            flex-direction: column;
            gap: 2px;
        }
        .employee-name-bold {
            font-weight: 700;
            color: var(--text-heading);
            font-size: 14px;
        }
        .employee-email-sub {
            font-size: 12.5px;
            color: var(--text-muted);
        }

        /* ── Status Badge ── */
        .status-badge {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            padding: 4px 10px;
            border-radius: 9999px;
            font-size: 12px;
            font-weight: 600;
            white-space: nowrap;
        }
        .status-badge.active {
            background-color: var(--status-green-bg);
            color: var(--status-green-text);
        }
        .status-badge.inactive {
            background-color: var(--status-red-bg);
            color: var(--status-red-text);
        }
        .status-dot {
            width: 6px; height: 6px; border-radius: 50%;
        }
        .status-badge.active .status-dot { background-color: var(--status-green-dot); }
        .status-badge.inactive .status-dot { background-color: var(--status-red-dot); }

        /* Actions in Table */
        .table-action-links {
            display: flex;
            align-items: center;
            justify-content: flex-end;
            gap: 14px;
        }
        .btn-action-kelola {
            display: inline-flex;
            align-items: center;
            gap: 5px;
            background: none;
            border: none;
            color: var(--navy-dark);
            font-size: 13.5px;
            font-weight: 600;
            cursor: pointer;
            padding: 4px 0;
            transition: color 0.15s ease;
        }
        .btn-action-kelola:hover {
            color: #2563eb;
            text-decoration: underline;
        }
        .btn-action-kelola:focus-visible {
            outline: 2px solid #2563eb;
            outline-offset: 4px;
            border-radius: 3px;
        }
        .employee-status-switch {
            appearance: none;
            width: 36px;
            height: 20px;
            border-radius: 999px;
            background: #94a3b8;
            cursor: pointer;
            position: relative;
            flex-shrink: 0;
        }
        .employee-status-switch::before {
            content: '';
            position: absolute;
            width: 14px;
            height: 14px;
            top: 3px;
            left: 3px;
            border-radius: 50%;
            background: white;
        }
        .employee-status-switch:checked { background: #16a34a; }
        .employee-status-switch:checked::before { transform: translateX(16px); }
        .employee-status-switch:focus-visible { outline: 2px solid #2563eb; outline-offset: 3px; }
        .employee-switch-label::before { content: 'OFF'; }
        .employee-status-switch:checked + .employee-switch-label::before { content: 'ON'; }

        .btn-action-hapus {
            background: none;
            border: none;
            color: #dc2626;
            font-size: 13.5px;
            font-weight: 600;
            cursor: pointer;
            padding: 4px 0;
            transition: color 0.15s ease;
        }
        .btn-action-hapus:hover {
            color: #b91c1c;
            text-decoration: underline;
        }

        /* ── Empty State ── */
        .empty-state-row {
            text-align: center;
            padding: 48px 24px;
        }
        .empty-state-icon {
            width: 44px; height: 44px; margin: 0 auto 12px; color: #94a3b8;
        }
        .empty-state-title {
            font-size: 15px; font-weight: 700; color: var(--text-heading); margin-bottom: 4px;
        }
        .empty-state-desc {
            font-size: 13px; color: var(--text-muted);
        }

        /* ── Table Footer ── */
        .table-card-footer {
            padding: 16px 20px;
            border-top: 1px solid var(--border-light);
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 16px;
            flex-wrap: wrap;
        }
        .footer-note-text {
            font-size: 12.5px;
            color: var(--text-muted);
        }

        /* ── Page Footer ── */
        .app-page-footer {
            margin-top: 32px;
            display: flex;
            align-items: center;
            justify-content: space-between;
            font-size: 12px;
            color: var(--text-light);
            padding: 0 4px;
        }
        .status-sync-indicator {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            color: #f59e0b;
            font-weight: 500;
        }
        .status-sync-dot {
            width: 7px; height: 7px; border-radius: 50%; background-color: #f59e0b;
        }

        /* ── Modal Design ── */
        .modal-backdrop {
            position: fixed;
            inset: 0;
            background: rgba(15, 23, 42, 0.45);
            backdrop-filter: blur(4px);
            z-index: 100;
            display: none;
            align-items: center;
            justify-content: center;
            padding: 16px;
            opacity: 0;
            transition: opacity 0.2s ease;
        }
        .modal-backdrop.open {
            display: flex;
            opacity: 1;
        }
        .modal-card {
            background: var(--bg-surface);
            border-radius: var(--radius-xl);
            width: 100%;
            max-width: 580px;
            box-shadow: var(--shadow-modal);
            transform: translateY(10px);
            transition: transform 0.2s ease;
            overflow: hidden;
        }
        .modal-backdrop.open .modal-card {
            transform: translateY(0);
        }
        .modal-header {
            padding: 20px 24px;
            display: flex;
            align-items: center;
            justify-content: space-between;
            border-bottom: 1px solid var(--border-light);
        }
        .modal-title {
            font-size: 17px;
            font-weight: 700;
            color: var(--navy-dark);
        }
        .btn-modal-close {
            background: none;
            border: none;
            font-size: 22px;
            line-height: 1;
            color: #94a3b8;
            cursor: pointer;
            padding: 4px;
            border-radius: 4px;
            transition: color 0.15s ease;
        }
        .btn-modal-close:hover { color: var(--text-heading); }

        .modal-body {
            padding: 24px;
        }

        /* Info Box inside Modal */
        .modal-info-box {
            background: #f0f7ff;
            border: 1px solid #dbeafe;
            border-radius: var(--radius-md);
            padding: 14px 18px;
            margin-bottom: 20px;
            display: flex;
            flex-direction: column;
            gap: 4px;
        }
        .info-box-name {
            font-size: 15px;
            font-weight: 700;
            color: var(--navy-dark);
        }
        .info-box-sub {
            font-size: 13px;
            color: var(--text-muted);
        }

        /* 2 Column Modal Grid */
        .modal-grid-row {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 16px;
            margin-bottom: 16px;
        }
        .form-group {
            display: flex;
            flex-direction: column;
        }
        .form-label {
            display: block;
            font-size: 13px;
            font-weight: 600;
            color: #334155;
            margin-bottom: 6px;
        }
        .form-input-text, .form-select-control {
            width: 100%;
            padding: 9px 12px;
            font-size: 13.5px;
            font-family: inherit;
            color: var(--text-heading);
            background: #ffffff;
            border: 1px solid var(--border-light);
            border-radius: var(--radius-sm);
            transition: all 0.15s ease;
        }
        .form-input-text[readonly] {
            background: #f8fafc;
            color: #64748b;
            cursor: not-allowed;
            border-color: #e2e8f0;
        }
        .form-input-text:focus, .form-select-control:focus {
            border-color: var(--border-focus);
            outline: none;
            box-shadow: 0 0 0 3px rgba(37, 99, 235, 0.12);
        }

        .modal-alert-error {
            display: none;
            padding: 10px 14px;
            border-radius: var(--radius-sm);
            background-color: #fef2f2;
            border: 1px solid #fecaca;
            color: #991b1b;
            font-size: 13px;
            margin-bottom: 16px;
        }

        .modal-footer {
            padding: 16px 24px;
            border-top: 1px solid var(--border-light);
            background: #ffffff;
            display: flex;
            align-items: center;
            justify-content: flex-end;
            gap: 12px;
        }
        .btn-modal-cancel {
            background: #ffffff;
            border: 1px solid var(--border-light);
            color: #475569;
            font-size: 13.5px;
            font-weight: 600;
            padding: 9px 20px;
            border-radius: var(--radius-sm);
            cursor: pointer;
            transition: all 0.15s ease;
        }
        .btn-modal-cancel:hover {
            background: #f8fafc;
            color: var(--text-heading);
        }
        .btn-modal-save {
            background: var(--navy-dark);
            border: none;
            color: #ffffff;
            font-size: 13.5px;
            font-weight: 700;
            padding: 9px 24px;
            border-radius: var(--radius-sm);
            cursor: pointer;
            box-shadow: 0 1px 2px rgba(15, 42, 74, 0.2);
            transition: background 0.15s ease;
            display: inline-flex;
            align-items: center;
            gap: 8px;
        }
        .btn-modal-save:hover { background: var(--navy-btn-hover); }
        .btn-modal-save:disabled, .btn-modal-danger-submit:disabled {
            opacity: 0.65;
            cursor: not-allowed;
        }

        .btn-modal-danger-submit {
            background: #dc2626;
            border: none;
            color: #ffffff;
            font-size: 13.5px;
            font-weight: 700;
            padding: 9px 24px;
            border-radius: var(--radius-sm);
            cursor: pointer;
            transition: background 0.15s ease;
            display: inline-flex;
            align-items: center;
            gap: 8px;
        }
        .btn-modal-danger-submit:hover { background: #b91c1c; }

        /* Floating Toast */
        .toast-floating {
            position: fixed;
            top: 24px;
            right: 24px;
            z-index: 120;
            padding: 12px 20px;
            border-radius: var(--radius-md);
            background: #0f172a;
            color: #ffffff;
            font-size: 13.5px;
            font-weight: 600;
            box-shadow: var(--shadow-modal);
            display: none;
            align-items: center;
            gap: 10px;
            opacity: 0;
            transform: translateY(-8px);
            transition: opacity 0.2s ease, transform 0.2s ease;
        }
        .toast-floating.show {
            display: flex;
            opacity: 1;
            transform: translateY(0);
        }
        .toast-floating.success { background: #065f46; color: #ffffff; }
        .toast-floating.error { background: #991b1b; color: #ffffff; }

        /* Responsive */
        @media (max-width: 900px) {
            .app-sidebar { transform: translateX(-100%); transition: transform 0.2s ease; }
            .app-sidebar.open { transform: translateX(0); }
            .app-main { margin-left: 0; }
            .summary-grid { grid-template-columns: 1fr; }
            .content-container { padding: 20px 16px 40px; }
            .app-topbar { padding: 0 16px; }
            .modal-grid-row { grid-template-columns: 1fr; }
        }

        .employee-actions-wrap { position: relative; }
        .employee-gear { display: flex; align-items: center; justify-content: center; min-height: 40px; padding: 9px 12px; }
        .employee-actions-menu { position: absolute; top: calc(100% + 8px); left: 0; min-width: 175px; padding: 6px; background: white; border: 1px solid var(--border-light); border-radius: 10px; box-shadow: var(--shadow-modal); z-index: 25; }
        .employee-actions-menu[hidden], .employee-selection-export[hidden] { display: none !important; }
        .employee-actions-menu button, .employee-actions-menu a { display: flex; gap: 10px; align-items: center; width: 100%; padding: 10px 12px; background: none; border: 0; text-align: left; font: inherit; font-size: 13px; color: var(--text-heading); cursor: pointer; text-decoration: none; border-radius: 6px; }
        .employee-actions-menu button:hover, .employee-actions-menu a:hover { background: #f1f5f9; }
        .employee-menu-icon { width: 15px; height: 15px; flex-shrink: 0; }
        .employee-row-checkbox, #selectAllEmployees { accent-color: var(--navy-btn); width: 15px; height: 15px; cursor: pointer; }
        .employee-selection-export { white-space: nowrap; padding: 9px 14px; }
        .employee-error-banner { padding: 12px; margin-bottom: 16px; background: #fef2f2; color: #b91c1c; border-radius: 8px; }
        .employee-dialog-card { max-height: 90vh; overflow-y: auto; }
        #modalImportEmployees .modal-card { max-width: 1120px; width: 96vw; }
        .employee-import-toolbar { display: flex; gap: 8px; flex-wrap: wrap; align-items: center; }
        .employee-import-layout { display: grid; grid-template-columns: 270px minmax(0, 1fr); gap: 24px; }
        .employee-file-panel { padding: 16px; background: #f8fafc; border: 1px solid var(--border-light); border-radius: 10px; overflow-wrap: anywhere; }
        .employee-file-panel h3 { font-size: 13px; margin-bottom: 8px; }
        .employee-file-panel p, .employee-import-help { font-size: 12px; line-height: 1.7; color: #64748b; }
        .employee-import-file { display: flex; gap: 10px; align-items: flex-start; padding: 12px; background: white; border: 1px solid var(--border-light); border-radius: 8px; }
        .employee-import-file svg { width: 20px; height: 20px; flex-shrink: 0; color: var(--navy-btn); }
        .employee-import-file p { margin: 0; font-weight: 600; color: #334155; overflow-wrap: anywhere; }
        .employee-import-guide-section { margin-top: 20px; padding-top: 16px; border-top: 1px solid var(--border-light); }
        .employee-import-steps { display: grid; gap: 12px; margin: 0; padding-left: 18px; font-size: 12px; line-height: 1.7; color: #64748b; }
        .employee-import-steps strong { display: block; color: #334155; }
        .employee-import-guide-list { display: grid; gap: 10px; margin: 0; padding-left: 16px; font-size: 12px; line-height: 1.7; color: #64748b; }
        .employee-import-guide-list strong { color: #334155; }
        .employee-file-panel .employee-import-guide-note { margin: 14px 0 0; padding: 10px; background: #eff6ff; border-radius: 6px; color: #475569; }
        .employee-preview-table { min-width: 760px; }
        .employee-preview-scroll { max-height: 360px; overflow: auto; margin-top: 16px; }
        .employee-preview-placeholder { padding: 42px 20px; text-align: center; color: #64748b; font-size: 13px; border: 1px dashed #cbd5e1; border-radius: 8px; }
        .employee-import-errors { max-height: 200px; overflow-y: auto; color: #b91c1c; font-size: 13px; }
        .employee-import-errors:not(:empty) { padding: 12px 12px 12px 28px; background: #fef2f2; border-radius: 8px; margin-bottom: 12px; }
        .employee-import-result { color: #15803d; font-size: 13px; margin-bottom: 12px; }
        .employee-upload-area { display: flex; flex-direction: column; align-items: center; gap: 10px; padding: 28px 20px; border: 2px dashed #cbd5e1; border-radius: 12px; background: #f8fafc; text-align: center; transition: border-color .15s, background-color .15s, box-shadow .15s; }
        .employee-upload-area.is-dragging { border-color: #2563eb; background: #eff6ff; box-shadow: 0 0 0 4px #dbeafe; }
        #modalUploadEmployees .modal-card { outline: 2px solid transparent; outline-offset: 3px; transition: outline-color .15s; }
        #modalUploadEmployees .modal-card.is-dragging { outline-color: #2563eb; }
        .employee-upload-icon { display: grid; place-items: center; width: 48px; height: 48px; background: #e2e8f0; color: var(--navy-btn); border-radius: 12px; }
        .employee-upload-icon svg { width: 27px; height: 27px; }
        .employee-upload-heading { margin: 2px 0 0; font-size: 15px; color: #1e293b; }
        .employee-upload-subtitle { margin: 0; font-size: 12px; color: #64748b; }
        .employee-upload-button { display: inline-flex; align-items: center; justify-content: center; gap: 8px; margin-top: 4px; }
        .employee-upload-button svg { width: 17px; height: 17px; }
        .employee-upload-limits { margin: 4px 0 0; font-size: 11px; color: #64748b; }
        .employee-upload-hover { display: none; }
        .employee-upload-area.is-dragging .employee-upload-default { display: none; }
        .employee-upload-area.is-dragging .employee-upload-hover { display: inline; color: #1d4ed8; }
        .employee-upload-guide { margin-top: 20px; font-size: 12px; line-height: 1.7; color: #64748b; }
        .employee-upload-guide h3 { font-size: 13px; color: #334155; margin-bottom: 4px; }
        .employee-upload-guide ul { display: grid; gap: 6px; padding-left: 18px; margin: 12px 0 0; }
        .employee-import-column-tags { display: flex; flex-wrap: wrap; gap: 6px; margin-top: 10px; }
        .employee-import-column-tags span { padding: 3px 8px; border: 1px solid #e2e8f0; border-radius: 5px; background: #f8fafc; color: #475569; font-size: 11px; font-weight: 600; }
        .employee-sr-only { position: absolute; width: 1px; height: 1px; padding: 0; margin: -1px; overflow: hidden; clip: rect(0, 0, 0, 0); white-space: nowrap; border: 0; }
        .employee-export-fields { display: grid; grid-template-columns: 1fr 1fr; gap: 12px; margin-top: 16px; }
        .employee-export-field { display: flex; align-items: center; gap: 10px; padding: 14px; border: 1px solid var(--border-light); border-radius: 8px; font-size: 13px; }
        .employee-export-field input { accent-color: var(--navy-btn); }
        .employee-success-icon { display: grid; place-items: center; width: 56px; height: 56px; border-radius: 50%; background: #dcfce7; color: #15803d; font-size: 28px; margin: 0 auto 16px; }
        .employee-success-body { text-align: center; padding: 32px; }
        .employee-success-body h2 { font-size: 20px; margin-bottom: 8px; }
        .employee-success-body p { color: #64748b; font-size: 13px; }
        @media (max-width: 760px) {
            .employee-import-layout { grid-template-columns: 1fr; }
            .employee-export-fields { grid-template-columns: 1fr; }
            #modalImportEmployees .modal-header { align-items: flex-start; flex-direction: column; gap: 12px; }
        }
    </style>
    @include('partials.favicon')
</head>
<body>
<div class="app-shell">

    <!-- ══ SafeTrack Sidebar ══ -->
    <aside class="app-sidebar" id="sidebarNav" role="navigation" aria-label="Navigasi SafeTrack">
        <!-- Logo SafeTrack -->
        <div class="brand-container">
            <div class="brand-logo-icon">
                <svg viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
                    <path d="M12 2L4 5V11.5C4 16.5 7.4 21.1 12 22.3C16.6 21.1 20 16.5 20 11.5V5L12 2Z" fill="currentColor" fill-opacity="0.2" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/>
                    <path d="M9 12L11 14L15 9.5" stroke="#ffffff" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"/>
                </svg>
            </div>
            <div class="brand-text">
                <div class="brand-title">safe<span>Track</span></div>
                <div class="brand-subtitle">SAFETY MANAGEMENT</div>
            </div>
        </div>

        <!-- Workspace Demonstrasi (PT Banjasari Pribumi) -->
        <div class="workspace-card">
            <div class="workspace-icon">
                <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M3.75 21h16.5M4.5 3h15M5.25 3v18m13.5-18v18M9 6.75h1.5m-1.5 3h1.5m-1.5 3h1.5m3-6H15m-1.5 3H15m-1.5 3H15M9 21v-3.375c0-.621.504-1.125 1.125-1.125h3.75c.621 0 1.125.504 1.125 1.125V21" />
                </svg>
            </div>
            <div class="workspace-info">
                <span class="workspace-name">PT Banjasari Pribumi</span>
                <span class="workspace-desc">Workspace demonstrasi</span>
            </div>
        </div>

        @include('partials.sidebar-menu', ['activeClass' => 'active-amber'])

        <!-- Bottom User Profile Card -->
        <div class="sidebar-user-footer">
            <div class="user-meta-wrap">
                <div class="user-avatar-badge">{{ strtoupper(substr(Auth::user()->name ?? 'AU', 0, 2)) }}</div>
                <div class="user-name-title">
                    <span class="user-full-name">{{ Auth::user()->name ?? 'Admin Utama' }}</span>
                    <span class="user-role-label">
                        {{ (Auth::user() && Auth::user()->role === 'super_admin') ? 'Admin Utama' : 'Admin' }}
                    </span>
                </div>
            </div>
            <form method="POST" action="{{ route('logout') }}" style="margin:0;">
                @csrf
                <button type="submit" class="btn-user-exit" title="Keluar / Logout" id="btnLogoutSidebar">
                    <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.8" stroke="currentColor" style="width:17px;height:17px;">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M15.75 9V5.25A2.25 2.25 0 0013.5 3h-6a2.25 2.25 0 00-2.25 2.25v13.5A2.25 2.25 0 007.5 21h6a2.25 2.25 0 002.25-2.25V15M12 9l-3 3m0 0l3 3m-3-3h12.75" />
                    </svg>
                </button>
            </form>
        </div>
    </aside>

    <!-- ══ Main Content ══ -->
    <main class="app-main">
        <!-- Topbar -->
        <header class="app-topbar">
            <nav class="topbar-breadcrumb" aria-label="Breadcrumb">
                <span>Workspace</span>
                <span>&rsaquo;</span>
                <span class="current">Kelola Karyawan</span>
            </nav>

            <div class="topbar-actions">
                <div style="position:relative;">
                    <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" style="position:absolute;left:10px;top:50%;transform:translateY(-50%);width:14px;height:14px;color:#94a3b8;">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M21 21l-5.197-5.197m0 0A7.5 7.5 0 105.196 5.196a7.5 7.5 0 0010.607 10.607z" />
                    </svg>
                    <input type="text" class="topbar-search-input" placeholder="Cari laporan bahaya..." readonly>
                </div>
                <div class="topbar-account-pill">
                    <span style="font-size:10px;color:#94a3b8;font-weight:700;">GANTI AKUN</span>
                    <span>Admin Utama · Admin</span>
                    <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" style="width:12px;height:12px;color:#64748b;">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M19.5 8.25l-7.5 7.5-7.5-7.5" />
                    </svg>
                </div>
                <button type="button" style="background:none;border:none;color:#64748b;cursor:pointer;display:flex;align-items:center;">
                    <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.8" stroke="currentColor" style="width:18px;height:18px;">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M14.857 17.082a23.848 23.848 0 005.454-1.31A8.967 8.967 0 0118 9.75v-.7V9A6 6 0 006 9v.75a8.967 8.967 0 01-2.312 6.022c1.733.64 3.56 1.085 5.455 1.31m5.714 0a24.255 24.255 0 01-5.714 0m5.714 0a3 3 0 11-5.714 0" />
                    </svg>
                </button>
                <div class="user-avatar-badge" style="width:28px;height:28px;font-size:11px;">AU</div>
            </div>
        </header>

        <div class="content-container">

            <!-- Page Title Section -->
            <div class="page-badge-label">ADMINISTRASI</div>
            <h1 class="page-title">Kelola karyawan</h1>
            <p class="page-subtitle">Atur departemen, status kepegawaian, dan akses akun karyawan.</p>
            @can('manage-user-roles')
                <a href="{{ route('admin.user-roles.index') }}">Kelola Role Pengguna</a>
            @endcan

            <div style="display:flex;gap:12px;margin:20px 0;">
                <button type="button" class="btn-modal-save" id="btnCreateEmployee" onclick="openRegistryDialog('modalCreateEmployee')">Tambah Data Karyawan</button>
                <div class="employee-actions-wrap">
                    <button type="button" class="btn-modal-cancel employee-gear" id="btnEmployeeActions" aria-label="Menu Import dan Export" aria-haspopup="menu" aria-expanded="false" aria-controls="employeeActionsMenu" onclick="toggleEmployeeActions()">
                        <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" aria-hidden="true"><path d="m9.5 3-.6 2a8 8 0 0 0-1.4.8l-2-.5-2.5 4.4 1.5 1.5a8 8 0 0 0 0 1.6L3 14.3l2.5 4.4 2-.5a8 8 0 0 0 1.4.8l.6 2h5l.6-2a8 8 0 0 0 1.4-.8l2 .5 2.5-4.4-1.5-1.5a8 8 0 0 0 0-1.6L21 9.7l-2.5-4.4-2 .5a8 8 0 0 0-1.4-.8l-.6-2z"/><circle cx="12" cy="12" r="3"/></svg>
                    </button>
                    <div id="employeeActionsMenu" class="employee-actions-menu" role="menu" hidden>
                        <button type="button" id="btnImportEmployees" role="menuitem" onclick="openEmployeeUpload()"><svg class="employee-menu-icon" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M10 3h4v8h4l-6 6-6-6h4V3ZM3 15h4v4h10v-4h4v6H3v-6Z"/></svg> Import</button>
                        <a href="{{ route('admin.pengguna.export.all') }}" role="menuitem" onclick="closeEmployeeActions()"><svg class="employee-menu-icon" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="m12 3 6 6h-4v8h-4V9H6l6-6ZM3 15h4v4h10v-4h4v6H3v-6Z"/></svg> Export All</a>
                    </div>
                </div>
            </div>
            @if (session('error'))
                <div class="employee-error-banner" role="alert">{{ session('error') }}</div>
            @endif
            <!-- 3 Summary Cards -->
            <div class="summary-grid">
                <div class="summary-card">
                    <div class="summary-card-title">Seluruh karyawan</div>
                    <div class="summary-card-val" id="statTotalUsers">{{ $totalUsers }}</div>
                </div>
                <div class="summary-card">
                    <div class="summary-card-title">Akun aktif</div>
                    <div class="summary-card-val" id="statActiveUsers">{{ $activeUsers }}</div>
                </div>
                <div class="summary-card">
                    <div class="summary-card-title">Departemen</div>
                    <div class="summary-card-val" id="statTotalDepartments">{{ $totalDepartments }}</div>
                </div>
            </div>

            <!-- Table Card -->
            <div class="table-card">
                <!-- Toolbar: Search & Filters -->
                <form method="GET" action="{{ route('admin.pengguna.index') }}" class="table-toolbar" id="filterForm">
                    <div class="search-field-wrap">
                        <svg class="search-icon-svg" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M21 21l-5.197-5.197m0 0A7.5 7.5 0 105.196 5.196a7.5 7.5 0 0010.607 10.607z" />
                        </svg>
                        <input type="text"
                               name="search"
                               id="inputSearch"
                               value="{{ $filters['search'] ?? '' }}"
                               class="search-input"
                               placeholder="Cari nama, NIK, atau email..."
                               aria-label="Pencarian nama, NIK, atau email">
                    </div>

                    <div class="filter-group-wrap">
                        <!-- Filter Departemen -->
                        <select name="department_id" class="select-filter" id="selectDepartment" onchange="this.form.submit()" aria-label="Filter Departemen">
                            <option value="">Semua departemen</option>
                            @foreach ($departments as $dept)
                                <option value="{{ $dept->id }}" {{ (string)($filters['department_id'] ?? '') === (string)$dept->id ? 'selected' : '' }}>
                                    {{ $dept->name }}
                                </option>
                            @endforeach
                        </select>

                        <!-- Filter Status Akun -->
                        <select name="status" class="select-filter" id="selectStatus" onchange="this.form.submit()" aria-label="Filter Status Akun">
                            <option value="">Semua status</option>
                            <option value="1" {{ (string)($filters['status'] ?? '') === '1' ? 'selected' : '' }}>Aktif</option>
                            <option value="0" {{ (string)($filters['status'] ?? '') === '0' ? 'selected' : '' }}>Nonaktif</option>
                        </select>

                        <button type="button" class="btn-modal-save employee-selection-export" id="btnExportEmployees" hidden onclick="openEmployeeExport()">Export Data <span id="employeeSelectedCount"></span></button>
                        @if (!empty($filters['search']) || !empty($filters['department_id']) || ($filters['status'] !== null && $filters['status'] !== ''))
                            <a href="{{ route('admin.pengguna.index') }}" class="btn-filter-reset" title="Reset semua filter">
                                <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" style="width:14px;height:14px;">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12" />
                                </svg>
                                <span>Reset</span>
                            </a>
                        @endif
                    </div>
                </form>

                <!-- Responsive Table -->
                <div class="table-responsive">
                    <table class="safetrack-table">
                        <thead>
                            <tr>
                                <th style="width:40px;"><input type="checkbox" id="selectAllEmployees" aria-label="Select All: pilih semua karyawan di halaman ini" title="Pilih semua karyawan di halaman ini"></th>
                                <th>Karyawan</th>
                                <th>NIK</th>
                                <th>Departemen</th>
                                <th>Kepegawaian</th>
                                <th>Peran</th>
                                <th>Status akun</th>
                                <th style="text-align:right;">Aksi</th>
                            </tr>
                        </thead>
                        <tbody id="userTableBody">
                            @forelse ($users as $user)
                                @php
                                    $nik = $user->employeeRegistry?->nik ?? '-';
                                    $deptName = $user->department?->name ?? '-';
                                    $employmentStatusName = $user->employeeRegistry?->employmentStatus?->name ?? 'Tetap';
                                    $employmentStatusId = $user->employeeRegistry?->employment_status_id ?? ($employmentStatuses->first()->id ?? 1);
                                    $roleText = match($user->role) {
                                        'super_admin' => 'Admin Utama',
                                        'admin' => 'Admin',
                                        default => 'Karyawan',
                                    };
                                    $isEmployee = ($user->role === 'employee');
                                @endphp
                                <tr id="user-row-{{ $user->id }}"
                                    data-status-url="{{ route('admin.pengguna.status', $user) }}"
                                    data-id="{{ $user->id }}"
                                    data-name="{{ $user->name }}"
                                    data-nik="{{ $nik }}"
                                    data-email="{{ $user->email }}"
                                    data-dept-id="{{ $user->department_id }}"
                                    data-employment-id="{{ $employmentStatusId }}"
                                    data-is-active="{{ $user->is_active ? 1 : 0 }}"
                                    data-is-employee="{{ $isEmployee ? 1 : 0 }}">
                                    <td><input type="checkbox" class="employee-row-checkbox" value="{{ $user->id }}" aria-label="Pilih {{ $user->name }}"></td>
                                    <td>
                                        <div class="employee-info-cell">
                                            <span class="employee-name-bold row-name">{{ $user->name }}</span>
                                            <span class="employee-email-sub row-email">{{ $user->email }}</span>
                                        </div>
                                    </td>
                                    <td>
                                        <span class="row-nik">{{ $nik }}</span>
                                    </td>
                                    <td class="row-dept">{{ $deptName }}</td>
                                    <td class="row-employment">{{ $employmentStatusName }}</td>
                                    <td>{{ $roleText }}</td>
                                    <td>
                                        <div class="row-status-container">
                                            @if ($user->is_active)
                                                <span class="status-badge active">
                                                    <span class="status-dot"></span>
                                                    Aktif
                                                </span>
                                            @else
                                                <span class="status-badge inactive">
                                                    <span class="status-dot"></span>
                                                    Nonaktif
                                                </span>
                                            @endif
                                        </div>
                                    </td>
                                    <td style="text-align:right;">
                                        <div class="table-action-links">
                                            <button type="button"
                                                    class="btn-action-kelola"
                                                    aria-label="Kelola akun {{ $user->name }}"
                                                    aria-haspopup="dialog"
                                                    aria-controls="modalManagePengguna"
                                                    onclick="openManageModal({{ $user->id }})">
                                                <svg aria-hidden="true" viewBox="0 0 24 24" width="15" height="15" fill="none" stroke="currentColor" stroke-width="1.7">
                                                    <path stroke-linecap="round" stroke-linejoin="round" d="M12 8a4 4 0 1 0-8 0 4 4 0 0 0 8 0ZM2 21v-2a6 6 0 0 1 10-4.5M16 8h6m-3-3v6M14 17h8m-5-3v6" />
                                                </svg>
                                                Kelola
                                            </button>
                                            <label style="display:flex;align-items:center;gap:6px;">
                                                <input type="checkbox" role="switch" class="employee-status-switch"
                                                       aria-label="Status akun {{ $user->name }}"
                                                       @checked($user->is_active)
                                                       onchange="confirmEmployeeStatus(this, {{ $user->id }})">
                                                <span class="employee-switch-label" aria-hidden="true"></span>
                                            </label>
                                        </div>
                                    </td>
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="8">
                                        <div class="empty-state-row">
                                            <svg class="empty-state-icon" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor">
                                                <path stroke-linecap="round" stroke-linejoin="round" d="M15.75 6a3.75 3.75 0 11-7.5 0 3.75 3.75 0 017.5 0zM4.501 20.118a7.5 7.5 0 0114.998 0A17.933 17.933 0 0112 21.75c-2.676 0-5.216-.584-7.499-1.632z" />
                                            </svg>
                                            @if (!empty($filters['search']) || !empty($filters['department_id']) || ($filters['status'] !== null && $filters['status'] !== ''))
                                                <div class="empty-state-title">Data tidak ditemukan</div>
                                                <div class="empty-state-desc">Tidak ada karyawan yang sesuai dengan kata kunci pencarian atau filter yang diterapkan.</div>
                                            @else
                                                <div class="empty-state-title">Belum ada data karyawan</div>
                                                <div class="empty-state-desc">Belum ada akun karyawan yang terdaftar di dalam sistem.</div>
                                            @endif
                                        </div>
                                    </td>
                                </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>

                <!-- Table Card Footer -->
                <div class="table-card-footer">
                    <div class="footer-note-text" id="footerCountText">
                        Menampilkan {{ $users->count() }} karyawan. Akun baru dibuat melalui registrasi menggunakan NIK yang terdaftar.
                    </div>
                    <div>
                        {{ $users->links() }}
                    </div>
                </div>
            </div>

            <!-- Page Bottom Footer -->
            <div class="app-page-footer">
                <div>&copy; 2026 SafeTrack. Setiap kepedulian berarti.</div>
                <div class="status-sync-indicator">
                    <span class="status-sync-dot"></span>
                    <span>Sistem aktif - Data tersimpan otomatis</span>
                </div>
            </div>

        </div>
    </main>
</div>

<!-- ══ Floating Toast ══ -->
<div class="toast-floating" id="floatingToast" role="alert">
    <span id="toastMessageText">-</span>
</div>

<!-- ══ Modal 1: Kelola Akun Karyawan ══ -->
<div class="modal-backdrop" id="modalManagePengguna" role="dialog" aria-modal="true" aria-labelledby="modalManageTitle">
    <div class="modal-card">
        <div class="modal-header">
            <h2 class="modal-title" id="modalManageTitle">Kelola akun karyawan</h2>
            <button type="button" class="btn-modal-close" onclick="closeManageModal()" aria-label="Tutup modal">&times;</button>
        </div>

        <form id="formManageUser" onsubmit="submitManageUser(event)">
            <div class="modal-body">
                <!-- Error Alert inside Modal -->
                <div class="modal-alert-error" id="modalManageErrorAlert"></div>

                <!-- Top Info Box (Nama & NIK · Email read-only) -->
                <div class="modal-info-box">
                    <div class="info-box-name" id="modalInfoName">-</div>
                    <div class="info-box-sub" id="modalInfoMeta">-</div>
                </div>

                <!-- Row 1: Departemen & Status kepegawaian (2 columns) -->
                <div class="modal-grid-row">
                    <div class="form-group">
                        <label class="form-label" for="modalDeptSelect">Departemen</label>
                        <select name="department_id" id="modalDeptSelect" class="form-select-control" required>
                            @foreach ($departments as $dept)
                                <option value="{{ $dept->id }}">{{ $dept->name }}</option>
                            @endforeach
                        </select>
                    </div>

                    <div class="form-group">
                        <label class="form-label" for="modalEmploymentSelect">Status kepegawaian</label>
                        <select name="employment_status_id" id="modalEmploymentSelect" class="form-select-control" required>
                            @foreach ($employmentStatuses as $empStatus)
                                <option value="{{ $empStatus->id }}">{{ $empStatus->name }}</option>
                            @endforeach
                        </select>
                    </div>
                </div>

                <!-- Row 2: Status akun & Peran (2 columns) -->
                <div class="modal-grid-row">
                    <input type="hidden" name="is_active" id="modalStatusSelect">
                    <div class="form-group">
                        <label class="form-label" for="modalRoleText">Peran</label>
                        <input type="text" id="modalRoleText" class="form-input-text" readonly value="Karyawan">
                    </div>
                </div>
            </div>

            <div class="modal-footer">
                <button type="button" class="btn-modal-cancel" onclick="closeManageModal()">Batal</button>
                <button type="submit" class="btn-modal-save" id="btnSubmitManageUser">
                    <span id="btnSubmitText">Simpan perubahan</span>
                </button>
            </div>
        </form>
    </div>
</div>

<!-- ══ Modal 2: Konfirmasi Hapus Akun (Soft Delete) ══ -->
@include('admin.pengguna.registry-forms')

<script>
    const csrfToken = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content');
    let currentSelectedUserId = null;

    // Toast Notification
    function showToast(message, type = 'success') {
        const toast = document.getElementById('floatingToast');
        const text = document.getElementById('toastMessageText');
        text.textContent = message;
        toast.className = 'toast-floating ' + type + ' show';

        setTimeout(() => {
            toast.classList.remove('show');
        }, 4000);
    }

    // Modal Kelola
    function openManageModal(userId) {
        const row = document.getElementById('user-row-' + userId);
        if (!row) return;

        if (row.dataset.isEmployee !== '1') return;

        currentSelectedUserId = userId;

        document.getElementById('modalManageErrorAlert').style.display = 'none';
        document.getElementById('modalManageErrorAlert').textContent = '';

        document.getElementById('modalInfoName').textContent = row.dataset.name;
        document.getElementById('modalInfoMeta').textContent = `${row.dataset.nik} · ${row.dataset.email}`;
        document.getElementById('modalDeptSelect').value = row.dataset.deptId;
        document.getElementById('modalEmploymentSelect').value = row.dataset.employmentId;
        document.getElementById('modalStatusSelect').value = row.dataset.isActive;

        document.getElementById('modalManagePengguna').classList.add('open');
    }

    function closeManageModal() {
        document.getElementById('modalManagePengguna').classList.remove('open');
        currentSelectedUserId = null;
    }

    // Submit Kelola Form via Fetch
    async function submitManageUser(event) {
        event.preventDefault();
        if (!currentSelectedUserId) return;
        const selectedRow = document.getElementById('user-row-' + currentSelectedUserId);
        if (selectedRow?.dataset.isEmployee !== '1') return;

        const btn = document.getElementById('btnSubmitManageUser');
        const btnText = document.getElementById('btnSubmitText');
        const errorAlert = document.getElementById('modalManageErrorAlert');

        errorAlert.style.display = 'none';
        errorAlert.textContent = '';
        btn.disabled = true;
        btnText.textContent = 'Menyimpan...';

        const payload = {
            department_id: parseInt(document.getElementById('modalDeptSelect').value, 10),
            employment_status_id: parseInt(document.getElementById('modalEmploymentSelect').value, 10),
            is_active: parseInt(document.getElementById('modalStatusSelect').value, 10) === 1
        };

        try {
            const response = await fetch("{{ url('admin/pengguna') }}/" + currentSelectedUserId, {
                method: 'PUT',
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json',
                    'X-CSRF-TOKEN': csrfToken
                },
                body: JSON.stringify(payload)
            });

            const data = await response.json();

            if (!response.ok) {
                let errorMsg = data.message || 'Terjadi kesalahan saat menyimpan data.';
                if (data.errors) {
                    const firstKey = Object.keys(data.errors)[0];
                    if (firstKey && data.errors[firstKey][0]) {
                        errorMsg = data.errors[firstKey][0];
                    }
                }
                errorAlert.textContent = errorMsg;
                errorAlert.style.display = 'block';
                btn.disabled = false;
                btnText.textContent = 'Simpan perubahan';
                return;
            }

            // Update row in DOM
            const row = document.getElementById('user-row-' + currentSelectedUserId);
            if (row && data.user) {
                row.dataset.deptId = data.user.department_id;
                row.dataset.employmentId = data.user.employment_status_id;
                row.dataset.isActive = data.user.is_active ? 1 : 0;

                const deptCell = row.querySelector('.row-dept');
                if (deptCell) deptCell.textContent = data.user.department_name;

                const empCell = row.querySelector('.row-employment');
                if (empCell) empCell.textContent = data.user.employment_status_name;

                const statusContainer = row.querySelector('.row-status-container');
                if (statusContainer) {
                    if (data.user.is_active) {
                        statusContainer.innerHTML = '<span class="status-badge active"><span class="status-dot"></span>Aktif</span>';
                    } else {
                        statusContainer.innerHTML = '<span class="status-badge inactive"><span class="status-dot"></span>Nonaktif</span>';
                    }
                }
            }

            // Update stats
            if (data.stats) {
                const statActive = document.getElementById('statActiveUsers');
                if (statActive) statActive.textContent = data.stats.activeUsers;
                const statTotal = document.getElementById('statTotalUsers');
                if (statTotal) statTotal.textContent = data.stats.totalUsers;
            }

            closeManageModal();
            showToast(data.message || 'Data akun karyawan berhasil diperbarui.', 'success');
        } catch (err) {
            errorAlert.textContent = 'Gagal menghubungi server: ' + err.message;
            errorAlert.style.display = 'block';
        } finally {
            btn.disabled = false;
            btnText.textContent = 'Simpan perubahan';
        }
    }

    // Close on Escape or click outside
    window.addEventListener('keydown', (e) => {
        if (e.key === 'Escape') {
            closeManageModal();
            closeRegistryDialogs();
        }
    });

    document.querySelectorAll('.modal-backdrop').forEach((backdrop) => {
        backdrop.addEventListener('click', (e) => {
            if (e.target === backdrop) {
                closeManageModal();
                closeRegistryDialogs();
            }
        });
    });
</script>
</body>
</html>
