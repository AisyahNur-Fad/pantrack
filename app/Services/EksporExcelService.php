<?php

namespace App\Services;

use App\Models\AnggotaTim;
use App\Models\DetailRealisasi;
use App\Models\DetailSpk;
use App\Models\EksporLaporan;
use App\Models\KasbonPersonil;
use App\Models\LaporanRealisasi;
use App\Models\PengeluaranOperasionalUnit;
use App\Models\PenutupanPeriode;
use App\Models\Spk;
use App\Models\TarifPekerjaan;
use App\Models\Tim;
use App\Models\TransaksiBbm;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Illuminate\Support\Facades\Auth;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Color;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Style\NumberFormat;
use PhpOffice\PhpSpreadsheet\Worksheet\PageSetup;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/**
 * Layanan pembuatan laporan rekapitulasi realisasi & keuangan resmi 8-Sheet (.xlsx) dan PDF (.pdf) berformula aktif.
 *
 * Mengikuti standar penutupan buku operasional bulanan PT. Panlibata Andalas Bertuah / Drone Bertuah:
 *  Sheet 1: Cover (Pengesahan Unit & Direksi)
 *  Sheet 2: Rekap Profit & Bon (Hasil Unit Dinamis %, ADM/PPH %, Investor %, Pengeluaran Bon, Profit, & Piutang)
 *  Sheet 3: Lampiran Realisasi (Standar 11/14 Kolom Resmi Realisasi Petak)
 *  Sheet 4: Slip Gaji (Pilot, Co-Pilot, Helper, Pengurus Ketek, & Admin Tim)
 *  Sheet 5: Rincian Operasional & Bon (Operasional Lapangan + BBM, Sparepart/PI, Kasbon Kru, Sewa/Ketek/Langsir/Biaya Khusus)
 *  Sheet 6: Ransum & Kantin (Bon Ransum, Bon Kantin per Warung/Vendor, & Pembagian Beban Kru)
 *  Sheet 7: BAP Pembayaran (Berita Acara Pembayaran 2-Blok Resmi & Rekapitulasi Akhir)
 *  Sheet 8: Pengajuan Transfer (Daftar Transfer Siap Bayar Finance untuk Kru, Vendor Kantin, Operasional, & Owner)
 */
class EksporExcelService
{
    public function __construct(private readonly RiwayatAktivitasService $aktivitas) {}

