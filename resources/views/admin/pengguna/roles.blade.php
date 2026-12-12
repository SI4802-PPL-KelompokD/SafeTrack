@extends('layouts.safetrack', ['title' => 'Kelola Role Pengguna', 'pageTitle' => 'Kelola Role Pengguna'])

@section('content')
    <div class="page-head">
        <h1>Kelola Role Pengguna</h1>
        <a class="btn" href="{{ route('admin.pengguna.index') }}">Kembali ke Kelola Karyawan</a>
    </div>

    <section class="panel">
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
                                <form class="actions" method="POST" action="{{ route('admin.user-roles.update', $account) }}">
                                    @csrf
                                    @method('PATCH')
                                    <select name="role" aria-label="Role {{ $account->username }}" required>
                                        @foreach ($roles as $value => $label)
                                            <option value="{{ $value }}" @selected($account->role === $value)>{{ $label }}</option>
                                        @endforeach
                                    </select>
                                    <button type="submit" class="btn primary">Simpan</button>
                                </form>
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="3">Belum ada akun Karyawan atau Admin.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        {{ $users->links() }}
    </section>
@endsection
