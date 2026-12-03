<?php

namespace Tests\Feature;

use App\Models\DetailRealisasi;
use App\Models\DetailSpk;
use App\Models\JenisBbm;
use App\Models\JenisPekerjaan;
use App\Models\KasbonPersonil;
use App\Models\LaporanRealisasi;
use App\Models\PengeluaranOperasionalUnit;
use App\Models\Pengguna;
use App\Models\PenutupanPeriode;
use App\Models\Petak;
use App\Models\Spk;
use App\Models\Tim;
use App\Models\TransaksiBbm;
use App\Services\EksporExcelService;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

class KeuanganDanEkspor7SheetTest extends TestCase
{
    public function test_hanya_admin_dan_atasan_bisa_akses_keuangan_unit(): void
    {
        $pekerja = Pengguna::where('nama_pengguna', 'pekerja')->first();
        $admin = Pengguna::where('nama_pengguna', 'admin')->first();
        $this->assertNotNull($pekerja);
        $this->assertNotNull($admin);

        // Pekerja ditolak
        $responsePekerja = $this->actingAs($pekerja)->get('/keuangan');
        $responsePekerja->assertStatus(403);

        // Admin diizinkan
        $responseAdmin = $this->actingAs($admin)->get('/keuangan');
        $responseAdmin->assertStatus(200);
        $responseAdmin->assertSee('Keuangan & Bon Operasional Unit Drone');
    }

    public function test_admin_dapat_mencatat_dan_mengubah_pengeluaran_operasional_unit(): void
    {
        $admin = Pengguna::where('nama_pengguna', 'admin')->first();
        $tim = Tim::where('status_tim', 'aktif')->first();
        $this->assertNotNull($tim);

        // 1. Catat pengeluaran baru
        $responseStore = $this->actingAs($admin)->post('/keuangan/pengeluaran', [
            'tim_id' => $tim->id,
            'periode_bulan' => (int) now()->month,
            'periode_tahun' => (int) now()->year,
            'tanggal_transaksi' => now()->toDateString(),
            'kategori_biaya' => PengeluaranOperasionalUnit::SPAREPART,
            'keterangan' => 'Pembelian Propeller & Arm Nozzle T50',
            'nominal' => 1125000,
            'nomor_bukti_pi' => 'PIHAN-TEST-001',
        ]);
        $responseStore->assertRedirect();
        $responseStore->assertSessionHas('sukses');

        $pengeluaran = PengeluaranOperasionalUnit::where('nomor_bukti_pi', 'PIHAN-TEST-001')->latest('id')->first();
        $this->assertNotNull($pengeluaran);
        $this->assertEquals(1125000, (float) $pengeluaran->nominal);

        // 2. Ubah pengeluaran
        $responseUpdate = $this->actingAs($admin)->put("/keuangan/pengeluaran/{$pengeluaran->id}", [
            'tim_id' => $tim->id,
            'periode_bulan' => (int) now()->month,
            'periode_tahun' => (int) now()->year,
            'tanggal_transaksi' => now()->toDateString(),
            'kategori_biaya' => PengeluaranOperasionalUnit::SPAREPART,
            'keterangan' => 'Pembelian Propeller & Arm Nozzle T50 Update',
            'nominal' => 1250000,
            'nomor_bukti_pi' => 'PIHAN-TEST-001',
        ]);
        $responseUpdate->assertRedirect();
        $pengeluaran->refresh();
        $this->assertEquals(1250000, (float) $pengeluaran->nominal);

        // 3. Bersihkan data
        $pengeluaran->delete();
    }

    public function test_admin_dapat_mencatat_kasbon_kru(): void
    {
        $admin = Pengguna::where('nama_pengguna', 'admin')->first();
        $tim = Tim::where('status_tim', 'aktif')->first();

        $response = $this->actingAs($admin)->post('/keuangan/kasbon', [
            'tim_id' => $tim->id,
            'periode_bulan' => (int) now()->month,
            'periode_tahun' => (int) now()->year,
            'tanggal_kasbon' => now()->toDateString(),
            'nama_personil' => 'Pranoto',
            'peran_kru' => 'pilot',
            'jumlah_kasbon' => 1500000,
            'keterangan' => 'Uang muka keperluan keluarga',
        ]);
        $response->assertRedirect();
        $response->assertSessionHas('sukses');

        $kasbon = KasbonPersonil::where('nama_personil', 'Pranoto')->where('jumlah_kasbon', 1500000)->first();
        $this->assertNotNull($kasbon);

        // Bersihkan
        $kasbon->delete();
    }

    public function test_transaksi_bbm_dapat_mencatat_harga_total_dan_nomor_struk(): void
    {
        $pekerja = Pengguna::where('nama_pengguna', 'pekerja')->first();
        $tim = Tim::where('status_tim', 'aktif')->first();
        $jenisBbm = JenisBbm::first();

        $nomorUnik = 'BBM/TEST/' . uniqid();
        $response = $this->actingAs($pekerja)->post('/bbm', [
            'nomor_transaksi' => $nomorUnik,
            'tim_id' => $tim->id,
            'jenis_bbm_id' => $jenisBbm->id,
            'jenis_transaksi' => 'penerimaan',
            'tanggal_transaksi' => now()->toDateString(),
            'jumlah_liter' => 100,
            'harga_per_liter' => 14500,
            'total_biaya' => 1450000,
            'nomor_struk_nota' => 'STRUK-SPBU-081',
            'keterangan' => 'Pengisian solar posko tim',
        ]);

        $response->assertRedirect();
        $bbm = TransaksiBbm::where('nomor_transaksi', $nomorUnik)->first();
        $this->assertNotNull($bbm);
        $this->assertEquals(14500, (float) $bbm->harga_per_liter);
        $this->assertEquals(1450000, (float) $bbm->total_biaya);
        $this->assertEquals('STRUK-SPBU-081', $bbm->nomor_struk_nota);

        $bbm->delete();
    }

    public function test_ekspor_excel_menghasilkan_7_sheet_lengkap(): void
    {
        $service = app(EksporExcelService::class);
        $tim = Tim::where('status_tim', 'aktif')->first();

        $hasil = $service->buatRekapitulasi(
            (int) now()->month,
            (int) now()->year,
            null,
            $tim?->id,
            null,
            null,
            true
        );

        $this->assertFileExists($hasil['path']);

        // Buka kembali file Excel dengan PhpSpreadsheet untuk verifikasi sheet
        $reader = IOFactory::createReader('Xlsx');
        $spreadsheet = $reader->load($hasil['path']);

        $sheetNames = $spreadsheet->getSheetNames();
        $this->assertCount(8, $sheetNames, 'Laporan resmi harus memiliki tepat 8 Sheet.');

        $expectedSheets = [
            'Cover',
            'Rekap Profit & Bon',
            'Lampiran Realisasi',
            'Slip Gaji',
            'Rincian Operasional',
            'Ransum & Kantin',
            'BAP Pembayaran',
            'Pengajuan Transfer',
        ];

        $this->assertEquals($expectedSheets, $sheetNames, 'Urutan 8-Sheet wajib sesuai standar alur tutup buku.');

        // Pastikan sheet Cover memiliki judul yang benar
        $sheetCover = $spreadsheet->getSheetByName('Cover');
        $this->assertEquals('PT. PANLIBATA ANDALAS BERTUAH / DRONE BERTUAH', $sheetCover->getCell('B2')->getValue());

        // Bersihkan
        if (file_exists($hasil['path'])) {
            @unlink($hasil['path']);
        }
        $hasil['ekspor']->delete();
    }

    public function test_ekspor_pdf_berhasil_dibuat_dan_dapat_diunduh(): void
    {
        $admin = Pengguna::where('nama_pengguna', 'admin')->first();
        $tim = Tim::where('status_tim', 'aktif')->first();
        $this->assertNotNull($admin);

        // 1. Uji pembuatan file PDF via service
        $service = app(EksporExcelService::class);
        $hasilPdf = $service->buatPdfRekapitulasi(
            (int) now()->month,
            (int) now()->year,
            null,
            $tim?->id,
            null,
            null,
            true
        );

        $this->assertFileExists($hasilPdf['path']);
        $this->assertStringEndsWith('.pdf', $hasilPdf['nama']);
        $this->assertGreaterThan(1000, filesize($hasilPdf['path']));

        // 2. Uji endpoint POST /ekspor/proses dengan format=pdf
        $responsePost = $this->actingAs($admin)->post('/ekspor/proses', [
            'bulan' => (int) now()->month,
            'tahun' => (int) now()->year,
            'tim_id' => $tim?->id,
            'format' => 'pdf',
        ]);
        $responsePost->assertOk();
        $this->assertEquals('application/pdf', $responsePost->headers->get('Content-Type'));

        // 3. Uji endpoint GET /ekspor/{ekspor}/unduh-pdf
        $responseUnduhPdf = $this->actingAs($admin)->get("/ekspor/{$hasilPdf['ekspor']->id}/unduh-pdf");
        $responseUnduhPdf->assertOk();
        $this->assertEquals('application/pdf', $responseUnduhPdf->headers->get('Content-Type'));

        // Bersihkan file PDF uji
        if (file_exists($hasilPdf['path'])) {
            @unlink($hasilPdf['path']);
        }
        $hasilPdf['ekspor']->delete();
    }

    public function test_admin_dapat_toggle_status_lunas_kasbon(): void
    {
        $admin = Pengguna::where('nama_pengguna', 'admin')->first();
        $tim = Tim::where('status_tim', 'aktif')->first();

        $kasbon = KasbonPersonil::create([
            'tim_id' => $tim->id,
            'periode_bulan' => (int) now()->month,
            'periode_tahun' => (int) now()->year,
            'tanggal_kasbon' => now()->toDateString(),
            'nama_personil' => 'Heru (Helper)',
            'peran_kru' => 'helper',
            'jumlah_kasbon' => 500000,
            'status_lunas' => false,
            'diinput_oleh' => $admin->id,
        ]);

        $this->assertFalse((bool) $kasbon->status_lunas);

        // Toggle lunas via PATCH
        $response = $this->actingAs($admin)->patch("/keuangan/kasbon/{$kasbon->id}/toggle-lunas");
        $response->assertRedirect();
        $kasbon->refresh();
        $this->assertTrue((bool) $kasbon->status_lunas);

        // Toggle kembali
        $this->actingAs($admin)->patch("/keuangan/kasbon/{$kasbon->id}/toggle-lunas");
        $kasbon->refresh();
        $this->assertFalse((bool) $kasbon->status_lunas);

        $kasbon->delete();
    }

    public function test_admin_dapat_mengatur_tarif_dan_gaji_tim_di_master(): void
    {
        $admin = Pengguna::where('nama_pengguna', 'admin')->first();
        $tim = Tim::where('status_tim', 'aktif')->first();

        $response = $this->actingAs($admin)->put("/master/tim/{$tim->id}", [
            'nama_tim' => $tim->nama_tim,
            'drone_id' => $tim->drone_id,
            'distrik_id' => $tim->distrik_id,
            'kepala_tim_id' => $tim->kepala_tim_id,
            'status_tim' => 'aktif',
            'premi_pilot_per_ha' => 25000,
            'premi_helper_per_ha' => 12000,
            'gaji_pokok_pilot' => 1200000,
            'gaji_pokok_helper' => 500000,
            'uang_makan_pilot' => 950000,
            'uang_makan_helper_per_hari' => 55000,
            'biaya_mapping_per_ha' => 35000,
            'biaya_enterteint_per_ha' => 15000,
            'honor_adm_tim' => 600000,
        ]);

        $response->assertRedirect();
        $tim->refresh();

        $this->assertEquals(25000, (float) $tim->premi_pilot_per_ha);
        $this->assertEquals(12000, (float) $tim->premi_helper_per_ha);
        $this->assertEquals(1200000, (float) $tim->gaji_pokok_pilot);
        $this->assertEquals(500000, (float) $tim->gaji_pokok_helper);
        $this->assertEquals(55000, (float) $tim->uang_makan_helper_per_hari);
        $this->assertEquals(600000, (float) $tim->honor_adm_tim);
    }

