@extends('layouts.safetrack', ['title' => 'Kelola Role Pengguna', 'pageTitle' => 'Kelola Role Pengguna'])

@section('content')
    <div class="page-head">
        <h1>Kelola Role Pengguna</h1>
        <a class="btn" href="{{ route('admin.pengguna.index') }}">Kembali ke Kelola Karyawan</a>
    </div>

    <section class="panel">
        <form class="toolbar filter-toolbar" method="GET" action="{{ route('admin.user-roles.index') }}" role="search">
            <label class="filter-search">
                <input type="search" name="search" value="{{ $search }}" maxlength="255"
                    placeholder="Cari nama, username, NIK, atau email" aria-label="Cari nama, username, NIK, atau email">
            </label>
            <button class="btn primary" type="submit">Cari</button>
            @if ($search !== '')
                <a class="btn" href="{{ route('admin.user-roles.index') }}">Reset</a>
            @endif
        </form>

        <div class="table-wrap">
            <table>
                <thead>
                    <tr><th scope="col">Nama</th><th scope="col">Username</th><th scope="col">Role</th></tr>
                </thead>
                <tbody>
                    @forelse ($users as $account)
                        <tr>
                            <td>{{ $account->name }}</td>
                            <td>{{ $account->username }}</td>
                            <td>
                                @if ($account->role === 'super_admin')
                                    <span class="badge">Admin (Super Admin)</span>
                                @else
                                    <form class="actions" method="POST" action="{{ route('admin.user-roles.update', $account) }}">
                                        @csrf
                                        @method('PATCH')
                                        @if ($search !== '')
                                            <input type="hidden" name="search" value="{{ $search }}">
                                        @endif
                                        @if ($users->currentPage() > 1)
                                            <input type="hidden" name="page" value="{{ $users->currentPage() }}">
                                        @endif
                                        <select class="filter-select" name="role" aria-label="Role {{ $account->username }}" required>
                                            @foreach ($roles as $value => $label)
                                                <option value="{{ $value }}" @selected($account->role === $value)>{{ $label }}</option>
                                            @endforeach
                                        </select>
                                        <button type="submit" class="btn primary">Simpan</button>
                                    </form>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="3">Tidak ada akun yang cocok dengan pencarian.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        {{ $users->links() }}
    </section>
@endsection
