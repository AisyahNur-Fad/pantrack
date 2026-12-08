<?php

namespace Tests\Feature;

use App\Models\Pengguna;
use Tests\TestCase;

class DashboardPerRoleTest extends TestCase
{
    public function test_pekerja_lapangan_melihat_dashboard_penghasilan_dan_spk_tim(): void
    {
        $pekerja = Pengguna::where('nama_pengguna', 'pekerja')->first();
        $this->assertNotNull($pekerja);

        $response = $this->actingAs($pekerja)->get(route('dashboard'));
        $response->assertStatus(200);
        $response->assertSee('Ringkasan Operasional', false);
        $response->assertSee('Penghasilan Bersih (THP)', false);
        $response->assertSee('Premi Terbang Disetujui', false);
        $response->assertSee('Rincian Slip Penghasilan', false);
        $response->assertSee('SPK Aktif Tim Saya', false);
        $response->assertSee('Stok BBM per Tim', false);
        $response->assertSee('Status Armada Drone Tim', false);
        $response->assertSee('Siklus Servis Berkala', false);
        $response->assertDontSee('kalender-mini', false);
    }

    public function test_pekerja_lapangan_dengan_peran_helper_melihat_slip_uang_makan_harian(): void
    {
        $pekerja = Pengguna::where('nama_pengguna', 'pekerja')->first();
        $this->assertNotNull($pekerja);

        $keanggotaan = \App\Models\AnggotaTim::where('pengguna_id', $pekerja->id)->first();
        if ($keanggotaan) {
            $keanggotaan->update(['jabatan_tim' => \App\Models\AnggotaTim::HELPER]);
        }

        try {
            $response = $this->actingAs($pekerja)->get(route('dashboard'));
            $response->assertStatus(200);
            $response->assertSee('Helper Lapangan', false);
            $response->assertSee('Uang Makan Kerja', false);
        } finally {
            if ($keanggotaan) {
                $keanggotaan->update(['jabatan_tim' => \App\Models\AnggotaTim::PILOT]);
            }
        }
    }

    public function test_kepala_lapangan_melihat_dashboard_monitoring_dan_antrean_laporan(): void
    {
        $kepala = Pengguna::where('nama_pengguna', 'kepala')->first();
        $this->assertNotNull($kepala);

        $response = $this->actingAs($kepala)->get(route('dashboard'));
        $response->assertStatus(200);
        $response->assertSee('Monitoring Operasional Lapangan', false);
        $response->assertSee('Antrean Laporan Butuh Verifikasi', false);
        $response->assertSee('Capaian Target Tiap Tim', false);
        $response->assertSee('Buat SPK Baru', false);
        $response->assertSee('Pipeline Operasional: Pre-Flight Mapping vs Aplikasi Drone', false);
        $response->assertSee('Pemetaan Petak (Mapping)', false);
        $response->assertSee('Aplikasi Semprot & Sebar', false);
        $response->assertSee('&lt; 24 Jam', false);
    }

    public function test_admin_melihat_dashboard_keuangan_bbm_dan_master(): void
    {
        $admin = Pengguna::where('nama_pengguna', 'admin')->first();
        $this->assertNotNull($admin);

        $response = $this->actingAs($admin)->get(route('dashboard'));
        $response->assertStatus(200);
        $response->assertSee('Ringkasan Finansial', false);
        $response->assertSee('Antrean BBM Menunggu Verifikasi', false);
        $response->assertSee('Kasbon Personil Terbaru', false);
        $response->assertSee('Drone Aktif Beroperasi', false);
        $response->assertSee('Pengeluaran Bon Unit', false);
        $response->assertSee('Kesehatan Finansial Kru & Rasio Keamanan Kasbon', false);
        $response->assertSee('Estimasi Hak Premi Terbang Kru', false);
    }

    public function test_atasan_melihat_dashboard_eksekutif_dan_profit_bap(): void
    {
        $atasan = Pengguna::where('nama_pengguna', 'atasan')->first();
        $this->assertNotNull($atasan);

        $response = $this->actingAs($atasan)->get(route('dashboard'));
        $response->assertStatus(200);
        $response->assertSee('Ringkasan Eksekutif', false);
        $response->assertSee('Hasil Bersih 80% (BAP)', false);
        $response->assertSee('Estimasi Profit Bersih', false);
        $response->assertSee('Efisiensi BBM', false);
        $response->assertSee('Produktivitas Tiap Tim Lapangan', false);
        $response->assertSee('Struktur Pendapatan & Distribusi Hasil BAP Resmi', false);
        $response->assertSee('Unit Operasional (80%)', false);
        $response->assertSee('Investor / Pemilik Modal (15%)', false);
        $response->assertSee('Administrasi PT (5%)', false);
        $response->assertSee('Komposisi Sumber Pendapatan', false);
        $response->assertSee('Aplikasi Pokok', false);
        $response->assertSee('Mapping Add-on', false);
    }