    public function test_admin_dapat_menutup_dan_membuka_kembali_periode_pembukuan(): void
    {
        $admin = Pengguna::where('nama_pengguna', 'admin')->first();
        $tim = Tim::where('status_tim', 'aktif')->first();
        $bulan = 11;
        $tahun = 2026;

        // 1. Admin menutup periode
        $responseTutup = $this->actingAs($admin)->post('/keuangan/periode/tutup', [
            'tim_id' => $tim->id,
            'periode_bulan' => $bulan,
            'periode_tahun' => $tahun,
            'catatan' => 'Closing buku bulanan unit untuk laporan resmi',
        ]);
        $responseTutup->assertRedirect();
        $responseTutup->assertSessionHas('sukses');

        $penutupan = PenutupanPeriode::where('tim_id', $tim->id)
            ->where('periode_bulan', $bulan)
            ->where('periode_tahun', $tahun)
            ->first();

        $this->assertNotNull($penutupan);
        $this->assertEquals(PenutupanPeriode::STATUS_TERKUNCI, $penutupan->status);
        $this->assertEquals($admin->id, $penutupan->ditutup_oleh);
        $this->assertTrue(PenutupanPeriode::apakahTerkunci($bulan, $tahun, $tim->id));

        // 2. Admin membuka kembali periode dengan menyertakan alasan
        $responseBuka = $this->actingAs($admin)->post('/keuangan/periode/buka', [
            'tim_id' => $tim->id,
            'periode_bulan' => $bulan,
            'periode_tahun' => $tahun,
            'alasan_buka' => 'Terdapat susulan nota perbaikan arm drone yang perlu dimasukkan',
        ]);
        $responseBuka->assertRedirect();
        $responseBuka->assertSessionHas('sukses');

        $penutupan->refresh();
        $this->assertEquals(PenutupanPeriode::STATUS_TERBUKA, $penutupan->status);
        $this->assertEquals($admin->id, $penutupan->dibuka_oleh);
        $this->assertFalse(PenutupanPeriode::apakahTerkunci($bulan, $tahun, $tim->id));

        // Bersihkan
        $penutupan->delete();
    }

    public function test_kasbon_tetap_terhitung_saat_periode_tutup_namun_penambahan_baru_dicegah(): void
    {
        $admin = Pengguna::where('nama_pengguna', 'admin')->first();
        $tim = Tim::where('status_tim', 'aktif')->first();
        $bulan = 12;
        $tahun = 2026;

        // 1. Buat data kasbon yang sudah ada sebelum periode ditutup
        $kasbonLama = KasbonPersonil::create([
            'tim_id' => $tim->id,
            'periode_bulan' => $bulan,
            'periode_tahun' => $tahun,
            'tanggal_kasbon' => '2026-12-05',
            'nama_personil' => 'Joko Susanto',
            'peran_kru' => 'helper',
            'jumlah_kasbon' => 450000,
            'keterangan' => 'Kasbon belanja bekal',
            'status_lunas' => false,
            'diinput_oleh' => $admin->id,
        ]);

        // 2. Tutup periode tersebut
        $this->actingAs($admin)->post('/keuangan/periode/tutup', [
            'tim_id' => $tim->id,
            'periode_bulan' => $bulan,
            'periode_tahun' => $tahun,
            'catatan' => 'Closing akhir tahun',
        ]);

        $this->assertTrue(PenutupanPeriode::apakahTerkunci($bulan, $tahun, $tim->id));

        // 3. Pastikan kasbon LAMA TETAP TERHITUNG dan tampil di halaman index keuangan
        $responseIndex = $this->actingAs($admin)->get("/keuangan?tim_id={$tim->id}&bulan={$bulan}&tahun={$tahun}");
        $responseIndex->assertStatus(200);
        $responseIndex->assertSee('Periode Pembukuan Ditutup (Terkunci)');
        $responseIndex->assertSee('Joko Susanto');
        $responseIndex->assertSee('450.000'); // Nominal kasbon tetap masuk perhitungan dan tampil

        // 4. Coba menambah kasbon baru pada periode yang sudah ditutup -> HARUS DITOLAK
        $responseTambahKasbon = $this->actingAs($admin)->post('/keuangan/kasbon', [
            'tim_id' => $tim->id,
            'periode_bulan' => $bulan,
            'periode_tahun' => $tahun,
            'tanggal_kasbon' => '2026-12-20',
            'nama_personil' => 'Budi Baru',
            'peran_kru' => 'pilot',
            'jumlah_kasbon' => 700000,
            'keterangan' => 'Kasbon baru seharusnya gagal',
        ]);
        $responseTambahKasbon->assertSessionHas('galat');

        // Pastikan kasbon baru TIDAK tersimpan
        $this->assertDatabaseMissing('kasbon_personil', [
            'nama_personil' => 'Budi Baru',
            'jumlah_kasbon' => 700000,
        ]);

        // 5. Coba menambah pengeluaran baru pada periode yang sudah ditutup -> HARUS DITOLAK
        $responseTambahPengeluaran = $this->actingAs($admin)->post('/keuangan/pengeluaran', [
            'tim_id' => $tim->id,
            'periode_bulan' => $bulan,
            'periode_tahun' => $tahun,
            'tanggal_transaksi' => '2026-12-20',
            'kategori_biaya' => 'operasional_lapangan',
            'keterangan' => 'Pengeluaran baru seharusnya ditolak',
            'nominal' => 200000,
        ]);
        $responseTambahPengeluaran->assertSessionHas('galat');
        $this->assertDatabaseMissing('pengeluaran_operasional_unit', [
            'keterangan' => 'Pengeluaran baru seharusnya ditolak',
        ]);

        // 6. Sekarang Admin membuka kembali (reopen) periode dengan alasan
        $this->actingAs($admin)->post('/keuangan/periode/buka', [
            'tim_id' => $tim->id,
            'periode_bulan' => $bulan,
            'periode_tahun' => $tahun,
            'alasan_buka' => 'Perlu menambahkan kasbon mendesak dan disetujui manajemen',
        ]);
        $this->assertFalse(PenutupanPeriode::apakahTerkunci($bulan, $tahun, $tim->id));

        // 7. Setelah dibuka kembali, penambahan kasbon baru HARUS BERHASIL
        $responseTambahKasbonUlang = $this->actingAs($admin)->post('/keuangan/kasbon', [
            'tim_id' => $tim->id,
            'periode_bulan' => $bulan,
            'periode_tahun' => $tahun,
            'tanggal_kasbon' => '2026-12-20',
            'nama_personil' => 'Budi Baru',
            'peran_kru' => 'pilot',
            'jumlah_kasbon' => 700000,
            'keterangan' => 'Kasbon baru setelah dibuka kembali',
        ]);
        $responseTambahKasbonUlang->assertSessionHas('sukses');
        $this->assertDatabaseHas('kasbon_personil', [
            'nama_personil' => 'Budi Baru',
            'jumlah_kasbon' => 700000,
        ]);

        // Bersihkan data uji
        KasbonPersonil::where('nama_personil', 'Budi Baru')->delete();
        $kasbonLama->delete();
        PenutupanPeriode::where('tim_id', $tim->id)->where('periode_bulan', $bulan)->where('periode_tahun', $tahun)->delete();
    }

    public function test_skema_investor_dinamis_copilot_dan_rental_ketek(): void
    {
        $admin = Pengguna::where('nama_pengguna', 'admin')->first();
        $this->assertNotNull($admin);

        $tim = Tim::where('status_tim', 'aktif')->first();
        $this->assertNotNull($tim);

        // 1. Simpan persentase investor 0% (seperti unit 906)
        $tim->update(['persentase_investor' => 0.00]);
        $this->assertEquals(0.00, (float) $tim->fresh()->persentase_investor);

        // 2. Buat pengeluaran rental ketek
        $pengeluaranKetek = PengeluaranOperasionalUnit::create([
            'tim_id' => $tim->id,
            'periode_bulan' => 8,
            'periode_tahun' => 2026,
            'tanggal_transaksi' => '2026-08-15',
            'kategori_biaya' => PengeluaranOperasionalUnit::RENTAL_KETEK,
            'keterangan' => 'Rental Perahu Ketek Penyeberangan',
            'nominal' => 400000,
            'diinput_oleh' => $admin->id,
        ]);
        $this->assertDatabaseHas('pengeluaran_operasional_unit', [
            'id' => $pengeluaranKetek->id,
            'kategori_biaya' => 'rental_ketek',
        ]);

        // 3. Uji mesin EksporExcelService
        $service = app(EksporExcelService::class);
        $dataRekap = $service->siapkanDataRekapitulasi(8, 2026, null, $tim->id);

        $this->assertEquals(0.0, $dataRekap['persenInvestor']);
        $this->assertEquals(95.0, $dataRekap['persenBersihUnit']);
        $this->assertEquals(0.0, $dataRekap['investor15Persen']);
        $this->assertGreaterThanOrEqual(400000, $dataRekap['totalRentalKetek']);

        // 4. Generate berkas 7-Sheet Excel dan verifikasi tidak ada error
        $hasilEkspor = $service->buatRekapitulasi(8, 2026, null, $tim->id);
        $this->assertFileExists($hasilEkspor['path']);

        $excel = IOFactory::load($hasilEkspor['path']);
        $this->assertNotNull($excel->getSheetByName('Cover'));
        $this->assertNotNull($excel->getSheetByName('Rekap Profit & Bon'));
        $this->assertNotNull($excel->getSheetByName('Slip Gaji'));
        $this->assertNotNull($excel->getSheetByName('BAP Pembayaran'));

        // Cek label 95% pada sheet Rekap Profit
        $sheetProfit = $excel->getSheetByName('Rekap Profit & Bon');
        $this->assertStringContainsString('95%', $sheetProfit->getCell('A9')->getValue());

        // Bersihkan data uji
        $pengeluaranKetek->delete();
        $tim->update(['persentase_investor' => 15.00]);
        if (file_exists($hasilEkspor['path'])) {
            unlink($hasilEkspor['path']);
        }
    }

    public function test_halaman_laporan_operasional_dapat_diakses_dan_menampilkan_ringkasan(): void
    {
        $admin = Pengguna::where('nama_pengguna', 'admin')->first();
        $this->assertNotNull($admin);

        $response = $this->actingAs($admin)->get('/ekspor');
        $response->assertStatus(200);
        $response->assertSee('Laporan Operasional Unit Drone');
        $response->assertSee('Unit Drone Operasional');
        $response->assertSee('Buku Besar Excel (.xlsx)');
        $response->assertSee('Riwayat Arsip Dokumen Diterbitkan (Audit Trail)');
    }

