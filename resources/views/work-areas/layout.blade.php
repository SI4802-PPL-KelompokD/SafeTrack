@extends('layouts.safetrack', ['title' => 'Area dan Pertanyaan', 'pageTitle' => 'Data Master'])
@section('content')
@vite(['resources/css/work-areas.css', 'resources/js/work-areas.js'])
<div class="work-area-content">
@yield('area-content')
</div>
@endsection
@push('modals')
<dialog id="admin-confirm" class="wa-dialog wa-confirm" aria-labelledby="confirm-title">
<header><h2 id="confirm-title">Konfirmasi simpan perubahan</h2><button type="button" data-close-dialog aria-label="Tutup">×</button></header>
<form id="admin-confirm-form">
<div class="wa-dialog-body">
<p>Perubahan akan dicatat atas nama akun Anda: <strong>{{ auth()->user()->name }}</strong>.</p>
</div>
<footer><button type="button" class="btn ghost" data-close-dialog>Batal</button><button class="btn primary" id="confirm-submit">Simpan perubahan</button></footer>
</form></dialog>

@endpush