    public function test_semua_peran_dapat_mengakses_dashboard_pada_periode_kosong_tanpa_error(): void
    {
        $pekerja = Pengguna::where('nama_pengguna', 'pekerja')->first();
        $kepala = Pengguna::where('nama_pengguna', 'kepala')->first();
        $admin = Pengguna::where('nama_pengguna', 'admin')->first();
        $atasan = Pengguna::where('nama_pengguna', 'atasan')->first();

        foreach ([$pekerja, $kepala, $admin, $atasan] as $user) {
            $response = $this->actingAs($user)->get(route('dashboard', ['bulan' => 1, 'tahun' => 2030]));
            $response->assertStatus(200);
        }
    }

    public function test_pekerja_lapangan_dilarang_akses_riwayat_aktivitas(): void
    {
        foreach (['pekerja', 'kepala', 'admin', 'atasan'] as $uname) {
            $user = Pengguna::where('nama_pengguna', $uname)->first();
            if ($user) {
                $response = $this->actingAs($user)->get(route('riwayat.index'));
                $response->assertStatus(403);
            }
        }
    }

    public function test_atasan_hanya_memiliki_dashboard_dan_dilarang_input_atau_akses_keuangan(): void
    {
        $atasan = Pengguna::where('nama_pengguna', 'atasan')->firstOrFail();

        $resDash = $this->actingAs($atasan)->get(route('dashboard', ['bulan' => 8, 'tahun' => 2026]));
        $resDash->assertOk();
        $resDash->assertSee('Persetujuan Laporan Operasional Admin', false);
        $resDash->assertSee('Ringkasan Pendapatan &amp; Profit Keseluruhan Per Unit', false);
        $resDash->assertSee('Cek Lampiran', false);
        $resDash->assertSee('Laporan &amp; Persetujuan', false);
        $resDash->assertDontSee('Keuangan Unit Drone', false);
        $resDash->assertDontSee('href="' . route('ekspor.index') . '"', false);
        $resDash->assertDontSee('href="' . route('keuangan.index') . '"', false);
        $resDash->assertDontSee('Monitoring BBM', false);

        // Semua route keuangan, generate ekspor, dan create modul dilarang keras untuk Atasan
        $this->actingAs($atasan)->get('/keuangan')->assertForbidden();
        $this->actingAs($atasan)->get('/keuangan/pengeluaran/create')->assertForbidden();
        $this->actingAs($atasan)->post('/keuangan/pengeluaran', [])->assertForbidden();
        $this->actingAs($atasan)->get('/keuangan/kasbon/create')->assertForbidden();
        $this->actingAs($atasan)->post('/keuangan/kasbon', [])->assertForbidden();
        $this->actingAs($atasan)->post('/keuangan/periode/tutup', [])->assertForbidden();
        $this->actingAs($atasan)->get('/ekspor')->assertForbidden();
        $this->actingAs($atasan)->post('/ekspor/proses', [])->assertForbidden();
        $this->actingAs($atasan)->get('/spk/create')->assertForbidden();
        $this->actingAs($atasan)->get('/realisasi/create')->assertForbidden();
        $this->actingAs($atasan)->get('/bbm/create')->assertForbidden();
    }