    public function test_prioritas1_langkah2_dan_langkah3_bbm_lain_lain_copilot_helper2_ransum_dan_gaji_minus(): void
    {
        $admin = Pengguna::where('nama_pengguna', 'admin')->first();
        $tim = Tim::where('status_tim', 'aktif')->first();
        $jenisBbm = JenisBbm::first();
        $jenisPekerjaan = JenisPekerjaan::utama()->first();

        $this->assertNotNull($admin);
        $this->assertNotNull($tim);
        $this->assertNotNull($jenisBbm);
        $this->assertNotNull($jenisPekerjaan);

        $bulan = 5;
        $tahun = 2030;
        $drone = $tim->drone;
        $pemilikAsli = $drone?->nama_pemilik;
        $simpanAsliTim = [
            'gaji_pokok_copilot' => $tim->gaji_pokok_copilot,
            'uang_makan_copilot' => $tim->uang_makan_copilot,
            'premi_copilot_per_ha' => $tim->premi_copilot_per_ha,
        ];

        $pengeluaranIds = [];
        $kasbonIds = [];
        $bbmIds = [];
        $laporanId = null;
        $eksporPaths = [];

        try {
            if ($drone) {
                $drone->update(['nama_pemilik' => 'Pak Eka Uji']);
            }
            $tim->update([
                'gaji_pokok_copilot' => 0,
                'uang_makan_copilot' => 1500000,
                'premi_copilot_per_ha' => 12000,
            ]);

            // 1. Uji simpan rental_ketek, lain_lain, operasional_lapangan, ransum via Controller
            $this->actingAs($admin)->post('/keuangan/pengeluaran', [
                'tim_id' => $tim->id,
                'periode_bulan' => $bulan,
                'periode_tahun' => $tahun,
                'tanggal_transaksi' => '2030-05-10',
                'kategori_biaya' => PengeluaranOperasionalUnit::RENTAL_KETEK,
                'keterangan' => 'Uji Ketek L3',
                'nominal' => 250000,
            ])->assertSessionHas('sukses');

            $this->actingAs($admin)->post('/keuangan/pengeluaran', [
                'tim_id' => $tim->id,
                'periode_bulan' => $bulan,
                'periode_tahun' => $tahun,
                'tanggal_transaksi' => '2030-05-11',
                'kategori_biaya' => PengeluaranOperasionalUnit::LAIN_LAIN,
                'keterangan' => 'Uji Biaya Lain L3',
                'nominal' => 300000,
            ])->assertSessionHas('sukses');

            $this->actingAs($admin)->post('/keuangan/pengeluaran', [
                'tim_id' => $tim->id,
                'periode_bulan' => $bulan,
                'periode_tahun' => $tahun,
                'tanggal_transaksi' => '2030-05-12',
                'kategori_biaya' => PengeluaranOperasionalUnit::OPERASIONAL_LAPANGAN,
                'keterangan' => 'Uji Starlink L3',
                'nominal' => 500000,
            ])->assertSessionHas('sukses');

            $this->actingAs($admin)->post('/keuangan/pengeluaran', [
                'tim_id' => $tim->id,
                'periode_bulan' => $bulan,
                'periode_tahun' => $tahun,
                'tanggal_transaksi' => '2030-05-13',
                'kategori_biaya' => PengeluaranOperasionalUnit::RANSUM_KANTIN,
                'keterangan' => 'Uji Ransum L3',
                'nominal' => 400000,
            ])->assertSessionHas('sukses');

            $pengeluaranIds = PengeluaranOperasionalUnit::where('tim_id', $tim->id)
                ->where('periode_bulan', $bulan)
                ->where('periode_tahun', $tahun)
                ->pluck('id')
                ->all();

            // 2. Uji BBM terverifikasi digabung (tidak hilang oleh operasional_lapangan)
            $bbm = TransaksiBbm::create([
                'nomor_transaksi' => 'BBM/UJI/L3/' . uniqid(),
                'tim_id' => $tim->id,
                'jenis_bbm_id' => $jenisBbm->id,
                'jenis_transaksi' => 'penerimaan',
                'tanggal_transaksi' => '2030-05-10',
                'jumlah_liter' => 200,
                'harga_per_liter' => 10000,
                'total_biaya' => 2000000,
                'status_verifikasi' => TransaksiBbm::TERVERIFIKASI,
                'diinput_oleh' => $admin->id,
                'diverifikasi_oleh' => $admin->id,
            ]);
            $bbmIds[] = $bbm->id;

            // 3. Uji Kasbon peran co_pilot yang melebihi gaji kotor (menyebabkan gaji minus)
            $this->actingAs($admin)->post('/keuangan/kasbon', [
                'tim_id' => $tim->id,
                'periode_bulan' => $bulan,
                'periode_tahun' => $tahun,
                'tanggal_kasbon' => '2030-05-14',
                'nama_personil' => 'Santo Uji',
                'peran_kru' => KasbonPersonil::CO_PILOT,
                'jumlah_kasbon' => 5000000,
                'keterangan' => 'Kasbon besar uji gaji minus',
            ])->assertSessionHas('sukses');

            $kasbonIds = KasbonPersonil::where('tim_id', $tim->id)
                ->where('periode_bulan', $bulan)
                ->where('periode_tahun', $tahun)
                ->pluck('id')
                ->all();

            // 4. Laporan realisasi disetujui dengan Co-Pilot + 2 Helper aktif
            $laporan = LaporanRealisasi::create([
                'nomor_laporan' => 'LAP/UJI/L3/' . uniqid(),
                'tim_id' => $tim->id,
                'nama_pilot' => 'Pilot Uji',
                'nama_copilot' => 'Santo Uji',
                'nama_helper' => 'Shobirin Uji, Samsul Uji',
                'tanggal_input' => '2030-05-15',
                'periode_bulan' => $bulan,
                'periode_tahun' => $tahun,
                'distrik_id' => $tim->distrik_id,
                'diinput_oleh' => $admin->id,
                'diperiksa_oleh' => $admin->id,
                'status_laporan' => LaporanRealisasi::DISETUJUI,
            ]);
            $laporanId = $laporan->id;

            DetailRealisasi::create([
                'laporan_realisasi_id' => $laporan->id,
                'tanggal_pekerjaan' => '2030-05-15',
                'kode_petak_manual' => 'UJI-L3-01',
                'jenis_pekerjaan_id' => $jenisPekerjaan->id,
                'luas_realisasi_ha' => 50,
                'status_pekerjaan' => 'selesai',
                'tarif_per_ha' => 300000,
            ]);

            // 5. Verifikasi hasil kalkulasi
            $service = app(EksporExcelService::class);
            $d = $service->siapkanDataRekapitulasi($bulan, $tahun, null, $tim->id);

            // BBM (2jt) + Operasional manual (500rb) = 2.500.000
            $this->assertEquals(2500000.0, $d['totalOperasional']);
            // Lain-lain (300rb) masuk ke totalRincian
            $this->assertEquals(300000.0, $d['totalLainLain']);
            $this->assertEquals(2500000.0 + 5000000.0 + 300000.0, $d['totalRincian']);
            // Ransum 400rb dibagi 4 kru (Pilot, Co-Pilot, Helper 1, Helper 2) = 100rb/orang
            $this->assertEquals(4, $d['jumlahKruRansum']);
            $this->assertEquals(100000.0, $d['ransumPerOrang']);
            // Tarif Co-Pilot membaca dari Tim (0 pokok + 1.5jt makan + 50*12rb premi = 2.1jt kotor - 5jt kasbon - 100rb ransum = -3.000.000)
            $this->assertEquals(-3000000.0, $d['gajiBersihCopilot']);
            // Helper 2 tetap dihitung meski ada Co-Pilot
            $this->assertGreaterThan(0.0, $d['gajiBersihHelper2']);
            // Total Gaji Transfer tidak berkurang oleh gaji minus (-3jt dianggap transfer 0)
            $expectedTransfer = max(0.0, $d['gajiBersihPilot'])
                + max(0.0, $d['gajiBersihCopilot'])
                + max(0.0, $d['gajiBersihHelper1'])
                + max(0.0, $d['gajiBersihHelper2'])
                + $d['honorAdmTim'];
            $this->assertEquals($expectedTransfer, $d['totalGajiTim']);

            // 6. Generate Excel & PDF dan pastikan sheet Slip Gaji, Owner Dinamis, Label Sheet, & OPS Lengkap
            $hasilXlsx = $service->buatRekapitulasi($bulan, $tahun, null, $tim->id);
            $hasilPdf = $service->buatPdfRekapitulasi($bulan, $tahun, null, $tim->id);
            $eksporPaths[] = $hasilXlsx['path'];
            $eksporPaths[] = $hasilPdf['path'];
            $this->assertFileExists($hasilXlsx['path']);
            $this->assertFileExists($hasilPdf['path']);

            $wb = IOFactory::load($hasilXlsx['path']);
            $coverText = implode(' ', array_map(fn ($r) => implode(' ', $r), $wb->getSheetByName('Cover')->toArray()));
            $profitText = implode(' ', array_map(fn ($r) => implode(' ', $r), $wb->getSheetByName('Rekap Profit & Bon')->toArray()));
            $opsText = implode(' ', array_map(fn ($r) => implode(' ', $r), $wb->getSheetByName('Rincian Operasional')->toArray()));
            $ransumText = implode(' ', array_map(fn ($r) => implode(' ', $r), $wb->getSheetByName('Ransum & Kantin')->toArray()));
            $slipText = implode(' ', array_map(fn ($r) => implode(' ', $r), $wb->getSheetByName('Slip Gaji')->toArray()));
            $bapText = implode(' ', array_map(fn ($r) => implode(' ', $r), $wb->getSheetByName('BAP Pembayaran')->toArray()));

            if ($drone) {
                $this->assertStringContainsString('Pak Eka Uji', $coverText);
                $this->assertStringContainsString('PAK EKA UJI', $profitText);
                $this->assertStringContainsString('Pak Eka Uji', $bapText);
            }
            $this->assertStringContainsString('Sheet 5 - Rincian Operasional', $profitText);
            $this->assertStringContainsString('Sheet 4 - Slip Gaji', $profitText);
            $this->assertStringContainsString('Uji Starlink L3', $opsText);
            $this->assertStringContainsString('BBM Solar (Terverifikasi)', $opsText);
            $this->assertStringContainsString('Uji Ketek L3', $opsText);
            $this->assertStringContainsString('Uji Biaya Lain L3', $opsText);

            // Verifikasi Slip Gaji, Ransum 4 Kru, & BAP Defisit
            $this->assertStringContainsString('CO-PILOT DRONE : SANTO UJI', $slipText);
            $this->assertStringContainsString('HELPER 1 : SHOBIRIN UJI', $slipText);
            $this->assertStringContainsString('HELPER 2 : SAMSUL UJI', $slipText);
            $this->assertStringContainsString('BON RANSUM (1/4 Bagian)', $slipText);
            $this->assertStringContainsString('Defisit / Piutang (Transfer Rp 0)', $slipText);
            $this->assertStringContainsString('POTONGAN (1/4 BAGIAN)', $ransumText);
            $this->assertStringContainsString('Santo Uji (Co-pilot Drone)', $ransumText);
            $this->assertStringContainsString('Samsul Uji (Helper 2)', $ransumText);
            $this->assertStringContainsString('4. Pengeluaran Lain-lain Operasional', $bapText);
            $this->assertStringContainsString('[Defisit Rp 3.000.000]', $bapText);

            // Verifikasi tampilan web Keuangan Unit menampilkan gabungan BBM + Ketek + Lain-lain + Co-Pilot
            $respKeuangan = $this->actingAs($admin)->get("/keuangan?tim_id={$tim->id}&bulan={$bulan}&tahun={$tahun}");
            $respKeuangan->assertOk();
            $respKeuangan->assertSee('Rp 2.500.000');
            $respKeuangan->assertSee('Rp 250.000');
            $respKeuangan->assertSee('lain-lain (Rp 300.000)');
            $respKeuangan->assertSee('Co-Pilot Drone');

            // 7. Pastikan konteks unit tersimpan di riwayat ekspor, tampil di halaman Ekspor, dan unduh-pdf memakai konteks tanpa duplikasi baris
            $arsipExcel = $hasilXlsx['ekspor']->fresh();
            $this->assertEquals($tim->id, $arsipExcel->tim_id);
            $this->assertEquals($tim->drone_id, $arsipExcel->drone_id);
            $this->assertTrue((bool) $arsipExcel->opsi_harga);

            $respEksporIndex = $this->actingAs($admin)->get('/ekspor');
            $respEksporIndex->assertOk();
            if ($drone) {
                $respEksporIndex->assertSee("Unit {$drone->nomor_drone} ({$tim->nama_tim})");
            }

            $lokasiPdfBersama = preg_replace('/\.xlsx$/i', '.pdf', $arsipExcel->lokasi_berkas);
            $pathPdfBersama = storage_path('app/public/' . $lokasiPdfBersama);
            if (file_exists($pathPdfBersama)) {
                @unlink($pathPdfBersama);
            }
            $jumlahArsipSebelum = \App\Models\EksporLaporan::where('periode_bulan', $bulan)->where('periode_tahun', $tahun)->count();
            $respUnduhPdfUlang = $this->actingAs($admin)->get("/ekspor/{$arsipExcel->id}/unduh-pdf");
            $respUnduhPdfUlang->assertOk();
            $this->assertEquals('application/pdf', $respUnduhPdfUlang->headers->get('Content-Type'));
            $this->assertEquals($jumlahArsipSebelum, \App\Models\EksporLaporan::where('periode_bulan', $bulan)->where('periode_tahun', $tahun)->count());
        } finally {
            if ($drone) {
                $drone->update(['nama_pemilik' => $pemilikAsli]);
            }
            $tim->update($simpanAsliTim);
            if ($laporanId) {
                DetailRealisasi::where('laporan_realisasi_id', $laporanId)->delete();
                LaporanRealisasi::where('id', $laporanId)->delete();
            }
            if ($pengeluaranIds !== []) {
                PengeluaranOperasionalUnit::whereIn('id', $pengeluaranIds)->delete();
            }
            if ($kasbonIds !== []) {
                KasbonPersonil::whereIn('id', $kasbonIds)->delete();
            }
            if ($bbmIds !== []) {
                TransaksiBbm::whereIn('id', $bbmIds)->delete();
            }
            \App\Models\EksporLaporan::where('periode_bulan', $bulan)->where('periode_tahun', $tahun)->delete();
            foreach ($eksporPaths as $p) {
                if (file_exists($p)) {
                    @unlink($p);
                }
            }
            $dir2030 = storage_path('app/public/ekspor/' . $tahun);
            if (is_dir($dir2030)) {
                foreach (glob($dir2030 . '/*') ?: [] as $f) {
                    @unlink($f);
                }
                @rmdir($dir2030);
            }
        }
    }

