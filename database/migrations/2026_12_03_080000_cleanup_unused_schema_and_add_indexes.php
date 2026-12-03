<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Menghapus tabel bawaan Laravel dan kolom sisa pengembangan yang tidak dipakai PANTRACK,
     * serta menambahkan indeks pada kolom filter/pencarian utama agar query lebih ringan.
     */
    public function up(): void
    {
        if (Schema::hasColumn('spk', 'catatan_perbaikan')) {
            Schema::table('spk', function (Blueprint $table) {
                $table->dropColumn('catatan_perbaikan');
            });
        }

        // Tabel bawaan starter Laravel yang tidak digunakan (.env memakai driver file/sync dan model Pengguna)
        foreach ([
            'sessions',
            'cache_locks',
            'cache',
            'failed_jobs',
            'job_batches',
            'jobs',
            'password_reset_tokens',
            'users',
        ] as $tabelMati) {
            Schema::dropIfExists($tabelMati);
        }

        $tambahIndeks = function (string $tabel, string $namaIndeks, array $kolom): void {
            if (Schema::hasTable($tabel) && ! Schema::hasIndex($tabel, $namaIndeks)) {
                Schema::table($tabel, fn (Blueprint $table) => $table->index($kolom, $namaIndeks));
            }
        };

        $tambahIndeks('laporan_realisasi', 'idx_lap_periode_status', ['periode_tahun', 'periode_bulan', 'status_laporan']);
        $tambahIndeks('laporan_realisasi', 'idx_lap_tanggal_input', ['tanggal_input']);
        $tambahIndeks('detail_realisasi', 'idx_detreal_tanggal_pekerjaan', ['tanggal_pekerjaan']);
        $tambahIndeks('detail_realisasi', 'idx_detreal_status', ['status_pekerjaan', 'status_penagihan']);
        $tambahIndeks('spk', 'idx_spk_periode_status', ['periode_tahun', 'periode_bulan', 'status_spk']);
        $tambahIndeks('spk', 'idx_spk_tanggal_spk', ['tanggal_spk']);
        $tambahIndeks('pengeluaran_operasional_unit', 'idx_pengeluaran_tgl_kat', ['tanggal_transaksi', 'kategori_biaya']);
        $tambahIndeks('kasbon_personil', 'idx_kasbon_tgl_lunas', ['tanggal_kasbon', 'status_lunas']);
        $tambahIndeks('transaksi_bbm', 'idx_bbm_verif_jenis', ['status_verifikasi', 'jenis_transaksi']);
        $tambahIndeks('ekspor_laporan', 'idx_ekspor_periode', ['periode_tahun', 'periode_bulan']);
        $tambahIndeks('ekspor_laporan', 'idx_ekspor_waktu', ['waktu_ekspor']);
        $tambahIndeks('riwayat_aktivitas', 'idx_riwayat_created', ['created_at']);
    }

    public function down(): void
    {
        $hapusIndeks = function (string $tabel, string $namaIndeks): void {
            if (Schema::hasTable($tabel) && Schema::hasIndex($tabel, $namaIndeks)) {
                Schema::table($tabel, fn (Blueprint $table) => $table->dropIndex($namaIndeks));
            }
        };

        $hapusIndeks('laporan_realisasi', 'idx_lap_periode_status');
        $hapusIndeks('laporan_realisasi', 'idx_lap_tanggal_input');
        $hapusIndeks('detail_realisasi', 'idx_detreal_tanggal_pekerjaan');
        $hapusIndeks('detail_realisasi', 'idx_detreal_status');
        $hapusIndeks('spk', 'idx_spk_periode_status');
        $hapusIndeks('spk', 'idx_spk_tanggal_spk');
        $hapusIndeks('pengeluaran_operasional_unit', 'idx_pengeluaran_tgl_kat');
        $hapusIndeks('kasbon_personil', 'idx_kasbon_tgl_lunas');
        $hapusIndeks('transaksi_bbm', 'idx_bbm_verif_jenis');
        $hapusIndeks('ekspor_laporan', 'idx_ekspor_periode');
        $hapusIndeks('ekspor_laporan', 'idx_ekspor_waktu');
        $hapusIndeks('riwayat_aktivitas', 'idx_riwayat_created');

        if (! Schema::hasColumn('spk', 'catatan_perbaikan')) {
            Schema::table('spk', function (Blueprint $table) {
                $table->text('catatan_perbaikan')->nullable()->after('jenis_spk');
            });
        }
    }
};
