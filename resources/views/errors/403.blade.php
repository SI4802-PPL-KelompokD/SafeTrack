@extends('layouts.safetrack')

@push('styles')
    <style>
        .access-denied-page .content { max-width: none; }
        .access-denied-page .workspace { display: block; }
        .access-denied-page .workspace strong, .access-denied-page .workspace small { display: block; }
        .access-denied-page .nav-label { text-transform: uppercase; }
        .access-denied-page .sidebar nav a.active {
            background: #0f2a4a !important;
            color: #fff !important;
            border-left: 0 !important;
            border-radius: 7px !important;
        }
        .access-denied-page .sidebar nav a.active svg { color: inherit !important; }
    </style>
@endpush

@section('content')
    <div class="flex min-h-[calc(100dvh-133px)] items-center justify-center py-8">
        <section id="access-denied-card" class="w-full max-w-xl rounded-2xl border border-slate-200 bg-white p-6 text-center shadow-sm sm:p-8" aria-labelledby="access-denied-title">
            <div class="mb-1 flex size-20 items-center justify-center rounded-full bg-[#fdf1d8] text-[#0f2a4a]">
                <svg class="size-8" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" aria-hidden="true">
                    <rect x="5" y="10" width="14" height="11" rx="2" />
                    <path stroke-linecap="round" d="M8 10V7a4 4 0 0 1 8 0v3m-4 5v2" />
                </svg>
            </div>
            <p class="text-xs font-bold tracking-[0.25em] text-amber-600">ERROR 403</p>
            <h1 id="access-denied-title" class="mb-1 text-3xl font-extrabold leading-tight text-[#0f2a4a]">Akses ditolak</h1>
            @auth
                @if ($roleLabel === 'Tidak dikenal')
                    <p class="text-sm leading-7 text-slate-500">Role akun Anda tidak dikenali oleh SafeTrack.</p>
                @elseif ($user->isAdmin())
                    <p class="text-sm leading-7 text-slate-500">Akun Anda tidak memiliki izin untuk mengakses halaman ini atau menjalankan tindakan tersebut.</p>
                @else
                    <p class="text-sm leading-7 text-slate-500">Halaman <strong class="font-semibold text-slate-700">{{ $feature ?? 'ini' }}</strong> hanya dapat diakses oleh Admin/HSE. Akun Anda terdaftar sebagai <strong class="font-semibold text-slate-700">{{ $roleLabel }}</strong>, sehingga tidak memiliki hak akses ke fitur ini.</p>
                @endif
                <div class="mt-3 flex flex-wrap justify-center gap-3">
                    <a class="btn primary" href="{{ route('dashboard') }}">Kembali ke Ringkasan</a>
                    <a class="btn" href="{{ route('hazards.mine') }}">Lihat Laporan Saya</a>
                </div>
            @else
                <p class="text-sm leading-7 text-slate-500">Silakan masuk untuk mengakses fitur yang tersedia bagi akun Anda.</p>
                <a class="btn primary mt-3" href="{{ route('login') }}">Masuk ke SafeTrack</a>
            @endauth
            <p class="mt-3 text-xs leading-5 text-slate-400">Jika Anda merasa membutuhkan akses ini, hubungi Admin/HSE perusahaan Anda.</p>
        </section>
    </div>
@endsection