    /**
     * Ekstraksi dan kalkulasi seluruh data bisnis untuk ekspor Excel maupun PDF.
     * Menerapkan prinsip anti-fraud: hanya laporan yang berstatus 'disetujui' yang dihitung.
     *
     * @return array<string, mixed>
     */
    public function siapkanDataRekapitulasi(
        int $bulan,
        int $tahun,
        ?int $distrikId = null,
        ?int $timId = null,
        ?string $tanggalMulai = null,
        ?string $tanggalSelesai = null,
        bool $tampilkanHarga = true,
        ?int $droneId = null
    ): array {
        // 1. Ambil detail realisasi yang disetujui (anti-fraud control)
        $query = DetailRealisasi::query()
            ->with(['laporan.spk', 'laporan.tim.drone', 'laporan.tim.anggota.pengguna', 'laporan.distrik', 'petak', 'jenisPekerjaan'])
            ->whereHas('laporan', function ($q) use ($bulan, $tahun, $distrikId, $timId, $droneId, $tanggalMulai, $tanggalSelesai) {
                $q->where('status_laporan', LaporanRealisasi::DISETUJUI)
                    ->when(! ($tanggalMulai && $tanggalSelesai), function ($sub) use ($bulan, $tahun) {
                        $sub->where('periode_bulan', $bulan)
                            ->where('periode_tahun', $tahun);
                    })
                    ->when($distrikId, fn ($sub) => $sub->where('distrik_id', $distrikId))
                    ->when($timId, fn ($sub) => $sub->where('tim_id', $timId))
                    ->when($droneId, fn ($sub) => $sub->whereHas('tim', fn ($timQ) => $timQ->where('drone_id', $droneId)));
            })
            ->when($tanggalMulai && $tanggalSelesai, function ($q) use ($tanggalMulai, $tanggalSelesai) {
                $q->whereBetween('tanggal_pekerjaan', [$tanggalMulai, $tanggalSelesai]);
            })
            ->orderBy('tanggal_pekerjaan')
            ->orderBy('id');

        $daftarDetail = $query->get();

        // 2. Identifikasi Tim dan Drone Terkait
        $tim = null;
        if ($timId) {
            $tim = Tim::with(['drone', 'kepalaTim', 'anggota.pengguna'])->find($timId);
        } elseif ($droneId) {
            $tim = Tim::with(['drone', 'kepalaTim', 'anggota.pengguna'])->where('drone_id', $droneId)->first();
        } elseif ($daftarDetail->isNotEmpty() && $daftarDetail->first()->laporan?->tim) {
            $tim = $daftarDetail->first()->laporan->tim->loadMissing(['drone', 'kepalaTim', 'anggota.pengguna']);
        } else {
            $tim = Tim::with(['drone', 'kepalaTim', 'anggota.pengguna'])->where('status_tim', 'aktif')->first();
        }

        // 3. Ambil data keuangan unit drone
        $daftarPengeluaran = PengeluaranOperasionalUnit::query()
            ->when($tim, fn ($q) => $q->where('tim_id', $tim->id))
            ->where('periode_bulan', $bulan)
            ->where('periode_tahun', $tahun)
            ->orderBy('tanggal_transaksi')
            ->get();

        $daftarKasbon = KasbonPersonil::query()
            ->when($tim, fn ($q) => $q->where('tim_id', $tim->id))
            ->where('periode_bulan', $bulan)
            ->where('periode_tahun', $tahun)
            ->orderBy('tanggal_kasbon')
            ->get();

        $daftarBbm = TransaksiBbm::query()
            ->when($tim, fn ($q) => $q->where('tim_id', $tim->id))
            ->whereMonth('tanggal_transaksi', $bulan)
            ->whereYear('tanggal_transaksi', $tahun)
            ->where('status_verifikasi', TransaksiBbm::TERVERIFIKASI)
            ->where('jenis_transaksi', TransaksiBbm::PENERIMAAN)
            ->get();

        // Periode Label
        $namaBulan = Carbon::create(2026, $bulan, 1)->translatedFormat('F');
        $labelPeriode = ($tanggalMulai && $tanggalSelesai)
            ? Carbon::parse($tanggalMulai)->translatedFormat('d M Y') . ' s/d ' . Carbon::parse($tanggalSelesai)->translatedFormat('d M Y')
            : strtoupper($namaBulan) . ' ' . $tahun;

        // 4. Hitung Total Realisasi, Penagihan SPK, Premi Aplikasi (Spraying/Spreading), & Keuangan
        $totalLuasSpk = 0.0;
        $totalLuasRealisasi = 0.0;
        $totalLuasMapping = 0.0;
        $totalNilaiPokok = 0.0;
        $totalNilaiMapping = 0.0;
        $totalNilai = 0.0;
        $spkPetakTercatat = [];
        $daftarBarisRealisasi = [];

        $basisPremiKru = $tim?->basis_premi_kru ?? Tim::BASIS_PREMI_REALISASI;
        $luasPremiPerKategori = [
            'spraying' => 0.0,
            'spreading' => 0.0,
            'umum' => 0.0,
        ];
        $kategoriPerTanggal = [];

        // Carry-over lintas bulan: catat pasangan (SPK + Petak) yang sudah ditagihkan pada periode sebelum periode ini
        $batasAwalPeriode = ($tanggalMulai && $tanggalSelesai)
            ? Carbon::parse($tanggalMulai)->toDateString()
            : Carbon::create($tahun, $bulan, 1)->startOfDay()->toDateString();

        $spkPetakSudahDitagihSebelumnya = [];
        $detailSebelumnya = DetailRealisasi::query()
            ->with(['laporan.spk', 'petak'])
            ->whereDate('tanggal_pekerjaan', '<', $batasAwalPeriode)
            ->where(function ($q) {
                $q->whereNull('status_penagihan')
                    ->orWhere('status_penagihan', DetailRealisasi::TAGIH_SPK);
            })
            ->whereHas('laporan', function ($q) use ($distrikId, $tim, $timId, $droneId) {
                $q->where('status_laporan', LaporanRealisasi::DISETUJUI)
                    ->when($distrikId, fn ($sub) => $sub->where('distrik_id', $distrikId))
                    ->when($timId ?? $tim?->id, fn ($sub, $tId) => $sub->where('tim_id', $tId))
                    ->when($droneId, fn ($sub) => $sub->whereHas('tim', fn ($tq) => $tq->where('drone_id', $droneId)));
            })
            ->get();

        foreach ($detailSebelumnya as $dPrev) {
            $spkPrev = $dPrev->laporan?->spk;
            if (! $spkPrev || ($spkPrev->jenis_spk ?? Spk::JENIS_RESMI) !== Spk::JENIS_RESMI) {
                continue;
            }
            if ($dPrev->petak_id) {
                $spkPetakSudahDitagihSebelumnya[$spkPrev->id . '_id_' . $dPrev->petak_id] = true;
            } elseif ($dPrev->kode_petak_manual) {
                $spkPetakSudahDitagihSebelumnya[$spkPrev->id . '_man_' . $dPrev->kode_petak_manual] = true;
            }
        }

        foreach ($daftarDetail as $d) {
            $laporan = $d->laporan;
            $spk = $laporan?->spk;
            $luasRealisasi = (float) $d->luas_realisasi_ha;
            $statusPenagihan = $d->status_penagihan ?? DetailRealisasi::TAGIH_SPK;
            $isPendingTagihan = ($statusPenagihan === DetailRealisasi::TAGIH_PENDING)
                || ($spk && ($spk->jenis_spk ?? Spk::JENIS_RESMI) === Spk::JENIS_SEMENTARA);

            // Cari target SPK petak (hanya dihitung 1x per pasangan SPK + Petak, termasuk lintas bulan)
            $detailSpk = null;
            $kunciSpkPetak = null;
            if ($spk) {
                if ($d->petak_id) {
                    $kunciSpkPetak = $spk->id . '_id_' . $d->petak_id;
                    $detailSpk = DetailSpk::where('spk_id', $spk->id)->where('petak_id', $d->petak_id)->first();
                } elseif ($d->kode_petak_manual) {
                    $kunciSpkPetak = $spk->id . '_man_' . $d->kode_petak_manual;
                    $detailSpk = DetailSpk::where('spk_id', $spk->id)
                        ->whereHas('petak', fn ($pq) => $pq->where('kode_petak', $d->kode_petak_manual))
                        ->first();
                }
            }

            $luasSpkUnik = 0.0;
            $sudahTercatatSpkPetak = false;
            $sudahDitagihPeriodeLalu = false;
            if ($detailSpk && $kunciSpkPetak !== null) {
                if (! $isPendingTagihan && $statusPenagihan !== DetailRealisasi::TAGIH_SELISIH_LUASAN && isset($spkPetakSudahDitagihSebelumnya[$kunciSpkPetak])) {
                    $sudahTercatatSpkPetak = true;
                    $sudahDitagihPeriodeLalu = true;
                } elseif (! isset($spkPetakTercatat[$kunciSpkPetak])) {
                    $luasSpkUnik = (float) ($detailSpk->luas_target_ha ?? 0);
                    if (! $isPendingTagihan) {
                        $spkPetakTercatat[$kunciSpkPetak] = true;
                    }
                } else {
                    $sudahTercatatSpkPetak = true;
                }
            }

            $tarif = (float) ($d->tarif_per_ha ?? 0);
            if ($tarif <= 0 && $d->jenis_pekerjaan_id) {
                $tarifData = TarifPekerjaan::where('jenis_pekerjaan_id', $d->jenis_pekerjaan_id)
                    ->where('berlaku_mulai', '<=', $d->tanggal_pekerjaan)
                    ->where(fn ($q) => $q->whereNull('berlaku_sampai')->orWhere('berlaku_sampai', '>=', $d->tanggal_pekerjaan))
                    ->latest('berlaku_mulai')
                    ->first();
                $tarif = (float) ($tarifData?->nilai_tarif ?? 0);
            }

            $tarifMapping = 0.0;
            if ($d->perlu_mapping) {
                $tarifMapping = (float) ($d->tarif_mapping_per_ha ?? 0);
                if ($tarifMapping <= 0) {
                    $pekerjaanMapping = \App\Models\JenisPekerjaan::where('tipe', \App\Models\JenisPekerjaan::TIPE_ADDON)
                        ->orWhere('kode_pekerjaan', 'SRV-MAPPING')
                        ->first();
                    if ($pekerjaanMapping) {
                        $tarifMapping = (float) (\App\Models\TarifPekerjaan::where('jenis_pekerjaan_id', $pekerjaanMapping->id)
                            ->where('berlaku_mulai', '<=', $d->tanggal_pekerjaan)
                            ->where(fn ($q) => $q->whereNull('berlaku_sampai')->orWhere('berlaku_sampai', '>=', $d->tanggal_pekerjaan))
                            ->latest('berlaku_mulai')
                            ->value('nilai_tarif') ?? 30000);
                    } else {
                        $tarifMapping = 30000.0;
                    }
                }
            }

            // Basis tagihan klien: SPK (bila ada detail_spk resmi), 0 bila *DIPENDING* / SPK Sementara,
            // atau luas selisih jika ditandai selisih_luasan; fallback realisasi jika tidak terkait SPK (data sintetis).
            if ($isPendingTagihan) {
                $luasTagihPokok = 0.0;
                $luasTagihMapping = 0.0;
            } elseif ($statusPenagihan === DetailRealisasi::TAGIH_SELISIH_LUASAN) {
                $luasTagihPokok = $luasRealisasi;
                $luasTagihMapping = $d->perlu_mapping ? $luasRealisasi : 0.0;
            } elseif ($detailSpk) {
                $luasTagihPokok = $luasSpkUnik;
                $luasTagihMapping = $d->perlu_mapping ? $luasSpkUnik : 0.0;
            } else {
                $luasTagihPokok = $luasRealisasi;
                $luasTagihMapping = $d->perlu_mapping ? $luasRealisasi : 0.0;
            }

            if ($detailSpk && ! $isPendingTagihan) {
                $totalLuasSpk += $luasSpkUnik;
            }

            $subtotalPokok = $luasTagihPokok * $tarif;
            $subtotalMapping = $luasTagihMapping * $tarifMapping;
            $subtotal = $subtotalPokok + $subtotalMapping;

            $totalLuasRealisasi += $luasRealisasi;
            $totalNilaiPokok += $subtotalPokok;
            $totalNilaiMapping += $subtotalMapping;
            $totalNilai += $subtotal;
            if ($d->perlu_mapping && ! $isPendingTagihan) {
                $totalLuasMapping += $luasTagihMapping;
            }

            // Akumulasi basis premi kru (default: Luas Realisasi meski penagihan ke klien memakai Luas SPK)
            $kategoriApp = $d->jenisPekerjaan?->kategori_aplikasi ?? 'umum';
            $luasPremiBaris = ($basisPremiKru === Tim::BASIS_PREMI_SPK)
                ? ($isPendingTagihan ? 0.0 : $luasTagihPokok)
                : $luasRealisasi;
            $luasPremiPerKategori[$kategoriApp] = ($luasPremiPerKategori[$kategoriApp] ?? 0.0) + $luasPremiBaris;

            if ($d->tanggal_pekerjaan) {
                $tglKey = $d->tanggal_pekerjaan instanceof Carbon ? $d->tanggal_pekerjaan->toDateString() : (string) $d->tanggal_pekerjaan;
                $kategoriPerTanggal[$tglKey][$kategoriApp] = true;
            }

            $tanggalCheck = $laporan?->tanggal_pemeriksaan
                ? $laporan->tanggal_pemeriksaan->format('d/m/Y')
                : ($d->tanggal_pekerjaan ? $d->tanggal_pekerjaan->format('d/m/Y') : 'Disetujui');

            if ($isPendingTagihan) {
                $statusCheckLabel = 'DITUNDA (PROGRES LINTAS BULAN)';
            } elseif ($sudahDitagihPeriodeLalu) {
                $statusCheckLabel = 'LANJUTAN SPK (TERTAGIH PERIODE LALU - ' . $tanggalCheck . ')';
            } elseif ($sudahTercatatSpkPetak) {
                $statusCheckLabel = 'LANJUTAN SPK (' . $tanggalCheck . ')';
            } elseif ($statusPenagihan === DetailRealisasi::TAGIH_SELISIH_LUASAN) {
                $statusCheckLabel = 'SELISIH LUASAN (' . $tanggalCheck . ')';
            } else {
                $statusCheckLabel = $tanggalCheck;
            }

            $daftarBarisRealisasi[] = [
                'detail' => $d,
                'luas_spk' => $detailSpk ? ($isPendingTagihan ? 0.0 : $luasSpkUnik) : 0.0,
                'luas_realisasi' => $luasRealisasi,
                'luas_tagih_pokok' => $luasTagihPokok,
                'luas_tagih_mapping' => $luasTagihMapping,
                'tarif_pokok' => $tarif,
                'tarif_mapping' => $tarifMapping,
                'tarif_total' => $tarif + $tarifMapping,
                'subtotal_pokok' => $subtotalPokok,
                'subtotal_mapping' => $subtotalMapping,
                'subtotal_tagihan' => $subtotal,
                'kategori_app' => $kategoriApp,
                'is_pending' => $isPendingTagihan,
                'check_label' => $statusCheckLabel,
            ];
        }

        // Persentase bagi hasil & ADM/PPH resmi (PPH/ADM dinamis 5%/6%, Investor 15%/10%/0%;
        // Jasa Mapping dihitung di luar potongan ADM & Investor lalu dibebankan sebagai Klaim Jasa Mapping)
        $persenAdm = $tim && $tim->persen_pph_adm !== null ? (float) $tim->persen_pph_adm : 5.0;
        $persenInvestor = $tim && isset($tim->persentase_investor) ? (float) $tim->persentase_investor : 15.0;
        $persenBersihUnit = 100.0 - $persenAdm - $persenInvestor;

        $adm5Persen = $totalNilaiPokok * ($persenAdm / 100.0);
        $investor15Persen = $totalNilaiPokok * ($persenInvestor / 100.0);
        $hasilBersihPekerjaan = $totalNilaiPokok - $adm5Persen - $investor15Persen;
        $hasilBersih80Persen = $hasilBersihPekerjaan + $totalNilaiMapping;
        $totalKlaimMapping = $totalNilaiMapping;

        // Pengeluaran operasional per kategori (BBM terverifikasi selalu digabungkan dengan operasional lapangan)
        $totalOperasionalManual = (float) $daftarPengeluaran->where('kategori_biaya', PengeluaranOperasionalUnit::OPERASIONAL_LAPANGAN)->sum('nominal');
        $totalBiayaBbm = (float) $daftarBbm->sum('total_biaya');
        $totalOperasional = $totalOperasionalManual + $totalBiayaBbm;

        $totalSparepart = (float) $daftarPengeluaran->where('kategori_biaya', PengeluaranOperasionalUnit::SPAREPART)->sum('nominal');
        $totalRansumKantin = (float) $daftarPengeluaran->where('kategori_biaya', PengeluaranOperasionalUnit::RANSUM_KANTIN)->sum('nominal');
        $totalRentalMobil = (float) $daftarPengeluaran->where('kategori_biaya', PengeluaranOperasionalUnit::RENTAL_MOBIL)->sum('nominal');
        $totalRentalKetek = (float) $daftarPengeluaran->where('kategori_biaya', PengeluaranOperasionalUnit::RENTAL_KETEK)->sum('nominal');
        $totalUpahLangsir = (float) $daftarPengeluaran->where('kategori_biaya', PengeluaranOperasionalUnit::UPAH_LANGSIR)->sum('nominal');
        $totalBonPribadi = (float) $daftarPengeluaran->where('kategori_biaya', PengeluaranOperasionalUnit::BON_PRIBADI)->sum('nominal');
        $totalLainLain = (float) $daftarPengeluaran->where('kategori_biaya', PengeluaranOperasionalUnit::LAIN_LAIN)->sum('nominal');
        $totalAngsuranMobil = (float) $daftarPengeluaran->where('kategori_biaya', PengeluaranOperasionalUnit::ANGSURAN_MOBIL)->sum('nominal');
        $totalAset = (float) $daftarPengeluaran->where('kategori_biaya', PengeluaranOperasionalUnit::ASET)->sum('nominal');
        $totalMaintenance = (float) $daftarPengeluaran->where('kategori_biaya', PengeluaranOperasionalUnit::MAINTENANCE)->sum('nominal');
        $totalUjroh = (float) $daftarPengeluaran->where('kategori_biaya', PengeluaranOperasionalUnit::UJROH)->sum('nominal');
        $totalBiayaKhusus = $totalAngsuranMobil + $totalAset + $totalMaintenance + $totalUjroh;

        $daftarKasbonTunai = $daftarKasbon->filter(fn ($k) => ($k->jenis_potongan ?? KasbonPersonil::POTONGAN_KASBON_CASH) !== KasbonPersonil::POTONGAN_MIN_HASIL_BULAN_LALU);
        $daftarMinHasilLalu = $daftarKasbon->filter(fn ($k) => ($k->jenis_potongan ?? KasbonPersonil::POTONGAN_KASBON_CASH) === KasbonPersonil::POTONGAN_MIN_HASIL_BULAN_LALU);
        $totalKasbonKru = (float) $daftarKasbonTunai->sum('jumlah_kasbon');
        $totalMinHasilLalu = (float) $daftarMinHasilLalu->sum('jumlah_kasbon');

        // Nama personil kru
        $namaPilot = $tim?->kepalaTim?->nama_lengkap
            ?? $tim?->anggota?->firstWhere('jabatan_tim', AnggotaTim::PILOT)?->pengguna?->nama_lengkap
            ?? $daftarDetail->first()?->laporan?->nama_pilot
            ?? 'Pranoto';

        $namaCopilot = null;
        foreach ($daftarDetail as $d) {
            if ($d->laporan && ! empty($d->laporan->nama_copilot)) {
                $namaCopilot = trim((string) $d->laporan->nama_copilot);
                break;
            }
        }
        if (! $namaCopilot && $tim?->anggota) {
            $angCopilot = $tim->anggota->firstWhere('jabatan_tim', AnggotaTim::CO_PILOT);
            $namaCopilot = $angCopilot?->pengguna?->nama_lengkap ?: $angCopilot?->nama_anggota;
        }

        $helperLaporan = [];
        foreach ($daftarDetail as $d) {
            if ($d->laporan && ! empty($d->laporan->daftar_helper)) {
                foreach ($d->laporan->daftar_helper as $h) {
                    if (! in_array($h, $helperLaporan, true)) {
                        $helperLaporan[] = $h;
                    }
                }
            } elseif ($d->laporan && ! empty($d->laporan->nama_helper)) {
                $hNama = trim((string) $d->laporan->nama_helper);
                if (! in_array($hNama, $helperLaporan, true)) {
                    $helperLaporan[] = $hNama;
                }
            }
        }
        // Daftar helper aktif: jika laporan belum menyebut nama helper & tanpa Co-Pilot, pakai fallback 2 slot standar
        $daftarHelperAktif = $helperLaporan;
        if ($daftarHelperAktif === [] && empty($namaCopilot)) {
            $daftarHelperAktif = ['Helper 1', 'Helper 2'];
        }
        $namaHelper1 = $daftarHelperAktif[0] ?? ($namaCopilot ? 'VACANT' : 'Helper 1');
        $namaHelper2 = $daftarHelperAktif[1] ?? ($namaCopilot ? '-' : 'Helper 2');

        // Saldo piutang / bon pribadi pemilik bulan-bulan sebelumnya
        $sisaPiutangBulanLalu = (float) PengeluaranOperasionalUnit::query()
            ->when($tim, fn ($q) => $q->where('tim_id', $tim->id))
            ->where('kategori_biaya', PengeluaranOperasionalUnit::BON_PRIBADI)
            ->where(function ($q) use ($bulan, $tahun) {
                $q->where('periode_tahun', '<', $tahun)
                    ->orWhere(function ($sub) use ($bulan, $tahun) {
                        $sub->where('periode_tahun', $tahun)
                            ->where('periode_bulan', '<', $bulan);
                    });
            })
            ->sum('nominal');

        // Hari kerja aktif helper dihitung dinamis dari tanggal realisasi unik
        $hariKerjaHelper = count($kategoriPerTanggal);
        if ($hariKerjaHelper <= 0) {
            $hariKerjaHelper = 18;
        }

        // Komponen Gaji & Insentif Kru (Gaji Pokok + Uang Makan + Premi Spraying/Spreading / Upah Harian)
        $premiPilotPerHa = (float) ($tim?->premi_pilot_per_ha ?? 22000);
        $premiHelperPerHa = (float) ($tim?->premi_helper_per_ha ?? 10000);
        $skemaHelper = $tim?->skema_upah_helper ?? Tim::SKEMA_HELPER_PER_HEKTAR;
        $tarifHelperPerHari = (float) ($tim?->tarif_helper_per_hari ?? 100000);
        $gajiPokokPilot = (float) ($tim?->gaji_pokok_pilot ?? 1000000);
        $gajiPokokHelper = (float) ($tim?->gaji_pokok_helper ?? 0);
        $uangMakanPilot = (float) ($tim?->uang_makan_pilot ?? 900000);
        $tarifMakanHelperPerHari = (float) ($tim?->uang_makan_helper_per_hari ?? 50000);
        $helperDapatMakan = $tim ? (bool) ($tim->helper_dapat_uang_makan ?? true) : true;
        $uangMakanHelper = $helperDapatMakan ? (float) ($hariKerjaHelper * $tarifMakanHelperPerHari) : 0.0;
        $honorAdmTim = (float) ($tim?->honor_adm_tim ?? 500000);
        $gajiPokokCopilot = $tim && $tim->gaji_pokok_copilot !== null ? (float) $tim->gaji_pokok_copilot : 1000000.0;
        $uangMakanCopilot = $tim && $tim->uang_makan_copilot !== null ? (float) $tim->uang_makan_copilot : 900000.0;
        $premiCopilotPerHa = $tim && $tim->premi_copilot_per_ha !== null ? (float) $tim->premi_copilot_per_ha : 10000.0;
        $hkPilotProrata = $tim && $tim->hari_kerja_pilot_prorata ? (int) $tim->hari_kerja_pilot_prorata : 30;
        $hkCopilotProrata = $tim && $tim->hari_kerja_copilot_prorata ? (int) $tim->hari_kerja_copilot_prorata : 30;
        $namaPengurusKetek = trim((string) ($tim?->nama_pengurus_ketek ?? ''));
        $gajiPengurusKetek = (float) ($tim?->gaji_pengurus_ketek ?? 0.0);

        // Direktori rekening bank kru (dibaca dari Pengguna maupun AnggotaTim non-akun)
        $direktoriBankKru = [];
        $formatRekening = function (?string $bank, ?string $noRek, ?string $atasNama): ?string {
            $bagian = trim((string) ($bank ?? '') . ' ' . (string) ($noRek ?? ''));
            if ($bagian === '') {
                return null;
            }

            return $atasNama ? "{$bagian} (a.n. {$atasNama})" : $bagian;
        };
        if ($tim?->kepalaTim) {
            $rek = $formatRekening($tim->kepalaTim->nama_bank, $tim->kepalaTim->no_rekening, $tim->kepalaTim->atas_nama_rekening ?: $tim->kepalaTim->nama_lengkap);
            if ($rek) {
                $direktoriBankKru[strtolower(trim((string) $tim->kepalaTim->nama_lengkap))] = $rek;
            }
        }
        if ($tim?->anggota) {
            foreach ($tim->anggota as $ang) {
                $namaAng = trim((string) ($ang->pengguna?->nama_lengkap ?: $ang->nama_anggota));
                $bankAng = $ang->nama_bank ?: $ang->pengguna?->nama_bank;
                $noAng = $ang->no_rekening ?: $ang->pengguna?->no_rekening;
                $anAng = $ang->atas_nama_rekening ?: $ang->pengguna?->atas_nama_rekening ?: $namaAng;
                $rek = $formatRekening($bankAng, $noAng, $anAng);
                if ($namaAng !== '' && $rek) {
                    $direktoriBankKru[strtolower($namaAng)] = $rek;
                }
            }
        }
        $cariRekeningKru = fn (string $nama): ?string => $direktoriBankKru[strtolower(trim($nama))] ?? null;

        // Kasbon tunai & potongan Min Hasil Bulan Lalu per kru (tanpa hitung ganda)
        $alokasiPotonganKru = function ($koleksiKasbon) use ($namaPilot, $namaCopilot, $daftarHelperAktif, $namaPengurusKetek, $gajiPengurusKetek): array {
            $terpakai = [];
            $rowOwners = [];
            $rowsPilot = $koleksiKasbon->filter(fn ($k) => $k->peran_kru === KasbonPersonil::PILOT);
            $pilot = (float) $rowsPilot->sum('jumlah_kasbon');
            foreach ($rowsPilot as $rp) {
                $terpakai[] = $rp->id;
                $rowOwners[$rp->id] = $namaPilot;
            }

            $copilot = 0.0;
            if ($namaCopilot) {
                $rowsCopilot = $koleksiKasbon->filter(function ($k) use ($namaCopilot, $terpakai) {
                    if (in_array($k->id, $terpakai, true)) {
                        return false;
                    }

                    return $k->peran_kru === KasbonPersonil::CO_PILOT
                        || strcasecmp(trim((string) $k->nama_personil), $namaCopilot) === 0;
                });
                $copilot = (float) $rowsCopilot->sum('jumlah_kasbon');
                foreach ($rowsCopilot as $rc) {
                    $terpakai[] = $rc->id;
                    $rowOwners[$rc->id] = $namaCopilot;
                }
            }

            $ketek = 0.0;
            if ($gajiPengurusKetek > 0 || $namaPengurusKetek !== '') {
                $namaKetekCanon = $namaPengurusKetek !== '' ? $namaPengurusKetek : 'Pengurus Ketek';
                $rowsKetek = $koleksiKasbon->filter(function ($k) use ($namaPengurusKetek, $terpakai) {
                    if (in_array($k->id, $terpakai, true)) {
                        return false;
                    }

                    return $k->peran_kru === KasbonPersonil::PENGURUS_KETEK
                        || ($namaPengurusKetek !== '' && strcasecmp(trim((string) $k->nama_personil), $namaPengurusKetek) === 0);
                });
                $ketek = (float) $rowsKetek->sum('jumlah_kasbon');
                foreach ($rowsKetek as $rk) {
                    $terpakai[] = $rk->id;
                    $rowOwners[$rk->id] = $namaKetekCanon;
                }
            }

            $helpers = [];
            foreach ($daftarHelperAktif as $idxH => $namaH) {
                $rowsH = $koleksiKasbon->filter(function ($k) use ($namaH, $terpakai) {
                    if (in_array($k->id, $terpakai, true)) {
                        return false;
                    }

                    return strcasecmp(trim((string) $k->nama_personil), trim((string) $namaH)) === 0;
                });
                $helpers[$idxH] = (float) $rowsH->sum('jumlah_kasbon');
                foreach ($rowsH as $rh) {
                    $terpakai[] = $rh->id;
                    $rowOwners[$rh->id] = $namaH;
                }
            }

            if ($daftarHelperAktif !== []) {
                $rowsSisaHelper = $koleksiKasbon->filter(function ($k) use ($terpakai) {
                    return ! in_array($k->id, $terpakai, true)
                        && $k->peran_kru === KasbonPersonil::HELPER;
                });
                $sisaHelper = (float) $rowsSisaHelper->sum('jumlah_kasbon');
                if ($sisaHelper > 0) {
                    $bagian = $sisaHelper / count($daftarHelperAktif);
                    foreach ($daftarHelperAktif as $idxH => $namaH) {
                        $helpers[$idxH] += $bagian;
                    }
                    $ownerSisa = count($daftarHelperAktif) === 1 ? $daftarHelperAktif[0] : '__SHARED_HELPER__';
                    foreach ($rowsSisaHelper as $rs) {
                        $rowOwners[$rs->id] = $ownerSisa;
                    }
                }
            }

            return [
                'pilot' => $pilot,
                'copilot' => $copilot,
                'ketek' => $ketek,
                'helpers' => $helpers,
                'row_owners' => $rowOwners,
            ];
        };

        $alokasiTunai = $alokasiPotonganKru($daftarKasbonTunai);
        $alokasiMinLalu = $alokasiPotonganKru($daftarMinHasilLalu);
        $kasbonResolvedOwners = ($alokasiTunai['row_owners'] ?? []) + ($alokasiMinLalu['row_owners'] ?? []);

        $kasbonPilot = $alokasiTunai['pilot'];
        $kasbonCopilot = $alokasiTunai['copilot'];
        $kasbonKetek = $alokasiTunai['ketek'];
        $kasbonPerHelper = $alokasiTunai['helpers'];

        $minHasilPilot = $alokasiMinLalu['pilot'];
        $minHasilCopilot = $alokasiMinLalu['copilot'];
        $minHasilKetek = $alokasiMinLalu['ketek'];
        $minHasilPerHelper = $alokasiMinLalu['helpers'];

        // Potongan ransum & kantin per vendor serta peserta aktual (perorangan vs patungan)
        $kruKantinSlots = ['pilot' => $namaPilot];
        if ($namaCopilot) {
            $kruKantinSlots['copilot'] = $namaCopilot;
        }
        foreach ($daftarHelperAktif as $idxHelper => $namaHelperItem) {
            $kruKantinSlots['helper_' . $idxHelper] = $namaHelperItem;
        }
        $jumlahKruRansum = count($kruKantinSlots);
        $ransumPerKruMap = array_fill_keys(array_keys($kruKantinSlots), 0.0);

        $transaksiRansum = $daftarPengeluaran->where('kategori_biaya', PengeluaranOperasionalUnit::RANSUM_KANTIN);
        $adaKantinKhusus = false;
        $ransumResolvedTargets = [];
        foreach ($transaksiRansum as $itemRansum) {
            $nomRansum = (float) $itemRansum->nominal;
            $targets = is_array($itemRansum->target_personil_kantin)
                ? array_values(array_filter(array_map(fn ($v) => trim((string) $v), $itemRansum->target_personil_kantin)))
                : [];
            $modeKantin = $itemRansum->mode_pembebanan_kantin ?? PengeluaranOperasionalUnit::MODE_KANTIN_PATUNGAN;

            $matchedKeys = [];
            foreach ($targets as $tNama) {
                $tLower = strtolower($tNama);
                foreach ($kruKantinSlots as $slotKey => $slotNama) {
                    if (strcasecmp($tNama, $slotNama) === 0 || $tLower === $slotKey) {
                        $matchedKeys[] = $slotKey;
                    }
                }
            }
            $matchedKeys = array_values(array_unique($matchedKeys));

            if ($matchedKeys === []) {
                $bagianRata = $nomRansum / max(1, $jumlahKruRansum);
                foreach ($ransumPerKruMap as $kSlot => $val) {
                    $ransumPerKruMap[$kSlot] += $bagianRata;
                }
                $ransumResolvedTargets[$itemRansum->id] = [];
            } elseif ($modeKantin === PengeluaranOperasionalUnit::MODE_KANTIN_PERORANGAN) {
                $adaKantinKhusus = true;
                $ransumPerKruMap[$matchedKeys[0]] += $nomRansum;
                $ransumResolvedTargets[$itemRansum->id] = [$kruKantinSlots[$matchedKeys[0]]];
            } else {
                $adaKantinKhusus = true;
                $bagianPatungan = $nomRansum / count($matchedKeys);
                $namaPatungan = [];
                foreach ($matchedKeys as $mKey) {
                    $ransumPerKruMap[$mKey] += $bagianPatungan;
                    $namaPatungan[] = $kruKantinSlots[$mKey];
                }
                $ransumResolvedTargets[$itemRansum->id] = $namaPatungan;
            }
        }
        $ransumPerOrang = $totalRansumKantin > 0 ? ($totalRansumKantin / max(1, $jumlahKruRansum)) : 0.0;

        $rekapVendorKantin = $transaksiRansum
            ->groupBy(fn ($p) => trim((string) ($p->nama_vendor ?? '')) ?: 'Kantin / Dapur Umum')
            ->map(function ($rows, $vendor) {
                $pertama = $rows->first();

                return [
                    'nama_vendor' => $vendor,
                    'bank_vendor' => $pertama?->bank_vendor,
                    'no_rekening_vendor' => $pertama?->no_rekening_vendor,
                    'atas_nama_vendor' => $pertama?->atas_nama_vendor,
                    'jumlah_transaksi' => $rows->count(),
                    'total' => (float) $rows->sum('nominal'),
                ];
            })
            ->values()
            ->all();

        // Premi & Upah Kru terpisah untuk Spraying vs Spreading (berbasis Luas Realisasi atau Luas SPK sesuai pengaturan Tim)
        $luasSpraying = (float) ($luasPremiPerKategori['spraying'] ?? 0.0);
        $luasSpreading = (float) ($luasPremiPerKategori['spreading'] ?? 0.0);
        $luasUmum = (float) ($luasPremiPerKategori['umum'] ?? 0.0);
        $totalLuasPremiKru = $luasSpraying + $luasSpreading + $luasUmum;

        $tarifPilotSpray = $tim ? $tim->premiPilotUntuk('spraying') : $premiPilotPerHa;
        $tarifPilotSpread = $tim ? $tim->premiPilotUntuk('spreading') : $premiPilotPerHa;
        $tarifPilotUmum = $tim ? $tim->premiPilotUntuk('umum') : $premiPilotPerHa;

        $premiPilotItems = [];
        if ($luasSpraying > 0) {
            $premiPilotItems[] = [
                'label' => 'Premi Spraying (' . number_format($luasSpraying, 2, ',', '.') . ' Ha @ Rp ' . number_format($tarifPilotSpray, 0, ',', '.') . ')',
                'nominal' => (float) ($luasSpraying * $tarifPilotSpray),
                'formula_key' => 'spraying',
                'tarif' => $tarifPilotSpray,
                'is_borongan' => true,
            ];
        }
        if ($luasSpreading > 0) {
            $premiPilotItems[] = [
                'label' => 'Premi Spreading (' . number_format($luasSpreading, 2, ',', '.') . ' Ha @ Rp ' . number_format($tarifPilotSpread, 0, ',', '.') . ')',
                'nominal' => (float) ($luasSpreading * $tarifPilotSpread),
                'formula_key' => 'spreading',
                'tarif' => $tarifPilotSpread,
                'is_borongan' => true,
            ];
        }
        if ($luasUmum > 0) {
            $premiPilotItems[] = [
                'label' => 'Premi (' . number_format($luasUmum, 2, ',', '.') . ' Ha @ Rp ' . number_format($tarifPilotUmum, 0, ',', '.') . ')',
                'nominal' => (float) ($luasUmum * $tarifPilotUmum),
                'formula_key' => 'umum',
                'tarif' => $tarifPilotUmum,
                'is_borongan' => true,
            ];
        }
        if ($premiPilotItems === []) {
            $premiPilotItems[] = [
                'label' => 'Premi (0,00 Ha @ Rp ' . number_format($premiPilotPerHa, 0, ',', '.') . ')',
                'nominal' => 0.0,
                'formula_key' => 'umum',
                'tarif' => $premiPilotPerHa,
                'is_borongan' => true,
            ];
        }
        $targetBonusHa = $tim && $tim->bonus_pilot_target_ha !== null ? (float) $tim->bonus_pilot_target_ha : 400.0;
        $nominalBonusCap = $tim && $tim->bonus_pilot_nominal !== null ? (float) $tim->bonus_pilot_nominal : 0.0;
        if ($nominalBonusCap > 0 && $totalLuasPremiKru > $targetBonusHa) {
            $premiPilotItems[] = [
                'label' => 'Bonus Capaian > ' . number_format($targetBonusHa, 0, ',', '.') . ' Ha',
                'nominal' => $nominalBonusCap,
                'formula_key' => 'bonus_capaian',
                'target_bonus_ha' => $targetBonusHa,
                'bonus_nominal' => $nominalBonusCap,
                'is_borongan' => true,
            ];
        }
        $nominalPremiPilot = (float) array_sum(array_column($premiPilotItems, 'nominal'));
        $labelPremiPilotRingkas = count($premiPilotItems) === 1
            ? $premiPilotItems[0]['label']
            : 'Premi Gabungan (' . number_format($totalLuasPremiKru, 2, ',', '.') . ' Ha)';

        // Upah / Premi Helper berdasarkan skema (Harian vs Per Hektar) & kategori aplikasi
        $labelMakanHelper = $helperDapatMakan
            ? ('Uang Makan (' . $hariKerjaHelper . ' Hari @ Rp ' . number_format($tarifMakanHelperPerHari, 0, ',', '.') . ')')
            : null;

        $premiHelperItems = [];
        if ($skemaHelper === Tim::SKEMA_HELPER_HARIAN) {
            $tarifHarianSpray = $tim ? $tim->tarifHelperHarianUntuk('spraying') : $tarifHelperPerHari;
            $tarifHarianSpread = $tim ? $tim->tarifHelperHarianUntuk('spreading') : $tarifHelperPerHari;

            $hariSpreading = 0;
            $hariSprayingHarian = 0;
            foreach ($kategoriPerTanggal as $cats) {
                if (! empty($cats['spreading'])) {
                    $hariSpreading++;
                } else {
                    $hariSprayingHarian++;
                }
            }

            if ($kategoriPerTanggal !== [] && $hariSpreading > 0 && abs($tarifHarianSpread - $tarifHarianSpray) > 0.01) {
                if ($hariSprayingHarian > 0) {
                    $premiHelperItems[] = [
                        'label' => 'Upah Harian Spraying (' . $hariSprayingHarian . ' Hari @ Rp ' . number_format($tarifHarianSpray, 0, ',', '.') . ')',
                        'nominal' => (float) ($hariSprayingHarian * $tarifHarianSpray),
                    ];
                }
                $premiHelperItems[] = [
                    'label' => 'Upah Harian Spreading (' . $hariSpreading . ' Hari @ Rp ' . number_format($tarifHarianSpread, 0, ',', '.') . ')',
                    'nominal' => (float) ($hariSpreading * $tarifHarianSpread),
                ];
            } else {
                $tarifEfektifHarian = ($kategoriPerTanggal !== [] && $hariSpreading > 0 && $hariSprayingHarian === 0)
                    ? $tarifHarianSpread
                    : $tarifHarianSpray;
                $premiHelperItems[] = [
                    'label' => 'Upah Harian (' . $hariKerjaHelper . ' Hari @ Rp ' . number_format($tarifEfektifHarian, 0, ',', '.') . ')',
                    'nominal' => (float) ($hariKerjaHelper * $tarifEfektifHarian),
                ];
            }
        } else {
            $tarifHelperSpray = $tim ? $tim->premiHelperUntuk('spraying') : $premiHelperPerHa;
            $tarifHelperSpread = $tim ? $tim->premiHelperUntuk('spreading') : $premiHelperPerHa;
            $tarifHelperUmum = $tim ? $tim->premiHelperUntuk('umum') : $premiHelperPerHa;

            if ($luasSpraying > 0) {
                $premiHelperItems[] = [
                    'label' => 'Premi Spraying (' . number_format($luasSpraying, 2, ',', '.') . ' Ha @ Rp ' . number_format($tarifHelperSpray, 0, ',', '.') . ')',
                    'nominal' => (float) ($luasSpraying * $tarifHelperSpray),
                    'formula_key' => 'spraying',
                    'tarif' => $tarifHelperSpray,
                    'is_borongan' => true,
                ];
            }
            if ($luasSpreading > 0) {
                $premiHelperItems[] = [
                    'label' => 'Premi Spreading (' . number_format($luasSpreading, 2, ',', '.') . ' Ha @ Rp ' . number_format($tarifHelperSpread, 0, ',', '.') . ')',
                    'nominal' => (float) ($luasSpreading * $tarifHelperSpread),
                    'formula_key' => 'spreading',
                    'tarif' => $tarifHelperSpread,
                    'is_borongan' => true,
                ];
            }
            if ($luasUmum > 0) {
                $premiHelperItems[] = [
                    'label' => 'Premi (' . number_format($luasUmum, 2, ',', '.') . ' Ha @ Rp ' . number_format($tarifHelperUmum, 0, ',', '.') . ')',
                    'nominal' => (float) ($luasUmum * $tarifHelperUmum),
                    'formula_key' => 'umum',
                    'tarif' => $tarifHelperUmum,
                    'is_borongan' => true,
                ];
            }
            if ($premiHelperItems === []) {
                $premiHelperItems[] = [
                    'label' => 'Premi (0,00 Ha @ Rp ' . number_format($premiHelperPerHa, 0, ',', '.') . ')',
                    'nominal' => 0.0,
                    'formula_key' => 'umum',
                    'tarif' => $premiHelperPerHa,
                    'is_borongan' => true,
                ];
            }
        }
        $upahHelperSatuan = (float) array_sum(array_column($premiHelperItems, 'nominal'));
        $labelUpahHelper = count($premiHelperItems) === 1
            ? $premiHelperItems[0]['label']
            : ($skemaHelper === Tim::SKEMA_HELPER_HARIAN
                ? 'Upah Harian Gabungan (' . $hariKerjaHelper . ' Hari)'
                : 'Premi Gabungan (' . number_format($totalLuasPremiKru, 2, ',', '.') . ' Ha)');

        // Pro-Rata Gaji Karyawan Baru (HK/30)
        $faktorProrataPilot = ($hkPilotProrata > 0 && $hkPilotProrata < 30) ? ($hkPilotProrata / 30.0) : 1.0;
        $gajiPokokPilotEfektif = round($gajiPokokPilot * $faktorProrataPilot);
        $uangMakanPilotEfektif = round($uangMakanPilot * $faktorProrataPilot);
        $suffixProrataPilot = $hkPilotProrata < 30 ? " (Pro-Rata {$hkPilotProrata}/30 HK)" : '';

        $faktorProrataCopilot = ($hkCopilotProrata > 0 && $hkCopilotProrata < 30) ? ($hkCopilotProrata / 30.0) : 1.0;
        $gajiPokokCopilotEfektif = round($gajiPokokCopilot * $faktorProrataCopilot);
        $uangMakanCopilotEfektif = round($uangMakanCopilot * $faktorProrataCopilot);
        $suffixProrataCopilot = $hkCopilotProrata < 30 ? " (Pro-Rata {$hkCopilotProrata}/30 HK)" : '';

        // Susun Slip Gaji Kru secara terpusat (single source of truth untuk Excel, PDF, & BAP)
        $buatSlip = function (
            string $jabatan,
            string $nama,
            ?string $pokokLabel,
            float $pokok,
            ?string $makanLabel,
            float $makan,
            string $premiLabel,
            float $premi,
            float $kasbon,
            float $ransum,
            bool $isAdmin = false,
            array $premiItems = [],
            float $minHasilLalu = 0.0,
            ?string $rekeningBank = null
        ): array {
            $kotor = $pokok + $makan + $premi;
            $potongan = $kasbon + $minHasilLalu + $ransum;
            $bersih = $kotor - $potongan;

            return [
                'jabatan' => $jabatan,
                'nama' => $nama,
                'rekening_bank' => $rekeningBank,
                'pokok_label' => $pokokLabel,
                'pokok' => $pokok,
                'makan_label' => $makanLabel,
                'makan' => $makan,
                'premi_label' => $premiLabel,
                'premi' => $premi,
                'premi_items' => $premiItems !== [] ? $premiItems : [['label' => $premiLabel, 'nominal' => $premi]],
                'pendapatan_kotor' => $kotor,
                'kasbon' => $kasbon,
                'min_hasil_lalu' => $minHasilLalu,
                'ransum' => $ransum,
                'total_potongan' => $potongan,
                'gaji_bersih' => $bersih,
                'gaji_dibayar' => max(0.0, $bersih),
                'is_admin' => $isAdmin,
            ];
        };

        $daftarSlipKru = [];
        $daftarSlipKru[] = $buatSlip(
            'PILOT DRONE',
            $namaPilot,
            'Gaji Pokok Pilot' . $suffixProrataPilot,
            $gajiPokokPilotEfektif,
            'Uang Makan Pilot Bulanan' . $suffixProrataPilot,
            $uangMakanPilotEfektif,
            $labelPremiPilotRingkas,
            $nominalPremiPilot,
            $kasbonPilot,
            $ransumPerKruMap['pilot'] ?? $ransumPerOrang,
            false,
            $premiPilotItems,
            $minHasilPilot,
            $cariRekeningKru($namaPilot)
        );

        if ($namaCopilot) {
            $daftarSlipKru[] = $buatSlip(
                'CO-PILOT DRONE',
                $namaCopilot,
                'Gaji Pokok Co-Pilot' . $suffixProrataCopilot,
                $gajiPokokCopilotEfektif,
                'Uang Makan Co-Pilot Bulanan' . $suffixProrataCopilot,
                $uangMakanCopilotEfektif,
                'Premi (' . number_format($totalLuasPremiKru, 2) . ' Ha @ Rp ' . number_format($premiCopilotPerHa, 0, ',', '.') . ')',
                $totalLuasPremiKru * $premiCopilotPerHa,
                $kasbonCopilot,
                $ransumPerKruMap['copilot'] ?? $ransumPerOrang,
                false,
                [[
                    'label' => 'Premi (' . number_format($totalLuasPremiKru, 2) . ' Ha @ Rp ' . number_format($premiCopilotPerHa, 0, ',', '.') . ')',
                    'nominal' => $totalLuasPremiKru * $premiCopilotPerHa,
                    'formula_key' => 'total_premi',
                    'tarif' => $premiCopilotPerHa,
                    'is_borongan' => true,
                ]],
                $minHasilCopilot,
                $cariRekeningKru($namaCopilot)
            );
        }

        $jumlahHelperAktif = count($daftarHelperAktif);
        foreach ($daftarHelperAktif as $idxHelper => $namaHelperItem) {
            $jabatanHelper = $jumlahHelperAktif === 1 ? 'HELPER LAPANGAN' : 'HELPER ' . ($idxHelper + 1);
            $daftarSlipKru[] = $buatSlip(
                $jabatanHelper,
                $namaHelperItem,
                $gajiPokokHelper > 0 ? 'Gaji Pokok Helper' : null,
                $gajiPokokHelper,
                $labelMakanHelper,
                $uangMakanHelper,
                $labelUpahHelper,
                $upahHelperSatuan,
                $kasbonPerHelper[$idxHelper] ?? 0.0,
                $ransumPerKruMap['helper_' . $idxHelper] ?? $ransumPerOrang,
                false,
                $premiHelperItems,
                $minHasilPerHelper[$idxHelper] ?? 0.0,
                $cariRekeningKru($namaHelperItem)
            );
        }

        if ($gajiPengurusKetek > 0) {
            $namaKetekSlip = $namaPengurusKetek !== '' ? $namaPengurusKetek : 'Pengurus Ketek';
            $daftarSlipKru[] = $buatSlip(
                'PENGURUS KETEK',
                $namaKetekSlip,
                'Gaji Pengurus Ketek Bulanan',
                $gajiPengurusKetek,
                null,
                0.0,
                'Tunjangan Tambahan Ketek',
                0.0,
                $kasbonKetek,
                0.0,
                false,
                [],
                $minHasilKetek,
                $cariRekeningKru($namaKetekSlip)
            );
        }

        $daftarSlipKru[] = $buatSlip(
            'ADMIN TIM LAPANGAN',
            'TIARA / ADM',
            'Honor Administrasi Tim Bulanan',
            $honorAdmTim,
            'Tunjangan Operasional',
            0.0,
            'Insentif Closing Laporan',
            0.0,
            0.0,
            0.0,
            true
        );

        $daftarKruRansum = array_values(array_map(fn (array $s) => [
            'jabatan' => $s['jabatan'],
            'nama' => $s['nama'],
            'potongan' => $s['ransum'],
        ], array_filter($daftarSlipKru, fn (array $s) => ! $s['is_admin'] && $s['jabatan'] !== 'PENGURUS KETEK')));

        // Gaji Bersih masing-masing kru (nilai slip dapat minus sebagai info utang, transfer kantor min. Rp 0)
        $gajiBersihPilot = $daftarSlipKru[0]['gaji_bersih'];
        $gajiBersihCopilot = $namaCopilot ? $daftarSlipKru[1]['gaji_bersih'] : 0.0;
        $offsetHelper = $namaCopilot ? 2 : 1;
        $gajiBersihHelper1 = isset($daftarHelperAktif[0]) ? $daftarSlipKru[$offsetHelper]['gaji_bersih'] : 0.0;
        $gajiBersihHelper2 = isset($daftarHelperAktif[1]) ? $daftarSlipKru[$offsetHelper + 1]['gaji_bersih'] : 0.0;
        $kasbonHelper1 = $kasbonPerHelper[0] ?? 0.0;
        $kasbonHelper2 = $kasbonPerHelper[1] ?? 0.0;

        $totalGajiTim = array_sum(array_column($daftarSlipKru, 'gaji_dibayar'));
        $totalGajiBersihSlip = array_sum(array_column($daftarSlipKru, 'gaji_bersih'));
        $totalDefisitGajiKru = array_sum(array_map(fn (array $s) => abs(min(0.0, $s['gaji_bersih'])), $daftarSlipKru));

        // Biaya Enterteint & Bonus Bos
        $biayaEnterteintPerHa = (float) ($tim?->biaya_enterteint_per_ha ?? 10000);
        $totalEnterteint = $totalLuasRealisasi * $biayaEnterteintPerHa;
        $tarifBonusBosPerHa = (float) ($tim?->tarif_bonus_bos_per_ha ?? 0);
        $totalBonusBos = $tarifBonusBosPerHa > 0 ? (float) ($totalLuasRealisasi * $tarifBonusBosPerHa) : 0.0;

        // Blok 1 & Blok 2 Resmi BAP
        $totalRincian = $totalOperasional + $totalSparepart + $totalKasbonKru + $totalLainLain + $totalBiayaKhusus;
        $totalPembayaran = $totalGajiTim + $totalEnterteint + $totalBonusBos + $totalRansumKantin + $totalRentalMobil + $totalRentalKetek + $totalUpahLangsir + $totalKlaimMapping;

        $totalPengeluaranBon = $totalRincian + $totalPembayaran + $totalBonPribadi;
        $profitBersihDrone = $hasilBersih80Persen - $totalPengeluaranBon;

        // Rolling Hutang Modal Unit (utamakan snapshot periode terkunci agar arsip bulan lama tidak berubah saat roll-over)
        $snapshotHutangPeriode = $tim
            ? PenutupanPeriode::where('tim_id', $tim->id)
                ->where('periode_bulan', $bulan)
                ->where('periode_tahun', $tahun)
                ->where('status', PenutupanPeriode::STATUS_TERKUNCI)
                ->whereNotNull('hutang_modal_awal')
                ->first()
            : null;

        $hutangModalAwal = $snapshotHutangPeriode !== null
            ? (float) $snapshotHutangPeriode->hutang_modal_awal
            : (float) ($tim?->hutang_modal_awal ?? 0);
        $bayarHutangModal = ($hutangModalAwal > 0 && $profitBersihDrone > 0)
            ? min($hutangModalAwal, $profitBersihDrone)
            : 0.0;
        $hutangModalAkhir = max(0.0, $hutangModalAwal - $bayarHutangModal);
        $sisaProfitSetelahHutang = $profitBersihDrone - $bayarHutangModal;

        // Skema Pembagian Profit Bersih (Profit Split mis. 50/25/25)
        $skemaProfitSplit = $tim?->skema_profit_split ?? Tim::SPLIT_STANDAR;
        $persenSplitOwner = $tim && $tim->persen_split_owner !== null ? (float) $tim->persen_split_owner : 100.0;
        $persenSplitPengelola = $tim && $tim->persen_split_pengelola !== null ? (float) $tim->persen_split_pengelola : 0.0;
        $persenSplitKasUnit = $tim && $tim->persen_split_kas_unit !== null ? (float) $tim->persen_split_kas_unit : 0.0;
        $basisProfitSplit = max(0.0, $sisaProfitSetelahHutang);
        $nominalSplitOwner = $skemaProfitSplit === Tim::SPLIT_CUSTOM ? ($basisProfitSplit * ($persenSplitOwner / 100.0)) : $sisaProfitSetelahHutang;
        $nominalSplitPengelola = $skemaProfitSplit === Tim::SPLIT_CUSTOM ? ($basisProfitSplit * ($persenSplitPengelola / 100.0)) : 0.0;
        $nominalSplitKasUnit = $skemaProfitSplit === Tim::SPLIT_CUSTOM ? ($basisProfitSplit * ($persenSplitKasUnit / 100.0)) : 0.0;

        return [
            'tim' => $tim,
            'bulan' => $bulan,
            'tahun' => $tahun,
            'distrikId' => $distrikId,
            'timId' => $timId,
            'droneId' => $droneId,
            'tanggalMulai' => $tanggalMulai,
            'tanggalSelesai' => $tanggalSelesai,
            'labelPeriode' => $labelPeriode,
            'daftarDetail' => $daftarDetail,
            'daftarBarisRealisasi' => $daftarBarisRealisasi,
            'daftarPengeluaran' => $daftarPengeluaran,
            'daftarKasbon' => $daftarKasbon,
            'daftarBbm' => $daftarBbm,
            'totalLuasSpk' => $totalLuasSpk,
            'totalLuasRealisasi' => $totalLuasRealisasi,
            'totalLuasMapping' => $totalLuasMapping,
            'totalNilaiPokok' => $totalNilaiPokok,
            'totalNilaiMapping' => $totalNilaiMapping,
            'totalKlaimMapping' => $totalKlaimMapping,
            'totalNilai' => $totalNilai,
            'adm5Persen' => $adm5Persen,
            'investor15Persen' => $investor15Persen,
            'hasilBersihPekerjaan' => $hasilBersihPekerjaan,
            'hasilBersih80Persen' => $hasilBersih80Persen,
            'persenAdm' => $persenAdm,
            'persenInvestor' => $persenInvestor,
            'persenBersihUnit' => $persenBersihUnit,
            'basisPremiKru' => $basisPremiKru,
            'helperDapatMakan' => $helperDapatMakan,
            'luasPremiPerKategori' => $luasPremiPerKategori,
            'totalOperasionalManual' => $totalOperasionalManual,
            'totalBiayaBbm' => $totalBiayaBbm,
            'totalOperasional' => $totalOperasional,
            'totalSparepart' => $totalSparepart,
            'totalRansumKantin' => $totalRansumKantin,
            'totalRentalMobil' => $totalRentalMobil,
            'totalRentalKetek' => $totalRentalKetek,
            'totalUpahLangsir' => $totalUpahLangsir,
            'totalBonPribadi' => $totalBonPribadi,
            'totalLainLain' => $totalLainLain,
            'totalAngsuranMobil' => $totalAngsuranMobil,
            'totalAset' => $totalAset,
            'totalMaintenance' => $totalMaintenance,
            'totalUjroh' => $totalUjroh,
            'totalBiayaKhusus' => $totalBiayaKhusus,
            'totalKasbonKru' => $totalKasbonKru,
            'totalMinHasilLalu' => $totalMinHasilLalu,
            'totalPengeluaranBon' => $totalPengeluaranBon,
            'profitBersihDrone' => $profitBersihDrone,
            'hutangModalAwal' => $hutangModalAwal,
            'bayarHutangModal' => $bayarHutangModal,
            'hutangModalAkhir' => $hutangModalAkhir,
            'sisaProfitSetelahHutang' => $sisaProfitSetelahHutang,
            'skemaProfitSplit' => $skemaProfitSplit,
            'persenSplitOwner' => $persenSplitOwner,
            'persenSplitPengelola' => $persenSplitPengelola,
            'persenSplitKasUnit' => $persenSplitKasUnit,
            'nominalSplitOwner' => $nominalSplitOwner,
            'nominalSplitPengelola' => $nominalSplitPengelola,
            'nominalSplitKasUnit' => $nominalSplitKasUnit,
            'namaPilot' => $namaPilot,
            'namaCopilot' => $namaCopilot,
            'namaPengurusKetek' => $namaPengurusKetek,
            'gajiPengurusKetek' => $gajiPengurusKetek,
            'namaHelper1' => $namaHelper1,
            'namaHelper2' => $namaHelper2,
            'daftarHelperAktif' => $daftarHelperAktif,
            'daftarSlipKru' => $daftarSlipKru,
            'daftarKruRansum' => $daftarKruRansum,
            'kasbonResolvedOwners' => $kasbonResolvedOwners,
            'ransumResolvedTargets' => $ransumResolvedTargets,
            'rekapVendorKantin' => $rekapVendorKantin,
            'adaKantinKhusus' => $adaKantinKhusus,
            'direktoriBankKru' => $direktoriBankKru,
            'jumlahKruRansum' => $jumlahKruRansum,
            'gajiPokokCopilot' => $gajiPokokCopilot,
            'uangMakanCopilot' => $uangMakanCopilot,
            'premiCopilotPerHa' => $premiCopilotPerHa,
            'gajiBersihCopilot' => $gajiBersihCopilot,
            'kasbonCopilot' => $kasbonCopilot,
            'sisaPiutangBulanLalu' => $sisaPiutangBulanLalu,
            'hariKerjaHelper' => $hariKerjaHelper,
            'premiPilotPerHa' => $premiPilotPerHa,
            'premiHelperPerHa' => $premiHelperPerHa,
            'gajiPokokPilot' => $gajiPokokPilot,
            'gajiPokokHelper' => $gajiPokokHelper,
            'uangMakanPilot' => $uangMakanPilot,
            'tarifMakanHelperPerHari' => $tarifMakanHelperPerHari,
            'uangMakanHelper' => $uangMakanHelper,
            'honorAdmTim' => $honorAdmTim,
            'kasbonPilot' => $kasbonPilot,
            'kasbonHelper1' => $kasbonHelper1,
            'kasbonHelper2' => $kasbonHelper2,
            'ransumPerOrang' => $ransumPerOrang,
            'gajiBersihPilot' => $gajiBersihPilot,
            'gajiBersihHelper1' => $gajiBersihHelper1,
            'gajiBersihHelper2' => $gajiBersihHelper2,
            'totalGajiTim' => $totalGajiTim,
            'totalGajiBersihSlip' => $totalGajiBersihSlip,
            'totalDefisitGajiKru' => $totalDefisitGajiKru,
            'biayaEnterteintPerHa' => $biayaEnterteintPerHa,
            'totalEnterteint' => $totalEnterteint,
            'tarifBonusBosPerHa' => $tarifBonusBosPerHa,
            'totalBonusBos' => $totalBonusBos,
            'totalRincian' => $totalRincian,
            'totalPembayaran' => $totalPembayaran,
            'tampilkanHarga' => $tampilkanHarga,
        ];
    }