    public function test_prioritas2_aturan_penagihan_spk_premi_spraying_spreading_dan_mapping(): void
    {
        $admin = Pengguna::where('nama_pengguna', 'admin')->first();
        $kepala = Pengguna::where('nama_pengguna', 'kepala')->first();
        $tim = Tim::where('status_tim', 'aktif')->first();
        $spraying = JenisPekerjaan::where('kode_pekerjaan', 'SPY-HPT')->first();
        $spreading = JenisPekerjaan::where('kode_pekerjaan', 'SPD-PS1')->first();
        $petaks = Petak::take(2)->get();

        $this->assertNotNull($admin);
        $this->assertNotNull($kepala);
        $this->assertNotNull($tim);
        $this->assertNotNull($spraying);
        $this->assertNotNull($spreading);
        $this->assertCount(2, $petaks);

        $bulan = 7;
        $tahun = 2030;

        $simpanAsliTim = $tim->only([
            'persen_pph_adm',
            'persentase_investor',
            'basis_premi_kru',
            'premi_pilot_per_ha',
            'premi_pilot_spraying_per_ha',
            'premi_pilot_spreading_per_ha',
            'premi_helper_per_ha',
            'premi_helper_spraying_per_ha',
            'premi_helper_spreading_per_ha',
            'skema_upah_helper',
            'tarif_helper_per_hari',
            'tarif_helper_spreading_per_hari',
            'gaji_pokok_pilot',
            'gaji_pokok_helper',
            'uang_makan_pilot',
            'uang_makan_helper_per_hari',
            'helper_dapat_uang_makan',
            'biaya_enterteint_per_ha',
        ]);

        $spkIds = [];
        $laporanIds = [];
        $eksporPaths = [];

        try {
            // 1. Konfigurasi aturan Tim Prioritas 2 melalui Master Controller
            $this->actingAs($admin)->put("/master/tim/{$tim->id}", [
                'nama_tim' => $tim->nama_tim,
                'drone_id' => $tim->drone_id,
                'distrik_id' => $tim->distrik_id,
                'kepala_tim_id' => $tim->kepala_tim_id,
                'status_tim' => 'aktif',
                'persentase_investor' => 15,
                'persen_pph_adm' => 6,
                'basis_premi_kru' => Tim::BASIS_PREMI_REALISASI,
                'premi_pilot_per_ha' => 22000,
                'premi_pilot_spraying_per_ha' => 17000,
                'premi_pilot_spreading_per_ha' => 22000,
                'skema_upah_helper' => Tim::SKEMA_HELPER_PER_HEKTAR,
                'premi_helper_per_ha' => 10000,
                'premi_helper_spraying_per_ha' => 8000,
                'premi_helper_spreading_per_ha' => 13000,
                'gaji_pokok_pilot' => 1000000,
                'gaji_pokok_helper' => 0,
                'uang_makan_pilot' => 900000,
                'uang_makan_helper_per_hari' => 50000,
                'helper_dapat_uang_makan' => 0,
                'biaya_enterteint_per_ha' => 10000,
            ])->assertRedirect();

            $tim->refresh();
            $this->assertEquals(6.0, (float) $tim->persen_pph_adm);
            $this->assertFalse((bool) $tim->helper_dapat_uang_makan);
            $this->assertEquals(17000.0, (float) $tim->premi_pilot_spraying_per_ha);
            $this->assertEquals(13000.0, (float) $tim->premi_helper_spreading_per_ha);

            // 2. SPK 1 Resmi: Petak A (12 Ha Spraying + Mapping, dikerjakan 2 hari: 6 + 5 = 11 Ha) & Petak B (8 Ha Spreading, 7.5 Ha realisasi)
            $spkResmi = Spk::create([
                'nomor_spk' => 'SPK/RESMI/P2/' . uniqid(),
                'tanggal_spk' => '2030-07-01',
                'periode_bulan' => $bulan,
                'periode_tahun' => $tahun,
                'distrik_id' => $tim->distrik_id,
                'tim_id' => $tim->id,
                'jenis_pekerjaan_id' => $spraying->id,
                'diinput_oleh' => $kepala->id,
                'disetujui_oleh' => $admin->id,
                'status_spk' => Spk::DISETUJUI,
                'jenis_spk' => Spk::JENIS_RESMI,
            ]);
            $spkIds[] = $spkResmi->id;

            DetailSpk::create([
                'spk_id' => $spkResmi->id,
                'petak_id' => $petaks[0]->id,
                'luas_target_ha' => 12.00,
                'tarif_per_ha' => 239500,
                'perlu_mapping' => true,
                'tarif_mapping_per_ha' => 30000,
            ]);
            DetailSpk::create([
                'spk_id' => $spkResmi->id,
                'petak_id' => $petaks[1]->id,
                'luas_target_ha' => 8.00,
                'tarif_per_ha' => 300000,
                'perlu_mapping' => false,
            ]);

            $lapResmi = LaporanRealisasi::create([
                'nomor_laporan' => 'LAP/RESMI/P2/' . uniqid(),
                'spk_id' => $spkResmi->id,
                'tim_id' => $tim->id,
                'nama_pilot' => 'Pilot P2',
                'nama_helper' => 'Helper Satu P2',
                'tanggal_input' => '2030-07-04',
                'periode_bulan' => $bulan,
                'periode_tahun' => $tahun,
                'distrik_id' => $tim->distrik_id,
                'diinput_oleh' => $admin->id,
                'diperiksa_oleh' => $kepala->id,
                'status_laporan' => LaporanRealisasi::DISETUJUI,
            ]);
            $laporanIds[] = $lapResmi->id;

            $detSprayH1 = DetailRealisasi::create([
                'laporan_realisasi_id' => $lapResmi->id,
                'petak_id' => $petaks[0]->id,
                'tanggal_pekerjaan' => '2030-07-02',
                'jenis_pekerjaan_id' => $spraying->id,
                'luas_realisasi_ha' => 6.00,
                'status_pekerjaan' => 'dalam_proses',
                'status_penagihan' => DetailRealisasi::TAGIH_SPK,
                'tarif_per_ha' => 239500,
                'perlu_mapping' => true,
                'tarif_mapping_per_ha' => 30000,
            ]);
            DetailRealisasi::create([
                'laporan_realisasi_id' => $lapResmi->id,
                'petak_id' => $petaks[0]->id,
                'tanggal_pekerjaan' => '2030-07-03',
                'jenis_pekerjaan_id' => $spraying->id,
                'luas_realisasi_ha' => 5.00,
                'status_pekerjaan' => 'selesai',
                'status_penagihan' => DetailRealisasi::TAGIH_SPK,
                'tarif_per_ha' => 239500,
                'perlu_mapping' => true,
                'tarif_mapping_per_ha' => 30000,
            ]);
            DetailRealisasi::create([
                'laporan_realisasi_id' => $lapResmi->id,
                'petak_id' => $petaks[1]->id,
                'tanggal_pekerjaan' => '2030-07-04',
                'jenis_pekerjaan_id' => $spreading->id,
                'luas_realisasi_ha' => 7.50,
                'status_pekerjaan' => 'selesai',
                'status_penagihan' => DetailRealisasi::TAGIH_SPK,
                'tarif_per_ha' => 300000,
                'perlu_mapping' => false,
            ]);

            // 3. SPK 2 Resmi (Progres Lintas Bulan): 5 Ha Spraying di klien ditunda penagihannya (Rp 0), tetapi 4 Ha realisasi tetap dihitung sebagai premi kru
            $spkSementara = Spk::create([
                'nomor_spk' => 'RES/P2/' . uniqid(),
                'tanggal_spk' => '2030-07-05',
                'periode_bulan' => $bulan,
                'periode_tahun' => $tahun,
                'distrik_id' => $tim->distrik_id,
                'tim_id' => $tim->id,
                'jenis_pekerjaan_id' => $spraying->id,
                'diinput_oleh' => $kepala->id,
                'disetujui_oleh' => $admin->id,
                'status_spk' => Spk::DISETUJUI,
                'jenis_spk' => Spk::JENIS_RESMI,
            ]);
            $spkIds[] = $spkSementara->id;

            $detailSpkSementara = DetailSpk::create([
                'spk_id' => $spkSementara->id,
                'petak_id' => $petaks[0]->id,
                'luas_target_ha' => 5.00,
                'tarif_per_ha' => 239500,
                'perlu_mapping' => false,
            ]);

            $lapSementara = LaporanRealisasi::create([
                'nomor_laporan' => 'LAP/RES/P2/' . uniqid(),
                'spk_id' => $spkSementara->id,
                'tim_id' => $tim->id,
                'nama_pilot' => 'Pilot P2',
                'nama_helper' => 'Helper Satu P2',
                'tanggal_input' => '2030-07-05',
                'periode_bulan' => $bulan,
                'periode_tahun' => $tahun,
                'distrik_id' => $tim->distrik_id,
                'diinput_oleh' => $admin->id,
                'diperiksa_oleh' => $kepala->id,
                'status_laporan' => LaporanRealisasi::DISETUJUI,
            ]);
            $laporanIds[] = $lapSementara->id;

            $detTunda = DetailRealisasi::create([
                'laporan_realisasi_id' => $lapSementara->id,
                'petak_id' => $petaks[0]->id,
                'tanggal_pekerjaan' => '2030-07-05',
                'jenis_pekerjaan_id' => $spraying->id,
                'luas_realisasi_ha' => 4.00,
                'status_pekerjaan' => 'dalam_proses',
                'status_penagihan' => DetailRealisasi::TAGIH_PENDING,
                'tarif_per_ha' => 239500,
                'perlu_mapping' => false,
            ]);

            // 4. Verifikasi kalkulasi saat SPK 2 masih ditunda penagihannya (progres lintas bulan)
            $service = app(EksporExcelService::class);
            $d = $service->siapkanDataRekapitulasi($bulan, $tahun, null, $tim->id);

            // Luas SPK tertagih = 12.00 + 8.00 = 20.00 Ha (baris ditunda = 0; hari kedua Petak A = 0 agar SPK tidak double billing)
            $this->assertEquals(20.0, $d['totalLuasSpk']);
            // Luas Realisasi kru = 6 + 5 + 7.5 + 4 = 22.50 Ha
            $this->assertEquals(22.5, $d['totalLuasRealisasi']);
            // Nilai Pokok = (12 * 239.500) + (8 * 300.000) = 2.874.000 + 2.400.000 = 5.274.000
            $this->assertEquals(5274000.0, $d['totalNilaiPokok']);
            // Jasa Mapping = 12 * 30.000 = 360.000 (di luar potongan ADM 6% & Investor 15%)
            $this->assertEquals(360000.0, $d['totalNilaiMapping']);
            $this->assertEquals(5634000.0, $d['totalNilai']);
            $this->assertEquals(6.0, $d['persenAdm']);
            $this->assertEquals(316440.0, $d['adm5Persen']);
            $this->assertEquals(791100.0, $d['investor15Persen']);
            $this->assertEquals(4166460.0, $d['hasilBersihPekerjaan']);
            $this->assertEquals(4526460.0, $d['hasilBersih80Persen']);
            $this->assertEquals(360000.0, $d['totalKlaimMapping']);

            // Premi kru berbasis Realisasi terpisah Spraying (15 Ha) vs Spreading (7.5 Ha)
            $slipPilot = $d['daftarSlipKru'][0];
            $slipHelper = $d['daftarSlipKru'][1];
            // Pilot: (15 * 17.000) + (7.5 * 22.000) = 255.000 + 165.000 = 420.000
            $this->assertEquals(420000.0, $slipPilot['premi']);
            // Helper tanpa uang makan: (15 * 8.000) + (7.5 * 13.000) = 120.000 + 97.500 = 217.500
            $this->assertNull($slipHelper['makan_label']);
            $this->assertEquals(0.0, $slipHelper['makan']);
            $this->assertEquals(217500.0, $slipHelper['premi']);

            // 5. Generate Excel & PDF dan cek isinya
            $hasilXlsx = $service->buatRekapitulasi($bulan, $tahun, null, $tim->id);
            $hasilPdf = $service->buatPdfRekapitulasi($bulan, $tahun, null, $tim->id);
            $eksporPaths[] = $hasilXlsx['path'];
            $eksporPaths[] = $hasilPdf['path'];

            $wb = IOFactory::load($hasilXlsx['path']);
            $allText = implode(' ', array_map(fn ($r) => implode(' ', $r), $wb->getSheetByName('Lampiran Realisasi')->toArray()));
            $gajiText = implode(' ', array_map(fn ($r) => implode(' ', $r), $wb->getSheetByName('Slip Gaji')->toArray()));
            $profitText = implode(' ', array_map(fn ($r) => implode(' ', $r), $wb->getSheetByName('Rekap Profit & Bon')->toArray()));
            $bapText = implode(' ', array_map(fn ($r) => implode(' ', $r), $wb->getSheetByName('BAP Pembayaran')->toArray()));

            $this->assertStringContainsString('DITUNDA (PROGRES LINTAS BULAN)', $allText);
            $this->assertStringContainsString('LANJUTAN SPK', $allText);
            $this->assertStringContainsString('Premi Spraying', $gajiText);
            $this->assertStringContainsString('Premi Spreading', $gajiText);
            $this->assertStringContainsString('ADM 6%', $profitText);
            $this->assertStringContainsString('Klaim Jasa Mapping', $bapText);

            // 6. Ubah status penagihan detail menjadi Tagih Sesuai SPK & verifikasi penagihan bertambah
            $this->actingAs($admin)->patch("/realisasi/detail/{$detTunda->id}/status-penagihan", [
                'status_penagihan' => DetailRealisasi::TAGIH_SPK,
            ])->assertSessionHas('sukses');

            $detTunda->refresh();
            $this->assertEquals(DetailRealisasi::TAGIH_SPK, $detTunda->status_penagihan);

            $dSetelahTagih = $service->siapkanDataRekapitulasi($bulan, $tahun, null, $tim->id);
            // Total nilai pokok bertambah 5.00 * 239.500 = 1.197.500 -> 6.471.500
            $this->assertEquals(6471500.0, $dSetelahTagih['totalNilaiPokok']);

            // 7. Ubah status penagihan detail menjadi Pending via endpoint Finance/Kepala
            $this->actingAs($admin)->patch("/realisasi/detail/{$detSprayH1->id}/status-penagihan", [
                'status_penagihan' => DetailRealisasi::TAGIH_PENDING,
            ])->assertSessionHas('sukses');

            $detSprayH1->refresh();
            $this->assertEquals(DetailRealisasi::TAGIH_PENDING, $detSprayH1->status_penagihan);
        } finally {
            $tim->update($simpanAsliTim);
            foreach ($laporanIds as $id) {
                DetailRealisasi::where('laporan_realisasi_id', $id)->delete();
                LaporanRealisasi::where('id', $id)->delete();
            }
            foreach ($spkIds as $id) {
                DetailSpk::where('spk_id', $id)->delete();
                Spk::where('id', $id)->delete();
            }
            \App\Models\EksporLaporan::where('periode_bulan', $bulan)->where('periode_tahun', $tahun)->delete();
            foreach ($eksporPaths as $p) {
                if (file_exists($p)) {
                    @unlink($p);
                }
            }
            $dir2030 = storage_path('app/public/ekspor/' . $tahun);
            if (is_dir($dir2030)) {
                foreach (glob($dir2030 . '/*') ?: [] as $f) {
                    @unlink($f);
                }
                @rmdir($dir2030);
            }
        }
    }

