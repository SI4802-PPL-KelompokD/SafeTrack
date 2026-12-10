@extends('layouts.safetrack')

@section('title', 'Notifikasi')

@section('content')
    <div class="page-head">
        <div>
            <h1>Notifikasi</h1>
            <p>Informasi terbaru terkait laporan bahaya dan inspeksi</p>
        </div>
    </div>

    <section class="panel" style="padding: 20px;">
        <div style="display:flex;justify-content:flex-end;margin-bottom:20px;">
            <form method="POST" action="{{ route('notifications.read-all') }}">
                @csrf
                @method('PATCH')

                <button
                    type="submit"
                    class="btn primary"
                    dusk="mark-all-read"
                    @disabled($unreadCount === 0)
                >
                    Tandai semua dibaca
                </button>
            </form>
        </div>

        @forelse ($notifications as $notification)
            @php
                $isUnread = is_null($notification->read_at);
                $title = $notification->data['title'] ?? 'Notifikasi';
                $message = $notification->data['message'] ?? '';
                $url = $notification->data['url'] ?? null;
            @endphp

            <div
                dusk="notification-{{ $notification->id }}"
                style="
                    padding:16px;
                    margin-bottom:12px;
                    border:1px solid #e5e7eb;
                    border-radius:8px;
                    {{ $isUnread ? 'background:#eff6ff;' : 'background:#fff;' }}
                "
            >
                <div style="display:flex;justify-content:space-between;align-items:flex-start;gap:16px;">
                    <div style="flex:1;min-width:0;">
                        <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;margin-bottom:6px;">
                            @if ($url)
                                <a
                                    href="{{ $url }}"
                                    style="font-weight:600;color:inherit;text-decoration:none;"
                                >
                                    {{ $title }}
                                </a>
                            @else
                                <strong>{{ $title }}</strong>
                            @endif

                            @if ($isUnread)
                                <span class="badge">Baru</span>
                            @endif
                        </div>

                        <p style="margin:0 0 8px;">
                            {{ $message }}
                        </p>

                        <small style="color:#6b7280;">
                            {{ $notification->created_at->diffForHumans() }}
                        </small>
                    </div>

                    @if ($isUnread)
                        <form
                            method="POST"
                            action="{{ route('notifications.read', $notification->id) }}"
                        >
                            @csrf
                            @method('PATCH')

                            <button
                                type="submit"
                                class="link-button"
                                dusk="mark-read-{{ $notification->id }}"
                            >
                                Tandai dibaca
                            </button>
                        </form>
                    @endif
                </div>
            </div>
        @empty
            <div class="empty">
                Belum ada notifikasi.
            </div>
        @endforelse

        @include('partials.pager', ['paginator' => $notifications])
    </section>
@endsection
