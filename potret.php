<?php
declare(strict_types=1);
defined('NOTICE') || exit;

/**
 * NOTICE · api/inc/potret.php
 * Potret data per peran (usulan, notifikasi, riwayat, pengguna) dan pencatat notifikasi/riwayat.
 */

/**
 * Snapshot = potret data yang BOLEH dilihat sesi saat ini, dalam bentuk yang dipakai UI
 * (lihat js/data.js: P, N, LOG, K, KT). Dikirim ulang setelah setiap perubahan,
 * sehingga server selalu menjadi sumber kebenaran.
 */

const ST_KE_UI = ['disetujui' => 'terverifikasi', 'menunggu' => 'menunggu', 'revisi' => 'revisi', 'ditolak' => 'ditolak'];
const ST_KE_DB = ['terverifikasi' => 'disetujui', 'menunggu' => 'menunggu', 'revisi' => 'revisi', 'ditolak' => 'ditolak'];

function jam(string $dt): string
{
    return date('H.i', strtotime($dt) ?: time());
}

/**
 * Klausa WHERE (tabel usulan memakai alias u) untuk usulan yang BOLEH dilihat sesi saat ini.
 *  - admin Kecamatan: semua (hanya untuk rekap)
 *  - operator: usulan kelurahannya sendiri + semua yang sudah disetujui
 *  - warga: yang sudah disetujui + usulannya sendiri
 *  - pengunjung: hanya yang sudah disetujui
 * Dipakai snapshot() dan api/foto.php, supaya foto tidak pernah lebih terbuka daripada datanya.
 * @return array{0:string,1:array}  [klausa, argumen]
 */
function cakupan_usulan(): array
{
    $w = sesi_warga();
    $p = sesi_petugas();
    if ($p !== null && lihat_semua_kelurahan($p)) return ['1=1', []];
    if ($p) return ["(u.id_kelurahan=? OR u.status_verifikasi='disetujui')", [$p['id_kelurahan']]];
    if ($w) return ["(u.status_verifikasi='disetujui' OR u.nik=?)", [$w['nik']]];
    return ["u.status_verifikasi='disetujui'", []];
}