    public function test_prioritas3_kantin_vendor_rekening_bank_biaya_khusus_bonus_hutang_modal_dan_split(): void
    {
        $admin = Pengguna::where('nama_pengguna', 'admin')->first();
        $kepala = Pengguna::where('nama_pengguna', 'kepala')->first();
        $tim = Tim::with('kepalaTim')->where('status_tim', 'aktif')->first();
        $spraying = JenisPekerjaan::where('kode_pekerjaan', 'SPY-HPT')->first();
        $petak = Petak::first();

        $this->assertNotNull($admin);
        $this->assertNotNull($kepala);
        $this->assertNotNull($tim);
        $this->assertNotNull($spraying);
        $this->assertNotNull($petak);

        $bulan = 8;
        $tahun = 2030;

        $simpanAsliTim = $tim->only([
            'persen_pph_adm',
            'persentase_investor',
            'basis_premi_kru',
            'premi_pilot_per_ha',
            'premi_pilot_spraying_per_ha',
            'premi_helper_per_ha',
            'skema_upah_helper',
            'gaji_pokok_pilot',
            'uang_makan_pilot',
            'biaya_enterteint_per_ha',
            'bonus_pilot_target_ha',
            'bonus_pilot_nominal',
            'tarif_bonus_bos_per_ha',
            'nama_pengurus_ketek',
            'gaji_pengurus_ketek',
            'hari_kerja_pilot_prorata',
            'hari_kerja_copilot_prorata',
            'hutang_modal_awal',
            'skema_profit_split',
            'persen_split_owner',
            'persen_split_pengelola',
            'persen_split_kas_unit',
        ]);

        $pilot = $tim->kepalaTim;
        $simpanAsliPilot = $pilot ? $pilot->only(['nama_bank', 'no_rekening', 'atas_nama_rekening']) : null;

        $spkIds = [];
        $laporanIds = [];
        $pengeluaranIds = [];
        $kasbonIds = [];
        $eksporPaths = [];

        try {
            if ($pilot) {
                $pilot->update([
                    'nama_bank' => 'BRI',
                    'no_rekening' => '1122334455',
                    'atas_nama_rekening' => $pilot->nama_lengkap,
                ]);
            }

            // 1. Atur Tim Prioritas 3 via Master Controller: Bonus >400 Ha, Bonus Bos, Pengurus Ketek, Pro-rata 15/30 HK, Hutang Modal, Profit Split 50/25/25
            $this->actingAs($admin)->put("/master/tim/{$tim->id}", [
                'nama_tim' => $tim->nama_tim,
                'drone_id' => $tim->drone_id,
                'distrik_id' => $tim->distrik_id,
                'kepala_tim_id' => $tim->kepala_tim_id,
                'status_tim' => 'aktif',
                'persentase_investor' => 15,
                'persen_pph_adm' => 5,
                'basis_premi_kru' => Tim::BASIS_PREMI_REALISASI,
                'premi_pilot_per_ha' => 20000,
                'premi_pilot_spraying_per_ha' => 20000,
                'skema_upah_helper' => Tim::SKEMA_HELPER_PER_HEKTAR,
                'premi_helper_per_ha' => 10000,
                'gaji_pokok_pilot' => 1000000,
                'uang_makan_pilot' => 900000,
                'biaya_enterteint_per_ha' => 10000,
                'bonus_pilot_target_ha' => 400,
                'bonus_pilot_nominal' => 1500000,
                'tarif_bonus_bos_per_ha' => 5000,
                'nama_pengurus_ketek' => 'Pak Ketek Uji',
                'gaji_pengurus_ketek' => 1200000,
                'hari_kerja_pilot_prorata' => 15,
                'hari_kerja_copilot_prorata' => 30,
                'hutang_modal_awal' => 5000000,
                'skema_profit_split' => Tim::SPLIT_CUSTOM,
                'persen_split_owner' => 50,
                'persen_split_pengelola' => 25,
                'persen_split_kas_unit' => 25,
            ])->assertRedirect();

            $tim->refresh();
            $this->assertEquals(1500000.0, (float) $tim->bonus_pilot_nominal);
            $this->assertEquals(5000.0, (float) $tim->tarif_bonus_bos_per_ha);
            $this->assertEquals(15, (int) $tim->hari_kerja_pilot_prorata);
            $this->assertEquals(Tim::SPLIT_CUSTOM, $tim->skema_profit_split);

            // 2. SPK & Realisasi 410 Ha (> 400 Ha agar memicu Bonus Capaian & menghasilkan profit > 5jt untuk Rolling Hutang Modal)
            $spk = Spk::create([
                'nomor_spk' => 'SPK/P3/' . uniqid(),
                'tanggal_spk' => '2030-08-01',
                'periode_bulan' => $bulan,
                'periode_tahun' => $tahun,
                'distrik_id' => $tim->distrik_id,
                'tim_id' => $tim->id,
                'jenis_pekerjaan_id' => $spraying->id,
                'diinput_oleh' => $kepala->id,
                'disetujui_oleh' => $admin->id,
                'status_spk' => Spk::DISETUJUI,
                'jenis_spk' => Spk::JENIS_RESMI,
            ]);
            $spkIds[] = $spk->id;

            DetailSpk::create([
                'spk_id' => $spk->id,
                'petak_id' => $petak->id,
                'luas_target_ha' => 410.00,
                'tarif_per_ha' => 239500,
                'perlu_mapping' => false,
            ]);

            $namaPilotAktif = $pilot?->nama_lengkap ?? 'Pilot P3';
            $laporan = LaporanRealisasi::create([
                'nomor_laporan' => 'LAP/P3/' . uniqid(),
                'spk_id' => $spk->id,
                'tim_id' => $tim->id,
                'nama_pilot' => $namaPilotAktif,
                'nama_helper' => 'Helper Satu P3, Helper Dua P3',
                'tanggal_input' => '2030-08-15',
                'periode_bulan' => $bulan,
                'periode_tahun' => $tahun,
                'distrik_id' => $tim->distrik_id,
                'diinput_oleh' => $admin->id,
                'diperiksa_oleh' => $kepala->id,
                'status_laporan' => LaporanRealisasi::DISETUJUI,
            ]);
            $laporanIds[] = $laporan->id;

            DetailRealisasi::create([
                'laporan_realisasi_id' => $laporan->id,
                'petak_id' => $petak->id,
                'tanggal_pekerjaan' => '2030-08-15',
                'jenis_pekerjaan_id' => $spraying->id,
                'luas_realisasi_ha' => 410.00,
                'status_pekerjaan' => 'selesai',
                'status_penagihan' => DetailRealisasi::TAGIH_SPK,
                'tarif_per_ha' => 239500,
                'perlu_mapping' => false,
            ]);

            // 3. Catat Kantin per Vendor (1 patungan 2 orang, 1 perorangan ke Pilot) & 4 Kategori Biaya Khusus via Controller
            $this->actingAs($admin)->post('/keuangan/pengeluaran', [
                'tim_id' => $tim->id,
                'periode_bulan' => $bulan,
                'periode_tahun' => $tahun,
                'tanggal_transaksi' => '2030-08-10',
                'kategori_biaya' => PengeluaranOperasionalUnit::RANSUM_KANTIN,
                'keterangan' => 'Makan Bersama Bik Hera',
                'nominal' => 300000,
                'nama_vendor' => 'Warung Bik Hera',
                'bank_vendor' => 'Mandiri',
                'no_rekening_vendor' => '99887766',
                'atas_nama_vendor' => 'Hera',
                'mode_pembebanan_kantin' => PengeluaranOperasionalUnit::MODE_KANTIN_PATUNGAN,
                'target_personil_kantin' => ['Helper Satu P3', 'Helper Dua P3'],
            ])->assertSessionHas('sukses');

            $this->actingAs($admin)->post('/keuangan/pengeluaran', [
                'tim_id' => $tim->id,
                'periode_bulan' => $bulan,
                'periode_tahun' => $tahun,
                'tanggal_transaksi' => '2030-08-12',
                'kategori_biaya' => PengeluaranOperasionalUnit::RANSUM_KANTIN,
                'keterangan' => 'Bon Rokok & Kopi Pilot',
                'nominal' => 200000,
                'nama_vendor' => 'Kantin DLH',
                'bank_vendor' => 'BCA',
                'no_rekening_vendor' => '55443322',
                'atas_nama_vendor' => 'Ibu Kantin',
                'mode_pembebanan_kantin' => PengeluaranOperasionalUnit::MODE_KANTIN_PERORANGAN,
                'target_personil_kantin' => [$namaPilotAktif],
            ])->assertSessionHas('sukses');

            foreach ([
                PengeluaranOperasionalUnit::ANGSURAN_MOBIL => 1000000,
                PengeluaranOperasionalUnit::ASET => 500000,
                PengeluaranOperasionalUnit::MAINTENANCE => 400000,
                PengeluaranOperasionalUnit::UJROH => 300000,
            ] as $katKhusus => $nomKhusus) {
                $this->actingAs($admin)->post('/keuangan/pengeluaran', [
                    'tim_id' => $tim->id,
                    'periode_bulan' => $bulan,
                    'periode_tahun' => $tahun,
                    'tanggal_transaksi' => '2030-08-14',
                    'kategori_biaya' => $katKhusus,
                    'keterangan' => 'Uji ' . $katKhusus,
                    'nominal' => $nomKhusus,
                ])->assertSessionHas('sukses');
            }

            $pengeluaranIds = PengeluaranOperasionalUnit::where('tim_id', $tim->id)
                ->where('periode_bulan', $bulan)
                ->where('periode_tahun', $tahun)
                ->pluck('id')
                ->all();

            // 4. Catat Potongan Min Hasil Bulan Lalu untuk Pilot & Kasbon Pengurus Ketek
            $this->actingAs($admin)->post('/keuangan/kasbon', [
                'tim_id' => $tim->id,
                'periode_bulan' => $bulan,
                'periode_tahun' => $tahun,
                'tanggal_kasbon' => '2030-08-05',
                'nama_personil' => $namaPilotAktif,
                'peran_kru' => KasbonPersonil::PILOT,
                'jenis_potongan' => KasbonPersonil::POTONGAN_MIN_HASIL_BULAN_LALU,
                'jumlah_kasbon' => 250000,
                'keterangan' => 'Sisa Defisit Bulan Juli',
            ])->assertSessionHas('sukses');

            $this->actingAs($admin)->post('/keuangan/kasbon', [
                'tim_id' => $tim->id,
                'periode_bulan' => $bulan,
                'periode_tahun' => $tahun,
                'tanggal_kasbon' => '2030-08-06',
                'nama_personil' => 'Pak Ketek Uji',
                'peran_kru' => KasbonPersonil::PENGURUS_KETEK,
                'jenis_potongan' => KasbonPersonil::POTONGAN_KASBON_CASH,
                'jumlah_kasbon' => 100000,
                'keterangan' => 'Pinjaman Pengurus Ketek',
            ])->assertSessionHas('sukses');

            $kasbonIds = KasbonPersonil::where('tim_id', $tim->id)
                ->where('periode_bulan', $bulan)
                ->where('periode_tahun', $tahun)
                ->pluck('id')
                ->all();

            // 5. Verifikasi kalkulasi EksporExcelService
            $service = app(EksporExcelService::class);
            $d = $service->siapkanDataRekapitulasi($bulan, $tahun, null, $tim->id);

            // Biaya Khusus: 1jt + 500rb + 400rb + 300rb = 2.200.000
            $this->assertEquals(2200000.0, $d['totalBiayaKhusus']);
            // Bonus Bos: 410 * 5000 = 2.050.000
            $this->assertEquals(2050000.0, $d['totalBonusBos']);

            $slipPilot = $d['daftarSlipKru'][0];
            $slipH1 = $d['daftarSlipKru'][1];
            $slipH2 = $d['daftarSlipKru'][2];
            $slipKetek = $d['daftarSlipKru'][3];

            // Pro-Rata Pilot 15/30 HK: Pokok 500rb, Makan 450rb
            $this->assertEquals(500000.0, $slipPilot['pokok']);
            $this->assertEquals(450000.0, $slipPilot['makan']);
            // Premi Pilot: 410 * 20.000 + Bonus >400 Ha 1.500.000 = 9.700.000
            $this->assertEquals(9700000.0, $slipPilot['premi']);
            // Kantin Perorangan Pilot: 200.000; Min Hasil Lalu Pilot: 250.000; Helper 1 & 2 patungan 300.000 / 2 = 150.000
            $this->assertEquals(200000.0, $slipPilot['ransum']);
            $this->assertEquals(250000.0, $slipPilot['min_hasil_lalu']);
            $this->assertEquals(150000.0, $slipH1['ransum']);
            $this->assertEquals(150000.0, $slipH2['ransum']);
            if ($pilot) {
                $this->assertStringContainsString('BRI 1122334455', (string) $slipPilot['rekening_bank']);
            }
            // Pengurus Ketek: 1.200.000 - 100.000 kasbon = 1.100.000
            $this->assertEquals('PENGURUS KETEK', $slipKetek['jabatan']);
            $this->assertEquals(1100000.0, $slipKetek['gaji_bersih']);

            // Rolling Hutang Modal (5jt lunas dari profit positif > 50jt) & Profit Split 50/25/25
            $this->assertEquals(5000000.0, $d['bayarHutangModal']);
            $this->assertEquals(0.0, $d['hutangModalAkhir']);
            $this->assertEquals(round($d['sisaProfitSetelahHutang'] * 0.5, 2), round($d['nominalSplitOwner'], 2));
            $this->assertEquals(round($d['sisaProfitSetelahHutang'] * 0.25, 2), round($d['nominalSplitPengelola'], 2));
            $this->assertEquals(round($d['sisaProfitSetelahHutang'] * 0.25, 2), round($d['nominalSplitKasUnit'], 2));

            // 6. Generate 7-Sheet Excel & PDF dan cek isinya
            $hasilXlsx = $service->buatRekapitulasi($bulan, $tahun, null, $tim->id);
            $hasilPdf = $service->buatPdfRekapitulasi($bulan, $tahun, null, $tim->id);
            $eksporPaths[] = $hasilXlsx['path'];
            $eksporPaths[] = $hasilPdf['path'];
            $this->assertFileExists($hasilXlsx['path']);
            $this->assertFileExists($hasilPdf['path']);

            $wb = IOFactory::load($hasilXlsx['path']);
            $profitText = implode(' ', array_map(fn ($r) => implode(' ', $r), $wb->getSheetByName('Rekap Profit & Bon')->toArray()));
            $ransumText = implode(' ', array_map(fn ($r) => implode(' ', $r), $wb->getSheetByName('Ransum & Kantin')->toArray()));
            $slipText = implode(' ', array_map(fn ($r) => implode(' ', $r), $wb->getSheetByName('Slip Gaji')->toArray()));
            $bapText = implode(' ', array_map(fn ($r) => implode(' ', $r), $wb->getSheetByName('BAP Pembayaran')->toArray()));

            $this->assertStringContainsString('Warung Bik Hera', $ransumText);
            $this->assertStringContainsString('Mandiri 99887766', $ransumText);
            $this->assertStringContainsString('Kantin DLH', $ransumText);
            $this->assertStringContainsString('Bonus Capaian > 400 Ha', $slipText);
            $this->assertStringContainsString('Potongan Min Hasil Bulan Lalu', $slipText);
            $this->assertStringContainsString('PENGURUS KETEK', $slipText);
            $this->assertStringContainsString('Rolling Hutang Modal Awal Unit', $profitText);
            $this->assertStringContainsString('Profit Split Owner (50%)', $profitText);
            $this->assertStringContainsString('Bonus Bos / Enterteint Tambahan', $bapText);
        } finally {
            if ($pilot && $simpanAsliPilot) {
                $pilot->update($simpanAsliPilot);
            }
            $tim->update($simpanAsliTim);
            foreach ($laporanIds as $id) {
                DetailRealisasi::where('laporan_realisasi_id', $id)->delete();
                LaporanRealisasi::where('id', $id)->delete();
            }
            foreach ($spkIds as $id) {
                DetailSpk::where('spk_id', $id)->delete();
                Spk::where('id', $id)->delete();
            }
            if ($pengeluaranIds !== []) {
                PengeluaranOperasionalUnit::whereIn('id', $pengeluaranIds)->delete();
            }
            if ($kasbonIds !== []) {
                KasbonPersonil::whereIn('id', $kasbonIds)->delete();
            }
            \App\Models\EksporLaporan::where('periode_bulan', $bulan)->where('periode_tahun', $tahun)->delete();
            foreach ($eksporPaths as $p) {
                if (file_exists($p)) {
                    @unlink($p);
                }
            }
            $dir2030 = storage_path('app/public/ekspor/' . $tahun);
            if (is_dir($dir2030)) {
                foreach (glob($dir2030 . '/*') ?: [] as $f) {
                    @unlink($f);
                }
                @rmdir($dir2030);
            }
        }
    }