    public function test_admin_mengajukan_laporan_dan_atasan_approve_atau_revisi(): void
    {
        $admin = Pengguna::where('nama_pengguna', 'admin')->firstOrFail();
        $atasan = Pengguna::where('nama_pengguna', 'atasan')->firstOrFail();
        $tim = \App\Models\Tim::with('drone')->where('status_tim', 'aktif')->firstOrFail();

        $ekspor = \App\Models\EksporLaporan::create([
            'nama_berkas' => 'Uji_Approval_Atasan_2033.xlsx',
            'periode_bulan' => 8,
            'periode_tahun' => 2033,
            'diekspor_oleh' => $admin->id,
            'waktu_ekspor' => now(),
            'jumlah_baris' => 5,
            'lokasi_berkas' => 'ekspor/2033/Uji_Approval_Atasan_2033.xlsx',
            'opsi_harga' => true,
            'tim_id' => $tim->id,
            'drone_id' => $tim->drone_id,
            'distrik_id' => $tim->distrik_id,
            'status_persetujuan' => \App\Models\EksporLaporan::STATUS_DRAFT,
        ]);

        try {
            // Admin tidak berhak approve, Atasan tidak berhak ajukan
            $this->actingAs($admin)->post(route('ekspor.persetujuan-atasan', $ekspor), ['tindakan' => 'setujui'])->assertForbidden();
            $this->actingAs($atasan)->post(route('ekspor.ajukan', $ekspor))->assertForbidden();

            // Admin ditolak mengajukan sebelum Periode Closing (Tutup Periode)
            $this->actingAs($admin)->post(route('ekspor.ajukan', $ekspor))
                ->assertSessionHas('galat');
            $ekspor->refresh();
            $this->assertEquals(\App\Models\EksporLaporan::STATUS_DRAFT, $ekspor->status_persetujuan);

            // Tutup periode terlebih dahulu, barulah Admin dapat mengajukan laporan bulanan
            \App\Models\PenutupanPeriode::create([
                'tim_id' => $tim->id,
                'periode_bulan' => 8,
                'periode_tahun' => 2033,
                'status' => \App\Models\PenutupanPeriode::STATUS_TERKUNCI,
                'ditutup_oleh' => $admin->id,
                'waktu_tutup' => now(),
            ]);

            $this->actingAs($admin)->post(route('ekspor.ajukan', $ekspor))->assertSessionHas('sukses');
            $ekspor->refresh();
            $this->assertEquals(\App\Models\EksporLaporan::STATUS_MENUNGGU, $ekspor->status_persetujuan);

            // Atasan meminta revisi
            $this->actingAs($atasan)->post(route('ekspor.persetujuan-atasan', $ekspor), [
                'tindakan' => 'revisi',
                'catatan_atasan' => 'Mohon cek ulang nominal BBM.',
            ])->assertRedirect();
            $ekspor->refresh();
            $this->assertEquals(\App\Models\EksporLaporan::STATUS_PERLU_REVISI, $ekspor->status_persetujuan);
            $this->assertEquals('Mohon cek ulang nominal BBM.', $ekspor->catatan_atasan);

            // Halaman daftar hanya menampilkan tombol Detail (belum ada tombol Approve langsung)
            $resList = $this->actingAs($atasan)->get(route('atasan.laporan.index', ['status' => 'belum_disetujui', 'bulan' => 8, 'tahun' => 2033]));
            $resList->assertOk();
            $resList->assertSee(route('atasan.laporan.show', $ekspor), false);
            $resList->assertDontSee('Approve (Setujui Laporan)', false);

            // Halaman Detail menampilkan rincian keuangan + tombol Approve/Tolak untuk Atasan (dan 403 untuk Admin)
            $this->actingAs($admin)->get(route('atasan.laporan.show', $ekspor))->assertForbidden();
            $resDetail = $this->actingAs($atasan)->get(route('atasan.laporan.show', $ekspor));
            $resDetail->assertOk();
            $resDetail->assertSee('Rincian Pendapatan &amp; Bagi Hasil', false);
            $resDetail->assertSee('Approve (Setujui Laporan)', false);
            $resDetail->assertSee('Tolak / Minta Revisi', false);

            // Admin mengajukan ulang dan Atasan menyetujui dari alur detail
            $this->actingAs($admin)->post(route('ekspor.ajukan', $ekspor))->assertRedirect();
            $this->actingAs($atasan)->post(route('ekspor.persetujuan-atasan', $ekspor), [
                'tindakan' => 'setujui',
            ])->assertRedirect();
            $ekspor->refresh();
            $this->assertEquals(\App\Models\EksporLaporan::STATUS_DISETUJUI, $ekspor->status_persetujuan);
            $this->assertEquals($atasan->id, $ekspor->disetujui_oleh);
            $this->assertNotNull($ekspor->waktu_persetujuan);

            // Atasan dapat memfilter laporan disetujui vs belum disetujui pada menu sidebar Laporan & Persetujuan
            $this->actingAs($admin)->get(route('atasan.laporan.index'))->assertForbidden();

            $resDisetujui = $this->actingAs($atasan)->get(route('atasan.laporan.index', ['status' => 'disetujui', 'bulan' => 8, 'tahun' => 2033]));
            $resDisetujui->assertOk();
            $resDisetujui->assertSee('Uji_Approval_Atasan_2033.xlsx', false);

            $resBelum = $this->actingAs($atasan)->get(route('atasan.laporan.index', ['status' => 'belum_disetujui', 'bulan' => 8, 'tahun' => 2033]));
            $resBelum->assertOk();
            $resBelum->assertDontSee('Uji_Approval_Atasan_2033.xlsx', false);

            // Admin & Atasan bisa mengecek & mengunduh Lampiran Realisasi kapan pun tanpa mencatat arsip keuangan bulanan
            $jumlahArsipSebelum = \App\Models\EksporLaporan::count();
            $this->actingAs($atasan)->get(route('lampiran.cek', ['bulan' => 8, 'tahun' => 2026, 'tanggal_mulai' => '2026-08-01', 'tanggal_selesai' => '2026-08-10']))
                ->assertOk()
                ->assertSee('Cek Lampiran Realisasi Pekerjaan', false);
            $this->actingAs($admin)->get(route('lampiran.cek'))
                ->assertOk()
                ->assertSee('Cek Lampiran Realisasi Pekerjaan', false);
            $this->actingAs($atasan)->get(route('lampiran.cek.unduh', ['bulan' => 8, 'tahun' => 2026, 'tim_id' => $tim->id, 'tanggal_mulai' => '2026-08-01', 'tanggal_selesai' => '2026-08-10', 'format' => 'excel']))
                ->assertOk();
            $this->assertEquals($jumlahArsipSebelum, \App\Models\EksporLaporan::count());
        } finally {
            \App\Models\PenutupanPeriode::where('tim_id', $tim->id)->where('periode_bulan', 8)->where('periode_tahun', 2033)->delete();
            $ekspor->delete();
        }
    }
}
