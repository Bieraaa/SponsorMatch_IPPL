<?php

// Fixture sintetis untuk membuktikan pemindai backend membedakan
// teks pesan UI dari identifier internal (kolom DB / perbandingan enum).

function internalQueryAndEnumComparison($query, $proposal): bool
{
    $query->where('data_origin', '!=', 'dummy')->orWhereNull('data_origin');

    return ($proposal->data_origin ?? 'real') === 'dummy';
}

function visibleBackendMessages(): void
{
    $flash = ['status' => 'Akun demo berhasil dibuat.'];
    $validation = ['email' => 'Data uji tidak boleh dipakai.'];
    $inertia = ['badge' => 'Mode contoh aktif'];
    $abortMsg = abort(403, 'Akses test ditolak.');
    throw new RuntimeException('Gagal menjalankan proses seed.');
}