function snapshot(): array
{
    $w = sesi_warga();
    $p = sesi_petugas();

    $kel = array_column(q('SELECT nama_kelurahan FROM kelurahan ORDER BY id_kelurahan')->fetchAll(), 'nama_kelurahan');
    $kat = array_column(q('SELECT nama_kategori FROM kategori_usulan ORDER BY id_kategori')->fetchAll(), 'nama_kategori');

    // --- cakupan usulan menurut peran (aturan yang sama dipakai api/foto.php) ---
    $operator = $p !== null && $p['peran'] === 'operator'; // operator: hanya kelurahannya sendiri
    [$where, $args] = cakupan_usulan();
    $rows = q("SELECT u.id_usulan,u.judul_usulan,u.deskripsi_usulan,u.lokasi_detail,u.estimasi_anggaran,
                      u.status_verifikasi,u.tanggal_usulan,u.catatan_verifikasi,u.jenis_pengusul,
                      u.instansi_pengusul,u.sumber_program,u.nik,k.nama_kelurahan,c.nama_kategori,wg.nama_lengkap AS nama_pengusul,
                      (SELECT COUNT(*) FROM voting v WHERE v.id_usulan=u.id_usulan AND v.status_otp=1) AS dukungan
               FROM usulan u
               JOIN kelurahan k ON k.id_kelurahan=u.id_kelurahan
               JOIN kategori_usulan c ON c.id_kategori=u.id_kategori
               LEFT JOIN warga wg ON wg.nik=u.nik
               WHERE $where ORDER BY u.id_usulan", $args)->fetchAll();

    $foto = foto_daftar(array_map('intval', array_column($rows, 'id_usulan')));
    $sudahDukung = [];
    if ($w) {
        $sudahDukung = array_flip(array_map('intval', array_column(
            q('SELECT id_usulan FROM voting WHERE nik=?', [$w['nik']])->fetchAll(), 'id_usulan')));
    }
    $hariIni = new DateTimeImmutable('today');
    $usulan = [];
    foreach ($rows as $r) {
        $id = (int)$r['id_usulan'];
        $umur = max(0, (int)$hariIni->diff(new DateTimeImmutable($r['tanggal_usulan']))->days);
        $usulan[] = [
            'id' => $id,
            'kel' => $r['nama_kelurahan'],
            't' => $r['judul_usulan'],
            'kat' => $r['nama_kategori'],
            'st' => ST_KE_UI[$r['status_verifikasi']] ?? $r['status_verifikasi'],
            'v' => (int)$r['dukungan'],
            'pagu' => $r['estimasi_anggaran'] === null ? 0 : (float)$r['estimasi_anggaran'] / 1e6, // juta rupiah
            'd' => $r['deskripsi_usulan'],
            'lok' => $r['lokasi_detail'],
            'mine' => $w !== null && $r['nik'] === $w['nik'],
            'note' => $r['catatan_verifikasi'] ?? '',
            'vn' => isset($sudahDukung[$id]) ? [$w['nik']] : [],
            'age' => $umur,
            'gov' => $r['jenis_pengusul'] === 'pemerintah',
            'png' => $r['instansi_pengusul'] ?? '',
            'src' => $r['sumber_program'] ?? '',
            'fotos' => $foto[$id] ?? [], // id foto: gambar diambil lewat api/foto.php?id=...
            'nm' => $operator && $r['nama_kelurahan'] === $p['kel'] ? (string)($r['nama_pengusul'] ?? '') : '', // nama warga pengusul: hanya untuk operator kelurahan itu sendiri
        ];
    }

    // --- notifikasi & riwayat ---
    $notif = [];
    if ($w) {
        $nr = q('SELECT kanal,pesan,dibuat_pada FROM notifikasi WHERE nik=? ORDER BY id_notifikasi DESC LIMIT 30', [$w['nik']])->fetchAll();
    } elseif ($operator) {
        $nr = q('SELECT kanal,pesan,dibuat_pada FROM notifikasi WHERE id_kelurahan=? ORDER BY id_notifikasi DESC LIMIT 30', [$p['id_kelurahan']])->fetchAll();
    } else { // admin Kecamatan hanya melihat rekap: tanpa notifikasi warga
        $nr = [];
    }
    foreach ($nr as $n) $notif[] = ['t' => jam($n['dibuat_pada']), 'ch' => $n['kanal'], 'm' => $n['pesan']];

    $riwayat = [];
    if ($operator) {
        $rr = q('SELECT keterangan,dibuat_pada FROM riwayat_keputusan WHERE id_kelurahan=? ORDER BY id_riwayat DESC LIMIT 20', [$p['id_kelurahan']])->fetchAll();
        foreach ($rr as $x) $riwayat[] = ['t' => jam($x['dibuat_pada']), 'm' => $x['keterangan']];
    }

    $user = null;
    if ($w) {
        $user = ['tipe' => 'warga', 'nik' => $w['nik'], 'nama' => $w['nama'], 'kel' => $w['kel']];
    } elseif ($p) {
        $user = ['tipe' => 'petugas', 'nama' => $p['nama'], 'peran' => $p['peran'], 'kel' => $p['kel'],
            'roles' => dasbor_petugas($p)];
    }

    return [
        'csrf' => $_SESSION['csrf'],
        'kelurahan' => $kel,
        'kategori' => $kat,
        'usulan' => $usulan,
        'notifikasi' => $notif,
        'riwayat' => $riwayat,
        'warga_terverifikasi' => (int)q('SELECT COUNT(*) FROM warga WHERE status_verifikasi_otp=1')->fetchColumn(),
        'user' => $user,
    ];
}

function kirim_snapshot(array $extra = []): never
{
    respond(['ok' => true, 'data' => snapshot()] + $extra);
}

/** Simpan pesan ke kotak keluar. Gateway WhatsApp/Email belum tersambung -> status 'antrean'. */
function catat_notif(?string $nik, ?int $idKel, ?int $idUsulan, string $pesan, string $kanal = 'WhatsApp'): void
{
    q('INSERT INTO notifikasi (nik,id_kelurahan,id_usulan,kanal,pesan,dibuat_pada) VALUES (?,?,?,?,?,?)',
        [$nik, $idKel, $idUsulan, $kanal, $pesan, date('Y-m-d H:i:s')]);
}

function catat_riwayat(?int $idOperator, int $idKel, ?int $idUsulan, string $ket): void
{
    q('INSERT INTO riwayat_keputusan (id_operator,id_kelurahan,id_usulan,keterangan,dibuat_pada) VALUES (?,?,?,?,?)',
        [$idOperator, $idKel, $idUsulan, u_sub($ket, 300), date('Y-m-d H:i:s')]);
}
