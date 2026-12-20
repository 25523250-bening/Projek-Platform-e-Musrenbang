<?php
declare(strict_types=1);
/**
 * NOTICE · api/operator.php   (tabel: operator)
 * POST operator.php?aksi=login    username + kata sandi petugas: operator@<kelurahan> atau admin@kecamatan
 * POST operator.php?aksi=logout
 */
require __DIR__ . '/inc/mulai.php';

/* ---------- petugas: username + kata sandi ---------- */
function operator_login(array $in): never
{
    $username = strtolower(str_in($in, 'username', 100, false));
    $pw = (string)($in['password'] ?? '');
    if ($username === '' || $pw === '') fail('Isi username dan kata sandi.');
    $kunci = 'petugas:' . client_ip() . ':' . $username;
    throttle_cek($kunci, 5);
    $o = q('SELECT o.*,k.nama_kelurahan FROM operator o LEFT JOIN kelurahan k ON k.id_kelurahan=o.id_kelurahan WHERE o.username=?', [$username])->fetch();
    // verifikasi tetap dijalankan walau username tak ada, agar waktu respons sama
    $hash = $o['password_hash'] ?? '$2y$10$fnD5NeTBPv2xrH7nx5oj.O7WVeKOYbtjdhTzhqa21Yn1RaM0jsPgS';
    if (!password_verify($pw, $hash) || !$o) {
        throttle_gagal($kunci, 900);
        fail('Username atau kata sandi salah.', 401);
    }
    // Hanya dua peran: operator (wajib terikat satu kelurahan) dan admin (Kecamatan, tidak terikat kelurahan).
    if (!in_array($o['peran'], ['operator', 'admin'], true) || ($o['peran'] === 'operator' && $o['id_kelurahan'] === null))
        fail('Peran akun ini belum sesuai. Jalankan db/migrasi-akun-sederhana.sql lalu coba lagi.', 403);
    throttle_bersih($kunci);
    session_regenerate_id(true);
    unset($_SESSION['warga'], $_SESSION['pend_nik']);
    $_SESSION['petugas'] = ['id' => (int)$o['id_operator'], 'nama' => $o['nama_operator'], 'peran' => $o['peran'],
        'id_kelurahan' => $o['id_kelurahan'] === null ? null : (int)$o['id_kelurahan'], 'kel' => (string)($o['nama_kelurahan'] ?? '')];
    kirim_snapshot(['status' => 'ok']);
}

function operator_logout(array $in): never
{
    unset($_SESSION['petugas']);
    session_regenerate_id(true);
    kirim_snapshot();
}

switch (tentukan_aksi('POST', ['login', 'logout'])) {
    case 'login': operator_login(read_json());
    case 'logout': operator_logout(read_json());
}