    public function test_prioritas4_8_sheet_urutan_formula_aktif_dan_pengajuan_transfer(): void
    {
        $admin = Pengguna::where('nama_pengguna', 'admin')->first();
        $kepala = Pengguna::where('nama_pengguna', 'kepala')->first();
        $tim = Tim::with('kepalaTim')->where('status_tim', 'aktif')->first();
        $spraying = JenisPekerjaan::where('kode_pekerjaan', 'SPY-HPT')->first();
        $petak = Petak::first();

        $this->assertNotNull($admin);
        $this->assertNotNull($kepala);
        $this->assertNotNull($tim);
        $this->assertNotNull($spraying);
        $this->assertNotNull($petak);

        $bulan = 9;
        $tahun = 2030;
        $spkIds = [];
        $laporanIds = [];
        $pengeluaranIds = [];
        $eksporPaths = [];

        try {
            $spk = Spk::create([
                'nomor_spk' => 'SPK/P4/' . uniqid(),
                'tanggal_spk' => '2030-09-01',
                'periode_bulan' => $bulan,
                'periode_tahun' => $tahun,
                'distrik_id' => $tim->distrik_id,
                'tim_id' => $tim->id,
                'jenis_pekerjaan_id' => $spraying->id,
                'diinput_oleh' => $kepala->id,
                'disetujui_oleh' => $admin->id,
                'status_spk' => Spk::DISETUJUI,
                'jenis_spk' => Spk::JENIS_RESMI,
            ]);
            $spkIds[] = $spk->id;

            DetailSpk::create([
                'spk_id' => $spk->id,
                'petak_id' => $petak->id,
                'luas_target_ha' => 50.00,
                'tarif_per_ha' => 240000,
                'perlu_mapping' => false,
            ]);

            $laporan = LaporanRealisasi::create([
                'nomor_laporan' => 'LAP/P4/' . uniqid(),
                'spk_id' => $spk->id,
                'tim_id' => $tim->id,
                'nama_pilot' => $tim->kepalaTim?->nama_lengkap ?? 'Pilot P4',
                'nama_helper' => 'Helper Satu P4',
                'tanggal_input' => '2030-09-10',
                'periode_bulan' => $bulan,
                'periode_tahun' => $tahun,
                'distrik_id' => $tim->distrik_id,
                'diinput_oleh' => $admin->id,
                'diperiksa_oleh' => $kepala->id,
                'status_laporan' => LaporanRealisasi::DISETUJUI,
            ]);
            $laporanIds[] = $laporan->id;

            DetailRealisasi::create([
                'laporan_realisasi_id' => $laporan->id,
                'petak_id' => $petak->id,
                'tanggal_pekerjaan' => '2030-09-10',
                'jenis_pekerjaan_id' => $spraying->id,
                'luas_realisasi_ha' => 48.00,
                'status_pekerjaan' => 'selesai',
                'status_penagihan' => DetailRealisasi::TAGIH_SPK,
                'tarif_per_ha' => 240000,
                'perlu_mapping' => false,
            ]);

            $expOps = PengeluaranOperasionalUnit::create([
                'tim_id' => $tim->id,
                'periode_bulan' => $bulan,
                'periode_tahun' => $tahun,
                'tanggal_transaksi' => '2030-09-10',
                'kategori_biaya' => PengeluaranOperasionalUnit::OPERASIONAL_LAPANGAN,
                'keterangan' => 'Uji Formula Ops P4',
                'nominal' => 1000000,
                'diinput_oleh' => $admin->id,
            ]);
            $expKantin = PengeluaranOperasionalUnit::create([
                'tim_id' => $tim->id,
                'periode_bulan' => $bulan,
                'periode_tahun' => $tahun,
                'tanggal_transaksi' => '2030-09-11',
                'kategori_biaya' => PengeluaranOperasionalUnit::RANSUM_KANTIN,
                'keterangan' => 'Makan Tim P4',
                'nominal' => 400000,
                'nama_vendor' => 'Warung P4',
                'bank_vendor' => 'BRI',
                'no_rekening_vendor' => '777888999',
                'atas_nama_vendor' => 'Warung P4',
                'diinput_oleh' => $admin->id,
            ]);
            $pengeluaranIds = [$expOps->id, $expKantin->id];

            $service = app(EksporExcelService::class);
            $d = $service->siapkanDataRekapitulasi($bulan, $tahun, null, $tim->id);
            $hasilXlsx = $service->buatRekapitulasi($bulan, $tahun, null, $tim->id);
            $hasilPdf = $service->buatPdfRekapitulasi($bulan, $tahun, null, $tim->id);
            $eksporPaths[] = $hasilXlsx['path'];
            $eksporPaths[] = $hasilPdf['path'];

            $this->assertFileExists($hasilXlsx['path']);
            $this->assertFileExists($hasilPdf['path']);

            $wb = IOFactory::load($hasilXlsx['path']);
            $this->assertEquals([
                'Cover',
                'Rekap Profit & Bon',
                'Lampiran Realisasi',
                'Slip Gaji',
                'Rincian Operasional',
                'Ransum & Kantin',
                'BAP Pembayaran',
                'Pengajuan Transfer',
            ], $wb->getSheetNames());

            // 1. Pastikan sel-sel utama mengandung formula Excel aktif (=...) dan hasil kalkulasinya tepat
            $sheetProfit = $wb->getSheetByName('Rekap Profit & Bon');
            $sheetRealisasi = $wb->getSheetByName('Lampiran Realisasi');
            $sheetOps = $wb->getSheetByName('Rincian Operasional');
            $sheetPengajuan = $wb->getSheetByName('Pengajuan Transfer');

            $this->assertStringStartsWith('=', (string) $sheetRealisasi->getCell('M5')->getValue());
            $this->assertStringStartsWith('=SUM(', (string) $sheetRealisasi->getCell('M6')->getValue());
            $this->assertEquals(12000000.0, (float) $sheetRealisasi->getCell('M6')->getCalculatedValue());

            $this->assertStringStartsWith("='Lampiran Realisasi'!", (string) $sheetProfit->getCell('B6')->getValue());
            $this->assertEquals(12000000.0, (float) $sheetProfit->getCell('B6')->getCalculatedValue());
            $this->assertStringStartsWith('=SUM(', (string) $sheetProfit->getCell('B9')->getValue());
            $this->assertEquals($d['hasilBersih80Persen'], (float) $sheetProfit->getCell('B9')->getCalculatedValue());

            $this->assertStringStartsWith("='Rincian Operasional'!", (string) $sheetProfit->getCell('B12')->getValue());
            $this->assertEquals(1000000.0, (float) $sheetProfit->getCell('B12')->getCalculatedValue());

            $pengajuanText = implode(' ', array_map(fn ($r) => implode(' ', $r), $sheetPengajuan->toArray()));
            $this->assertStringContainsString('PENGAJUAN TRANSFER DANA OPERASIONAL & PROFIT', $pengajuanText);
            $this->assertStringContainsString('Warung P4', $pengajuanText);
            $this->assertStringContainsString('BRI 777888999', $pengajuanText);

            // 2. Uji reaktifitas formula berantai: ubah E5 di Rincian Operasional (1jt -> 2jt), pastikan Rekap Profit B12 & B24 ikut berubah
            $sheetOps->setCellValue('E5', 2000000);
            \PhpOffice\PhpSpreadsheet\Calculation\Calculation::getInstance($wb)->clearCalculationCache();
            $this->assertEquals(2000000.0, (float) $sheetProfit->getCell('B12')->getCalculatedValue());
        } finally {
            foreach ($laporanIds as $id) {
                DetailRealisasi::where('laporan_realisasi_id', $id)->delete();
                LaporanRealisasi::where('id', $id)->delete();
            }
            foreach ($spkIds as $id) {
                DetailSpk::where('spk_id', $id)->delete();
                Spk::where('id', $id)->delete();
            }
            if ($pengeluaranIds !== []) {
                PengeluaranOperasionalUnit::whereIn('id', $pengeluaranIds)->delete();
            }
            \App\Models\EksporLaporan::where('periode_bulan', $bulan)->where('periode_tahun', $tahun)->delete();
            foreach ($eksporPaths as $p) {
                if (file_exists($p)) {
                    @unlink($p);
                }
            }
            $dir2030 = storage_path('app/public/ekspor/' . $tahun);
            if (is_dir($dir2030)) {
                foreach (glob($dir2030 . '/*') ?: [] as $f) {
                    @unlink($f);
                }
                @rmdir($dir2030);
            }
        }
    }