    /**
     * Buat berkas Excel rekapitulasi lengkap 7-Sheet dengan tampilan rapi, jelas, dan bergaris kisi (gridlines).
     *
     * @return array{ekspor: EksporLaporan, path: string, nama: string, baris: int}
     */
    public function buatRekapitulasi(
        int $bulan,
        int $tahun,
        ?int $distrikId = null,
        ?int $timId = null,
        ?string $tanggalMulai = null,
        ?string $tanggalSelesai = null,
        bool $tampilkanHarga = true,
        ?int $droneId = null
    ): array {
        $d = $this->siapkanDataRekapitulasi(
            $bulan,
            $tahun,
            $distrikId,
            $timId,
            $tanggalMulai,
            $tanggalSelesai,
            $tampilkanHarga,
            $droneId
        );

        $spreadsheet = new Spreadsheet();

        // Styling Global Standar Perusahaan
        $spreadsheet->getDefaultStyle()->getFont()->setName('Segoe UI')->setSize(10);
        $spreadsheet->getDefaultStyle()->getAlignment()->setVertical(Alignment::VERTICAL_CENTER);

        if ($tampilkanHarga) {
            // Alokasi 8 sheet dasar (plus sheet kondisional 'Hutang Modal' jika unit memiliki saldo hutang modal):
            // Cover -> Rekap Profit & Bon -> Lampiran Realisasi -> [Hutang Modal] -> Slip Gaji -> Rincian Operasional -> Ransum & Kantin -> BAP Pembayaran -> Pengajuan Transfer
            $sheetCover = $spreadsheet->getActiveSheet();
            $sheetCover->setTitle('Cover');

            $sheetProfit = $spreadsheet->createSheet();
            $sheetProfit->setTitle('Rekap Profit & Bon');

            $sheetRealisasi = $spreadsheet->createSheet();
            $sheetRealisasi->setTitle('Lampiran Realisasi');

            $adaHutangModal = ((float) ($d['hutangModalAwal'] ?? 0)) > 0;
            $sheetHutangModal = null;
            if ($adaHutangModal) {
                $sheetHutangModal = $spreadsheet->createSheet();
                $sheetHutangModal->setTitle('Hutang Modal');
            }

            $sheetGaji = $spreadsheet->createSheet();
            $sheetGaji->setTitle('Slip Gaji');

            $sheetOperasional = $spreadsheet->createSheet();
            $sheetOperasional->setTitle('Rincian Operasional');

            $sheetRansum = $spreadsheet->createSheet();
            $sheetRansum->setTitle('Ransum & Kantin');

            $sheetBap = $spreadsheet->createSheet();
            $sheetBap->setTitle('BAP Pembayaran');

            $sheetPengajuan = $spreadsheet->createSheet();
            $sheetPengajuan->setTitle('Pengajuan Transfer');

            // Susun sheet sumber detail lebih dulu (Realisasi, Ops, Ransum) lalu Slip Gaji agar seluruh formula berantai eksak
            $coordsRealisasi = $this->susunSheetRealisasi($sheetRealisasi, $d['daftarBarisRealisasi'], $d['labelPeriode'], true, $d['totalLuasSpk'], $d['totalLuasRealisasi'], $d['totalNilai'], $d['adm5Persen'], $d['investor15Persen'], $d['hasilBersih80Persen'], $d['tim'], $d['persenInvestor'], $d['persenBersihUnit'], $d['persenAdm'], $d['totalNilaiMapping']);
            $coordsOps = $this->susunSheetRincianOperasional($sheetOperasional, $d['tim'], $d['labelPeriode'], $d['daftarPengeluaran'], $d['daftarKasbon'], $d['daftarBbm'], $d['kasbonResolvedOwners'] ?? []);
            $coordsRansum = $this->susunSheetRansumKantin($sheetRansum, $d['tim'], $d['labelPeriode'], $d['daftarPengeluaran'], $d['daftarKruRansum'], $d['jumlahKruRansum'], $d['rekapVendorKantin'] ?? [], $d['ransumResolvedTargets'] ?? []);
            $coordsGaji = $this->susunSheetSlipGaji($sheetGaji, $d['tim'], $d['labelPeriode'], $d['daftarSlipKru'], $d['jumlahKruRansum'], $d['totalGajiTim'], $d['totalDefisitGajiKru'], (bool) ($d['adaKantinKhusus'] ?? false), $coordsRealisasi, $coordsOps, $coordsRansum, (string) ($d['basisPremiKru'] ?? Tim::BASIS_PREMI_REALISASI), max(1, count($d['daftarHelperAktif'] ?? [])));

            $coordsProfit = $this->susunSheetRekapProfit($sheetProfit, $d['tim'], $d['labelPeriode'], $d['totalLuasRealisasi'], $d['totalNilai'], $d['adm5Persen'], $d['investor15Persen'], $d['hasilBersih80Persen'], $d['totalOperasional'], $d['totalSparepart'], $d['totalGajiTim'], $d['totalKasbonKru'], $d['totalRansumKantin'], $d['totalRentalMobil'], $d['totalRentalKetek'], $d['totalUpahLangsir'], $d['totalEnterteint'], $d['totalBonPribadi'], $d['totalPengeluaranBon'], $d['profitBersihDrone'], $d['sisaPiutangBulanLalu'], $d['persenInvestor'], $d['persenBersihUnit'], $d['totalLainLain'], $d['persenAdm'], $d['totalNilaiPokok'], $d['totalNilaiMapping'], $d['totalKlaimMapping'], $d['totalLuasSpk'], $d, $coordsRealisasi, $coordsGaji, $coordsOps, $coordsRansum);
            if ($sheetHutangModal !== null) {
                $this->susunSheetHutangModal($sheetHutangModal, $d, $coordsProfit);
            }
            $this->susunSheetCover($sheetCover, $d['tim'], $d['labelPeriode'], $d['totalLuasSpk'], $d['totalLuasRealisasi'], $d['totalNilai'], $d['hasilBersih80Persen'], $d['namaPilot'], $d['namaHelper1'], $d['namaHelper2'], $d['namaCopilot'], $d['persenBersihUnit'], $coordsRealisasi, $coordsProfit);
            $this->susunSheetBapPembayaran($sheetBap, $d['tim'], $d['labelPeriode'], $d['hasilBersih80Persen'], $d['totalOperasional'], $d['totalSparepart'], $d['totalKasbonKru'], $d['totalLainLain'], $d['daftarSlipKru'], $d['totalGajiTim'], $d['totalEnterteint'], $d['totalRansumKantin'], $d['totalRentalMobil'], $d['totalRentalKetek'], $d['totalUpahLangsir'], $d['totalBonPribadi'], $d['profitBersihDrone'], $d['persenBersihUnit'], $d['totalKlaimMapping'], $d, $coordsProfit, $coordsGaji);
            $this->susunSheetPengajuanTransfer($sheetPengajuan, $d, $coordsGaji, $coordsRansum, $coordsProfit);

            $spreadsheet->setActiveSheetIndex(0);
        } else {
            // Mode Tanpa Harga: Sheet Ringkas Rekap Realisasi Non-Harga
            $sheetRealisasi = $spreadsheet->getActiveSheet();
            $sheetRealisasi->setTitle('Rekap ' . ($tanggalMulai ? 'Kustom' : $bulan . '-' . $tahun));
            $this->susunSheetRealisasi($sheetRealisasi, $d['daftarBarisRealisasi'], $d['labelPeriode'], false, $d['totalLuasSpk'], $d['totalLuasRealisasi'], 0, 0, 0, 0, $d['tim'], $d['persenInvestor'], $d['persenBersihUnit'], $d['persenAdm'], 0.0);
        }

        // Simpan File Excel ke Storage
        $unitDroneSlug = $d['tim']?->drone?->nomor_drone ? preg_replace('/[^A-Za-z0-9_-]/', '_', $d['tim']->drone->nomor_drone) : 'SEMUA_UNIT';
        $namaBulanTeks = Carbon::create(2026, $bulan, 1)->translatedFormat('F');
        $folderPath = 'ekspor/' . $tahun;
        $baseNama = sprintf('Laporan_Operasional_Drone_%s_%s_%04d', $unitDroneSlug, $namaBulanTeks, $tahun);
        $namaBerkas = $baseNama . '.xlsx';
        $simpanRelatif = $folderPath . '/' . $namaBerkas;
        $simpanAbsolut = storage_path('app/public/' . $simpanRelatif);

        if (file_exists($simpanAbsolut)) {
            $namaBerkas = sprintf('%s_(%s).xlsx', $baseNama, now()->format('H.i'));
            $simpanRelatif = $folderPath . '/' . $namaBerkas;
            $simpanAbsolut = storage_path('app/public/' . $simpanRelatif);
        }

        if (! is_dir(dirname($simpanAbsolut))) {
            mkdir(dirname($simpanAbsolut), 0755, true);
        }

        $writer = new Xlsx($spreadsheet);
        $writer->save($simpanAbsolut);

        // Catat ke tabel `ekspor_laporan`
        $ekspor = EksporLaporan::create([
            'nama_berkas' => $namaBerkas,
            'periode_bulan' => $bulan,
            'periode_tahun' => $tahun,
            'tanggal_mulai' => $tanggalMulai,
            'tanggal_selesai' => $tanggalSelesai,
            'diekspor_oleh' => Auth::id() ?? 1,
            'waktu_ekspor' => now(),
            'jumlah_baris' => $d['daftarDetail']->count(),
            'lokasi_berkas' => $simpanRelatif,
            'opsi_harga' => $tampilkanHarga,
            'tim_id' => $d['timId'] ?? $d['tim']?->id,
            'drone_id' => $d['droneId'] ?? $d['tim']?->drone_id,
            'distrik_id' => $d['distrikId'] ?? $d['tim']?->distrik_id,
        ]);

        $this->aktivitas->catat(
            'Ekspor Laporan Excel 7-Sheet',
            $ekspor,
            "Berkas: {$namaBerkas}, Baris Realisasi: {$d['daftarDetail']->count()}, Periode: {$d['labelPeriode']}"
        );

        return [
            'ekspor' => $ekspor,
            'path' => $simpanAbsolut,
            'nama' => $namaBerkas,
            'baris' => $d['daftarDetail']->count(),
        ];
    }

    /**
     * Buat berkas PDF rekapitulasi resmi 7-Sheet dengan tata letak dokumen cetak A4 landscape profesional.
     *
     * @return array{ekspor: ?EksporLaporan, path: string, nama: string, baris: int}
     */
    public function buatPdfRekapitulasi(
        int $bulan,
        int $tahun,
        ?int $distrikId = null,
        ?int $timId = null,
        ?string $tanggalMulai = null,
        ?string $tanggalSelesai = null,
        bool $tampilkanHarga = true,
        ?int $droneId = null,
        bool $catatRiwayat = true
    ): array {
        $d = $this->siapkanDataRekapitulasi(
            $bulan,
            $tahun,
            $distrikId,
            $timId,
            $tanggalMulai,
            $tanggalSelesai,
            $tampilkanHarga,
            $droneId
        );

        $unitDroneSlug = $d['tim']?->drone?->nomor_drone ? preg_replace('/[^A-Za-z0-9_-]/', '_', $d['tim']->drone->nomor_drone) : 'SEMUA_UNIT';
        $namaBulanTeks = Carbon::create(2026, $bulan, 1)->translatedFormat('F');
        $folderPath = 'ekspor/' . $tahun;
        $baseNama = sprintf('Laporan_Operasional_Drone_%s_%s_%04d', $unitDroneSlug, $namaBulanTeks, $tahun);
        $namaBerkas = $baseNama . '.pdf';
        $simpanRelatif = $folderPath . '/' . $namaBerkas;
        $simpanAbsolut = storage_path('app/public/' . $simpanRelatif);

        if (file_exists($simpanAbsolut)) {
            $namaBerkas = sprintf('%s_(%s).pdf', $baseNama, now()->format('H.i'));
            $simpanRelatif = $folderPath . '/' . $namaBerkas;
            $simpanAbsolut = storage_path('app/public/' . $simpanRelatif);
        }

        if (! is_dir(dirname($simpanAbsolut))) {
            mkdir(dirname($simpanAbsolut), 0755, true);
        }

        $pdf = Pdf::loadView('ekspor.pdf', $d)
            ->setPaper('a4', 'landscape')
            ->setOption([
                'isHtml5ParserEnabled' => true,
                'isRemoteEnabled' => true,
                'defaultFont' => 'DejaVu Sans',
            ]);

        $pdf->save($simpanAbsolut);

        $ekspor = null;
        if ($catatRiwayat) {
            // Catat ke tabel `ekspor_laporan`
            $ekspor = EksporLaporan::create([
                'nama_berkas' => $namaBerkas,
                'periode_bulan' => $bulan,
                'periode_tahun' => $tahun,
                'tanggal_mulai' => $tanggalMulai,
                'tanggal_selesai' => $tanggalSelesai,
                'diekspor_oleh' => Auth::id() ?? 1,
                'waktu_ekspor' => now(),
                'jumlah_baris' => $d['daftarDetail']->count(),
                'lokasi_berkas' => $simpanRelatif,
                'opsi_harga' => $tampilkanHarga,
                'tim_id' => $d['timId'] ?? $d['tim']?->id,
                'drone_id' => $d['droneId'] ?? $d['tim']?->drone_id,
                'distrik_id' => $d['distrikId'] ?? $d['tim']?->distrik_id,
            ]);

            $this->aktivitas->catat(
                'Ekspor Laporan PDF 7-Sheet',
                $ekspor,
                "Berkas: {$namaBerkas}, Baris Realisasi: {$d['daftarDetail']->count()}, Periode: {$d['labelPeriode']}"
            );
        }

        return [
            'ekspor' => $ekspor,
            'path' => $simpanAbsolut,
            'nama' => $namaBerkas,
            'baris' => $d['daftarDetail']->count(),
        ];
    }

    /**
     * SHEET 1: Cover Laporan Resmi & Lembar Pengesahan.
     */
    private function susunSheetCover(
        Worksheet $sheet,
        ?Tim $tim,
        string $periode,
        float $luasSpk,
        float $luasRealisasi,
        float $nilaiKotor,
        float $nilaiBersih,
        string $pilot,
        string $helper1,
        string $helper2,
        ?string $copilot = null,
        float $persenBersihUnit = 80.0,
        array $coordsRealisasi = [],
        array $coordsProfit = []
    ): void {
        $sheet->setShowGridLines(true);
        $sheet->getPageSetup()->setOrientation(PageSetup::ORIENTATION_PORTRAIT);
        $sheet->getPageSetup()->setFitToWidth(1)->setFitToHeight(0);

        $sheet->mergeCells('B2:F2');
        $sheet->setCellValue('B2', 'PT. PANLIBATA ANDALAS BERTUAH / DRONE BERTUAH');
        $sheet->getStyle('B2')->getFont()->setBold(true)->setSize(15)->setColor(new Color('0F3D2F'));
        $sheet->getStyle('B2')->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);

