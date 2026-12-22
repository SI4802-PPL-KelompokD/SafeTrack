@extends('layouts.safetrack', ['title' => 'Jejak Audit', 'pageTitle' => 'Jejak Audit'])

@section('content')
    <div class="page-head"><h1>Jejak Audit</h1></div>
    <div class="alert error" role="alert">Jejak audit gagal dimuat. Silakan coba lagi.</div>
    <a class="btn" href="{{ route('audit.index') }}">Kembali ke Jejak Audit</a>
@endsection