    public function test_perbaikan_3_poin_wajib_spk_rollover_hutang_modal_dan_formula_penuh(): void
    {
        $admin = Pengguna::whereHas('peran', fn ($q) => $q->where('nama', \App\Models\Peran::ADMIN))->firstOrFail();
        $kepala = Pengguna::whereHas('peran', fn ($q) => $q->where('nama', \App\Models\Peran::KEPALA_LAPANGAN))->firstOrFail();
        $pekerja = Pengguna::whereHas('peran', fn ($q) => $q->where('nama', \App\Models\Peran::PEKERJA_LAPANGAN))->firstOrFail();
        $tim = Tim::with(['drone', 'distrik'])->where('status_tim', 'aktif')->firstOrFail();
        $petak = Petak::where('distrik_id', $tim->distrik_id)->first() ?? Petak::firstOrFail();
        $spraying = JenisPekerjaan::where('kode_pekerjaan', 'SPRAYING')->first() ?? JenisPekerjaan::firstOrFail();

        $simpanAsliTim = $tim->only([
            'persentase_investor', 'persen_pph_adm', 'premi_pilot_spraying_per_ha',
            'gaji_pokok_pilot', 'uang_makan_pilot', 'hutang_modal_awal',
            'bonus_pilot_target_ha', 'bonus_pilot_nominal', 'biaya_enterteint_per_ha',
        ]);

        $tahun = 2031;
        $bulan1 = 4;
        $bulan2 = 5;
        $spkIds = [];
        $laporanIds = [];
        $pengeluaranIds = [];
        $kasbonIds = [];
        $eksporPaths = [];

        try {
            // A. Validasi SPK Wajib Resmi Sebelum Pekerjaan (tolak JENIS_SEMENTARA dan tanggal SPK > hari ini)
            $this->actingAs($kepala)->post('/spk', [
                'nomor_spk' => 'SPK/TOLAK/' . uniqid(),
                'tanggal_spk' => now()->toDateString(),
                'periode_bulan' => $bulan1,
                'periode_tahun' => $tahun,
                'distrik_id' => $tim->distrik_id,
                'tim_id' => $tim->id,
                'jenis_pekerjaan_id' => $spraying->id,
                'jenis_spk' => Spk::JENIS_SEMENTARA,
                'petak' => [
                    ['petak_id' => $petak->id, 'luas_target_ha' => 10],
                ],
            ])->assertSessionHasErrors('jenis_spk');

            $spkMasaDepan = Spk::create([
                'nomor_spk' => 'SPK/FUTURE/' . uniqid(),
                'tanggal_spk' => now()->addDays(3)->toDateString(),
                'periode_bulan' => $bulan1,
                'periode_tahun' => $tahun,
                'distrik_id' => $tim->distrik_id,
                'tim_id' => $tim->id,
                'jenis_pekerjaan_id' => $spraying->id,
                'diinput_oleh' => $kepala->id,
                'status_spk' => Spk::DISETUJUI,
                'jenis_spk' => Spk::JENIS_RESMI,
            ]);
            $spkIds[] = $spkMasaDepan->id;
            DetailSpk::create([
                'spk_id' => $spkMasaDepan->id,
                'petak_id' => $petak->id,
                'luas_target_ha' => 10.0,
                'tarif_per_ha' => 300000,
            ]);

            $this->actingAs($pekerja)->post('/realisasi', [
                'tim_id' => $tim->id,
                'nama_pilot' => 'Pilot Poin',
                'spk_id' => $spkMasaDepan->id,
                'periode_bulan' => $bulan1,
                'periode_tahun' => $tahun,
                'distrik_id' => $tim->distrik_id,
                'ada_kendala' => '0',
                'ada_bbm' => '0',
                'keterangan_tanpa_bbm' => 'Uji tanggal SPK',
                'petak' => [
                    [
                        'petak_id' => $petak->id,
                        'jenis_pekerjaan_id' => $spraying->id,
                        'luas_realisasi_ha' => 5.0,
                        'status_pekerjaan' => 'selesai',
                    ],
                ],
            ])->assertSessionHasErrors('spk_id');

            // B. Setup Tim dengan Hutang Modal 10jt, Kantin Patungan, Bon Pribadi, Mapping, dan Carry-Over SPK Bulan 4 -> 5
            $tim->update([
                'persentase_investor' => 0.00,
                'persen_pph_adm' => 5.00,
                'premi_pilot_spraying_per_ha' => 20000.00,
                'gaji_pokok_pilot' => 1000000.00,
                'uang_makan_pilot' => 500000.00,
                'hutang_modal_awal' => 10000000.00,
                'biaya_enterteint_per_ha' => 0.00,
            ]);

            $spkLintas = Spk::create([
                'nomor_spk' => 'SPK/LINTAS/' . uniqid(),
                'tanggal_spk' => '2031-04-28',
                'periode_bulan' => $bulan1,
                'periode_tahun' => $tahun,
                'distrik_id' => $tim->distrik_id,
                'tim_id' => $tim->id,
                'jenis_pekerjaan_id' => $spraying->id,
                'diinput_oleh' => $kepala->id,
                'status_spk' => Spk::DISETUJUI,
                'jenis_spk' => Spk::JENIS_RESMI,
            ]);
            $spkIds[] = $spkLintas->id;
            DetailSpk::create([
                'spk_id' => $spkLintas->id,
                'petak_id' => $petak->id,
                'luas_target_ha' => 40.0,
                'tarif_per_ha' => 300000,
                'perlu_mapping' => true,
            ]);

            // Bulan 4: tertagih 40 Ha SPK (12jt) + Mapping 40 Ha (1.2jt)
            $lapB4 = LaporanRealisasi::create([
                'nomor_laporan' => 'LAP/B4/' . uniqid(),
                'spk_id' => $spkLintas->id,
                'tim_id' => $tim->id,
                'nama_pilot' => 'Pilot Poin',
                'nama_helper' => 'Helper Poin',
                'tanggal_input' => '2031-04-29',
                'periode_bulan' => $bulan1,
                'periode_tahun' => $tahun,
                'distrik_id' => $tim->distrik_id,
                'diinput_oleh' => $admin->id,
                'diperiksa_oleh' => $kepala->id,
                'status_laporan' => LaporanRealisasi::DISETUJUI,
            ]);
            $laporanIds[] = $lapB4->id;
            DetailRealisasi::create([
                'laporan_realisasi_id' => $lapB4->id,
                'petak_id' => $petak->id,
                'tanggal_pekerjaan' => '2031-04-29',
                'jenis_pekerjaan_id' => $spraying->id,
                'luas_realisasi_ha' => 25.0,
                'status_pekerjaan' => 'dalam_proses',
                'status_penagihan' => DetailRealisasi::TAGIH_SPK,
                'tarif_per_ha' => 300000,
                'tarif_mapping_per_ha' => 30000,
                'perlu_mapping' => true,
            ]);

            // Bulan 5: lanjutan 15 Ha dari SPK yang sama -> tidak boleh double billing ke klien, tapi premi pilot tetap 15 * 20.000 = 300.000
            $lapB5 = LaporanRealisasi::create([
                'nomor_laporan' => 'LAP/B5/' . uniqid(),
                'spk_id' => $spkLintas->id,
                'tim_id' => $tim->id,
                'nama_pilot' => 'Pilot Poin',
                'nama_helper' => 'Helper Poin',
                'tanggal_input' => '2031-05-02',
                'periode_bulan' => $bulan2,
                'periode_tahun' => $tahun,
                'distrik_id' => $tim->distrik_id,
                'diinput_oleh' => $admin->id,
                'diperiksa_oleh' => $kepala->id,
                'status_laporan' => LaporanRealisasi::DISETUJUI,
            ]);
            $laporanIds[] = $lapB5->id;
            DetailRealisasi::create([
                'laporan_realisasi_id' => $lapB5->id,
                'petak_id' => $petak->id,
                'tanggal_pekerjaan' => '2031-05-02',
                'jenis_pekerjaan_id' => $spraying->id,
                'luas_realisasi_ha' => 15.0,
                'status_pekerjaan' => 'selesai',
                'status_penagihan' => DetailRealisasi::TAGIH_SPK,
                'tarif_per_ha' => 300000,
                'tarif_mapping_per_ha' => 30000,
                'perlu_mapping' => true,
            ]);

            // Bon Kantin di Bulan 4 (600rb dibagi rata 2 kru aktif => 300rb per kru) + Bon Pribadi Owner 400rb + Kasbon besar di Helper sehingga Helper minus (defisit)
            $pengKantin = PengeluaranOperasionalUnit::create([
                'tim_id' => $tim->id,
                'periode_bulan' => $bulan1,
                'periode_tahun' => $tahun,
                'tanggal_transaksi' => '2031-04-29',
                'kategori_biaya' => PengeluaranOperasionalUnit::RANSUM_KANTIN,
                'nama_vendor' => 'Warung Rollover',
                'bank_vendor' => 'BRI',
                'no_rekening_vendor' => '11223344',
                'atas_nama_vendor' => 'Warung Rollover',
                'mode_pembebanan_kantin' => PengeluaranOperasionalUnit::MODE_KANTIN_PATUNGAN,
                'target_personil_kantin' => ['pilot', 'Helper Poin'],
                'keterangan' => 'Makan tim April',
                'nominal' => 600000,
                'diinput_oleh' => $admin->id,
            ]);
            $pengeluaranIds[] = $pengKantin->id;

            $pengBonOwner = PengeluaranOperasionalUnit::create([
                'tim_id' => $tim->id,
                'periode_bulan' => $bulan1,
                'periode_tahun' => $tahun,
                'tanggal_transaksi' => '2031-04-29',
                'kategori_biaya' => PengeluaranOperasionalUnit::BON_PRIBADI,
                'keterangan' => 'Bon Pribadi Owner Poin',
                'nominal' => 400000,
                'diinput_oleh' => $admin->id,
            ]);
            $pengeluaranIds[] = $pengBonOwner->id;

            // Kasbon Pilot 100rb + Kasbon Helper besar (3jt) supaya Helper defisit gaji pada Bulan 4
            $kb1 = KasbonPersonil::create([
                'tim_id' => $tim->id,
                'nama_personil' => 'Pilot Poin',
                'peran_kru' => KasbonPersonil::PILOT,
                'jenis_potongan' => KasbonPersonil::POTONGAN_KASBON_CASH,
                'tanggal_kasbon' => '2031-04-29',
                'periode_bulan' => $bulan1,
                'periode_tahun' => $tahun,
                'jumlah_kasbon' => 100000,
                'keterangan' => 'Pinjaman tunai pilot',
                'diinput_oleh' => $admin->id,
            ]);
            $kb2 = KasbonPersonil::create([
                'tim_id' => $tim->id,
                'nama_personil' => 'Helper Poin',
                'peran_kru' => KasbonPersonil::HELPER,
                'jenis_potongan' => KasbonPersonil::POTONGAN_KASBON_CASH,
                'tanggal_kasbon' => '2031-04-29',
                'periode_bulan' => $bulan1,
                'periode_tahun' => $tahun,
                'jumlah_kasbon' => 3000000,
                'keterangan' => 'Pinjaman besar helper',
                'diinput_oleh' => $admin->id,
            ]);
            $kasbonIds[] = $kb1->id;
            $kasbonIds[] = $kb2->id;

            // C. Cek Carry-Over Bulan 5 tidak double billing ke klien, namun tetap bayar premi 15 Ha
            $service = app(EksporExcelService::class);
            $d5 = $service->siapkanDataRekapitulasi($bulan2, $tahun, null, $tim->id);
            $this->assertEquals(0.0, $d5['totalLuasSpk']);
            $this->assertEquals(15.0, $d5['totalLuasRealisasi']);
            $this->assertEquals(300000.0, $d5['daftarSlipKru'][0]['premi']);
            $this->assertStringContainsString('TERTAGIH PERIODE LALU', $d5['daftarBarisRealisasi'][0]['check_label']);

            // D. Generate Excel (9 sheets termasuk Hutang Modal kondisional) & PDF (9 halaman), cek formula aktif penuh
            $hasilXlsx = $service->buatRekapitulasi($bulan1, $tahun, null, $tim->id);
            $hasilPdf = $service->buatPdfRekapitulasi($bulan1, $tahun, null, $tim->id);
            $eksporPaths[] = $hasilXlsx['path'];
            $eksporPaths[] = $hasilPdf['path'];

            $wb = IOFactory::load($hasilXlsx['path']);
            $this->assertEquals([
                'Cover',
                'Rekap Profit & Bon',
                'Lampiran Realisasi',
                'Hutang Modal',
                'Slip Gaji',
                'Rincian Operasional',
                'Ransum & Kantin',
                'BAP Pembayaran',
                'Pengajuan Transfer',
            ], $wb->getSheetNames());

            $sheetRealisasi = $wb->getSheetByName('Lampiran Realisasi');
            $sheetGaji = $wb->getSheetByName('Slip Gaji');
            $sheetRansum = $wb->getSheetByName('Ransum & Kantin');
            $sheetProfit = $wb->getSheetByName('Rekap Profit & Bon');
            $sheetHutang = $wb->getSheetByName('Hutang Modal');

            // Cek formula pada Slip Gaji (Premi, Kasbon, Ransum) & Ransum (Tabel 2 SUMIF) & Rekap Profit (Mapping & Bon Pribadi)
            $this->assertStringStartsWith("='Lampiran Realisasi'!", (string) $sheetGaji->getCell('B7')->getValue());
            $this->assertEquals(500000.0, (float) $sheetGaji->getCell('B7')->getCalculatedValue()); // 25 Ha * 20.000
            $this->assertStringStartsWith('=-SUMIF(', (string) $sheetGaji->getCell('B9')->getValue()); // Kasbon Pilot via SUMIF
            $this->assertEquals(-100000.0, (float) $sheetGaji->getCell('B9')->getCalculatedValue());
            $this->assertStringStartsWith("=-'Ransum & Kantin'!", (string) $sheetGaji->getCell('B10')->getValue()); // Ransum Pilot via link
            $this->assertEquals(-300000.0, (float) $sheetGaji->getCell('B10')->getCalculatedValue());
            $this->assertStringStartsWith('=SUMIF(', (string) $sheetRansum->getCell('D10')->getValue());
            $this->assertEquals(300000.0, (float) $sheetRansum->getCell('D10')->getCalculatedValue());
            $this->assertEquals(1200000.0, (float) $sheetProfit->getCell('B23')->getCalculatedValue()); // Klaim Mapping via formula
            $this->assertStringStartsWith("='Lampiran Realisasi'!", (string) $sheetProfit->getCell('B23')->getValue());
            $this->assertStringStartsWith('=SUMIF(', (string) $sheetProfit->getCell('B21')->getValue()); // Bon Pribadi via SUMIF
            $this->assertEquals(400000.0, (float) $sheetProfit->getCell('B21')->getCalculatedValue());
            $this->assertStringContainsString('ROLL-OVER', (string) $sheetHutang->getCell('B10')->getCalculatedValue());

            // Uji reaktivitas berantai: ubah Ransum D5 (600rb -> 1.000.000), maka Potongan Pilot di Ransum D10 (500rb) & Slip Gaji B10 (-500rb) otomatis berubah
            $sheetRansum->setCellValue('D5', 1000000);
            \PhpOffice\PhpSpreadsheet\Calculation\Calculation::getInstance($wb)->clearCalculationCache();
            $this->assertEquals(500000.0, (float) $sheetRansum->getCell('D10')->getCalculatedValue());
            $this->assertEquals(-500000.0, (float) $sheetGaji->getCell('B10')->getCalculatedValue());

            // E. Uji Tutup Periode Bulan 4 (Roll-Over otomatis Hutang Modal & Defisit Gaji Helper ke Bulan 5) + Buka Periode
            $d4SebelumTutup = $service->siapkanDataRekapitulasi($bulan1, $tahun, null, $tim->id);
            $expectedHutangAkhir = $d4SebelumTutup['hutangModalAkhir'];
            $expectedDefisitHelper = abs(min(0.0, $d4SebelumTutup['daftarSlipKru'][1]['gaji_bersih']));
            $this->assertGreaterThan(0.0, $expectedDefisitHelper);
            $this->assertLessThan(10000000.0, $expectedHutangAkhir);

            $this->actingAs($admin)->post('/keuangan/periode/tutup', [
                'tim_id' => $tim->id,
                'periode_bulan' => $bulan1,
                'periode_tahun' => $tahun,
            ])->assertSessionHas('sukses');

            $tim->refresh();
            $this->assertEquals($expectedHutangAkhir, (float) $tim->hutang_modal_awal);

            // Cetak ulang Bulan 4 tetap mempertahankan saldo awal historis 10.000.000
            $d4SetelahTutup = $service->siapkanDataRekapitulasi($bulan1, $tahun, null, $tim->id);
            $this->assertEquals(10000000.0, $d4SetelahTutup['hutangModalAwal']);

            // Bulan 5 otomatis menerima tagihan min_hasil_bulan_lalu sebesar defisit Helper Bulan 4
            $autoMinHasil = KasbonPersonil::where('tim_id', $tim->id)
                ->where('periode_bulan', $bulan2)
                ->where('periode_tahun', $tahun)
                ->where('jenis_potongan', KasbonPersonil::POTONGAN_MIN_HASIL_BULAN_LALU)
                ->first();
            $this->assertNotNull($autoMinHasil);
            $this->assertEquals(round($expectedDefisitHelper, 2), (float) $autoMinHasil->jumlah_kasbon);

            // Buka Kembali Periode Bulan 4 mengembalikan hutang_modal_awal & menghapus auto-rollover kasbon Bulan 5
            $this->actingAs($admin)->post('/keuangan/periode/buka', [
                'tim_id' => $tim->id,
                'periode_bulan' => $bulan1,
                'periode_tahun' => $tahun,
                'alasan_buka' => 'Revisi uji roll-over otomatis',
            ])->assertSessionHas('sukses');

            $tim->refresh();
            $this->assertEquals(10000000.0, (float) $tim->hutang_modal_awal);
            $this->assertFalse(KasbonPersonil::where('id', $autoMinHasil->id)->exists());
        } finally {
            $tim->update($simpanAsliTim);
            \App\Models\PenutupanPeriode::where('tim_id', $tim->id)->where('periode_tahun', $tahun)->delete();
            KasbonPersonil::where('tim_id', $tim->id)->where('periode_tahun', $tahun)->delete();
            foreach ($laporanIds as $id) {
                DetailRealisasi::where('laporan_realisasi_id', $id)->delete();
                LaporanRealisasi::where('id', $id)->delete();
            }
            foreach ($spkIds as $id) {
                DetailSpk::where('spk_id', $id)->delete();
                Spk::where('id', $id)->delete();
            }
            if ($pengeluaranIds !== []) {
                PengeluaranOperasionalUnit::whereIn('id', $pengeluaranIds)->delete();
            }
            \App\Models\EksporLaporan::where('periode_tahun', $tahun)->delete();
            foreach ($eksporPaths as $p) {
                if (file_exists($p)) {
                    @unlink($p);
                }
            }
            $dir2031 = storage_path('app/public/ekspor/' . $tahun);
            if (is_dir($dir2031)) {
                foreach (glob($dir2031 . '/*') ?: [] as $f) {
                    @unlink($f);
                }
                @rmdir($dir2031);
            }
        }
    }
}