        $sheet->mergeCells('B3:F3');
        $sheet->setCellValue('B3', 'LAPORAN PENGERJAAN & KEUANGAN UNIT DRONE');
        $sheet->getStyle('B3')->getFont()->setBold(true)->setSize(12)->setColor(new Color('1E3A8A'));
        $sheet->getStyle('B3')->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);

        $sheet->mergeCells('B4:F4');
        $sheet->setCellValue('B4', 'PERIODE: ' . $periode . ' — DOKUMEN CLOSING RESMI');
        $sheet->getStyle('B4')->getFont()->setSize(10)->setColor(new Color('4B5563'))->setBold(true);
        $sheet->getStyle('B4')->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);

        // Box Informasi Unit Drone
        $unitLabel = ($tim?->drone?->nomor_drone ?? 'DRONE OPERASIONAL') . (!empty($tim?->drone?->nama_drone) ? ' · ' . $tim->drone->nama_drone : '') . ' (' . ($tim?->drone?->tipe_drone ?? 'DJI Agras T50') . ')';
        $sheet->mergeCells('B6:F6');
        $sheet->setCellValue('B6', 'INFORMASI UNIT & TIM OPERASIONAL LAPANGAN');
        $sheet->getStyle('B6')->getFont()->setBold(true)->setSize(11)->setColor(new Color('FFFFFF'));
        $sheet->getStyle('B6')->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB('FF0F3D2F');
        $sheet->getStyle('B6')->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $sheet->getRowDimension(6)->setRowHeight(26);

        $infoRows = [
            ['Unit Drone & Tipe', $unitLabel, 'FF0F3D2F'],
            ['Nama Tim Lapangan', $tim?->nama_tim ?? 'Tim Lapangan', null],
            ['Pilot Utama', $pilot, null],
        ];

        if ($copilot) {
            $infoRows[] = ['Co-Pilot / Kru Drone', $copilot, null];
            $infoRows[] = ['Helper Lapangan', $helper1, null];
        } else {
            $infoRows[] = ['Helper Lapangan', $helper1 . ($helper2 && $helper2 !== 'Helper 2' ? ' & ' . $helper2 : ''), null];
        }

        $infoRows[] = [
            'Total Target Luasan SPK',
            ! empty($coordsRealisasi['cellLuasSpk']) ? "='Lampiran Realisasi'!{$coordsRealisasi['cellLuasSpk']}" : $luasSpk,
            null,
            '#,##0.00" Ha"',
        ];
        $infoRows[] = [
            'Total Realisasi Aktual Selesai',
            ! empty($coordsRealisasi['cellLuasRealisasi']) ? "='Lampiran Realisasi'!{$coordsRealisasi['cellLuasRealisasi']}" : $luasRealisasi,
            'FF059669',
            '#,##0.00" Ha"',
        ];
        $infoRows[] = [
            'Nilai Hasil Kotor (Gross Revenue)',
            ! empty($coordsRealisasi['cellTotalNilai']) ? "='Lampiran Realisasi'!{$coordsRealisasi['cellTotalNilai']}" : $nilaiKotor,
            null,
            '"Rp "#,##0',
        ];
        $infoRows[] = [
            'Hasil Bersih Unit Operasional (' . round($persenBersihUnit) . '%)',
            ! empty($coordsProfit['cellHasilBersih']) ? "='Rekap Profit & Bon'!{$coordsProfit['cellHasilBersih']}" : $nilaiBersih,
            'FF065F46',
            '"Rp "#,##0',
        ];

        $r = 7;
        foreach ($infoRows as $idx => $row) {
            $sheet->mergeCells("B{$r}:C{$r}");
            $sheet->setCellValue("B{$r}", $row[0]);
            $sheet->getStyle("B{$r}")->getFont()->setBold(true);

            $sheet->mergeCells("D{$r}:F{$r}");
            $sheet->setCellValue("D{$r}", $row[1]);
            if (isset($row[3])) {
                $sheet->getStyle("D{$r}")->getNumberFormat()->setFormatCode($row[3]);
                $sheet->getStyle("D{$r}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_LEFT);
            }

            if ($row[2] !== null) {
                $sheet->getStyle("D{$r}")->getFont()->setBold(true)->setColor(new Color($row[2]));
            }

            $bg = $idx % 2 === 1 ? 'FFF8FAFC' : 'FFFFFFFF';
            if ($idx === 7) {
                $bg = 'FFD1FAE5'; // Highlight 80% bersih
            }
            $sheet->getStyle("B{$r}:F{$r}")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB($bg);
            $sheet->getStyle("B{$r}:F{$r}")->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN)->setColor(new Color('CBD5E1'));
            $sheet->getRowDimension($r)->setRowHeight(22);
            $r++;
        }

        // Box Lembar Pengesahan
        $barisTtd = $r + 2;
        $sheet->mergeCells("B{$barisTtd}:F{$barisTtd}");
        $sheet->setCellValue("B{$barisTtd}", 'LEMBAR PENGESAHAN LAPORAN CLOSING BULANAN');
        $sheet->getStyle("B{$barisTtd}")->getFont()->setBold(true)->setSize(11)->setColor(new Color('0F3D2F'));
        $sheet->getStyle("B{$barisTtd}")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB('FFF1F5F9');
        $sheet->getStyle("B{$barisTtd}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $sheet->getStyle("B{$barisTtd}:F{$barisTtd}")->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN)->setColor(new Color('CBD5E1'));
        $sheet->getRowDimension($barisTtd)->setRowHeight(24);

        $barisLabel = $barisTtd + 2;
        $sheet->mergeCells("B{$barisLabel}:C{$barisLabel}");
        $sheet->setCellValue("B{$barisLabel}", 'Dibuat Oleh:');
        $sheet->setCellValue("D{$barisLabel}", 'Diperiksa Oleh:');
        $sheet->mergeCells("E{$barisLabel}:F{$barisLabel}");
        $sheet->setCellValue("E{$barisLabel}", 'Disetujui Oleh:');
        $sheet->getStyle("B{$barisLabel}:F{$barisLabel}")->getFont()->setBold(true)->setColor(new Color('64748B'));
        $sheet->getStyle("B{$barisLabel}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $sheet->getStyle("D{$barisLabel}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $sheet->getStyle("E{$barisLabel}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);

        $namaOwner = trim((string) ($tim?->drone?->nama_pemilik ?? '')) ?: 'Pemilik Unit';
        $barisNama = $barisLabel + 5;
        $sheet->mergeCells("B{$barisNama}:C{$barisNama}");
        $sheet->setCellValue("B{$barisNama}", '( Admin Finance / Tiara )');
        $sheet->setCellValue("D{$barisNama}", 'Icuk Harma');
        $sheet->mergeCells("E{$barisNama}:F{$barisNama}");
        $sheet->setCellValue("E{$barisNama}", $namaOwner);
        $sheet->getStyle("B{$barisNama}:F{$barisNama}")->getFont()->setBold(true);
        $sheet->getStyle("B{$barisNama}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $sheet->getStyle("D{$barisNama}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $sheet->getStyle("E{$barisNama}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);

        $barisJab = $barisNama + 1;
        $sheet->mergeCells("B{$barisJab}:C{$barisJab}");
        $sheet->setCellValue("B{$barisJab}", 'Admin & Keuangan');
        $sheet->setCellValue("D{$barisJab}", 'Head of Operations');
        $sheet->mergeCells("E{$barisJab}:F{$barisJab}");
        $sheet->setCellValue("E{$barisJab}", 'Owner / Direktur Utama');
        $sheet->getStyle("B{$barisJab}:F{$barisJab}")->getFont()->setSize(9)->setColor(new Color('64748B'));
        $sheet->getStyle("B{$barisJab}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $sheet->getStyle("D{$barisJab}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $sheet->getStyle("E{$barisJab}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);

        // Lebar kolom terukur rapi
        $sheet->getColumnDimension('A')->setWidth(5);
        $sheet->getColumnDimension('B')->setWidth(26);
        $sheet->getColumnDimension('C')->setWidth(8);
        $sheet->getColumnDimension('D')->setWidth(24);
        $sheet->getColumnDimension('E')->setWidth(14);
        $sheet->getColumnDimension('F')->setWidth(22);
    }

    /**
     * SHEET 2: Rekap Profit & Bon.
     * Menggunakan 4 kolom murni (tanpa merge data) agar tabel sejajar rapi, mudah dihitung, dan jelas terbaca.
     */
    private function susunSheetRekapProfit(
        Worksheet $sheet,
        ?Tim $tim,
        string $periode,
        float $luasRealisasi,
        float $nilaiKotor,
        float $adm5Persen,
        float $investor15Persen,
        float $hasilBersih80Persen,
        float $operasional,
        float $sparepart,
        float $gajiTim,
        float $kasbonKru,
        float $ransumKantin,
        float $rentalMobil,
        float $rentalKetek,
        float $upahLangsir,
        float $enterteint,
        float $bonPribadi,
        float $totalPengeluaranBon,
        float $profitBersih,
        float $sisaPiutangBulanLalu = 0.0,
        float $persenInvestor = 15.0,
        float $persenBersihUnit = 80.0,
        float $lainLain = 0.0,
        float $persenAdm = 5.0,
        float $nilaiPokok = 0.0,
        float $nilaiMapping = 0.0,
        float $klaimMapping = 0.0,
        float $luasSpk = 0.0,
        array $ekstra = [],
        array $coordsRealisasi = [],
        array $coordsGaji = [],
        array $coordsOps = [],
        array $coordsRansum = []
    ): array {
        $sheet->setShowGridLines(true);
        $sheet->getPageSetup()->setFitToWidth(1)->setFitToHeight(0);

        $unitLabel = ($tim?->drone?->nomor_drone ?? 'DRONE OPERASIONAL') . (!empty($tim?->drone?->nama_drone) ? ' · ' . $tim->drone->nama_drone : '') . ' - ' . ($tim?->drone?->tipe_drone ?? 'T50');

        $sheet->mergeCells('A1:D1');
        $sheet->setCellValue('A1', 'REKAPITULASI HASIL, OPERASIONAL & PROFIT UNIT DRONE');
        $sheet->getStyle('A1')->getFont()->setBold(true)->setSize(14)->setColor(new Color('0B2E24'));

        $sheet->mergeCells('A2:D2');
        $sheet->setCellValue('A2', 'UNIT: ' . $unitLabel . ' | PERIODE: ' . $periode);
        $sheet->getStyle('A2')->getFont()->setSize(10)->setColor(new Color('5B6C64'))->setBold(true);

        // Bagian A: HASIL PEKERJAAN (Baris A5:A9 tetap presisi untuk integritas rekap)
        $sheet->mergeCells('A4:D4');
        $sheet->setCellValue('A4', 'A. PENDAPATAN & BAGI HASIL PEKERJAAN');
        $sheet->getStyle('A4')->getFont()->setBold(true)->setSize(11)->setColor(new Color('FFFFFF'));
        $sheet->getStyle('A4')->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB('FF0F3D2F');
        $sheet->getRowDimension(4)->setRowHeight(25);

        $pendapatanDasar = $nilaiPokok > 0 || $nilaiMapping > 0 ? $nilaiPokok : $nilaiKotor;
        $ketPendapatan = $nilaiMapping > 0
            ? 'Gross Tagih: Rp ' . number_format($nilaiKotor, 0, ',', '.') . ' (Mapping +Rp ' . number_format($nilaiMapping, 0, ',', '.') . ')'
            : '100% Kontrak Tagih SPK';
        $ketBersih = $nilaiMapping > 0
            ? 'Termasuk Jasa Mapping +Rp ' . number_format($nilaiMapping, 0, ',', '.') . ' (Di Luar Potongan)'
            : 'Hak Bersih Unit Drone';

        $valLuasA = ! empty($coordsRealisasi)
            ? ($luasSpk > 0 ? "='Lampiran Realisasi'!{$coordsRealisasi['cellLuasSpk']}" : "='Lampiran Realisasi'!{$coordsRealisasi['cellLuasRealisasi']}")
            : ($luasSpk > 0 ? $luasSpk : $luasRealisasi);
        $hasCellMapping = ! empty($coordsRealisasi['cellTotalMapping']);
        $valPokokA = ! empty($coordsRealisasi['cellTotalNilai'])
            ? ($nilaiMapping > 0 && $hasCellMapping
                ? "='Lampiran Realisasi'!{$coordsRealisasi['cellTotalNilai']}-'Lampiran Realisasi'!{$coordsRealisasi['cellTotalMapping']}"
                : "='Lampiran Realisasi'!{$coordsRealisasi['cellTotalNilai']}")
            : $pendapatanDasar;
        $valAdmA = "=-B6*({$persenAdm}/100)";
        $valInvA = "=-B6*({$persenInvestor}/100)";
        $valBersihA = $nilaiMapping > 0
            ? ($hasCellMapping ? "=SUM(B6:B8)+'Lampiran Realisasi'!{$coordsRealisasi['cellTotalMapping']}" : "=B6+B7+B8+{$nilaiMapping}")
            : '=SUM(B6:B8)';

        $rowsPendapatan = [
            ['Total Luasan Realisasi (' . number_format($luasRealisasi, 2) . ' Ha) | Tagih SPK', $valLuasA, 'Ha', 'Disetujui Pemeriksa'],
            ['Pendapatan Pokok Pekerjaan (Tagih SPK)', $valPokokA, 'Rp', $ketPendapatan],
            ['Potongan Administrasi & Pajak (ADM ' . round($persenAdm) . '%)', $valAdmA, 'Rp', 'Biaya Kantor Panlibata'],
            ['Bagi Hasil Pemilik Modal / Investor (' . round($persenInvestor) . '%)', $valInvA, 'Rp', 'Bagi Hasil Investor Unit'],
            ['HASIL BERSIH UNIT OPERASIONAL (' . round($persenBersihUnit) . '%)', $valBersihA, 'Rp', $ketBersih],
        ];

        $r = 5;
        foreach ($rowsPendapatan as $idx => $item) {
            $sheet->setCellValue("A{$r}", $item[0]);
            $sheet->setCellValue("B{$r}", $item[1]);
            $sheet->setCellValue("C{$r}", $item[2]);
            $sheet->setCellValue("D{$r}", $item[3]);

            $sheet->getStyle("B{$r}")->getNumberFormat()->setFormatCode($item[2] === 'Ha' ? '#,##0.00' : '#,##0');
            $sheet->getStyle("C{$r}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);

            if ($idx === 4) {
                $sheet->getStyle("A{$r}:D{$r}")->getFont()->setBold(true)->setColor(new Color('065F46'));
                $sheet->getStyle("A{$r}:D{$r}")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB('FFD1FAE5');
            } else {
                $bg = $idx % 2 === 1 ? 'FFF8FAFC' : 'FFFFFFFF';
                $sheet->getStyle("A{$r}:D{$r}")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB($bg);
            }
            $sheet->getStyle("A{$r}:D{$r}")->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN)->setColor(new Color('CBD5E1'));
            $sheet->getRowDimension($r)->setRowHeight(22);
            $r++;
        }

        // Bagian B: BIAYA & BON OPERASIONAL
        $r++;
        $sheet->mergeCells("A{$r}:D{$r}");
        $sheet->setCellValue("A{$r}", 'B. PENGELUARAN & BON OPERASIONAL UNIT (BULAN BERJALAN)');
        $sheet->getStyle("A{$r}")->getFont()->setBold(true)->setSize(11)->setColor(new Color('FFFFFF'));
        $sheet->getStyle("A{$r}")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB('FF1E3A8A');
        $sheet->getRowDimension($r)->setRowHeight(25);

        $sumifOps = function (string $kategoriJudul, float $fallback) use ($coordsOps) {
            if (! empty($coordsOps) && ($coordsOps['t4End'] ?? -1) >= ($coordsOps['t4Start'] ?? 0)) {
                return "=SUMIF('Rincian Operasional'!C{$coordsOps['t4Start']}:C{$coordsOps['t4End']},\"{$kategoriJudul}\",'Rincian Operasional'!E{$coordsOps['t4Start']}:E{$coordsOps['t4End']})";
            }

            return $fallback;
        };

        $tarifEnterteint = (float) ($tim?->biaya_enterteint_per_ha ?? 10000);
        $valEnterteint = ! empty($coordsRealisasi['cellLuasRealisasi'])
            ? "='Lampiran Realisasi'!{$coordsRealisasi['cellLuasRealisasi']}*{$tarifEnterteint}"
            : $enterteint;

        $rowsBiaya = [
            ['operasional', 'Operasional Lapangan (Solar BBM, Belanja Logistik, Antar Drone)', ! empty($coordsOps['cellOperasional']) ? "='Rincian Operasional'!{$coordsOps['cellOperasional']}" : $operasional, 'Sheet 5 - Rincian Operasional'],
            ['sparepart', 'Bon Suku Cadang / Sparepart (Nomor PI Resmi)', ! empty($coordsOps['cellSparepart']) ? "='Rincian Operasional'!{$coordsOps['cellSparepart']}" : $sparepart, 'Sheet 5 - Bon PI'],
            ['gaji', 'Gaji Bersih Tim Lapangan & Admin (Pilot, Kru, Adm)', ! empty($coordsGaji['cellTotalGajiTim']) ? "='Slip Gaji'!{$coordsGaji['cellTotalGajiTim']}" : $gajiTim, 'Sheet 4 - Slip Gaji'],
            ['kasbon', 'Bon Dana Cash / Kasbon Kru Lapangan', ! empty($coordsOps['cellKasbon']) ? "='Rincian Operasional'!{$coordsOps['cellKasbon']}" : $kasbonKru, 'Sheet 5 - Pinjaman Kru'],
            ['ransum', 'Bon Ransum Konsumsi Tim & Kantin Distrik', ! empty($coordsRansum['cellTotalRansum']) ? "='Ransum & Kantin'!{$coordsRansum['cellTotalRansum']}" : $ransumKantin, 'Sheet 6 - Ransum & Kantin'],
            ['rental_mobil', 'Rental Mobil Operasional Unit', $sumifOps('Rental Mobil', $rentalMobil), 'Sheet 5 - Sewa & Transport'],
            ['rental_ketek', 'Rental Ketek / Ketinting (Perahu Air)', $sumifOps('Rental Ketek', $rentalKetek), 'Sheet 5 - Transportasi Air'],
            ['upah_langsir', 'Upah Langsir Pupuk / Pestisida', $sumifOps('Upah Langsir', $upahLangsir), 'Sheet 5 - Tenaga Langsir'],
            ['enterteint', 'Enterteint / Koordinasi Lapangan (' . number_format($luasRealisasi, 2) . ' Ha @ Rp ' . number_format($tarifEnterteint, 0, ',', '.') . ')', $valEnterteint, 'Koordinasi Mandor/Distrik'],
            ['bon_pribadi', 'Bon Pribadi Owner / Keperluan Khusus', $sumifOps('Bon Pribadi', $bonPribadi), 'Sheet 5 - Bon Pemilik Unit'],
            ['lain_lain', 'Pengeluaran Lain-lain Unit', $sumifOps('Lain Lain', $lainLain), 'Sheet 5 - Biaya Lainnya'],
            ['klaim_mapping', 'Klaim Jasa Mapping (Payment Mapping)', ! empty($coordsRealisasi['cellTotalMapping']) ? "='Lampiran Realisasi'!{$coordsRealisasi['cellTotalMapping']}" : $klaimMapping, 'Di Luar Potongan ADM/Investor'],
        ];
        if (($ekstra['totalBonusBos'] ?? 0) > 0) {
            $tarifBonusBos = (float) ($ekstra['tarifBonusBosPerHa'] ?? 0);
            $valBonusBos = ! empty($coordsRealisasi['cellLuasRealisasi'])
                ? "='Lampiran Realisasi'!{$coordsRealisasi['cellLuasRealisasi']}*{$tarifBonusBos}"
                : $ekstra['totalBonusBos'];
            $rowsBiaya[] = ['bonus_bos', 'Bonus Bos / Enterteint Tambahan (' . number_format($luasRealisasi, 2) . ' Ha @ Rp ' . number_format($tarifBonusBos, 0, ',', '.') . ')', $valBonusBos, 'Bonus Lapangan'];
        }
        if (($ekstra['totalAngsuranMobil'] ?? 0) > 0) {
            $rowsBiaya[] = ['angsuran_mobil', 'Angsuran Mobil Unit', $sumifOps('Angsuran Mobil', (float) $ekstra['totalAngsuranMobil']), 'Sheet 5 - Biaya Khusus'];
        }
        if (($ekstra['totalAset'] ?? 0) > 0) {
            $rowsBiaya[] = ['aset', 'Aset / Pengadaan Peralatan Unit', $sumifOps('Aset', (float) $ekstra['totalAset']), 'Sheet 5 - Biaya Khusus'];
        }
        if (($ekstra['totalMaintenance'] ?? 0) > 0) {
            $rowsBiaya[] = ['maintenance', 'Maintenance / Perawatan Unit', $sumifOps('Maintenance', (float) $ekstra['totalMaintenance']), 'Sheet 5 - Biaya Khusus'];
        }
        if (($ekstra['totalUjroh'] ?? 0) > 0) {
            $rowsBiaya[] = ['ujroh', 'Ujroh / Fee Koordinasi', $sumifOps('Ujroh', (float) $ekstra['totalUjroh']), 'Sheet 5 - Biaya Khusus'];
        }

        $r++;
        $rBiayaStart = $r;
        $cellBiaya = [];
        foreach ($rowsBiaya as $idx => $b) {
            $sheet->setCellValue("A{$r}", $b[1]);
            $sheet->setCellValue("B{$r}", $b[2]);
            $sheet->setCellValue("C{$r}", 'Rp');
            $sheet->setCellValue("D{$r}", $b[3]);
            $sheet->getStyle("B{$r}")->getNumberFormat()->setFormatCode('#,##0');
            $sheet->getStyle("C{$r}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);

            $bg = $idx % 2 === 1 ? 'FFF8FAFC' : 'FFFFFFFF';
            $sheet->getStyle("A{$r}:D{$r}")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB($bg);
            $sheet->getStyle("A{$r}:D{$r}")->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN)->setColor(new Color('CBD5E1'));
            $sheet->getRowDimension($r)->setRowHeight(22);
            $cellBiaya[$b[0]] = "B{$r}";
            $r++;
        }
        $rBiayaEnd = $r - 1;
        $rTotalPengeluaran = $r;
        $sheet->setCellValue("A{$r}", 'TOTAL PENGELUARAN & BON OPERASIONAL');
        $sheet->setCellValue("B{$r}", "=SUM(B{$rBiayaStart}:B{$rBiayaEnd})");
        $sheet->setCellValue("C{$r}", 'Rp');
        $sheet->setCellValue("D{$r}", 'Total Seluruh Pengurang');
        $sheet->getStyle("B{$r}")->getNumberFormat()->setFormatCode('#,##0');
        $sheet->getStyle("C{$r}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $sheet->getStyle("A{$r}:D{$r}")->getFont()->setBold(true)->setColor(new Color('991B1B'));
        $sheet->getStyle("A{$r}:D{$r}")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB('FFFEE2E2');
        $sheet->getStyle("A{$r}:D{$r}")->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN)->setColor(new Color('CBD5E1'));
        $sheet->getRowDimension($r)->setRowHeight(22);
        $r++;

        // Bagian C: PROFIT UNIT DRONE
        $r++;
        $sheet->mergeCells("A{$r}:D{$r}");
        $sheet->setCellValue("A{$r}", 'C. SISA HASIL / PROFIT UNIT DRONE BERTUAH');
        $sheet->getStyle("A{$r}")->getFont()->setBold(true)->setSize(11)->setColor(new Color('FFFFFF'));
        $sheet->getStyle("A{$r}")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB('FF047857');
        $sheet->getRowDimension($r)->setRowHeight(25);

        $r++;
        $rHasilC = $r;
        $sheet->setCellValue("A{$r}", 'Hasil Bersih Unit (' . round($persenBersihUnit) . '%)');
        $sheet->setCellValue("B{$r}", '=B9');
        $sheet->setCellValue("C{$r}", 'Rp');
        $sheet->setCellValue("D{$r}", 'Net Pendapatan');
        $sheet->getStyle("B{$r}")->getNumberFormat()->setFormatCode('#,##0');
        $sheet->getStyle("C{$r}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $sheet->getStyle("A{$r}:D{$r}")->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN)->setColor(new Color('CBD5E1'));
        $sheet->getRowDimension($r)->setRowHeight(22);

        $r++;
        $rKeluarC = $r;
        $sheet->setCellValue("A{$r}", 'Total Pengeluaran Bon Operasional');
        $sheet->setCellValue("B{$r}", "=-B{$rTotalPengeluaran}");
        $sheet->setCellValue("C{$r}", 'Rp');
        $sheet->setCellValue("D{$r}", 'Akumulasi Beban');
        $sheet->getStyle("B{$r}")->getNumberFormat()->setFormatCode('#,##0');
        $sheet->getStyle("C{$r}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $sheet->getStyle("A{$r}:D{$r}")->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN)->setColor(new Color('CBD5E1'));
        $sheet->getRowDimension($r)->setRowHeight(22);

        $r++;
        $rProfit = $r;
        $sheet->setCellValue("A{$r}", 'PROFIT BERSIH DRONE BERTUAH (DITRANSFER)');
        $sheet->setCellValue("B{$r}", "=B{$rHasilC}+B{$rKeluarC}");
        $sheet->setCellValue("C{$r}", 'Rp');
        $sheet->setCellValue("D{$r}", 'Laba Bersih Ditransfer');
        $sheet->getStyle("B{$r}")->getNumberFormat()->setFormatCode('#,##0');
        $sheet->getStyle("C{$r}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $sheet->getStyle("A{$r}:D{$r}")->getFont()->setBold(true)->setSize(11)->setColor(new Color('065F46'));
        $sheet->getStyle("A{$r}:D{$r}")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB('FFD1FAE5');
        $sheet->getStyle("A{$r}:D{$r}")->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN)->setColor(new Color('059669'));
        $sheet->getRowDimension($r)->setRowHeight(24);

        $rProfitFinal = $rProfit;
        $cellHutangAwal = null;
        $cellBayarHutang = null;
        $cellHutangAkhir = null;
        if (($ekstra['hutangModalAwal'] ?? 0) > 0) {
            $rHutangAwal = $r + 1;
            $rBayarHutang = $r + 2;
            $rHutangAkhir = $r + 3;
            $rProfitFinal = $r + 4;
            $cellHutangAwal = "B{$rHutangAwal}";
            $cellBayarHutang = "B{$rBayarHutang}";
            $cellHutangAkhir = "B{$rHutangAkhir}";

            $barisHutang = [
                ['Rolling Hutang Modal Awal Unit', -(float) $ekstra['hutangModalAwal'], 'Kewajiban Modal Unit'],
                ['Pelunasan Hutang Modal Bulan Ini (Dari Profit)', "=-MIN(ABS(B{$rHutangAwal}),MAX(0,B{$rProfit}))", 'Otomatis Saat Profit > 0'],
                ['Sisa Saldo Hutang Modal Akhir Unit', "=ABS(B{$rHutangAwal})+B{$rBayarHutang}", 'Sisa Rolling Bulan Depan'],
                ['SISA PROFIT SETELAH ROLLING HUTANG MODAL', "=B{$rProfit}+B{$rBayarHutang}", 'Profit Final Dibagikan'],
            ];
            foreach ($barisHutang as $bh) {
                $r++;
                $sheet->setCellValue("A{$r}", $bh[0]);
                $sheet->setCellValue("B{$r}", $bh[1]);
                $sheet->setCellValue("C{$r}", 'Rp');
                $sheet->setCellValue("D{$r}", $bh[2]);
                $sheet->getStyle("B{$r}")->getNumberFormat()->setFormatCode('#,##0');
                $sheet->getStyle("C{$r}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
                $sheet->getStyle("A{$r}:D{$r}")->getFont()->setBold(true);
                $sheet->getStyle("A{$r}:D{$r}")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB('FFFEF3C7');
                $sheet->getStyle("A{$r}:D{$r}")->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN)->setColor(new Color('D97706'));
                $sheet->getRowDimension($r)->setRowHeight(22);
            }
        }

        $splitCoords = [];
        if (($ekstra['skemaProfitSplit'] ?? Tim::SPLIT_STANDAR) === Tim::SPLIT_CUSTOM) {
            $pctOwner = (float) ($ekstra['persenSplitOwner'] ?? 50);
            $pctPengelola = (float) ($ekstra['persenSplitPengelola'] ?? 25);
            $pctKas = (float) ($ekstra['persenSplitKasUnit'] ?? 25);
            $barisSplit = [
                ['owner', 'Profit Split Owner (' . number_format($pctOwner, 0) . '%)', "=MAX(0,B{$rProfitFinal})*({$pctOwner}/100)", 'Bagian Owner / Pemodal'],
                ['pengelola', 'Profit Split Pengelola / Kepala (' . number_format($pctPengelola, 0) . '%)', "=MAX(0,B{$rProfitFinal})*({$pctPengelola}/100)", 'Bagian Manajemen Lapangan'],
                ['kas', 'Profit Split Kas Unit (' . number_format($pctKas, 0) . '%)', "=MAX(0,B{$rProfitFinal})*({$pctKas}/100)", 'Cadangan Kas Operasional'],
            ];
            foreach ($barisSplit as $bs) {
                $r++;
                $sheet->setCellValue("A{$r}", $bs[1]);
                $sheet->setCellValue("B{$r}", $bs[2]);
                $sheet->setCellValue("C{$r}", 'Rp');
                $sheet->setCellValue("D{$r}", $bs[3]);
                $sheet->getStyle("B{$r}")->getNumberFormat()->setFormatCode('#,##0');
                $sheet->getStyle("C{$r}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
                $sheet->getStyle("A{$r}:D{$r}")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB('FFE0E7FF');
                $sheet->getStyle("A{$r}:D{$r}")->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN)->setColor(new Color('6366F1'));
                $sheet->getRowDimension($r)->setRowHeight(21);
                $splitCoords[$bs[0]] = "B{$r}";
            }
        }

        // Bagian D: REKAPITULASI BON / PIUTANG PEMILIK UNIT
        $namaOwner = trim((string) ($tim?->drone?->nama_pemilik ?? '')) ?: 'Pemilik Unit';
        $r += 2;
        $sheet->mergeCells("A{$r}:D{$r}");
        $sheet->setCellValue("A{$r}", 'D. REKAPITULASI BON / PIUTANG PEMILIK UNIT (' . strtoupper($namaOwner) . ')');
        $sheet->getStyle("A{$r}")->getFont()->setBold(true)->setSize(11)->setColor(new Color('FFFFFF'));
        $sheet->getStyle("A{$r}")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB('FF991B1B');
        $sheet->getRowDimension($r)->setRowHeight(25);

        $r++;
        $rPiutangStart = $r;
        $rowsPiutang = [
            ['Sisa Bon / Piutang Bulan Sebelumnya (Kumulatif)', -$sisaPiutangBulanLalu, 'Saldo Piutang Lalu'],
            ['Penggantian Bon Bulan Berjalan (' . $periode . ')', "=-{$cellBiaya['bon_pribadi']}", 'Bon Baru Bulan Ini'],
            ['TOTAL SISA SALDO PIUTANG BERJALAN PEMILIK', "=SUM(B{$rPiutangStart}:B" . ($rPiutangStart + 1) . ')', 'Kewajiban Penggantian'],
        ];

        foreach ($rowsPiutang as $idx => $p) {
            $sheet->setCellValue("A{$r}", $p[0]);
            $sheet->setCellValue("B{$r}", $p[1]);
            $sheet->setCellValue("C{$r}", 'Rp');
            $sheet->setCellValue("D{$r}", $p[2]);
            $sheet->getStyle("B{$r}")->getNumberFormat()->setFormatCode('#,##0');
            $sheet->getStyle("C{$r}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);

            if ($idx === 2) {
                $sheet->getStyle("A{$r}:D{$r}")->getFont()->setBold(true)->setColor(new Color('991B1B'));
                $sheet->getStyle("A{$r}:D{$r}")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB('FFFEE2E2');
            } else {
                $bg = $idx % 2 === 1 ? 'FFF8FAFC' : 'FFFFFFFF';
                $sheet->getStyle("A{$r}:D{$r}")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB($bg);
            }
            $sheet->getStyle("A{$r}:D{$r}")->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN)->setColor(new Color('CBD5E1'));
            $sheet->getRowDimension($r)->setRowHeight(22);
            $r++;
        }

        // Lebar Kolom Terukur
        $sheet->getColumnDimension('A')->setWidth(50);
        $sheet->getColumnDimension('B')->setWidth(20);
        $sheet->getColumnDimension('C')->setWidth(8);
        $sheet->getColumnDimension('D')->setWidth(28);

        return [
            'cellHasilBersih' => 'B9',
            'cellTotalPengeluaran' => "B{$rTotalPengeluaran}",
            'cellProfitBersih' => "B{$rProfit}",
            'cellProfitFinal' => "B{$rProfitFinal}",
            'cellHutangAwal' => $cellHutangAwal,
            'cellBayarHutang' => $cellBayarHutang,
            'cellHutangAkhir' => $cellHutangAkhir,
            'cellBiaya' => $cellBiaya,
            'splitCoords' => $splitCoords,
        ];
    }

    /**
     * SHEET 3: Lampiran Realisasi Pekerjaan (Standar Resmi 11/14 Kolom).
     *
     * @param  \Illuminate\Support\Collection<int, DetailRealisasi>  $daftarDetail
     */
    private function susunSheetRealisasi(
        Worksheet $sheet,
        $daftarBarisRealisasi,
        string $periode,
        bool $tampilkanHarga,
        float $totalLuasSpk,
        float $totalLuasRealisasi,
        float $totalNilai,
        float $adm,
        float $investor,
        float $bersih,
        ?Tim $tim = null,
        float $persenInvestor = 15.0,
        float $persenBersihUnit = 80.0,
        float $persenAdm = 5.0,
        float $totalNilaiMapping = 0.0
    ): array {
        $sheet->setShowGridLines(true);
        $sheet->getPageSetup()->setOrientation(PageSetup::ORIENTATION_LANDSCAPE);
        $sheet->getPageSetup()->setFitToWidth(1)->setFitToHeight(0);

        $kolomAkhir = $tampilkanHarga ? 'P' : 'L';

        $sheet->mergeCells('A1:' . $kolomAkhir . '1');
        $sheet->setCellValue('A1', 'LAMPIRAN HASIL PEKERJAAN DRONE SPRAYING & MAPPING');
        $sheet->getStyle('A1')->getFont()->setBold(true)->setSize(13)->setColor(new Color('0B2E24'));
        $sheet->getStyle('A1')->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);

        $sheet->mergeCells('A2:' . $kolomAkhir . '2');
        $sheet->setCellValue('A2', 'PT. PANLIBATA ANDALAS BERTUAH — PERIODE: ' . $periode . ' — STANDAR RESMI');
        $sheet->getStyle('A2')->getFont()->setSize(10)->setColor(new Color('5B6C64'))->setBold(true);
        $sheet->getStyle('A2')->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);

        // Header Kolom
        if ($tampilkanHarga) {
            $headers = [
                'A4' => 'TGL',
                'B4' => 'SPK',
                'C4' => 'TIM',
                'D4' => 'PILOT',
                'E4' => 'HELPER',
                'F4' => 'LUASAN SPK',
                'G4' => 'Ha',
                'H4' => 'PEKERJAAN',
                'I4' => 'PETAK',
                'J4' => 'LUAS',
                'K4' => 'Ha',
                'L4' => 'HARGA (Rp)',
                'M4' => 'TOTAL (Rp)',
                'N4' => 'CHECK',
                'O4' => 'KATEGORI',
                'P4' => 'JASA MAPPING (Rp)',
            ];
        } else {
            $headers = [
                'A4' => 'TGL',
                'B4' => 'SPK',
                'C4' => 'TIM',
                'D4' => 'PILOT',
                'E4' => 'HELPER',
                'F4' => 'LUASAN SPK',
                'G4' => 'Ha',
                'H4' => 'PEKERJAAN',
                'I4' => 'PETAK',
                'J4' => 'LUAS',
                'K4' => 'Ha',
                'L4' => 'CHECK',
            ];
        }

        foreach ($headers as $cell => $text) {
            $sheet->setCellValue($cell, $text);
        }

        $headerRange = 'A4:' . $kolomAkhir . '4';
        $sheet->getStyle($headerRange)->getFont()->setBold(true)->setColor(new Color('FFFFFF'));
        $sheet->getStyle($headerRange)->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB('FF0F3D2F');
        $sheet->getStyle($headerRange)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $sheet->getRowDimension(4)->setRowHeight(28);

        $barisIndex = 5;

        foreach ($daftarBarisRealisasi as $idx => $row) {
            $d = $row['detail'];
            $laporan = $d->laporan;
            $spk = $laporan?->spk;

            $luasSpkDisplay = (float) $row['luas_spk'];
            $luasRealisasi = (float) $row['luas_realisasi'];
            $tarifTotalSatuan = (float) $row['tarif_total'];
            $subtotal = (float) $row['subtotal_tagihan'];
            $tanggalCheck = $row['check_label'];

            $namaPekerjaan = $d->jenisPekerjaan?->nama_pekerjaan ?? '-';
            if ($d->perlu_mapping) {
                $namaPekerjaan .= ' (+Mapping)';
            }

            $sheet->setCellValue('A' . $barisIndex, $d->tanggal_pekerjaan ? $d->tanggal_pekerjaan->format('d/m/Y') : '-');
            $sheet->setCellValue('B' . $barisIndex, $spk?->nomor_spk ?? '-');
            $sheet->setCellValue('C' . $barisIndex, $laporan?->tim?->nama_tim ?? '-');
            $sheet->setCellValue('D' . $barisIndex, $laporan?->nama_pilot ?? '-');
            $sheet->setCellValue('E' . $barisIndex, $laporan?->nama_helper ?? '—');
            $sheet->setCellValue('F' . $barisIndex, $luasSpkDisplay > 0 ? $luasSpkDisplay : 0);
            $sheet->setCellValue('G' . $barisIndex, 'Ha');
            $sheet->setCellValue('H' . $barisIndex, $namaPekerjaan);
            $sheet->setCellValue('I' . $barisIndex, $d->petak?->kode_petak ?? ($d->kode_petak_manual ?: '-'));
            $sheet->setCellValue('J' . $barisIndex, $luasRealisasi);
            $sheet->setCellValue('K' . $barisIndex, 'Ha');

            if ($tampilkanHarga) {
                $sheet->setCellValue('L' . $barisIndex, $tarifTotalSatuan);
                $luasTagihPokokRow = (float) ($row['luas_tagih_pokok'] ?? 0);
                if (! empty($row['is_pending'])) {
                    $sheet->setCellValue('M' . $barisIndex, 0);
                } elseif ($luasSpkDisplay > 0 && abs($luasTagihPokokRow - $luasSpkDisplay) < 0.01) {
                    $sheet->setCellValue('M' . $barisIndex, "=F{$barisIndex}*L{$barisIndex}");
                } elseif ($luasTagihPokokRow > 0 && abs($luasTagihPokokRow - $luasRealisasi) < 0.01) {
                    $sheet->setCellValue('M' . $barisIndex, "=J{$barisIndex}*L{$barisIndex}");
                } else {
                    $sheet->setCellValue('M' . $barisIndex, $subtotal);
                }
                $sheet->setCellValue('N' . $barisIndex, $tanggalCheck);
                $sheet->setCellValue('O' . $barisIndex, (string) ($row['kategori_app'] ?? 'umum'));
                $tarifMapRow = (float) ($row['tarif_mapping'] ?? 0);
                $luasMapRow = (float) ($row['luas_tagih_mapping'] ?? 0);
                if (! empty($row['is_pending']) || ! $d->perlu_mapping || $luasMapRow <= 0 || $tarifMapRow <= 0) {
                    $sheet->setCellValue('P' . $barisIndex, 0);
                } elseif ($luasSpkDisplay > 0 && abs($luasMapRow - $luasSpkDisplay) < 0.01) {
                    $sheet->setCellValue('P' . $barisIndex, "=F{$barisIndex}*{$tarifMapRow}");
                } elseif (abs($luasMapRow - $luasRealisasi) < 0.01) {
                    $sheet->setCellValue('P' . $barisIndex, "=J{$barisIndex}*{$tarifMapRow}");
                } else {
                    $sheet->setCellValue('P' . $barisIndex, (float) ($row['subtotal_mapping'] ?? 0));
                }
                $sheet->getStyle('L' . $barisIndex)->getNumberFormat()->setFormatCode('#,##0');
                $sheet->getStyle('M' . $barisIndex)->getNumberFormat()->setFormatCode('#,##0');
                $sheet->getStyle('P' . $barisIndex)->getNumberFormat()->setFormatCode('#,##0');
                $sheet->getStyle('N' . $barisIndex)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
                $sheet->getStyle('O' . $barisIndex)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            } else {
                $sheet->setCellValue('L' . $barisIndex, $tanggalCheck);
                $sheet->getStyle('L' . $barisIndex)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            }

            $sheet->getStyle('F' . $barisIndex)->getNumberFormat()->setFormatCode('#,##0.00');
            $sheet->getStyle('J' . $barisIndex)->getNumberFormat()->setFormatCode('#,##0.00');

            // Alignment rapi
            $sheet->getStyle('A' . $barisIndex)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            $sheet->getStyle('B' . $barisIndex)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            $sheet->getStyle('G' . $barisIndex)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            $sheet->getStyle('I' . $barisIndex)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            $sheet->getStyle('K' . $barisIndex)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);

            $bg = $row['is_pending'] ? 'FFFEF3C7' : ($idx % 2 === 1 ? 'FFF8FAFC' : 'FFFFFFFF');
            $sheet->getStyle("A{$barisIndex}:{$kolomAkhir}{$barisIndex}")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB($bg);
            $sheet->getStyle("A{$barisIndex}:{$kolomAkhir}{$barisIndex}")->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN)->setColor(new Color('CBD5E1'));
            $sheet->getRowDimension($barisIndex)->setRowHeight(21);

            $barisIndex++;
        }

        // Baris Grand Total Realisasi
        $barisTotal = $barisIndex;
        $barisAkhirData = $barisTotal - 1;
        $adaBarisData = $barisAkhirData >= 5;

        $sheet->mergeCells('A' . $barisTotal . ':E' . $barisTotal);
        $sheet->setCellValue('A' . $barisTotal, 'TOTAL REKAPITULASI REALISASI');
        $sheet->getStyle('A' . $barisTotal)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);

        $sheet->setCellValue('F' . $barisTotal, $adaBarisData ? "=SUM(F5:F{$barisAkhirData})" : $totalLuasSpk);
        $sheet->setCellValue('G' . $barisTotal, 'Ha');
        $sheet->setCellValue('H' . $barisTotal, '-');
        $sheet->setCellValue('I' . $barisTotal, '-');
        $sheet->setCellValue('J' . $barisTotal, $adaBarisData ? "=SUM(J5:J{$barisAkhirData})" : $totalLuasRealisasi);
        $sheet->setCellValue('K' . $barisTotal, 'Ha');

        if ($tampilkanHarga) {
            $sheet->setCellValue('L' . $barisTotal, '-');
            $sheet->setCellValue('M' . $barisTotal, $adaBarisData ? "=SUM(M5:M{$barisAkhirData})" : $totalNilai);
            $sheet->setCellValue('N' . $barisTotal, 'SELESAI');
            $sheet->setCellValue('O' . $barisTotal, '-');
            $sheet->setCellValue('P' . $barisTotal, $adaBarisData ? "=SUM(P5:P{$barisAkhirData})" : $totalNilaiMapping);
            $sheet->getStyle('M' . $barisTotal)->getNumberFormat()->setFormatCode('#,##0');
            $sheet->getStyle('P' . $barisTotal)->getNumberFormat()->setFormatCode('#,##0');
            $sheet->getStyle('N' . $barisTotal)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            $sheet->getStyle('O' . $barisTotal)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        } else {
            $sheet->setCellValue('L' . $barisTotal, 'SELESAI');
            $sheet->getStyle('L' . $barisTotal)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        }

        $sheet->getStyle('F' . $barisTotal)->getNumberFormat()->setFormatCode('#,##0.00');
        $sheet->getStyle('J' . $barisTotal)->getNumberFormat()->setFormatCode('#,##0.00');
        $sheet->getStyle('G' . $barisTotal)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $sheet->getStyle('H' . $barisTotal)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $sheet->getStyle('I' . $barisTotal)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $sheet->getStyle('K' . $barisTotal)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);

        $rangeTotal = 'A' . $barisTotal . ':' . $kolomAkhir . $barisTotal;
        $sheet->getStyle($rangeTotal)->getFont()->setBold(true);
        $sheet->getStyle($rangeTotal)->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB('FFE2E8F0');
        $sheet->getStyle($rangeTotal)->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN)->setColor(new Color('94A3B8'));
        $sheet->getRowDimension($barisTotal)->setRowHeight(24);

        if ($tampilkanHarga) {
            $barisAdm = $barisTotal + 2;
            $sheet->mergeCells('I' . $barisAdm . ':L' . $barisAdm);
            $sheet->setCellValue('I' . $barisAdm, 'Biaya Administrasi Perusahaan (ADM ' . round($persenAdm) . '%):');
            $sheet->setCellValue('M' . $barisAdm, "=-'Rekap Profit & Bon'!B7");
            $sheet->getStyle('I' . $barisAdm . ':M' . $barisAdm)->getFont()->setBold(true);
            $sheet->getStyle('M' . $barisAdm)->getNumberFormat()->setFormatCode('#,##0');
            $sheet->getStyle('I' . $barisAdm . ':M' . $barisAdm)->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN)->setColor(new Color('CBD5E1'));
            $sheet->getRowDimension($barisAdm)->setRowHeight(21);

            $barisInv = $barisAdm + 1;
            $sheet->mergeCells('I' . $barisInv . ':L' . $barisInv);
            $sheet->setCellValue('I' . $barisInv, 'Bagi Hasil Investor Modal (' . round($persenInvestor) . '%):');
            $sheet->setCellValue('M' . $barisInv, "=-'Rekap Profit & Bon'!B8");
            $sheet->getStyle('I' . $barisInv . ':M' . $barisInv)->getFont()->setBold(true);
            $sheet->getStyle('M' . $barisInv)->getNumberFormat()->setFormatCode('#,##0');
            $sheet->getStyle('I' . $barisInv . ':M' . $barisInv)->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN)->setColor(new Color('CBD5E1'));
            $sheet->getRowDimension($barisInv)->setRowHeight(21);

            $barisBersih = $barisInv + 1;
            $labelBersihReal = 'Sisa Bersih Operasional Unit (' . round($persenBersihUnit) . '%):';
            if ($totalNilaiMapping > 0) {
                $labelBersihReal = 'Sisa Bersih Unit (' . round($persenBersihUnit) . '%) + Jasa Mapping (Rp ' . number_format($totalNilaiMapping, 0, ',', '.') . '):';
            }
            $sheet->mergeCells('I' . $barisBersih . ':L' . $barisBersih);
            $sheet->setCellValue('I' . $barisBersih, $labelBersihReal);
            $sheet->setCellValue('M' . $barisBersih, "='Rekap Profit & Bon'!B9");
            $sheet->getStyle('I' . $barisBersih . ':M' . $barisBersih)->getFont()->setBold(true)->setColor(new Color('065F46'));
            $sheet->getStyle('M' . $barisBersih)->getNumberFormat()->setFormatCode('#,##0');
            $sheet->getStyle('I' . $barisBersih . ':M' . $barisBersih)->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB('FFD1FAE5');
            $sheet->getStyle('I' . $barisBersih . ':M' . $barisBersih)->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN)->setColor(new Color('059669'));
            $sheet->getRowDimension($barisBersih)->setRowHeight(22);

            // Ringkasan Basis Premi Kru di sisi kiri (A..E) agar Slip Gaji menarik langsung dari Lampiran Realisasi
            $colPremiRef = ($tim?->basis_premi_kru === Tim::BASIS_PREMI_SPK && $totalLuasSpk > 0) ? 'F' : 'J';
            $premiSummaryRows = [
                [$barisAdm, 'Basis Premi Spraying (Ha):', $adaBarisData ? "=SUMIF(O5:O{$barisAkhirData},\"spraying\",{$colPremiRef}5:{$colPremiRef}{$barisAkhirData})" : 0],
                [$barisInv, 'Basis Premi Spreading (Ha):', $adaBarisData ? "=SUMIF(O5:O{$barisAkhirData},\"spreading\",{$colPremiRef}5:{$colPremiRef}{$barisAkhirData})" : 0],
                [$barisBersih, 'Basis Premi Umum (Ha):', $adaBarisData ? "=SUMIF(O5:O{$barisAkhirData},\"umum\",{$colPremiRef}5:{$colPremiRef}{$barisAkhirData})" : 0],
            ];
            foreach ($premiSummaryRows as [$rSum, $lblSum, $valSum]) {
                $sheet->mergeCells("A{$rSum}:D{$rSum}");
                $sheet->setCellValue("A{$rSum}", $lblSum);
                $sheet->setCellValue("E{$rSum}", $valSum);
                $sheet->getStyle("E{$rSum}")->getNumberFormat()->setFormatCode('#,##0.00');
                $sheet->getStyle("A{$rSum}:E{$rSum}")->getFont()->setBold(true);
                $sheet->getStyle("A{$rSum}:E{$rSum}")->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN)->setColor(new Color('CBD5E1'));
            }
        }

        // Lebar kolom terukur proporsional
        $sheet->getColumnDimension('A')->setWidth(13);
        $sheet->getColumnDimension('B')->setWidth(20);
        $sheet->getColumnDimension('C')->setWidth(18);
        $sheet->getColumnDimension('D')->setWidth(16);
        $sheet->getColumnDimension('E')->setWidth(16);
        $sheet->getColumnDimension('F')->setWidth(14);
        $sheet->getColumnDimension('G')->setWidth(6);
        $sheet->getColumnDimension('H')->setWidth(22);
        $sheet->getColumnDimension('I')->setWidth(14);
        $sheet->getColumnDimension('J')->setWidth(14);
        $sheet->getColumnDimension('K')->setWidth(6);
        if ($tampilkanHarga) {
            $sheet->getColumnDimension('L')->setWidth(16);
            $sheet->getColumnDimension('M')->setWidth(18);
            $sheet->getColumnDimension('N')->setWidth(16);
            $sheet->getColumnDimension('O')->setWidth(12);
            $sheet->getColumnDimension('P')->setWidth(18);
        } else {
            $sheet->getColumnDimension('L')->setWidth(16);
        }

        return [
            'barisTotal' => $barisTotal,
            'cellLuasSpk' => "F{$barisTotal}",
            'cellLuasRealisasi' => "J{$barisTotal}",
            'cellTotalNilai' => "M{$barisTotal}",
            'cellTotalMapping' => "P{$barisTotal}",
            'cellLuasSpraying' => $tampilkanHarga ? "E{$barisAdm}" : null,
            'cellLuasSpreading' => $tampilkanHarga ? "E{$barisInv}" : null,
            'cellLuasUmum' => $tampilkanHarga ? "E{$barisBersih}" : null,
        ];
    }

    /**
     * SHEET 6: Slip Gaji & Insentif Kru Operasional Drone (Pilot, Co-Pilot, Helper, Admin).
     *
     * @param  array<int, array<string, mixed>>  $daftarSlipKru
     */
    private function susunSheetSlipGaji(
        Worksheet $sheet,
        ?Tim $tim,
        string $periode,
        array $daftarSlipKru,
        int $jumlahKruRansum = 3,
        float $totalGajiTim = 0.0,
        float $totalDefisitGajiKru = 0.0,
        bool $adaKantinKhusus = false,
        array $coordsRealisasi = [],
        array $coordsOps = [],
        array $coordsRansum = [],
        string $basisPremiKru = Tim::BASIS_PREMI_REALISASI,
        int $jumlahHelperAktif = 1
    ): array {
        $sheet->setShowGridLines(true);
        $sheet->getPageSetup()->setFitToWidth(1)->setFitToHeight(0);

        $sheet->mergeCells('A1:D1');
        $sheet->setCellValue('A1', 'SLIP GAJI & INSENTIF KRU OPERASIONAL DRONE');
        $sheet->getStyle('A1')->getFont()->setBold(true)->setSize(14)->setColor(new Color('0B2E24'));

        $sheet->mergeCells('A2:D2');
        $sheet->setCellValue('A2', 'PERIODE: ' . $periode . ' | UNIT: ' . ($tim?->drone?->nomor_drone ?? 'UNIT DRONE'));
        $sheet->getStyle('A2')->getFont()->setSize(10)->setColor(new Color('5B6C64'))->setBold(true);

        $labelBagianRansum = $adaKantinKhusus
            ? 'BON RANSUM / KANTIN'
            : ('BON RANSUM (1/' . max(1, $jumlahKruRansum) . ' Bagian)');
        $r = 4;
        $slipCoords = [];
        $bagianTransferRumus = [];
        $hasPremiRef = ! empty($coordsRealisasi['cellLuasSpraying']) && ! empty($coordsRealisasi['cellLuasSpreading']) && ! empty($coordsRealisasi['cellLuasUmum']);
        $hasKbRef = ! empty($coordsOps['kbStart']) && ! empty($coordsOps['kbEnd']) && $coordsOps['kbEnd'] >= $coordsOps['kbStart'];

        foreach ($daftarSlipKru as $slip) {
            $judulHeaderSlip = $slip['jabatan'] . ' : ' . strtoupper((string) $slip['nama']);
            if (! empty($slip['rekening_bank'])) {
                $judulHeaderSlip .= ' [' . $slip['rekening_bank'] . ']';
            }
            $sheet->mergeCells("A{$r}:D{$r}");
            $sheet->setCellValue("A{$r}", $judulHeaderSlip);
            $sheet->getStyle("A{$r}")->getFont()->setBold(true)->setSize(11)->setColor(new Color('FFFFFF'));
            $sheet->getStyle("A{$r}")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB($slip['is_admin'] ? 'FF1E3A8A' : 'FF0F3D2F');
            $sheet->getRowDimension($r)->setRowHeight(24);
            $r++;

            $rIncomeStart = $r;
            $rIncomeEnd = $r - 1;
            $rKotorRow = null;
            $rDedStart = null;
            $rDedEnd = null;
            $rPotRow = null;
            $rBersihRow = null;

            $items = [];
            if (! empty($slip['pokok_label'])) {
                $items[] = [$slip['pokok_label'], $slip['pokok'], 'income'];
            }
            if (! empty($slip['makan_label'])) {
                $items[] = [$slip['makan_label'], $slip['makan'], 'income'];
            }
            foreach ($slip['premi_items'] ?? [['label' => $slip['premi_label'], 'nominal' => $slip['premi']]] as $pItem) {
                $valPremi = $pItem['nominal'];
                if ($hasPremiRef && ! empty($pItem['is_borongan'])) {
                    $fKey = $pItem['formula_key'] ?? '';
                    $tarifItem = (float) ($pItem['tarif'] ?? 0);
                    if ($fKey === 'spraying') {
                        $valPremi = "='Lampiran Realisasi'!{$coordsRealisasi['cellLuasSpraying']}*{$tarifItem}";
                    } elseif ($fKey === 'spreading') {
                        $valPremi = "='Lampiran Realisasi'!{$coordsRealisasi['cellLuasSpreading']}*{$tarifItem}";
                    } elseif ($fKey === 'umum') {
                        $valPremi = "='Lampiran Realisasi'!{$coordsRealisasi['cellLuasUmum']}*{$tarifItem}";
                    } elseif ($fKey === 'total_premi') {
                        $valPremi = "=('Lampiran Realisasi'!{$coordsRealisasi['cellLuasSpraying']}+'Lampiran Realisasi'!{$coordsRealisasi['cellLuasSpreading']}+'Lampiran Realisasi'!{$coordsRealisasi['cellLuasUmum']})*{$tarifItem}";
                    } elseif ($fKey === 'bonus_capaian') {
                        $tHa = (float) ($pItem['target_bonus_ha'] ?? 400);
                        $bNom = (float) ($pItem['bonus_nominal'] ?? 0);
                        $valPremi = "=IF(('Lampiran Realisasi'!{$coordsRealisasi['cellLuasSpraying']}+'Lampiran Realisasi'!{$coordsRealisasi['cellLuasSpreading']}+'Lampiran Realisasi'!{$coordsRealisasi['cellLuasUmum']})>{$tHa},{$bNom},0)";
                    }
                }
                $items[] = [$pItem['label'], $valPremi, 'income'];
            }
            $items[] = ['Subtotal Pendapatan Kotor', $slip['pendapatan_kotor'], 'kotor'];

            $valKasbonSlip = -$slip['kasbon'];
            if (! $slip['is_admin'] && $hasKbRef) {
                $isHelperRow = str_starts_with((string) ($slip['jabatan'] ?? ''), 'HELPER');
                $sharedPartKb = ($isHelperRow && $jumlahHelperAktif > 1)
                    ? "-(SUMIF('Rincian Operasional'!\$I\${$coordsOps['kbStart']}:\$I\${$coordsOps['kbEnd']},\"KASBON_CASH|__SHARED_HELPER__\",'Rincian Operasional'!\$E\${$coordsOps['kbStart']}:\$E\${$coordsOps['kbEnd']})/{$jumlahHelperAktif})"
                    : '';
                $valKasbonSlip = "=-SUMIF('Rincian Operasional'!\$I\${$coordsOps['kbStart']}:\$I\${$coordsOps['kbEnd']},\"KASBON_CASH|{$slip['nama']}\",'Rincian Operasional'!\$E\${$coordsOps['kbStart']}:\$E\${$coordsOps['kbEnd']})";
                if ($sharedPartKb !== '') {
                    $valKasbonSlip .= $sharedPartKb;
                }
            }
            $items[] = [$slip['is_admin'] ? 'Potongan Kasbon / Bon Cash' : 'Bon Dana Cash (Kasbon)', $valKasbonSlip, 'ded'];

            if (($slip['min_hasil_lalu'] ?? 0) > 0) {
                $isHelperRow = str_starts_with((string) ($slip['jabatan'] ?? ''), 'HELPER');
                $valMinHasil = $hasKbRef
                    ? "=-SUMIF('Rincian Operasional'!\$I\${$coordsOps['kbStart']}:\$I\${$coordsOps['kbEnd']},\"MIN_HASIL|{$slip['nama']}\",'Rincian Operasional'!\$E\${$coordsOps['kbStart']}:\$E\${$coordsOps['kbEnd']})"
                    : -(float) $slip['min_hasil_lalu'];
                if ($hasKbRef && $isHelperRow && $jumlahHelperAktif > 1) {
                    $valMinHasil .= "-(SUMIF('Rincian Operasional'!\$I\${$coordsOps['kbStart']}:\$I\${$coordsOps['kbEnd']},\"MIN_HASIL|__SHARED_HELPER__\",'Rincian Operasional'!\$E\${$coordsOps['kbStart']}:\$E\${$coordsOps['kbEnd']})/{$jumlahHelperAktif})";
                }
                $items[] = ['Potongan Min Hasil Bulan Lalu', $valMinHasil, 'ded'];
            }
            if (! $slip['is_admin'] && $slip['jabatan'] !== 'PENGURUS KETEK') {
                $cellPotRansumKru = $coordsRansum['kruPotonganCells'][$slip['nama']] ?? null;
                $valRansumSlip = $cellPotRansumKru
                    ? "=-'Ransum & Kantin'!{$cellPotRansumKru}"
                    : -$slip['ransum'];
                $items[] = [$labelBagianRansum, $valRansumSlip, 'ded'];
            }
            $items[] = ['Total Potongan', -$slip['total_potongan'], 'potongan'];
            $items[] = ['Gaji Bersih Diterima', $slip['gaji_bersih'], 'bersih'];

            foreach ($items as $it) {
                $nilaiSel = $it[1];
                if ($it[2] === 'income') {
                    $rIncomeEnd = $r;
                } elseif ($it[2] === 'kotor') {
                    $rKotorRow = $r;
                    $nilaiSel = $rIncomeEnd >= $rIncomeStart ? "=SUM(B{$rIncomeStart}:B{$rIncomeEnd})" : 0;
                } elseif ($it[2] === 'ded') {
                    if ($rDedStart === null) {
                        $rDedStart = $r;
                    }
                    $rDedEnd = $r;
                } elseif ($it[2] === 'potongan') {
                    $rPotRow = $r;
                    $nilaiSel = ($rDedStart !== null && $rDedEnd >= $rDedStart) ? "=SUM(B{$rDedStart}:B{$rDedEnd})" : 0;
                } elseif ($it[2] === 'bersih') {
                    $rBersihRow = $r;
                    $nilaiSel = "=B{$rKotorRow}+B{$rPotRow}";
                }

                $sheet->setCellValue("A{$r}", $it[0]);
                $sheet->setCellValue("B{$r}", $nilaiSel);
                $sheet->setCellValue("C{$r}", 'Rp');

                $catatan = '';
                if ($it[2] === 'bersih') {
                    $catatan = $it[1] < 0 ? 'Defisit / Piutang (Transfer Rp 0)' : 'Gaji Masuk Rekening';
                } elseif ($it[2] === 'potongan') {
                    $catatan = 'Potongan Pinjaman';
                }
                $sheet->setCellValue("D{$r}", $catatan);

                $sheet->getStyle("B{$r}")->getNumberFormat()->setFormatCode('#,##0');
                $sheet->getStyle("C{$r}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);

                if ($it[2] === 'kotor') {
                    $sheet->getStyle("A{$r}:D{$r}")->getFont()->setBold(true);
                    $sheet->getStyle("A{$r}:D{$r}")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB('FFF1F5F9');
                } elseif ($it[2] === 'potongan') {
                    $sheet->getStyle("A{$r}:D{$r}")->getFont()->setBold(true)->setColor(new Color('991B1B'));
                    $sheet->getStyle("A{$r}:D{$r}")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB('FFFEE2E2');
                } elseif ($it[2] === 'bersih') {
                    $warnaTeks = $it[1] < 0 ? '991B1B' : '065F46';
                    $warnaBg = $it[1] < 0 ? 'FFFEE2E2' : 'FFD1FAE5';
                    $sheet->getStyle("A{$r}:D{$r}")->getFont()->setBold(true)->setColor(new Color($warnaTeks));
                    $sheet->getStyle("A{$r}:D{$r}")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB($warnaBg);
                }

                $sheet->getStyle("A{$r}:D{$r}")->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN)->setColor(new Color('CBD5E1'));
                $sheet->getRowDimension($r)->setRowHeight(21);
                $r++;
            }

            if ($rBersihRow !== null) {
                $slipCoords[] = [
                    'jabatan' => $slip['jabatan'],
                    'nama' => $slip['nama'],
                    'rekening_bank' => $slip['rekening_bank'] ?? null,
                    'is_admin' => $slip['is_admin'],
                    'gaji_bersih' => $slip['gaji_bersih'],
                    'cellGajiBersih' => "B{$rBersihRow}",
                ];
                $bagianTransferRumus[] = "MAX(0,B{$rBersihRow})";
            }
            $r++;
        }

        // Grand Total Dana Gaji Ditransfer (Rumus MAX(0, ...) dari tiap slip bersih)
        $rGrandTotal = $r;
        $sheet->mergeCells("A{$r}:C{$r}");
        $labelTotalGaji = 'TOTAL DANA GAJI & PREMI DIBAYARKAN (TRANSFER KANTOR)';
        if ($totalDefisitGajiKru > 0) {
            $labelTotalGaji .= ' · Defisit/Piutang Kru: Rp ' . number_format($totalDefisitGajiKru, 0, ',', '.');
        }
        $sheet->setCellValue("A{$r}", $labelTotalGaji);
        $sheet->setCellValue("D{$r}", $bagianTransferRumus !== [] ? '=' . implode('+', $bagianTransferRumus) : $totalGajiTim);
        $sheet->getStyle("D{$r}")->getNumberFormat()->setFormatCode('#,##0');
        $sheet->getStyle("A{$r}:D{$r}")->getFont()->setBold(true)->setSize(11)->setColor(new Color('064E3B'));
        $sheet->getStyle("A{$r}:D{$r}")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB('FFECFDF5');
        $sheet->getStyle("A{$r}:D{$r}")->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN)->setColor(new Color('059669'));
        $sheet->getRowDimension($r)->setRowHeight(26);

        // Lebar kolom terukur
        $sheet->getColumnDimension('A')->setWidth(48);
        $sheet->getColumnDimension('B')->setWidth(20);
        $sheet->getColumnDimension('C')->setWidth(8);
        $sheet->getColumnDimension('D')->setWidth(32);

        return [
            'cellTotalGajiTim' => "D{$rGrandTotal}",
            'slips' => $slipCoords,
        ];
    }

    /**
     * SHEET 4: Rincian Pengeluaran Operasional + BBM, Bon Sparepart, Kasbon Kru, & Sewa/Transport/Lainnya.
     *
     * @param  \Illuminate\Support\Collection<int, PengeluaranOperasionalUnit>  $pengeluaran
     * @param  \Illuminate\Support\Collection<int, KasbonPersonil>  $kasbon
     * @param  \Illuminate\Support\Collection<int, TransaksiBbm>  $bbm
     */
    private function susunSheetRincianOperasional(
        Worksheet $sheet,
        ?Tim $tim,
        string $periode,
        $pengeluaran,
        $kasbon,
        $bbm,
        array $kasbonResolvedOwners = []
    ): array {
        $sheet->setShowGridLines(true);
        $sheet->getPageSetup()->setOrientation(PageSetup::ORIENTATION_LANDSCAPE);
        $sheet->getPageSetup()->setFitToWidth(1)->setFitToHeight(0);

        $sheet->mergeCells('A1:H1');
        $sheet->setCellValue('A1', 'RINCIAN PENGELUARAN KAS OPERASIONAL & BON UNIT');
        $sheet->getStyle('A1')->getFont()->setBold(true)->setSize(13)->setColor(new Color('0B2E24'));

        // TABEL 1: Operasional Lapangan
        $sheet->mergeCells('A3:H3');
        $sheet->setCellValue('A3', '1. OPERASIONAL LAPANGAN (SOLAR BBM, BELANJA LOGISTIK, ANTAR DRONE)');
        $sheet->getStyle('A3')->getFont()->setBold(true)->setSize(11)->setColor(new Color('FFFFFF'));
        $sheet->getStyle('A3')->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB('FF0F3D2F');
        $sheet->getRowDimension(3)->setRowHeight(24);

        $headers = ['A4' => 'NO', 'B4' => 'TANGGAL', 'C4' => 'KATEGORI', 'D4' => 'RINCIAN / KETERANGAN', 'E4' => 'JUMLAH (Rp)', 'F4' => 'YTD (Rp)', 'G4' => 'ALL YTD (Rp)', 'H4' => 'NO. BUKTI'];
        foreach ($headers as $cell => $t) {
            $sheet->setCellValue($cell, $t);
        }
        $sheet->getStyle('A4:H4')->getFont()->setBold(true);
        $sheet->getStyle('A4:H4')->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB('FFE2E8F0');
        $sheet->getStyle('A4:H4')->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $sheet->getRowDimension(4)->setRowHeight(24);

        $ops = $pengeluaran->where('kategori_biaya', PengeluaranOperasionalUnit::OPERASIONAL_LAPANGAN);

        $opsStart = 5;
        $r = 5;
        $no = 1;

        foreach ($ops as $p) {
            $nom = (float) $p->nominal;
            $ytdFormula = $r === $opsStart ? "=E{$r}" : "=F" . ($r - 1) . "+E{$r}";
            $sheet->setCellValue("A{$r}", $no++);
            $sheet->setCellValue("B{$r}", $p->tanggal_transaksi ? $p->tanggal_transaksi->format('d/m/Y') : '-');
            $sheet->setCellValue("C{$r}", ucwords(str_replace('_', ' ', $p->kategori_biaya)));
            $sheet->setCellValue("D{$r}", $p->keterangan);
            $sheet->setCellValue("E{$r}", $nom);
            $sheet->setCellValue("F{$r}", $ytdFormula);
            $sheet->setCellValue("G{$r}", $ytdFormula);
            $sheet->setCellValue("H{$r}", $p->nomor_bukti_pi ?? '-');

            $sheet->getStyle("A{$r}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            $sheet->getStyle("B{$r}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            $sheet->getStyle("H{$r}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            $sheet->getStyle("E{$r}:G{$r}")->getNumberFormat()->setFormatCode('#,##0');

            $bg = $no % 2 === 1 ? 'FFF8FAFC' : 'FFFFFFFF';
            $sheet->getStyle("A{$r}:H{$r}")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB($bg);
            $sheet->getStyle("A{$r}:H{$r}")->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN)->setColor(new Color('CBD5E1'));
            $sheet->getRowDimension($r)->setRowHeight(21);
            $r++;
        }

        // Gabungkan pembelian BBM terverifikasi agar cocok dengan total operasional di Rekap Profit & BAP
        foreach ($bbm as $b) {
            $nomBbm = (float) $b->total_biaya;
            $ytdFormula = $r === $opsStart ? "=E{$r}" : "=F" . ($r - 1) . "+E{$r}";
            $sheet->setCellValue("A{$r}", $no++);
            $sheet->setCellValue("B{$r}", $b->tanggal_transaksi ? $b->tanggal_transaksi->format('d/m/Y') : '-');
            $sheet->setCellValue("C{$r}", 'BBM Solar (Terverifikasi)');
            $sheet->setCellValue("D{$r}", 'Pembelian BBM: ' . ($b->jenisBbm?->nama_bbm ?? 'Solar') . ' (' . number_format((float) $b->jumlah_liter, 2, ',', '.') . ' L)');
            $sheet->setCellValue("E{$r}", $nomBbm);
            $sheet->setCellValue("F{$r}", $ytdFormula);
            $sheet->setCellValue("G{$r}", $ytdFormula);
            $sheet->setCellValue("H{$r}", $b->nomor_struk_nota ?? $b->nomor_transaksi);

            $sheet->getStyle("A{$r}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            $sheet->getStyle("B{$r}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            $sheet->getStyle("H{$r}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            $sheet->getStyle("E{$r}:G{$r}")->getNumberFormat()->setFormatCode('#,##0');

            $bg = $no % 2 === 1 ? 'FFF8FAFC' : 'FFFFFFFF';
            $sheet->getStyle("A{$r}:H{$r}")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB($bg);
            $sheet->getStyle("A{$r}:H{$r}")->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN)->setColor(new Color('CBD5E1'));
            $sheet->getRowDimension($r)->setRowHeight(21);
            $r++;
        }

        $opsEnd = $r - 1;
        $rOpsSubtotal = $r;
        $sumOpsFormula = $opsEnd >= $opsStart ? "=SUM(E{$opsStart}:E{$opsEnd})" : 0;
        $sheet->mergeCells("A{$r}:D{$r}");
        $sheet->setCellValue("A{$r}", 'SUBTOTAL OPERASIONAL LAPANGAN');
        $sheet->setCellValue("E{$r}", $sumOpsFormula);
        $sheet->setCellValue("F{$r}", $opsEnd >= $opsStart ? "=E{$r}" : 0);
        $sheet->setCellValue("G{$r}", $opsEnd >= $opsStart ? "=E{$r}" : 0);
        $sheet->getStyle("E{$r}:G{$r}")->getNumberFormat()->setFormatCode('#,##0');
        $sheet->getStyle("A{$r}:H{$r}")->getFont()->setBold(true);
        $sheet->getStyle("A{$r}:H{$r}")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB('FFE2E8F0');
        $sheet->getStyle("A{$r}:H{$r}")->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN)->setColor(new Color('94A3B8'));
        $sheet->getRowDimension($r)->setRowHeight(23);

        // TABEL 2: Bon Suku Cadang / Sparepart
        $r += 2;
        $sheet->mergeCells("A{$r}:H{$r}");
        $sheet->setCellValue("A{$r}", '2. BON SUKU CADANG / SPAREPART (DENGAN NOMOR PI RESMI)');
        $sheet->getStyle("A{$r}")->getFont()->setBold(true)->setSize(11)->setColor(new Color('FFFFFF'));
        $sheet->getStyle("A{$r}")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB('FF0284C7');
        $sheet->getRowDimension($r)->setRowHeight(24);

        $r++;
        $headersSp = ['A' . $r => 'NO', 'B' . $r => 'TANGGAL', 'C' . $r => 'NOMOR PI / BON', 'D' . $r => 'NAMA SUKU CADANG', 'E' . $r => 'JUMLAH (Rp)', 'F' . $r => 'YTD (Rp)', 'G' . $r => 'ALL YTD (Rp)', 'H' . $r => 'STATUS'];
        foreach ($headersSp as $cell => $t) {
            $sheet->setCellValue($cell, $t);
        }
        $sheet->getStyle("A{$r}:H{$r}")->getFont()->setBold(true);
        $sheet->getStyle("A{$r}:H{$r}")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB('FFE2E8F0');
        $sheet->getStyle("A{$r}:H{$r}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $sheet->getRowDimension($r)->setRowHeight(24);

        $sp = $pengeluaran->where('kategori_biaya', PengeluaranOperasionalUnit::SPAREPART);
        $r++;
        $spStart = $r;
        $noSp = 1;

        foreach ($sp as $s) {
            $nomSp = (float) $s->nominal;
            $ytdFormula = $r === $spStart ? "=E{$r}" : "=F" . ($r - 1) . "+E{$r}";
            $sheet->setCellValue("A{$r}", $noSp++);
            $sheet->setCellValue("B{$r}", $s->tanggal_transaksi ? $s->tanggal_transaksi->format('d/m/Y') : '-');
            $sheet->setCellValue("C{$r}", $s->nomor_bukti_pi ?? '-');
            $sheet->setCellValue("D{$r}", $s->keterangan);
            $sheet->setCellValue("E{$r}", $nomSp);
            $sheet->setCellValue("F{$r}", $ytdFormula);
            $sheet->setCellValue("G{$r}", $ytdFormula);
            $sheet->setCellValue("H{$r}", 'Terpasang');

            $sheet->getStyle("A{$r}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            $sheet->getStyle("B{$r}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            $sheet->getStyle("C{$r}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            $sheet->getStyle("H{$r}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            $sheet->getStyle("E{$r}:G{$r}")->getNumberFormat()->setFormatCode('#,##0');

            $bg = $noSp % 2 === 1 ? 'FFF8FAFC' : 'FFFFFFFF';
            $sheet->getStyle("A{$r}:H{$r}")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB($bg);
            $sheet->getStyle("A{$r}:H{$r}")->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN)->setColor(new Color('CBD5E1'));
            $sheet->getRowDimension($r)->setRowHeight(21);
            $r++;
        }

        $spEnd = $r - 1;
        $rSpSubtotal = $r;
        $sumSpFormula = $spEnd >= $spStart ? "=SUM(E{$spStart}:E{$spEnd})" : 0;
        $sheet->mergeCells("A{$r}:D{$r}");
        $sheet->setCellValue("A{$r}", 'SUBTOTAL BON SUKU CADANG (SPAREPART)');
        $sheet->setCellValue("E{$r}", $sumSpFormula);
        $sheet->setCellValue("F{$r}", $spEnd >= $spStart ? "=E{$r}" : 0);
        $sheet->setCellValue("G{$r}", $spEnd >= $spStart ? "=E{$r}" : 0);
        $sheet->getStyle("E{$r}:G{$r}")->getNumberFormat()->setFormatCode('#,##0');
        $sheet->getStyle("A{$r}:H{$r}")->getFont()->setBold(true);
        $sheet->getStyle("A{$r}:H{$r}")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB('FFE0F2FE');
        $sheet->getStyle("A{$r}:H{$r}")->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN)->setColor(new Color('94A3B8'));
        $sheet->getRowDimension($r)->setRowHeight(23);

        // TABEL 3: Bon Dana Cash / Kasbon Kru
        $r += 2;
        $sheet->mergeCells("A{$r}:H{$r}");
        $sheet->setCellValue("A{$r}", '3. BON DANA CASH / KASBON KRU LAPANGAN');
        $sheet->getStyle("A{$r}")->getFont()->setBold(true)->setSize(11)->setColor(new Color('FFFFFF'));
        $sheet->getStyle("A{$r}")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB('FF1E3A8A');
        $sheet->getRowDimension($r)->setRowHeight(24);

        $r++;
        $headersKb = ['A' . $r => 'NO', 'B' . $r => 'TANGGAL', 'C' . $r => 'NAMA KRU', 'D' . $r => 'KEPERLUAN KASBON', 'E' . $r => 'JUMLAH (Rp)', 'F' . $r => 'YTD (Rp)', 'G' . $r => 'ALL YTD (Rp)', 'H' . $r => 'STATUS', 'I' . $r => 'KODE SLIP'];
        foreach ($headersKb as $cell => $t) {
            $sheet->setCellValue($cell, $t);
        }
        $sheet->getStyle("A{$r}:I{$r}")->getFont()->setBold(true);
        $sheet->getStyle("A{$r}:I{$r}")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB('FFE2E8F0');
        $sheet->getStyle("A{$r}:I{$r}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $sheet->getRowDimension($r)->setRowHeight(24);

        $r++;
        $kbStart = $r;
        $noKb = 1;

        foreach ($kasbon as $k) {
            $nomKb = (float) $k->jumlah_kasbon;
            $ytdFormula = $r === $kbStart ? "=E{$r}" : "=F" . ($r - 1) . "+E{$r}";
            $isMinLalu = ($k->jenis_potongan ?? KasbonPersonil::POTONGAN_KASBON_CASH) === KasbonPersonil::POTONGAN_MIN_HASIL_BULAN_LALU;
            $statusKb = $isMinLalu
                ? 'Min Hasil Bulan Lalu'
                : ($k->status_lunas ? 'Lunas' : 'Dipotong Gaji');
            $ownerSlipNama = $kasbonResolvedOwners[$k->id] ?? $k->nama_personil;
            $kodeSlip = ($isMinLalu ? 'MIN_HASIL|' : 'KASBON_CASH|') . $ownerSlipNama;
            $sheet->setCellValue("A{$r}", $noKb++);
            $sheet->setCellValue("B{$r}", $k->tanggal_kasbon ? $k->tanggal_kasbon->format('d/m/Y') : '-');
            $sheet->setCellValue("C{$r}", $k->nama_personil . ' (' . strtoupper($k->peran_kru) . ')');
            $sheet->setCellValue("D{$r}", $k->keterangan ?? 'Kasbon Operasional');
            $sheet->setCellValue("E{$r}", $nomKb);
            $sheet->setCellValue("F{$r}", $ytdFormula);
            $sheet->setCellValue("G{$r}", $ytdFormula);
            $sheet->setCellValue("H{$r}", $statusKb);
            $sheet->setCellValue("I{$r}", $kodeSlip);

            $sheet->getStyle("A{$r}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            $sheet->getStyle("B{$r}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            $sheet->getStyle("H{$r}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            $sheet->getStyle("E{$r}:G{$r}")->getNumberFormat()->setFormatCode('#,##0');

            $bg = $noKb % 2 === 1 ? 'FFF8FAFC' : 'FFFFFFFF';
            $sheet->getStyle("A{$r}:I{$r}")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB($bg);
            $sheet->getStyle("A{$r}:I{$r}")->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN)->setColor(new Color('CBD5E1'));
            $sheet->getRowDimension($r)->setRowHeight(21);
            $r++;
        }

        $kbEnd = $r - 1;
        $rKbSubtotal = $r;
        $sumKbFormula = $kbEnd >= $kbStart
            ? "=SUMIF(H{$kbStart}:H{$kbEnd},\"<>Min Hasil Bulan Lalu\",E{$kbStart}:E{$kbEnd})"
            : 0;
        $sheet->mergeCells("A{$r}:D{$r}");
        $sheet->setCellValue("A{$r}", 'SUBTOTAL BON DANA CASH / KASBON KRU');
        $sheet->setCellValue("E{$r}", $sumKbFormula);
        $sheet->setCellValue("F{$r}", $kbEnd >= $kbStart ? "=E{$r}" : 0);
        $sheet->setCellValue("G{$r}", $kbEnd >= $kbStart ? "=E{$r}" : 0);
        $sheet->getStyle("E{$r}:G{$r}")->getNumberFormat()->setFormatCode('#,##0');
        $sheet->getStyle("A{$r}:H{$r}")->getFont()->setBold(true);
        $sheet->getStyle("A{$r}:H{$r}")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB('FFFEF3C7');
        $sheet->getStyle("A{$r}:H{$r}")->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN)->setColor(new Color('94A3B8'));
        $sheet->getRowDimension($r)->setRowHeight(23);

        // TABEL 4: Rental Mobil, Rental Ketek, Upah Langsir & Pengeluaran Lain-lain
        $r += 2;
        $sheet->mergeCells("A{$r}:H{$r}");
        $sheet->setCellValue("A{$r}", '4. RENTAL MOBIL, RENTAL KETEK, UPAH LANGSIR & BIAYA LAIN-LAIN');
        $sheet->getStyle("A{$r}")->getFont()->setBold(true)->setSize(11)->setColor(new Color('FFFFFF'));
        $sheet->getStyle("A{$r}")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB('FF6D28D9');
        $sheet->getRowDimension($r)->setRowHeight(24);

        $r++;
        $headersLain = ['A' . $r => 'NO', 'B' . $r => 'TANGGAL', 'C' . $r => 'KATEGORI', 'D' . $r => 'RINCIAN / KETERANGAN', 'E' . $r => 'JUMLAH (Rp)', 'F' . $r => 'YTD (Rp)', 'G' . $r => 'ALL YTD (Rp)', 'H' . $r => 'NO. BUKTI'];
        foreach ($headersLain as $cell => $t) {
            $sheet->setCellValue($cell, $t);
        }
        $sheet->getStyle("A{$r}:H{$r}")->getFont()->setBold(true);
        $sheet->getStyle("A{$r}:H{$r}")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB('FFE2E8F0');
        $sheet->getStyle("A{$r}:H{$r}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $sheet->getRowDimension($r)->setRowHeight(24);

        $lainOps = $pengeluaran->whereIn('kategori_biaya', [
            PengeluaranOperasionalUnit::RENTAL_MOBIL,
            PengeluaranOperasionalUnit::RENTAL_KETEK,
            PengeluaranOperasionalUnit::UPAH_LANGSIR,
            PengeluaranOperasionalUnit::ANGSURAN_MOBIL,
            PengeluaranOperasionalUnit::ASET,
            PengeluaranOperasionalUnit::MAINTENANCE,
            PengeluaranOperasionalUnit::UJROH,
            PengeluaranOperasionalUnit::BON_PRIBADI,
            PengeluaranOperasionalUnit::LAIN_LAIN,
        ]);

        $r++;
        $t4Start = $r;
        $noLain = 1;

        foreach ($lainOps as $lItem) {
            $nomL = (float) $lItem->nominal;
            $ytdFormula = $r === $t4Start ? "=E{$r}" : "=F" . ($r - 1) . "+E{$r}";
            $ketVendor = trim((string) ($lItem->nama_vendor ?? '')) !== '' ? ' [Vendor: ' . $lItem->nama_vendor . ']' : '';
            $sheet->setCellValue("A{$r}", $noLain++);
            $sheet->setCellValue("B{$r}", $lItem->tanggal_transaksi ? $lItem->tanggal_transaksi->format('d/m/Y') : '-');
            $sheet->setCellValue("C{$r}", ucwords(str_replace('_', ' ', $lItem->kategori_biaya)));
            $sheet->setCellValue("D{$r}", $lItem->keterangan . $ketVendor);
            $sheet->setCellValue("E{$r}", $nomL);
            $sheet->setCellValue("F{$r}", $ytdFormula);
            $sheet->setCellValue("G{$r}", $ytdFormula);
            $sheet->setCellValue("H{$r}", $lItem->nomor_bukti_pi ?? '-');

            $sheet->getStyle("A{$r}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            $sheet->getStyle("B{$r}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            $sheet->getStyle("H{$r}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            $sheet->getStyle("E{$r}:G{$r}")->getNumberFormat()->setFormatCode('#,##0');

            $bg = $noLain % 2 === 1 ? 'FFF8FAFC' : 'FFFFFFFF';
            $sheet->getStyle("A{$r}:H{$r}")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB($bg);
            $sheet->getStyle("A{$r}:H{$r}")->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN)->setColor(new Color('CBD5E1'));
            $sheet->getRowDimension($r)->setRowHeight(21);
            $r++;
        }

        $t4End = $r - 1;
        $rT4Subtotal = $r;
        $sumT4Formula = $t4End >= $t4Start ? "=SUM(E{$t4Start}:E{$t4End})" : 0;
        $sheet->mergeCells("A{$r}:D{$r}");
        $sheet->setCellValue("A{$r}", 'SUBTOTAL RENTAL, KETEK, LANGSIR & LAIN-LAIN');
        $sheet->setCellValue("E{$r}", $sumT4Formula);
        $sheet->setCellValue("F{$r}", $t4End >= $t4Start ? "=E{$r}" : 0);
        $sheet->setCellValue("G{$r}", $t4End >= $t4Start ? "=E{$r}" : 0);
        $sheet->getStyle("E{$r}:G{$r}")->getNumberFormat()->setFormatCode('#,##0');
        $sheet->getStyle("A{$r}:H{$r}")->getFont()->setBold(true);
        $sheet->getStyle("A{$r}:H{$r}")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB('FFEDE9FE');
        $sheet->getStyle("A{$r}:H{$r}")->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN)->setColor(new Color('94A3B8'));
        $sheet->getRowDimension($r)->setRowHeight(23);

        // Lebar kolom terukur
        $sheet->getColumnDimension('A')->setWidth(6);
        $sheet->getColumnDimension('B')->setWidth(13);
        $sheet->getColumnDimension('C')->setWidth(22);
        $sheet->getColumnDimension('D')->setWidth(38);
        $sheet->getColumnDimension('E')->setWidth(18);
        $sheet->getColumnDimension('F')->setWidth(18);
        $sheet->getColumnDimension('G')->setWidth(18);
        $sheet->getColumnDimension('H')->setWidth(20);
        $sheet->getColumnDimension('I')->setWidth(22);

        return [
            'cellOperasional' => "E{$rOpsSubtotal}",
            'cellSparepart' => "E{$rSpSubtotal}",
            'cellKasbon' => "E{$rKbSubtotal}",
            'cellLainTotal' => "E{$rT4Subtotal}",
            'kbStart' => $kbStart,
            'kbEnd' => $kbEnd,
            't4Start' => $t4Start,
            't4End' => $t4End,
        ];
    }

    /**
     * SHEET 5: Ransum & Kantin Distrik.
     *
     * @param  array<int, array{jabatan: string, nama: string, potongan: float}>  $daftarKruRansum
     */
    private function susunSheetRansumKantin(
        Worksheet $sheet,
        ?Tim $tim,
        string $periode,
        $pengeluaran,
        array $daftarKruRansum,
        int $jumlahKruRansum = 3,
        array $rekapVendorKantin = [],
        array $ransumResolvedTargets = []
    ): array {
        $sheet->setShowGridLines(true);
        $sheet->getPageSetup()->setFitToWidth(1)->setFitToHeight(0);

        $sheet->mergeCells('A1:H1');
        $sheet->setCellValue('A1', 'REKAPITULASI BON RANSUM & KANTIN DISTRIK');
        $sheet->getStyle('A1')->getFont()->setBold(true)->setSize(13)->setColor(new Color('0B2E24'));

        // TABEL 1: Bon Ransum
        $sheet->mergeCells('A3:H3');
        $sheet->setCellValue('A3', '1. BON RANSUM & KONSUMSI TIM DRONE');
        $sheet->getStyle('A3')->getFont()->setBold(true)->setSize(11)->setColor(new Color('FFFFFF'));
        $sheet->getStyle('A3')->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB('FF16A34A');
        $sheet->getRowDimension(3)->setRowHeight(24);

        $headers = ['A4' => 'NO', 'B4' => 'TANGGAL', 'C4' => 'WARUNG & KETERANGAN', 'D4' => 'NOMINAL (Rp)', 'E4' => 'PEMBAGIAN', 'F4' => 'BEBAN / KRU', 'G4' => 'JML KRU', 'H4' => 'BEBAN/KRU (Rp)'];
        foreach ($headers as $cell => $t) {
            $sheet->setCellValue($cell, $t);
        }
        $sheet->getStyle('A4:H4')->getFont()->setBold(true);
        $sheet->getStyle('A4:H4')->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB('FFE2E8F0');
        $sheet->getStyle('A4:H4')->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $sheet->getRowDimension(4)->setRowHeight(24);

        $ransumItems = $pengeluaran->where('kategori_biaya', PengeluaranOperasionalUnit::RANSUM_KANTIN);
        $r = 5;
        $no = 1;
        $totalRansum = 0.0;

        $ransumStart = $r;
        $ransumEnd = $r - 1;
        foreach ($ransumItems as $item) {
            $nom = (float) $item->nominal;
            $ketVendor = trim((string) ($item->nama_vendor ?? '')) !== '' ? '[' . $item->nama_vendor . '] ' . $item->keterangan : $item->keterangan;
            $resolvedNames = array_key_exists($item->id, $ransumResolvedTargets)
                ? $ransumResolvedTargets[$item->id]
                : (is_array($item->target_personil_kantin) ? array_values(array_filter($item->target_personil_kantin)) : []);
            $modeLabel = ($item->mode_pembebanan_kantin === PengeluaranOperasionalUnit::MODE_KANTIN_PERORANGAN && $resolvedNames !== [])
                ? 'Khusus Perorangan'
                : ($resolvedNames !== [] ? 'Patungan (' . count($resolvedNames) . ' Kru)' : 'Dibagi ' . max(1, $jumlahKruRansum) . ' Kru');
            $bebanLabel = $resolvedNames !== [] ? '| ' . implode(' | ', $resolvedNames) . ' |' : '| SELURUH KRU AKTIF |';
            $jmlPesertaBaris = $resolvedNames !== [] ? max(1, count($resolvedNames)) : max(1, $jumlahKruRansum);

            $sheet->setCellValue("A{$r}", $no++);
            $sheet->setCellValue("B{$r}", $item->tanggal_transaksi ? $item->tanggal_transaksi->format('d/m/Y') : '-');
            $sheet->setCellValue("C{$r}", $ketVendor);
            $sheet->setCellValue("D{$r}", $nom);
            $sheet->setCellValue("E{$r}", $modeLabel);
            $sheet->setCellValue("F{$r}", $bebanLabel);
            $sheet->setCellValue("G{$r}", $jmlPesertaBaris);
            $sheet->setCellValue("H{$r}", "=D{$r}/G{$r}");

            $sheet->getStyle("A{$r}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            $sheet->getStyle("B{$r}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            $sheet->getStyle("E{$r}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            $sheet->getStyle("G{$r}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            $sheet->getStyle("D{$r}")->getNumberFormat()->setFormatCode('#,##0');
            $sheet->getStyle("H{$r}")->getNumberFormat()->setFormatCode('#,##0');

            $bg = $no % 2 === 1 ? 'FFF8FAFC' : 'FFFFFFFF';
            $sheet->getStyle("A{$r}:H{$r}")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB($bg);
            $sheet->getStyle("A{$r}:H{$r}")->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN)->setColor(new Color('CBD5E1'));
            $sheet->getRowDimension($r)->setRowHeight(21);
            $ransumEnd = $r;
            $totalRansum += $nom;
            $r++;
        }

        $rTotalRansum = $r;
        $sheet->mergeCells("A{$r}:C{$r}");
        $sheet->setCellValue("A{$r}", 'TOTAL BON RANSUM BULAN BERJALAN');
        $sheet->setCellValue("D{$r}", $ransumEnd >= $ransumStart ? "=SUM(D{$ransumStart}:D{$ransumEnd})" : 0);
        $sheet->setCellValue("E{$r}", '100%');
        $sheet->setCellValue("F{$r}", '-');
        $sheet->setCellValue("G{$r}", '-');
        $sheet->setCellValue("H{$r}", '-');
        $sheet->getStyle("D{$r}")->getNumberFormat()->setFormatCode('#,##0');
        $sheet->getStyle("A{$r}:H{$r}")->getFont()->setBold(true);
        $sheet->getStyle("A{$r}:H{$r}")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB('FFDCFCE7');
        $sheet->getStyle("A{$r}:H{$r}")->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN)->setColor(new Color('94A3B8'));
        $sheet->getRowDimension($r)->setRowHeight(24);

        // TABEL 2: Pembagian Ransum per Personil
        $r += 2;
        $sheet->mergeCells("A{$r}:F{$r}");
        $sheet->setCellValue("A{$r}", '2. PEMBAGIAN BEBAN RANSUM PER PERSONIL (DIPOTONG DI SLIP GAJI)');
        $sheet->getStyle("A{$r}")->getFont()->setBold(true)->setSize(11)->setColor(new Color('FFFFFF'));
        $sheet->getStyle("A{$r}")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB('FF1E3A8A');
        $sheet->getRowDimension($r)->setRowHeight(24);

        $r++;
        $sheet->setCellValue("A{$r}", 'NO');
        $sheet->mergeCells("B{$r}:C{$r}");
        $sheet->setCellValue("B{$r}", 'NAMA KRU LAPANGAN');
        $sheet->setCellValue("D{$r}", 'POTONGAN (1/' . max(1, $jumlahKruRansum) . ' BAGIAN)');
        $sheet->mergeCells("E{$r}:F{$r}");
        $sheet->setCellValue("E{$r}", 'STATUS POTONGAN');
        $sheet->getStyle("A{$r}:F{$r}")->getFont()->setBold(true);
        $sheet->getStyle("A{$r}:F{$r}")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB('FFE2E8F0');
        $sheet->getStyle("A{$r}:F{$r}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $sheet->getRowDimension($r)->setRowHeight(24);

        $r++;
        $kruStart = $r;
        $kruEnd = $r - 1;
        $kruPotonganCells = [];
        foreach ($daftarKruRansum as $idxKru => $k) {
            $sheet->setCellValue("A{$r}", (string) ($idxKru + 1));
            $sheet->mergeCells("B{$r}:C{$r}");
            $sheet->setCellValue("B{$r}", $k['nama'] . ' (' . ucwords(strtolower($k['jabatan'])) . ')');
            $valPotonganFormula = $ransumEnd >= $ransumStart
                ? "=SUMIF(\$F\${$ransumStart}:\$F\${$ransumEnd},\"*| {$k['nama']} |*\",\$H\${$ransumStart}:\$H\${$ransumEnd})+SUMIF(\$F\${$ransumStart}:\$F\${$ransumEnd},\"| SELURUH KRU AKTIF |\",\$H\${$ransumStart}:\$H\${$ransumEnd})"
                : 0;
            $sheet->setCellValue("D{$r}", $valPotonganFormula);
            $sheet->mergeCells("E{$r}:F{$r}");
            $sheet->setCellValue("E{$r}", 'Dipotong dari Slip Gaji');

            $sheet->getStyle("A{$r}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            $sheet->getStyle("D{$r}")->getNumberFormat()->setFormatCode('#,##0');
            $sheet->getStyle("A{$r}:F{$r}")->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN)->setColor(new Color('CBD5E1'));
            $sheet->getRowDimension($r)->setRowHeight(21);
            $kruPotonganCells[$k['nama']] = "D{$r}";
            $kruEnd = $r;
            $r++;
        }

        $rTotalPotongan = $r;
        $sheet->mergeCells("A{$r}:C{$r}");
        $sheet->setCellValue("A{$r}", 'TOTAL POTONGAN RANSUM KRU');
        $sheet->setCellValue("D{$r}", $kruEnd >= $kruStart ? "=SUM(D{$kruStart}:D{$kruEnd})" : 0);
        $sheet->mergeCells("E{$r}:F{$r}");
        $sheet->setCellValue("E{$r}", 'Tercatat di Slip Gaji');
        $sheet->getStyle("D{$r}")->getNumberFormat()->setFormatCode('#,##0');
        $sheet->getStyle("A{$r}:F{$r}")->getFont()->setBold(true);
        $sheet->getStyle("A{$r}:F{$r}")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB('FFE0E7FF');
        $sheet->getStyle("A{$r}:F{$r}")->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN)->setColor(new Color('94A3B8'));
        $sheet->getRowDimension($r)->setRowHeight(24);

        $vendorCoords = [];
        if ($rekapVendorKantin !== []) {
            $r += 2;
            $sheet->mergeCells("A{$r}:F{$r}");
            $sheet->setCellValue("A{$r}", '3. REKAP TAGIHAN & REKENING WARUNG / KANTIN DISTRIK');
            $sheet->getStyle("A{$r}")->getFont()->setBold(true)->setSize(11)->setColor(new Color('FFFFFF'));
            $sheet->getStyle("A{$r}")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB('FF0F766E');
            $sheet->getRowDimension($r)->setRowHeight(24);

            $r++;
            $sheet->setCellValue("A{$r}", 'NO');
            $sheet->mergeCells("B{$r}:C{$r}");
            $sheet->setCellValue("B{$r}", 'NAMA WARUNG / VENDOR');
            $sheet->setCellValue("D{$r}", 'TOTAL TAGIHAN (Rp)');
            $sheet->mergeCells("E{$r}:F{$r}");
            $sheet->setCellValue("E{$r}", 'BANK & NO. REKENING TUJUAN');
            $sheet->getStyle("A{$r}:F{$r}")->getFont()->setBold(true);
            $sheet->getStyle("A{$r}:F{$r}")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB('FFE2E8F0');
            $sheet->getStyle("A{$r}:F{$r}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            $sheet->getRowDimension($r)->setRowHeight(24);

            foreach ($rekapVendorKantin as $idxV => $vk) {
                $r++;
                $rekVendorTeks = trim((string) ($vk['bank_vendor'] ?? '') . ' ' . (string) ($vk['no_rekening_vendor'] ?? ''));
                if (! empty($vk['atas_nama_vendor'])) {
                    $rekVendorTeks .= ' (a.n. ' . $vk['atas_nama_vendor'] . ')';
                }
                $sheet->setCellValue("A{$r}", (string) ($idxV + 1));
                $sheet->mergeCells("B{$r}:C{$r}");
                $sheet->setCellValue("B{$r}", $vk['nama_vendor']);
                $sheet->setCellValue("D{$r}", $vk['total']);
                $sheet->mergeCells("E{$r}:F{$r}");
                $sheet->setCellValue("E{$r}", trim($rekVendorTeks) ?: '-');
                $sheet->getStyle("A{$r}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
                $sheet->getStyle("D{$r}")->getNumberFormat()->setFormatCode('#,##0');
                $sheet->getStyle("A{$r}:F{$r}")->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN)->setColor(new Color('CBD5E1'));
                $sheet->getRowDimension($r)->setRowHeight(21);
                $vendorCoords[] = [
                    'nama_vendor' => $vk['nama_vendor'],
                    'rekening' => trim($rekVendorTeks) ?: '-',
                    'total' => $vk['total'],
                    'cellTotal' => "D{$r}",
                ];
            }
        }

        // Lebar kolom terukur
        $sheet->getColumnDimension('A')->setWidth(6);
        $sheet->getColumnDimension('B')->setWidth(14);
        $sheet->getColumnDimension('C')->setWidth(40);
        $sheet->getColumnDimension('D')->setWidth(20);
        $sheet->getColumnDimension('E')->setWidth(18);
        $sheet->getColumnDimension('F')->setWidth(28);
        $sheet->getColumnDimension('G')->setWidth(10);
        $sheet->getColumnDimension('H')->setWidth(18);

        return [
            'cellTotalRansum' => "D{$rTotalRansum}",
            'cellTotalPotongan' => "D{$rTotalPotongan}",
            'kruPotonganCells' => $kruPotonganCells,
            'vendors' => $vendorCoords,
        ];
    }

    /**
     * SHEET 7: Berita Acara Pembayaran (BAP).
     * Mengikuti format resmi 2-blok PDF halaman 7:
     *   Blok 1: Rincian Bon Operasional (Rp 26.944.001)
     *   Blok 2: Pembayaran Kantor (Rp 19.972.501)
     *   Rekapitulasi Akhir & Profit Bersih Ditransfer (Rp 10.403.498)
     */
    /**
     * SHEET 7: Berita Acara Pembayaran (BAP).
     *
     * @param  array<int, array<string, mixed>>  $daftarSlipKru
     */
    private function susunSheetBapPembayaran(
        Worksheet $sheet,
        ?Tim $tim,
        string $periode,
        float $hasilBersih80,
        float $operasional,
        float $sparepart,
        float $kasbonKru,
        float $lainLain,
        array $daftarSlipKru,
        float $totalGajiTim,
        float $enterteint,
        float $ransum,
        float $rentalMobil,
        float $rentalKetek,
        float $upahLangsir,
        float $bonPribadi,
        float $profitDitransfer,
        float $persenBersihUnit = 80.0,
        float $klaimMapping = 0.0,
        array $ekstra = [],
        array $coordsProfit = [],
        array $coordsGaji = []
    ): void {
        $sheet->setShowGridLines(true);
        $sheet->getPageSetup()->setFitToWidth(1)->setFitToHeight(0);

        $unitLabel = ($tim?->drone?->nomor_drone ?? 'DRONE BERTUAH') . ' - ' . ($tim?->drone?->tipe_drone ?? 'T50');

        $sheet->mergeCells('A1:F1');
        $sheet->setCellValue('A1', 'BERITA ACARA PEMBAYARAN (BAP) & PROFIT UNIT');
        $sheet->getStyle('A1')->getFont()->setBold(true)->setSize(14)->setColor(new Color('0B2E24'));

        $sheet->mergeCells('A2:F2');
        $sheet->setCellValue('A2', 'UNIT: ' . $unitLabel . ' | PERIODE: ' . $periode . ' — FORMAT RESMI 2-BLOK');
        $sheet->getStyle('A2')->getFont()->setSize(10)->setColor(new Color('5B6C64'))->setBold(true);

        $cb = $coordsProfit['cellBiaya'] ?? [];
        $linkProfit = fn (string $k, float $fallback) => ! empty($cb[$k]) ? "='Rekap Profit & Bon'!{$cb[$k]}" : $fallback;

        // BLOK 1: RINCIAN BON OPERASIONAL
        $sheet->mergeCells('A4:F4');
        $sheet->setCellValue('A4', 'BLOK 1: RINCIAN BON OPERASIONAL UNIT DRONE BERTUAH');
        $sheet->getStyle('A4')->getFont()->setBold(true)->setSize(11)->setColor(new Color('FFFFFF'));
        $sheet->getStyle('A4')->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB('FF0F3D2F');
        $sheet->getRowDimension(4)->setRowHeight(25);

        $rowsRincian = [
            ['1. Operasional Lapangan (Solar BBM, Belanja Logistik)', $linkProfit('operasional', $operasional)],
            ['2. Bon Suku Cadang / Sparepart (PI Resmi)', $linkProfit('sparepart', $sparepart)],
            ['3. Bon Dana Cash / Kasbon Kru Lapangan', $linkProfit('kasbon', $kasbonKru)],
        ];
        if ($lainLain > 0) {
            $rowsRincian[] = ['4. Pengeluaran Lain-lain Operasional', $linkProfit('lain_lain', $lainLain)];
        }
        if (($ekstra['totalBiayaKhusus'] ?? 0) > 0) {
            $khususFormulaParts = [];
            foreach (['angsuran_mobil', 'aset', 'maintenance', 'ujroh'] as $kKh) {
                if (! empty($cb[$kKh])) {
                    $khususFormulaParts[] = "'Rekap Profit & Bon'!{$cb[$kKh]}";
                }
            }
            $valKhusus = $khususFormulaParts !== [] ? '=' . implode('+', $khususFormulaParts) : (float) $ekstra['totalBiayaKhusus'];
            $rowsRincian[] = ['5. Angsuran Mobil, Aset, Maintenance & Ujroh', $valKhusus];
        }

        $r = 5;
        $b1Start = $r;
        foreach ($rowsRincian as $idx => $item) {
            $sheet->mergeCells("A{$r}:C{$r}");
            $sheet->setCellValue("A{$r}", $item[0]);
            $sheet->setCellValue("D{$r}", $item[1]);
            $sheet->setCellValue("E{$r}", 'Rp');
            $sheet->getStyle("D{$r}")->getNumberFormat()->setFormatCode('#,##0');
            $sheet->getStyle("E{$r}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);

            $bg = $idx % 2 === 1 ? 'FFF8FAFC' : 'FFFFFFFF';
            $sheet->getStyle("A{$r}:F{$r}")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB($bg);
            $sheet->getStyle("A{$r}:F{$r}")->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN)->setColor(new Color('CBD5E1'));
            $sheet->getRowDimension($r)->setRowHeight(21);
            $r++;
        }
        $b1End = $r - 1;
        $rB1Total = $r;

        // Total Rincian Row (Sejajar di Kolom F)
        $sheet->mergeCells("A{$r}:E{$r}");
        $sheet->setCellValue("A{$r}", 'TOTAL RINCIAN BON OPERASIONAL');
        $sheet->setCellValue("F{$r}", $b1End >= $b1Start ? "=SUM(D{$b1Start}:D{$b1End})" : 0);
        $sheet->getStyle("F{$r}")->getNumberFormat()->setFormatCode('#,##0');
        $sheet->getStyle("A{$r}:F{$r}")->getFont()->setBold(true)->setColor(new Color('991B1B'));
        $sheet->getStyle("A{$r}:F{$r}")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB('FFFEE2E2');
        $sheet->getStyle("A{$r}:F{$r}")->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN)->setColor(new Color('94A3B8'));
        $sheet->getRowDimension($r)->setRowHeight(24);
        $r += 2;

        // BLOK 2: PEMBAYARAN KANTOR
        $sheet->mergeCells("A{$r}:F{$r}");
        $sheet->setCellValue("A{$r}", 'BLOK 2: PEMBAYARAN LANGSUNG KANTOR (TRANSFER KRU & VENDOR)');
        $sheet->getStyle("A{$r}")->getFont()->setBold(true)->setSize(11)->setColor(new Color('FFFFFF'));
        $sheet->getStyle("A{$r}")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB('FF1E3A8A');
        $sheet->getRowDimension($r)->setRowHeight(25);
        $r++;

        $slipRefs = $coordsGaji['slips'] ?? [];
        $gajiItems = [
            ['Gaji Tim :', null],
        ];
        foreach ($daftarSlipKru as $idxSlip => $slip) {
            $labelKru = $slip['is_admin']
                ? 'ADM TIARA / TIM'
                : ucwords(strtolower($slip['jabatan'])) . ' (' . strtoupper((string) $slip['nama']) . ')';
            if ($slip['gaji_bersih'] < 0) {
                $labelKru .= ' [Defisit Rp ' . number_format(abs($slip['gaji_bersih']), 0, ',', '.') . ']';
            }
            $valSlip = ! empty($slipRefs[$idxSlip]['cellGajiBersih'])
                ? "=MAX(0,'Slip Gaji'!{$slipRefs[$idxSlip]['cellGajiBersih']})"
                : $slip['gaji_dibayar'];
            $gajiItems[] = [$labelKru, $valSlip];
        }

        $b2Start = $r;
        $gajiNumStart = $r + 1;
        foreach ($gajiItems as $idx => $g) {
            $sheet->mergeCells("B{$r}:C{$r}");
            $sheet->setCellValue("B{$r}", $g[0]);
            if ($g[1] !== null) {
                $sheet->setCellValue("D{$r}", $g[1]);
                $sheet->setCellValue("E{$r}", 'Rp');
                $sheet->getStyle("D{$r}")->getNumberFormat()->setFormatCode('#,##0');
                $sheet->getStyle("E{$r}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            } else {
                $sheet->getStyle("B{$r}")->getFont()->setBold(true);
            }

            if ($idx === count($gajiItems) - 1) {
                $sheet->setCellValue("F{$r}", "=SUM(D{$gajiNumStart}:D{$r})");
                $sheet->getStyle("F{$r}")->getNumberFormat()->setFormatCode('#,##0');
                $sheet->getStyle("F{$r}")->getFont()->setBold(true);
            }

            $bg = $idx % 2 === 1 ? 'FFF8FAFC' : 'FFFFFFFF';
            $sheet->getStyle("A{$r}:F{$r}")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB($bg);
            $sheet->getStyle("A{$r}:F{$r}")->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN)->setColor(new Color('CBD5E1'));
            $sheet->getRowDimension($r)->setRowHeight(21);
            $r++;
        }

        // Enterteint
        $valEnterteintBap = $linkProfit('enterteint', $enterteint);
        $sheet->mergeCells("B{$r}:C{$r}");
        $sheet->setCellValue("B{$r}", 'Enterteint Lapangan (' . $periode . ')');
        $sheet->setCellValue("D{$r}", $valEnterteintBap);
        $sheet->setCellValue("E{$r}", 'Rp');
        $sheet->setCellValue("F{$r}", "=D{$r}");
        $sheet->getStyle("D{$r}:F{$r}")->getNumberFormat()->setFormatCode('#,##0');
        $sheet->getStyle("E{$r}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $sheet->getStyle("F{$r}")->getFont()->setBold(true);
        $sheet->getStyle("A{$r}:F{$r}")->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN)->setColor(new Color('CBD5E1'));
        $sheet->getRowDimension($r)->setRowHeight(21);
        $r++;

        // Bon Ransum
        $valRansumBap = $linkProfit('ransum', $ransum);
        $sheet->mergeCells("B{$r}:C{$r}");
        $sheet->setCellValue("B{$r}", 'Bon Ransum & Logistik Tim');
        $sheet->setCellValue("D{$r}", $valRansumBap);
        $sheet->setCellValue("E{$r}", 'Rp');
        $sheet->setCellValue("F{$r}", "=D{$r}");
        $sheet->getStyle("D{$r}:F{$r}")->getNumberFormat()->setFormatCode('#,##0');
        $sheet->getStyle("E{$r}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $sheet->getStyle("F{$r}")->getFont()->setBold(true);
        $sheet->getStyle("A{$r}:F{$r}")->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN)->setColor(new Color('CBD5E1'));
        $sheet->getRowDimension($r)->setRowHeight(21);
        $r++;

        // Rental & Upah Langsir
        $totalTransport = $rentalMobil + $rentalKetek + $upahLangsir;
        $transportFormula = (! empty($cb['rental_mobil']) && ! empty($cb['rental_ketek']) && ! empty($cb['upah_langsir']))
            ? "='Rekap Profit & Bon'!{$cb['rental_mobil']}+'Rekap Profit & Bon'!{$cb['rental_ketek']}+'Rekap Profit & Bon'!{$cb['upah_langsir']}"
            : $totalTransport;
        $sheet->mergeCells("B{$r}:C{$r}");
        $labelTransport = $rentalKetek > 0 ? 'Rental Mobil, Ketek & Upah Langsiran' : 'Rental Mobil & Upah Langsiran';
        $sheet->setCellValue("B{$r}", $labelTransport);
        $sheet->setCellValue("D{$r}", $transportFormula);
        $sheet->setCellValue("E{$r}", 'Rp');
        $sheet->setCellValue("F{$r}", "=D{$r}");
        $sheet->getStyle("D{$r}:F{$r}")->getNumberFormat()->setFormatCode('#,##0');
        $sheet->getStyle("E{$r}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $sheet->getStyle("F{$r}")->getFont()->setBold(true);
        $sheet->getStyle("A{$r}:F{$r}")->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN)->setColor(new Color('CBD5E1'));
        $sheet->getRowDimension($r)->setRowHeight(21);
        $r++;

        if ($klaimMapping > 0) {
            $sheet->mergeCells("B{$r}:C{$r}");
            $sheet->setCellValue("B{$r}", 'Klaim Jasa Mapping (Payment Mapping)');
            $sheet->setCellValue("D{$r}", $linkProfit('klaim_mapping', $klaimMapping));
            $sheet->setCellValue("E{$r}", 'Rp');
            $sheet->setCellValue("F{$r}", "=D{$r}");
            $sheet->getStyle("D{$r}:F{$r}")->getNumberFormat()->setFormatCode('#,##0');
            $sheet->getStyle("E{$r}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            $sheet->getStyle("F{$r}")->getFont()->setBold(true);
            $sheet->getStyle("A{$r}:F{$r}")->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN)->setColor(new Color('CBD5E1'));
            $sheet->getRowDimension($r)->setRowHeight(21);
            $r++;
        }

        $totalBonusBos = (float) ($ekstra['totalBonusBos'] ?? 0);
        if ($totalBonusBos > 0) {
            $sheet->mergeCells("B{$r}:C{$r}");
            $sheet->setCellValue("B{$r}", 'Bonus Bos / Enterteint Tambahan');
            $sheet->setCellValue("D{$r}", $linkProfit('bonus_bos', $totalBonusBos));
            $sheet->setCellValue("E{$r}", 'Rp');
            $sheet->setCellValue("F{$r}", "=D{$r}");
            $sheet->getStyle("D{$r}:F{$r}")->getNumberFormat()->setFormatCode('#,##0');
            $sheet->getStyle("E{$r}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            $sheet->getStyle("F{$r}")->getFont()->setBold(true);
            $sheet->getStyle("A{$r}:F{$r}")->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN)->setColor(new Color('CBD5E1'));
            $sheet->getRowDimension($r)->setRowHeight(21);
            $r++;
        }
        $b2End = $r - 1;
        $rB2Total = $r;

        // Total Pembayaran Row (Sejajar di Kolom F)
        $sheet->mergeCells("A{$r}:E{$r}");
        $sheet->setCellValue("A{$r}", 'TOTAL PEMBAYARAN KANTOR');
        $sheet->setCellValue("F{$r}", "=SUM(D{$b2Start}:D{$b2End})");
        $sheet->getStyle("F{$r}")->getNumberFormat()->setFormatCode('#,##0');
        $sheet->getStyle("A{$r}:F{$r}")->getFont()->setBold(true)->setColor(new Color('1E3A8A'));
        $sheet->getStyle("A{$r}:F{$r}")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB('FFE0E7FF');
        $sheet->getStyle("A{$r}:F{$r}")->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN)->setColor(new Color('94A3B8'));
        $sheet->getRowDimension($r)->setRowHeight(24);
        $r += 2;

        // BLOK 3: REKAPITULASI AKHIR & PROFIT BERSIH (Nilai sejajar di Kolom F)
        $b3Start = $r;
        $sheet->mergeCells("A{$r}:E{$r}");
        $sheet->setCellValue("A{$r}", 'HASIL BERSIH UNIT (' . round($persenBersihUnit) . '% NET OPERASIONAL)');
        $sheet->setCellValue("F{$r}", ! empty($coordsProfit['cellHasilBersih']) ? "='Rekap Profit & Bon'!{$coordsProfit['cellHasilBersih']}" : $hasilBersih80);
        $sheet->getStyle("F{$r}")->getNumberFormat()->setFormatCode('#,##0');
        $sheet->getStyle("A{$r}:F{$r}")->getFont()->setBold(true);
        $sheet->getStyle("A{$r}:F{$r}")->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN)->setColor(new Color('CBD5E1'));
        $sheet->getRowDimension($r)->setRowHeight(22);
        $r++;

        $sheet->mergeCells("A{$r}:E{$r}");
        $sheet->setCellValue("A{$r}", 'Operasional & Bon Dana Cash (Blok 1)');
        $sheet->setCellValue("F{$r}", "=-F{$rB1Total}");
        $sheet->getStyle("F{$r}")->getNumberFormat()->setFormatCode('#,##0');
        $sheet->getStyle("A{$r}:F{$r}")->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN)->setColor(new Color('CBD5E1'));
        $sheet->getRowDimension($r)->setRowHeight(21);
        $r++;

        $sheet->mergeCells("A{$r}:E{$r}");
        $sheet->setCellValue("A{$r}", 'Bayaran Kantor: Gaji, Enterteint, Ransum, Rental (Blok 2)');
        $sheet->setCellValue("F{$r}", "=-F{$rB2Total}");
        $sheet->getStyle("F{$r}")->getNumberFormat()->setFormatCode('#,##0');
        $sheet->getStyle("A{$r}:F{$r}")->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN)->setColor(new Color('CBD5E1'));
        $sheet->getRowDimension($r)->setRowHeight(21);
        $r++;

        $sheet->mergeCells("A{$r}:E{$r}");
        $sheet->setCellValue("A{$r}", 'Bon Lainnya (Bon Pribadi Owner)');
        $sheet->setCellValue("F{$r}", ! empty($cb['bon_pribadi']) ? "=-'Rekap Profit & Bon'!{$cb['bon_pribadi']}" : -$bonPribadi);
        $sheet->getStyle("F{$r}")->getNumberFormat()->setFormatCode('#,##0');
        $sheet->getStyle("A{$r}:F{$r}")->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN)->setColor(new Color('CBD5E1'));
        $sheet->getRowDimension($r)->setRowHeight(21);
        $r++;

        $rProfitBap = $r;
        $sheet->mergeCells("A{$r}:E{$r}");
        $sheet->setCellValue("A{$r}", 'PROFIT BERSIH DRONE BERTUAH (DITRANSFER)');
        $sheet->setCellValue("F{$r}", "=SUM(F{$b3Start}:F" . ($r - 1) . ')');
        $sheet->getStyle("F{$r}")->getNumberFormat()->setFormatCode('#,##0');
        $sheet->getStyle("A{$r}:F{$r}")->getFont()->setBold(true)->setSize(11)->setColor(new Color('065F46'));
        $sheet->getStyle("A{$r}:F{$r}")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB('FFD1FAE5');
        $sheet->getStyle("A{$r}:F{$r}")->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN)->setColor(new Color('059669'));
        $sheet->getRowDimension($r)->setRowHeight(25);

        $rProfitFinalBap = $rProfitBap;
        if (($ekstra['hutangModalAwal'] ?? 0) > 0) {
            $rBayarBap = $r + 1;
            $rSisaBap = $r + 2;
            $rProfitFinalBap = $rSisaBap;
            $valBayarBap = ! empty($coordsProfit['cellBayarHutang'])
                ? "='Rekap Profit & Bon'!{$coordsProfit['cellBayarHutang']}"
                : -(float) ($ekstra['bayarHutangModal'] ?? 0);
            foreach ([
                ['Potongan Rolling Hutang Modal (Sisa Akhir: Rp ' . number_format((float) ($ekstra['hutangModalAkhir'] ?? 0), 0, ',', '.') . ')', $valBayarBap],
                ['SISA PROFIT BERSIH SETELAH HUTANG MODAL', "=F{$rProfitBap}+F{$rBayarBap}"],
            ] as $bh) {
                $r++;
                $sheet->mergeCells("A{$r}:E{$r}");
                $sheet->setCellValue("A{$r}", $bh[0]);
                $sheet->setCellValue("F{$r}", $bh[1]);
                $sheet->getStyle("F{$r}")->getNumberFormat()->setFormatCode('#,##0');
                $sheet->getStyle("A{$r}:F{$r}")->getFont()->setBold(true);
                $sheet->getStyle("A{$r}:F{$r}")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB('FFFEF3C7');
                $sheet->getStyle("A{$r}:F{$r}")->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN)->setColor(new Color('D97706'));
                $sheet->getRowDimension($r)->setRowHeight(22);
            }
        }

        if (($ekstra['skemaProfitSplit'] ?? Tim::SPLIT_STANDAR) === Tim::SPLIT_CUSTOM) {
            $pctOwner = (float) ($ekstra['persenSplitOwner'] ?? 50);
            $pctPengelola = (float) ($ekstra['persenSplitPengelola'] ?? 25);
            $pctKas = (float) ($ekstra['persenSplitKasUnit'] ?? 25);
            foreach ([
                ['Split Owner (' . number_format($pctOwner, 0) . '%)', "=MAX(0,F{$rProfitFinalBap})*({$pctOwner}/100)"],
                ['Split Pengelola (' . number_format($pctPengelola, 0) . '%)', "=MAX(0,F{$rProfitFinalBap})*({$pctPengelola}/100)"],
                ['Split Kas Unit (' . number_format($pctKas, 0) . '%)', "=MAX(0,F{$rProfitFinalBap})*({$pctKas}/100)"],
            ] as $bs) {
                $r++;
                $sheet->mergeCells("A{$r}:E{$r}");
                $sheet->setCellValue("A{$r}", $bs[0]);
                $sheet->setCellValue("F{$r}", $bs[1]);
                $sheet->getStyle("F{$r}")->getNumberFormat()->setFormatCode('#,##0');
                $sheet->getStyle("A{$r}:F{$r}")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB('FFE0E7FF');
                $sheet->getStyle("A{$r}:F{$r}")->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN)->setColor(new Color('6366F1'));
                $sheet->getRowDimension($r)->setRowHeight(21);
            }
        }
        $r += 2;

        // Tanda Tangan Para Pihak
        $sheet->setCellValue("B{$r}", 'Made by,');
        $sheet->setCellValue("E{$r}", 'Approve by,');
        $sheet->getStyle("B{$r}:E{$r}")->getFont()->setBold(true)->setColor(new Color('64748B'));
        $sheet->getStyle("B{$r}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $sheet->getStyle("E{$r}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);

        $namaOwner = trim((string) ($tim?->drone?->nama_pemilik ?? '')) ?: 'Pemilik Unit';
        $r += 4;
        $sheet->setCellValue("B{$r}", 'Tiara');
        $sheet->setCellValue("E{$r}", $namaOwner);
        $sheet->getStyle("B{$r}:E{$r}")->getFont()->setBold(true);
        $sheet->getStyle("B{$r}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $sheet->getStyle("E{$r}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);

        $r++;
        $sheet->setCellValue("B{$r}", 'Drone Bertuah / Admin');
        $sheet->setCellValue("E{$r}", 'Owner Unit');
        $sheet->getStyle("B{$r}:E{$r}")->getFont()->setSize(9)->setColor(new Color('64748B'));
        $sheet->getStyle("B{$r}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $sheet->getStyle("E{$r}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);

        // Lebar kolom terukur
        $sheet->getColumnDimension('A')->setWidth(6);
        $sheet->getColumnDimension('B')->setWidth(34);
        $sheet->getColumnDimension('C')->setWidth(14);
        $sheet->getColumnDimension('D')->setWidth(18);
        $sheet->getColumnDimension('E')->setWidth(8);
        $sheet->getColumnDimension('F')->setWidth(24);
    }

    /**
     * SHEET 8: Pengajuan Transfer Finance (Siap Bayar untuk Kru, Warung/Kantin, Operasional, & Owner/Split).
     * Seluruh angka terhubung dengan formula aktif dari Slip Gaji, Ransum & Kantin, dan Rekap Profit & Bon.
     *
     * @param  array<string, mixed>  $d
     * @param  array<string, mixed>  $coordsGaji
     * @param  array<string, mixed>  $coordsRansum
     * @param  array<string, mixed>  $coordsProfit
     */
    private function susunSheetPengajuanTransfer(
        Worksheet $sheet,
        array $d,
        array $coordsGaji,
        array $coordsRansum,
        array $coordsProfit
    ): void {
        $sheet->setShowGridLines(true);
        $sheet->getPageSetup()->setOrientation(PageSetup::ORIENTATION_LANDSCAPE);
        $sheet->getPageSetup()->setFitToWidth(1)->setFitToHeight(0);

        $tim = $d['tim'] ?? null;
        $unitLabel = ($tim?->drone?->nomor_drone ?? 'DRONE BERTUAH') . ' - ' . ($tim?->drone?->tipe_drone ?? 'T50');
        $namaOwner = trim((string) ($tim?->drone?->nama_pemilik ?? '')) ?: 'Pemilik Unit';
        $cb = $coordsProfit['cellBiaya'] ?? [];

        $sheet->mergeCells('A1:F1');
        $sheet->setCellValue('A1', 'PENGAJUAN TRANSFER DANA OPERASIONAL & PROFIT (SIAP BAYAR FINANCE)');
        $sheet->getStyle('A1')->getFont()->setBold(true)->setSize(13)->setColor(new Color('0B2E24'));

        $sheet->mergeCells('A2:F2');
        $sheet->setCellValue('A2', 'UNIT: ' . $unitLabel . ' | PERIODE: ' . ($d['labelPeriode'] ?? '') . ' — DIRECT LINK ANTAR-SHEET');
        $sheet->getStyle('A2')->getFont()->setSize(10)->setColor(new Color('5B6C64'))->setBold(true);

        $headers = [
            'A4' => 'NO',
            'B4' => 'KELOMPOK',
            'C4' => 'PENERIMA TRANSFER',
            'D4' => 'BANK & NO. REKENING TUJUAN',
            'E4' => 'NOMINAL TRANSFER (Rp)',
            'F4' => 'KETERANGAN / SUMBER',
        ];
        foreach ($headers as $cell => $text) {
            $sheet->setCellValue($cell, $text);
        }
        $sheet->getStyle('A4:F4')->getFont()->setBold(true)->setColor(new Color('FFFFFF'));
        $sheet->getStyle('A4:F4')->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB('FF0F3D2F');
        $sheet->getStyle('A4:F4')->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $sheet->getRowDimension(4)->setRowHeight(26);

        $r = 5;
        $no = 1;
        $subtotals = [];

        // 1. Gaji Kru & Admin Tim
        $gStart = $r;
        foreach ($coordsGaji['slips'] ?? [] as $slip) {
            $sheet->setCellValue("A{$r}", $no++);
            $sheet->setCellValue("B{$r}", 'Gaji Kru');
            $sheet->setCellValue("C{$r}", ucwords(strtolower($slip['jabatan'])) . ' - ' . $slip['nama']);
            $sheet->setCellValue("D{$r}", $slip['rekening_bank'] ?: '-');
            $sheet->setCellValue("E{$r}", "=MAX(0,'Slip Gaji'!{$slip['cellGajiBersih']})");
            $sheet->setCellValue("F{$r}", $slip['gaji_bersih'] < 0 ? 'Defisit Slip (Rp 0)' : 'Sheet 4 - Slip Gaji');

            $sheet->getStyle("A{$r}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            $sheet->getStyle("E{$r}")->getNumberFormat()->setFormatCode('#,##0');
            $sheet->getStyle("A{$r}:F{$r}")->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN)->setColor(new Color('CBD5E1'));
            $sheet->getRowDimension($r)->setRowHeight(21);
            $r++;
        }
        $gEnd = $r - 1;
        $sheet->mergeCells("A{$r}:D{$r}");
        $sheet->setCellValue("A{$r}", 'SUBTOTAL TRANSFER GAJI & PREMI KRU');
        $sheet->setCellValue("E{$r}", $gEnd >= $gStart ? "=SUM(E{$gStart}:E{$gEnd})" : 0);
        $sheet->setCellValue("F{$r}", 'Cocok dengan Slip Gaji');
        $sheet->getStyle("E{$r}")->getNumberFormat()->setFormatCode('#,##0');
        $sheet->getStyle("A{$r}:F{$r}")->getFont()->setBold(true);
        $sheet->getStyle("A{$r}:F{$r}")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB('FFECFDF5');
        $sheet->getStyle("A{$r}:F{$r}")->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN)->setColor(new Color('059669'));
        $sheet->getRowDimension($r)->setRowHeight(23);
        $subtotals[] = "E{$r}";
        $r++;

        // 2. Pembayaran Warung / Kantin Distrik
        $vendors = $coordsRansum['vendors'] ?? [];
        if ($vendors !== []) {
            $vStart = $r;
            foreach ($vendors as $v) {
                $sheet->setCellValue("A{$r}", $no++);
                $sheet->setCellValue("B{$r}", 'Warung / Kantin');
                $sheet->setCellValue("C{$r}", $v['nama_vendor']);
                $sheet->setCellValue("D{$r}", $v['rekening'] ?: '-');
                $sheet->setCellValue("E{$r}", "='Ransum & Kantin'!{$v['cellTotal']}");
                $sheet->setCellValue("F{$r}", 'Sheet 6 - Tagihan Warung');

                $sheet->getStyle("A{$r}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
                $sheet->getStyle("E{$r}")->getNumberFormat()->setFormatCode('#,##0');
                $sheet->getStyle("A{$r}:F{$r}")->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN)->setColor(new Color('CBD5E1'));
                $sheet->getRowDimension($r)->setRowHeight(21);
                $r++;
            }
            $vEnd = $r - 1;
            $sheet->mergeCells("A{$r}:D{$r}");
            $sheet->setCellValue("A{$r}", 'SUBTOTAL TRANSFER WARUNG & KANTIN');
            $sheet->setCellValue("E{$r}", "=SUM(E{$vStart}:E{$vEnd})");
            $sheet->setCellValue("F{$r}", 'Cocok dengan Kantin');
            $sheet->getStyle("E{$r}")->getNumberFormat()->setFormatCode('#,##0');
            $sheet->getStyle("A{$r}:F{$r}")->getFont()->setBold(true);
            $sheet->getStyle("A{$r}:F{$r}")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB('FFDCFCE7');
            $sheet->getStyle("A{$r}:F{$r}")->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN)->setColor(new Color('16A34A'));
            $sheet->getRowDimension($r)->setRowHeight(23);
            $subtotals[] = "E{$r}";
            $r++;
        }

        // 3. Penggantian Operasional, Transport, Mapping, & Biaya Khusus
        $posBiayaTransfer = [
            ['Operasional', 'Operasional Lapangan & BBM Solar', 'operasional'],
            ['Sparepart', 'Sparepart & Suku Cadang (PI)', 'sparepart'],
            ['Kasbon Kru', 'Kasbon Tunai Kru', 'kasbon'],
            ['Rental Mobil', 'Sewa Mobil Operasional', 'rental_mobil'],
            ['Rental Ketek', 'Sewa Perahu Ketek', 'rental_ketek'],
            ['Langsir', 'Upah Langsir Pupuk/Pestisida', 'upah_langsir'],
            ['Enterteint', 'Enterteint & Koordinasi Lapangan', 'enterteint'],
            ['Bonus Bos', 'Bonus Bos / Enterteint Tambahan', 'bonus_bos'],
            ['Mapping', 'Klaim Jasa Mapping', 'klaim_mapping'],
            ['Lain-lain', 'Pengeluaran Lain-lain', 'lain_lain'],
            ['Angsuran', 'Angsuran Mobil Unit', 'angsuran_mobil'],
            ['Aset', 'Pengadaan Aset Unit', 'aset'],
            ['Maintenance', 'Maintenance / Servis Unit', 'maintenance'],
            ['Ujroh', 'Ujroh / Fee Koordinasi', 'ujroh'],
        ];
        if ($vendors === [] && ! empty($cb['ransum'])) {
            $posBiayaTransfer[] = ['Ransum/Kantin', 'Bon Ransum & Konsumsi Tim', 'ransum'];
        }

        $oStart = $r;
        $adaPosOps = false;
        foreach ($posBiayaTransfer as $pos) {
            $keyPos = $pos[2];
            if (empty($cb[$keyPos])) {
                continue;
            }
            $adaPosOps = true;
            $sheet->setCellValue("A{$r}", $no++);
            $sheet->setCellValue("B{$r}", $pos[0]);
            $sheet->setCellValue("C{$r}", $pos[1]);
            $sheet->setCellValue("D{$r}", '-');
            $sheet->setCellValue("E{$r}", "='Rekap Profit & Bon'!{$cb[$keyPos]}");
            $sheet->setCellValue("F{$r}", 'Sheet 2 - Rekap Profit & Bon');

            $sheet->getStyle("A{$r}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            $sheet->getStyle("E{$r}")->getNumberFormat()->setFormatCode('#,##0');
            $sheet->getStyle("A{$r}:F{$r}")->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN)->setColor(new Color('CBD5E1'));
            $sheet->getRowDimension($r)->setRowHeight(21);
            $r++;
        }
        if ($adaPosOps) {
            $oEnd = $r - 1;
            $sheet->mergeCells("A{$r}:D{$r}");
            $sheet->setCellValue("A{$r}", 'SUBTOTAL PENGAJUAN BIAYA OPERASIONAL, TRANSPORT & MAPPING');
            $sheet->setCellValue("E{$r}", "=SUM(E{$oStart}:E{$oEnd})");
            $sheet->setCellValue("F{$r}", 'Pengeluaran Unit');
            $sheet->getStyle("E{$r}")->getNumberFormat()->setFormatCode('#,##0');
            $sheet->getStyle("A{$r}:F{$r}")->getFont()->setBold(true);
            $sheet->getStyle("A{$r}:F{$r}")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB('FFE0E7FF');
            $sheet->getStyle("A{$r}:F{$r}")->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN)->setColor(new Color('1E3A8A'));
            $sheet->getRowDimension($r)->setRowHeight(23);
            $subtotals[] = "E{$r}";
            $r++;
        }

        // 4. Transfer Sisa Profit Bersih (Owner atau Profit Split)
        $pStart = $r;
        if (($d['skemaProfitSplit'] ?? Tim::SPLIT_STANDAR) === Tim::SPLIT_CUSTOM && ! empty($coordsProfit['splitCoords'])) {
            $sc = $coordsProfit['splitCoords'];
            $splitBaris = [
                ['Profit Split', "Owner Unit ({$namaOwner})", $sc['owner']],
                ['Profit Split', 'Pengelola / Kepala Lapangan', $sc['pengelola']],
                ['Profit Split', 'Cadangan Kas Unit', $sc['kas']],
            ];
            foreach ($splitBaris as $sb) {
                $sheet->setCellValue("A{$r}", $no++);
                $sheet->setCellValue("B{$r}", $sb[0]);
                $sheet->setCellValue("C{$r}", $sb[1]);
                $sheet->setCellValue("D{$r}", '-');
                $sheet->setCellValue("E{$r}", "='Rekap Profit & Bon'!{$sb[2]}");
                $sheet->setCellValue("F{$r}", 'Pembagian Profit Bersih');
                $sheet->getStyle("A{$r}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
                $sheet->getStyle("E{$r}")->getNumberFormat()->setFormatCode('#,##0');
                $sheet->getStyle("A{$r}:F{$r}")->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN)->setColor(new Color('CBD5E1'));
                $sheet->getRowDimension($r)->setRowHeight(21);
                $r++;
            }
        } else {
            $profitCoord = $coordsProfit['cellProfitFinal'] ?? 'B15';
            $sheet->setCellValue("A{$r}", $no++);
            $sheet->setCellValue("B{$r}", 'Profit Unit');
            $sheet->setCellValue("C{$r}", 'Transfer Sisa Profit Bersih ke Owner (' . $namaOwner . ')');
            $sheet->setCellValue("D{$r}", '-');
            $sheet->setCellValue("E{$r}", "=MAX(0,'Rekap Profit & Bon'!{$profitCoord})");
            $sheet->setCellValue("F{$r}", 'Sisa Laba Bersih');
            $sheet->getStyle("A{$r}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            $sheet->getStyle("E{$r}")->getNumberFormat()->setFormatCode('#,##0');
            $sheet->getStyle("A{$r}:F{$r}")->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN)->setColor(new Color('CBD5E1'));
            $sheet->getRowDimension($r)->setRowHeight(21);
            $r++;
        }
        $pEnd = $r - 1;
        $sheet->mergeCells("A{$r}:D{$r}");
        $sheet->setCellValue("A{$r}", 'SUBTOTAL TRANSFER PROFIT BERSIH');
        $sheet->setCellValue("E{$r}", "=SUM(E{$pStart}:E{$pEnd})");
        $sheet->setCellValue("F{$r}", 'Profit Siap Transfer');
        $sheet->getStyle("E{$r}")->getNumberFormat()->setFormatCode('#,##0');
        $sheet->getStyle("A{$r}:F{$r}")->getFont()->setBold(true);
        $sheet->getStyle("A{$r}:F{$r}")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB('FFFEF3C7');
        $sheet->getStyle("A{$r}:F{$r}")->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN)->setColor(new Color('D97706'));
        $sheet->getRowDimension($r)->setRowHeight(23);
        $subtotals[] = "E{$r}";
        $r += 2;

        // Grand Total Pengajuan
        $sheet->mergeCells("A{$r}:D{$r}");
        $sheet->setCellValue("A{$r}", 'TOTAL PENGAJUAN TRANSFER DANA KELUAR');
        $sheet->setCellValue("E{$r}", $subtotals !== [] ? '=' . implode('+', $subtotals) : 0);
        $sheet->setCellValue("F{$r}", 'Siap Otorisasi Finance');
        $sheet->getStyle("E{$r}")->getNumberFormat()->setFormatCode('#,##0');
        $sheet->getStyle("A{$r}:F{$r}")->getFont()->setBold(true)->setSize(11)->setColor(new Color('FFFFFF'));
        $sheet->getStyle("A{$r}:F{$r}")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB('FF0F3D2F');
        $sheet->getStyle("A{$r}:F{$r}")->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN)->setColor(new Color('059669'));
        $sheet->getRowDimension($r)->setRowHeight(26);

        $sheet->getColumnDimension('A')->setWidth(6);
        $sheet->getColumnDimension('B')->setWidth(18);
        $sheet->getColumnDimension('C')->setWidth(42);
        $sheet->getColumnDimension('D')->setWidth(28);
        $sheet->getColumnDimension('E')->setWidth(22);
        $sheet->getColumnDimension('F')->setWidth(26);
    }

    /**
     * SHEET KONDISIONAL: Kartu Rolling Hutang Modal Unit Drone.
     *
     * @param  array<string, mixed>  $d
     * @param  array<string, mixed>  $coordsProfit
     */
    private function susunSheetHutangModal(Worksheet $sheet, array $d, array $coordsProfit): void
    {
        $sheet->setShowGridLines(true);
        $sheet->getPageSetup()->setFitToWidth(1)->setFitToHeight(0);

        $tim = $d['tim'] ?? null;
        $unitLabel = ($tim?->drone?->nomor_drone ?? 'DRONE OPERASIONAL') . (! empty($tim?->drone?->nama_drone) ? ' · ' . $tim->drone->nama_drone : '');

        $sheet->mergeCells('A1:D1');
        $sheet->setCellValue('A1', 'KARTU ROLLING HUTANG MODAL UNIT DRONE');
        $sheet->getStyle('A1')->getFont()->setBold(true)->setSize(14)->setColor(new Color('0B2E24'));

        $sheet->mergeCells('A2:D2');
        $sheet->setCellValue('A2', 'UNIT: ' . $unitLabel . ' | PERIODE: ' . ($d['labelPeriode'] ?? '-'));
        $sheet->getStyle('A2')->getFont()->setSize(10)->setColor(new Color('5B6C64'))->setBold(true);

        $sheet->mergeCells('A4:D4');
        $sheet->setCellValue('A4', 'MUTASI PELUNASAN HUTANG MODAL TERHADAP PROFIT BERSIH');
        $sheet->getStyle('A4')->getFont()->setBold(true)->setSize(11)->setColor(new Color('FFFFFF'));
        $sheet->getStyle('A4')->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB('FFB45309');
        $sheet->getRowDimension(4)->setRowHeight(25);

        $cellProfit = $coordsProfit['cellProfitBersih'] ?? null;
        $cellHutangAwal = $coordsProfit['cellHutangAwal'] ?? null;
        $cellBayarHutang = $coordsProfit['cellBayarHutang'] ?? null;
        $cellHutangAkhir = $coordsProfit['cellHutangAkhir'] ?? null;

        $rows = [
            ['Saldo Hutang Modal Awal Periode', $cellHutangAwal ? "=ABS('Rekap Profit & Bon'!{$cellHutangAwal})" : (float) ($d['hutangModalAwal'] ?? 0), 'Kewajiban Awal Bulan', 'FFFFFF'],
            ['Profit Bersih Unit Sebelum Potong Hutang Modal', $cellProfit ? "='Rekap Profit & Bon'!{$cellProfit}" : (float) ($d['profitBersihDrone'] ?? 0), 'Dari Sheet Rekap Profit & Bon', 'FFF8FAFC'],
            ['Pemotongan / Pelunasan Hutang Modal Bulan Ini', $cellBayarHutang ? "='Rekap Profit & Bon'!{$cellBayarHutang}" : -(float) ($d['bayarHutangModal'] ?? 0), 'Otomatis Saat Profit > 0', 'FFFEF3C7'],
            ['SISA SALDO HUTANG MODAL AKHIR PERIODE', $cellHutangAkhir ? "='Rekap Profit & Bon'!{$cellHutangAkhir}" : '=B5+B7', 'Dibawa Roll-Over Bulan Berikutnya', 'FFFEE2E2'],
            ['SISA PROFIT BERSIH SETELAH HUTANG MODAL', '=B6+B7', 'Net Profit Final Dibagikan', 'FFD1FAE5'],
            ['STATUS KEWAJIBAN HUTANG MODAL', '=IF(B8<=0,"LUNAS / TIDAK ADA TUNGGAKAN","ROLL-OVER KE BULAN DEPAN")', 'Status Closing', 'FFE0E7FF'],
        ];

        $r = 5;
        foreach ($rows as $row) {
            $sheet->setCellValue("A{$r}", $row[0]);
            $sheet->setCellValue("B{$r}", $row[1]);
            $sheet->setCellValue("C{$r}", $r === 10 ? '-' : 'Rp');
            $sheet->setCellValue("D{$r}", $row[2]);

            if ($r < 10) {
                $sheet->getStyle("B{$r}")->getNumberFormat()->setFormatCode('#,##0');
            } else {
                $sheet->getStyle("B{$r}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            }
            $sheet->getStyle("C{$r}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            $sheet->getStyle("A{$r}:D{$r}")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB($row[3]);
            $sheet->getStyle("A{$r}:D{$r}")->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN)->setColor(new Color('CBD5E1'));
            if ($r >= 7) {
                $sheet->getStyle("A{$r}:D{$r}")->getFont()->setBold(true);
            }
            $sheet->getRowDimension($r)->setRowHeight(23);
            $r++;
        }

        $sheet->getColumnDimension('A')->setWidth(46);
        $sheet->getColumnDimension('B')->setWidth(24);
        $sheet->getColumnDimension('C')->setWidth(8);
        $sheet->getColumnDimension('D')->setWidth(32);
    }
}
