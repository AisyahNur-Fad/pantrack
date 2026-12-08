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
use PhpOffice\PhpSpreadsheet\Worksheet\Drawing;
use PhpOffice\PhpSpreadsheet\Worksheet\PageSetup;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/**
 * Layanan pembuatan laporan rekapitulasi realisasi & keuangan resmi (.xlsx & .pdf) berformula aktif.
 *
 * Urutan & tata letak Excel mengikuti format standar workbook PANTRACK / Drone Bertuah:
 *  Sheet 1: COVER (Pengesahan Unit & Direksi)
 *  Sheet 2: ALL (Rekapitulasi Hasil Pekerjaan, ADM/Investor, Bon Operasional, Profit & Pembayaran)
 *  Sheet 3: LAMPIRAN (Rincian Hasil Pekerjaan Per Petak & Basis Premi Kru)
 *  Sheet 4 (Kondisional): HUTANG MODAL (Mutasi Pelunasan Hutang Modal Unit)
 *  Sheet 5: OPS (Rincian Operasional + BBM Terverifikasi, Sparepart, Dana Kasbon, & Biaya Lain)
 *  Sheet 6: KASBON (Blok Kasbon Dana Cash, Min Hasil Lalu, & Bon Kantin/Ransum per Vendor)
 *  Sheet 7: GAJI (Slip Gaji Pendapatan vs Potongan Bersebelahan per Kru & Admin)
 *  Sheet 8: ALL RINCIAN (Ringkasan Rincian Biaya, Pembayaran Kantor, & Rekap Profit Berwarna)
 *  Sheet 9: PENGAJUAN (Rekap Pengajuan Transfer Siap Bayar Finance)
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
        $luasPremiCopilot = 0.0;
        $adaLaporanDenganCopilot = false;
        $kategoriPerTanggal = [];
        $tanggalPerHelper = [];
        $luasPerHelper = [];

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
                $tarif = TarifPekerjaan::tarifAktifUntuk((int) $d->jenis_pekerjaan_id, (string) $d->tanggal_pekerjaan) ?? 0.0;
            }

            $tarifMapping = 0.0;
            if ($d->perlu_mapping) {
                $tarifMapping = (float) ($d->tarif_mapping_per_ha ?? 0);
                if ($tarifMapping <= 0) {
                    $tarifMapping = TarifPekerjaan::tarifMappingAktif((string) $d->tanggal_pekerjaan);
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

            $copilotRowNama = trim((string) ($laporan?->nama_copilot ?? ''));
            if ($copilotRowNama !== '' && $copilotRowNama !== '-' && strtoupper($copilotRowNama) !== 'VACANT') {
                $adaLaporanDenganCopilot = true;
                $luasPremiCopilot += $luasPremiBaris;
            }

            if ($d->tanggal_pekerjaan) {
                $tglKey = $d->tanggal_pekerjaan instanceof Carbon ? $d->tanggal_pekerjaan->toDateString() : (string) $d->tanggal_pekerjaan;
                $kategoriPerTanggal[$tglKey][$kategoriApp] = true;
            }

            $helperBarisList = ! empty($laporan?->daftar_helper)
                ? $laporan->daftar_helper
                : (trim((string) ($laporan?->nama_helper ?? '')) !== '' ? [trim((string) $laporan->nama_helper)] : []);
            foreach ($helperBarisList as $hBaris) {
                $hLower = strtolower(trim((string) $hBaris));
                if ($hLower === '' || $hLower === '-' || $hLower === 'vacant') {
                    continue;
                }
                if ($d->tanggal_pekerjaan) {
                    $tglKeyH = $d->tanggal_pekerjaan instanceof Carbon ? $d->tanggal_pekerjaan->toDateString() : (string) $d->tanggal_pekerjaan;
                    $tanggalPerHelper[$hLower][$tglKeyH][$kategoriApp] = true;
                }
                $luasPerHelper[$hLower] = ($luasPerHelper[$hLower] ?? 0.0) + $luasPremiBaris;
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

        $luasCopilotEfektif = $adaLaporanDenganCopilot ? $luasPremiCopilot : $totalLuasPremiKru;
        $copilotParsial = $adaLaporanDenganCopilot && abs($luasCopilotEfektif - $totalLuasPremiKru) > 0.005;
        if ($namaCopilot) {
            $daftarSlipKru[] = $buatSlip(
                'CO-PILOT DRONE',
                $namaCopilot,
                'Gaji Pokok Co-Pilot' . $suffixProrataCopilot,
                $gajiPokokCopilotEfektif,
                'Uang Makan Co-Pilot Bulanan' . $suffixProrataCopilot,
                $uangMakanCopilotEfektif,
                'Premi (' . number_format($luasCopilotEfektif, 2) . ' Ha @ Rp ' . number_format($premiCopilotPerHa, 0, ',', '.') . ')',
                $luasCopilotEfektif * $premiCopilotPerHa,
                $kasbonCopilot,
                $ransumPerKruMap['copilot'] ?? $ransumPerOrang,
                false,
                [[
                    'label' => 'Premi (' . number_format($luasCopilotEfektif, 2) . ' Ha @ Rp ' . number_format($premiCopilotPerHa, 0, ',', '.') . ')',
                    'nominal' => $luasCopilotEfektif * $premiCopilotPerHa,
                    'formula_key' => 'total_premi',
                    'tarif' => $premiCopilotPerHa,
                    'is_borongan' => true,
                ]],
                $minHasilCopilot,
                $cariRekeningKru($namaCopilot)
            );
            $daftarSlipKru[array_key_last($daftarSlipKru)]['luas_premi_slip'] = $luasCopilotEfektif;
            $daftarSlipKru[array_key_last($daftarSlipKru)]['copilot_parsial'] = $copilotParsial;
        }

        $helperIndivMap = [];
        if (is_array($tim?->gaji_helper_individu)) {
            foreach ($tim->gaji_helper_individu as $kH => $vH) {
                if (is_array($vH)) {
                    $helperIndivMap[strtolower(trim((string) $kH))] = $vH;
                }
            }
        }

        $jumlahHelperAktif = count($daftarHelperAktif);
        foreach ($daftarHelperAktif as $idxHelper => $namaHelperItem) {
            $jabatanHelper = $jumlahHelperAktif === 1 ? 'HELPER LAPANGAN' : 'HELPER ' . ($idxHelper + 1);
            $hLower = strtolower(trim((string) $namaHelperItem));
            $cfgH = $helperIndivMap[$hLower] ?? null;

            $pokokItem = $gajiPokokHelper;
            $labelPokokItem = $pokokItem > 0 ? 'Gaji Pokok Helper' : null;
            $makanItem = $uangMakanHelper;
            $labelMakanItem = $labelMakanHelper;
            $premiItemsItem = $premiHelperItems;
            $upahItem = $upahHelperSatuan;
            $labelUpahItem = $labelUpahHelper;

            if ($cfgH !== null) {
                if (array_key_exists('gaji_pokok', $cfgH)) {
                    $pokokItem = (float) $cfgH['gaji_pokok'];
                    $labelPokokItem = $pokokItem > 0 ? ($cfgH['label_pokok'] ?? 'Gaji Pokok Helper') : null;
                }
                if (array_key_exists('makan', $cfgH)) {
                    $makanItem = (float) $cfgH['makan'];
                    $labelMakanItem = $makanItem > 0 ? ($cfgH['label_makan'] ?? 'Uang Makan Helper') : null;
                } elseif (isset($cfgH['hari_kerja'])) {
                    $hkCfg = (int) $cfgH['hari_kerja'];
                    $makanItem = $helperDapatMakan ? (float) ($hkCfg * $tarifMakanHelperPerHari) : 0.0;
                    $labelMakanItem = $helperDapatMakan ? ('Uang Makan (' . $hkCfg . ' Hari @ Rp ' . number_format($tarifMakanHelperPerHari, 0, ',', '.') . ')') : null;
                }

                if (array_key_exists('upah_harian', $cfgH)) {
                    $upahItem = (float) $cfgH['upah_harian'];
                    $labelUpahItem = $cfgH['label_premi'] ?? 'Upah Harian Helper';
                    $premiItemsItem = [['label' => $labelUpahItem, 'nominal' => $upahItem]];
                } elseif (isset($cfgH['hari_kerja']) || isset($cfgH['tarif_harian'])) {
                    $hkCfg = (int) ($cfgH['hari_kerja'] ?? (! empty($tanggalPerHelper[$hLower]) ? count($tanggalPerHelper[$hLower]) : $hariKerjaHelper));
                    $tarifHCfg = (float) ($cfgH['tarif_harian'] ?? $tarifHelperPerHari);
                    $upahItem = (float) ($hkCfg * $tarifHCfg);
                    $labelUpahItem = $cfgH['label_premi'] ?? ('Upah Harian (' . $hkCfg . ' Hari @ Rp ' . number_format($tarifHCfg, 0, ',', '.') . ')');
                    $premiItemsItem = [['label' => $labelUpahItem, 'nominal' => $upahItem]];
                } elseif (array_key_exists('premi', $cfgH)) {
                    $upahItem = (float) $cfgH['premi'];
                    $labelUpahItem = $cfgH['label_premi'] ?? $labelUpahHelper;
                    $premiItemsItem = [['label' => $labelUpahItem, 'nominal' => $upahItem]];
                }
            } elseif ($skemaHelper === Tim::SKEMA_HELPER_HARIAN && ! empty($tanggalPerHelper[$hLower]) && count($tanggalPerHelper[$hLower]) !== $hariKerjaHelper) {
                $tglMapH = $tanggalPerHelper[$hLower];
                $hariH = count($tglMapH);
                $makanItem = $helperDapatMakan ? (float) ($hariH * $tarifMakanHelperPerHari) : 0.0;
                $labelMakanItem = $helperDapatMakan ? ('Uang Makan (' . $hariH . ' Hari @ Rp ' . number_format($tarifMakanHelperPerHari, 0, ',', '.') . ')') : null;

                $tarifHarianSpray = $tim ? $tim->tarifHelperHarianUntuk('spraying') : $tarifHelperPerHari;
                $tarifHarianSpread = $tim ? $tim->tarifHelperHarianUntuk('spreading') : $tarifHelperPerHari;
                $hariSprayH = 0;
                $hariSpreadH = 0;
                foreach ($tglMapH as $catsH) {
                    if (! empty($catsH['spreading'])) {
                        $hariSpreadH++;
                    } else {
                        $hariSprayH++;
                    }
                }
                $premiItemsItem = [];
                if ($hariSpreadH > 0 && abs($tarifHarianSpread - $tarifHarianSpray) > 0.01) {
                    if ($hariSprayH > 0) {
                        $premiItemsItem[] = [
                            'label' => 'Upah Harian Spraying (' . $hariSprayH . ' Hari @ Rp ' . number_format($tarifHarianSpray, 0, ',', '.') . ')',
                            'nominal' => (float) ($hariSprayH * $tarifHarianSpray),
                        ];
                    }
                    $premiItemsItem[] = [
                        'label' => 'Upah Harian Spreading (' . $hariSpreadH . ' Hari @ Rp ' . number_format($tarifHarianSpread, 0, ',', '.') . ')',
                        'nominal' => (float) ($hariSpreadH * $tarifHarianSpread),
                    ];
                } else {
                    $tarifEffH = ($hariSpreadH > 0 && $hariSprayH === 0) ? $tarifHarianSpread : $tarifHarianSpray;
                    $premiItemsItem[] = [
                        'label' => 'Upah Harian (' . $hariH . ' Hari @ Rp ' . number_format($tarifEffH, 0, ',', '.') . ')',
                        'nominal' => (float) ($hariH * $tarifEffH),
                    ];
                }
                $upahItem = (float) array_sum(array_column($premiItemsItem, 'nominal'));
                $labelUpahItem = count($premiItemsItem) === 1 ? $premiItemsItem[0]['label'] : ('Upah Harian Gabungan (' . $hariH . ' Hari)');
            }

            $daftarSlipKru[] = $buatSlip(
                $jabatanHelper,
                $namaHelperItem,
                $labelPokokItem,
                $pokokItem,
                $labelMakanItem,
                $makanItem,
                $labelUpahItem,
                $upahItem,
                $kasbonPerHelper[$idxHelper] ?? 0.0,
                $ransumPerKruMap['helper_' . $idxHelper] ?? $ransumPerOrang,
                false,
                $premiItemsItem,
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

        $spreadsheet = new Spreadsheet();

        // Styling Global Standar Perusahaan
        $spreadsheet->getDefaultStyle()->getFont()->setName('Segoe UI')->setSize(10);
        $spreadsheet->getDefaultStyle()->getAlignment()->setVertical(Alignment::VERTICAL_CENTER);

        if ($tampilkanHarga) {
            // Urutan & nama sheet sesuai standar Excel pengguna:
            // COVER -> ALL -> LAMPIRAN -> [HUTANG MODAL] -> OPS -> KASBON -> GAJI -> ALL RINCIAN -> PENGAJUAN
            $sheetCover = $spreadsheet->getActiveSheet();
            $sheetCover->setTitle('COVER');

            $sheetAll = $spreadsheet->createSheet();
            $sheetAll->setTitle('ALL');

            $sheetLampiran = $spreadsheet->createSheet();
            $sheetLampiran->setTitle('LAMPIRAN');

            $adaHutangModal = ((float) ($d['hutangModalAwal'] ?? 0)) > 0;
            $sheetHutangModal = null;
            if ($adaHutangModal) {
                $sheetHutangModal = $spreadsheet->createSheet();
                $sheetHutangModal->setTitle('HUTANG MODAL');
            }

            $sheetOps = $spreadsheet->createSheet();
            $sheetOps->setTitle('OPS');

            $sheetKasbon = $spreadsheet->createSheet();
            $sheetKasbon->setTitle('KASBON');

            $sheetGaji = $spreadsheet->createSheet();
            $sheetGaji->setTitle('GAJI');

            $sheetAllRincian = $spreadsheet->createSheet();
            $sheetAllRincian->setTitle('ALL RINCIAN');

            $sheetPengajuan = $spreadsheet->createSheet();
            $sheetPengajuan->setTitle('PENGAJUAN');

            // Susun sheet detail lebih dulu agar seluruh koordinat formula antar-sheet terhubung eksak tanpa circular reference
            $coordsLampiran = $this->susunSheetLampiran($sheetLampiran, $d['daftarBarisRealisasi'], $d['labelPeriode'], true, $d['totalLuasSpk'], $d['totalLuasRealisasi'], $d['totalNilai'], $d['tim'], $d['persenInvestor'], $d['persenBersihUnit'], $d['persenAdm'], $d['totalNilaiMapping']);
            $coordsOps = $this->susunSheetOps($sheetOps, $d['tim'], $d['labelPeriode'], $d['daftarPengeluaran'], $d['daftarKasbon'], $d['daftarBbm'], $d['kasbonResolvedOwners'] ?? []);
            $coordsKasbon = $this->susunSheetKasbon($sheetKasbon, $d['tim'], $d['labelPeriode'], $d['daftarPengeluaran'], $d['daftarSlipKru'], $d['daftarKruRansum'], $d['jumlahKruRansum'], $d['rekapVendorKantin'] ?? [], $d['ransumResolvedTargets'] ?? [], $coordsOps, max(1, count($d['daftarHelperAktif'] ?? [])), (float) ($d['totalMinHasilLalu'] ?? 0));
            $coordsGaji = $this->susunSheetGaji($sheetGaji, $d['tim'], $d['labelPeriode'], $d['daftarSlipKru'], $d['jumlahKruRansum'], $d['totalGajiTim'], $d['totalDefisitGajiKru'], (bool) ($d['adaKantinKhusus'] ?? false), $coordsLampiran, $coordsKasbon);
            $coordsAllRincian = $this->susunSheetAllRincian($sheetAllRincian, $d, $coordsOps, $coordsKasbon, $coordsGaji, $coordsLampiran);
            $coordsAll = $this->susunSheetAll($sheetAll, $d, $coordsLampiran, $coordsAllRincian, $coordsGaji);

            if ($sheetHutangModal !== null) {
                $this->susunSheetHutangModal($sheetHutangModal, $d, $coordsAll);
            }
            $this->susunSheetCover($sheetCover, $d['tim'], $d['labelPeriode'], $d['totalLuasSpk'], $d['totalLuasRealisasi'], $d['totalNilai'], $d['hasilBersih80Persen'], $d['namaPilot'], $d['namaHelper1'], $d['namaHelper2'], $d['namaCopilot'], $d['persenBersihUnit'], $coordsLampiran, $coordsAll);
            $this->susunSheetPengajuan($sheetPengajuan, $d, $coordsAllRincian, $coordsAll);

            $spreadsheet->setActiveSheetIndex(0);
        } else {
            // Mode Tanpa Harga: Sheet Ringkas Rekap Realisasi Non-Harga
            $sheetLampiran = $spreadsheet->getActiveSheet();
            $sheetLampiran->setTitle('Rekap ' . ($tanggalMulai ? 'Kustom' : $bulan . '-' . $tahun));
            $this->susunSheetLampiran($sheetLampiran, $d['daftarBarisRealisasi'], $d['labelPeriode'], false, $d['totalLuasSpk'], $d['totalLuasRealisasi'], 0, $d['tim'], $d['persenInvestor'], $d['persenBersihUnit'], $d['persenAdm'], 0.0);
        }

        // Simpan File Excel ke Storage
        $unitDroneSlug = $d['tim']?->drone?->nomor_drone ? preg_replace('/[^A-Za-z0-9_-]/', '_', $d['tim']->drone->nomor_drone) : 'SEMUA_UNIT';
        $namaBulanTeks = Carbon::create(2026, $bulan, 1)->translatedFormat('F');
        $folderPath = 'ekspor/' . $tahun;
        $baseNama = sprintf('%s_%s_%s_%04d', $tampilkanHarga ? 'Laporan_Operasional_Drone' : 'Cek_Lampiran_Drone', $unitDroneSlug, $namaBulanTeks, $tahun);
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
                'Ekspor Laporan Excel 7-Sheet',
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
        $baseNama = sprintf('%s_%s_%s_%04d', $tampilkanHarga ? 'Laporan_Operasional_Drone' : 'Cek_Lampiran_Drone', $unitDroneSlug, $namaBulanTeks, $tahun);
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
    /** Helper styling ringan bersama untuk seluruh sheet Excel agar rapi dan seragam. */
    private function isiInfoHeaderKlasik(Worksheet $sheet, string $kolomLabel, string $kolomTitik, string $kolomNilai, array $barisInfo, int $mulaiBaris = 4): void
    {
        $r = $mulaiBaris;
        foreach ($barisInfo as [$label, $nilai, $tebal]) {
            $sheet->setCellValue("{$kolomLabel}{$r}", $label);
            $sheet->setCellValue("{$kolomTitik}{$r}", ':');
            $sheet->setCellValue("{$kolomNilai}{$r}", $nilai);
            if ($tebal) {
                $sheet->getStyle("{$kolomLabel}{$r}")->getFont()->setBold(true);
                $sheet->getStyle("{$kolomNilai}{$r}")->getFont()->setBold(true);
            }
            $sheet->getRowDimension($r)->setRowHeight(19);
            $r++;
        }
    }

    private function gayaTabel(Worksheet $sheet, string $range, ?string $bgHex = null, bool $bold = false, string $borderHex = 'CBD5E1'): void
    {
        if ($bold) {
            $sheet->getStyle($range)->getFont()->setBold(true);
        }
        if ($bgHex !== null) {
            $sheet->getStyle($range)->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB('FF' . ltrim($bgHex, '#'));
        }
        $sheet->getStyle($range)->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN)->setColor(new Color($borderHex));
    }

    private function gayaBlokTtd(Worksheet $sheet, int $barisJudul, string $kolKiri, string $kolKanan, string $namaKiri, string $jabatanKiri, string $namaKanan, string $jabatanKanan, string $labelKiri = 'Approve by,', string $labelKanan = 'Made By,'): void
    {
        $sheet->setCellValue("{$kolKiri}{$barisJudul}", $labelKiri);
        $sheet->setCellValue("{$kolKanan}{$barisJudul}", $labelKanan);
        $sheet->getStyle("{$kolKiri}{$barisJudul}:{$kolKanan}{$barisJudul}")->getFont()->setBold(true)->setColor(new Color('475569'));
        $sheet->getStyle("{$kolKiri}{$barisJudul}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $sheet->getStyle("{$kolKanan}{$barisJudul}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);

        $rNama = $barisJudul + 5;
        $sheet->setCellValue("{$kolKiri}{$rNama}", $namaKiri);
        $sheet->setCellValue("{$kolKanan}{$rNama}", $namaKanan);
        $sheet->getStyle("{$kolKiri}{$rNama}:{$kolKanan}{$rNama}")->getFont()->setBold(true);
        $sheet->getStyle("{$kolKiri}{$rNama}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $sheet->getStyle("{$kolKanan}{$rNama}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);

        $rJab = $rNama + 1;
        $sheet->setCellValue("{$kolKiri}{$rJab}", $jabatanKiri);
        $sheet->setCellValue("{$kolKanan}{$rJab}", $jabatanKanan);
        $sheet->getStyle("{$kolKiri}{$rJab}:{$kolKanan}{$rJab}")->getFont()->setSize(9)->setColor(new Color('64748B'));
        $sheet->getStyle("{$kolKiri}{$rJab}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $sheet->getStyle("{$kolKanan}{$rJab}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
    }

    /**
     * SHEET 1: COVER (Format Sampul & Lembar Pengesahan Drone Bertuah).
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
        array $coordsLampiran = [],
        array $coordsAll = []
    ): void {
        $sheet->setShowGridLines(true);
        $sheet->getPageSetup()->setOrientation(PageSetup::ORIENTATION_PORTRAIT);
        $sheet->getPageSetup()->setFitToWidth(1)->setFitToHeight(0);

        $logoPath = public_path('storage/images/logo.png');
        if (extension_loaded('gd') && is_file($logoPath)) {
            $drawing = new Drawing();
            $drawing->setName('Logo Drone Bertuah');
            $drawing->setPath($logoPath);
            $drawing->setCoordinates('B2');
            $drawing->setHeight(48);
            $drawing->setWorksheet($sheet);
        }

        $sheet->mergeCells('B2:F2');
        $sheet->setCellValue('B2', 'PT. PANLIBATA ANDALAS BERTUAH / DRONE BERTUAH');
        $sheet->getStyle('B2')->getFont()->setBold(true)->setSize(14)->setColor(new Color('0F3D2F'));
        $sheet->getStyle('B2')->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $sheet->getRowDimension(2)->setRowHeight(26);

        $sheet->mergeCells('B3:F3');
        $sheet->setCellValue('B3', 'LAPORAN PENGERJAAN & KEUANGAN UNIT DRONE');
        $sheet->getStyle('B3')->getFont()->setBold(true)->setSize(12)->setColor(new Color('1E3A8A'));
        $sheet->getStyle('B3')->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);

        $sheet->mergeCells('B4:F4');
        $sheet->setCellValue('B4', 'PERIODE: ' . strtoupper($periode));
        $sheet->getStyle('B4')->getFont()->setSize(10)->setColor(new Color('4B5563'))->setBold(true);
        $sheet->getStyle('B4')->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);

        $unitLabel = ($tim?->drone?->nomor_drone ?? 'DRONE OPERASIONAL')
            . (! empty($tim?->drone?->nama_drone) ? ' · ' . $tim->drone->nama_drone : '')
            . ' (' . ($tim?->drone?->tipe_drone ?? 'DJI Agras T50') . ')';
        $sheet->mergeCells('B6:F6');
        $sheet->setCellValue('B6', 'INFORMASI UNIT & TIM OPERASIONAL');
        $sheet->getStyle('B6')->getFont()->setBold(true)->setSize(11)->setColor(new Color('0F3D2F'));
        $this->gayaTabel($sheet, 'B6:F6', 'A9D18E', true, '94A3B8');
        $sheet->getStyle('B6')->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $sheet->getRowDimension(6)->setRowHeight(25);

        $infoRows = [
            ['Unit Drone & Tipe', $unitLabel, '0F3D2F', null],
            ['Nama Tim Lapangan', $tim?->nama_tim ?? 'Tim Lapangan', null, null],
            ['Distrik / Rute', $tim?->distrik?->nama_distrik ?? '-', null, null],
            ['Pilot Utama', $pilot, null, null],
        ];
        if ($copilot) {
            $infoRows[] = ['Co-Pilot / Kru Drone', $copilot, null, null];
            $infoRows[] = ['Helper Lapangan', $helper1, null, null];
        } else {
            $infoRows[] = ['Helper Lapangan', $helper1 . ($helper2 && $helper2 !== 'Helper 2' ? ' & ' . $helper2 : ''), null, null];
        }

        $infoRows[] = ['Total Target Luasan SPK', ! empty($coordsLampiran['cellLuasSpk']) ? "='LAMPIRAN'!{$coordsLampiran['cellLuasSpk']}" : $luasSpk, null, '#,##0.00" Ha"'];
        $infoRows[] = ['Total Realisasi Aktual Selesai', ! empty($coordsLampiran['cellLuasRealisasi']) ? "='LAMPIRAN'!{$coordsLampiran['cellLuasRealisasi']}" : $luasRealisasi, '059669', '#,##0.00" Ha"'];
        $infoRows[] = ['Nilai Hasil Kotor (Gross)', ! empty($coordsLampiran['cellTotalNilai']) ? "='LAMPIRAN'!{$coordsLampiran['cellTotalNilai']}" : $nilaiKotor, null, '"Rp "#,##0'];
        $infoRows[] = ['Total Hasil Bersih (' . round($persenBersihUnit) . '%)', ! empty($coordsAll['cellHasilBersih']) ? "='ALL'!{$coordsAll['cellHasilBersih']}" : $nilaiBersih, '065F46', '"Rp "#,##0'];

        $r = 7;
        $lastIdx = count($infoRows) - 1;
        foreach ($infoRows as $idx => $row) {
            $sheet->mergeCells("B{$r}:C{$r}");
            $sheet->setCellValue("B{$r}", $row[0]);
            $sheet->getStyle("B{$r}")->getFont()->setBold(true);

            $sheet->mergeCells("D{$r}:F{$r}");
            $sheet->setCellValue("D{$r}", $row[1]);
            if ($row[3] !== null) {
                $sheet->getStyle("D{$r}")->getNumberFormat()->setFormatCode($row[3]);
                $sheet->getStyle("D{$r}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_LEFT);
            }
            if ($row[2] !== null) {
                $sheet->getStyle("D{$r}")->getFont()->setBold(true)->setColor(new Color($row[2]));
            }

            $bg = $idx === $lastIdx ? 'E2F0D9' : ($idx % 2 === 1 ? 'F8FAFC' : 'FFFFFF');
            $this->gayaTabel($sheet, "B{$r}:F{$r}", $bg, $idx === $lastIdx, 'CBD5E1');
            $sheet->getRowDimension($r)->setRowHeight(22);
            $r++;
        }

        $barisTtd = $r + 2;
        $sheet->mergeCells("B{$barisTtd}:F{$barisTtd}");
        $sheet->setCellValue("B{$barisTtd}", 'LEMBAR PENGESAHAN LAPORAN CLOSING BULANAN');
        $this->gayaTabel($sheet, "B{$barisTtd}:F{$barisTtd}", 'E2F0D9', true, '94A3B8');
        $sheet->getStyle("B{$barisTtd}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $sheet->getRowDimension($barisTtd)->setRowHeight(24);

        $barisLabel = $barisTtd + 2;
        $sheet->mergeCells("B{$barisLabel}:C{$barisLabel}");
        $sheet->mergeCells("E{$barisLabel}:F{$barisLabel}");
        $barisNama = $barisLabel + 5;
        $sheet->mergeCells("B{$barisNama}:C{$barisNama}");
        $sheet->mergeCells("E{$barisNama}:F{$barisNama}");
        $barisJab = $barisNama + 1;
        $sheet->mergeCells("B{$barisJab}:C{$barisJab}");
        $sheet->mergeCells("E{$barisJab}:F{$barisJab}");

        $namaOwner = trim((string) ($tim?->drone?->nama_pemilik ?? '')) ?: 'Pemilik Unit';
        $this->gayaBlokTtd($sheet, $barisLabel, 'B', 'E', $namaOwner, 'Owner / Approve by', 'Tiara', 'Drone Bertuah / Admin', 'Approve by,', 'Made By,');
        $sheet->setCellValue("D{$barisLabel}", 'Diperiksa Oleh:');
        $sheet->setCellValue("D{$barisNama}", 'Icuk Harma');
        $sheet->setCellValue("D{$barisJab}", 'Head of Operations');
        $sheet->getStyle("D{$barisLabel}")->getFont()->setBold(true)->setColor(new Color('475569'));
        $sheet->getStyle("D{$barisNama}")->getFont()->setBold(true);
        $sheet->getStyle("D{$barisJab}")->getFont()->setSize(9)->setColor(new Color('64748B'));
        $sheet->getStyle("D{$barisLabel}:D{$barisJab}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);

        $sheet->getColumnDimension('A')->setWidth(5);
        $sheet->getColumnDimension('B')->setWidth(26);
        $sheet->getColumnDimension('C')->setWidth(8);
        $sheet->getColumnDimension('D')->setWidth(24);
        $sheet->getColumnDimension('E')->setWidth(14);
        $sheet->getColumnDimension('F')->setWidth(24);
    }

    /**
     * SHEET 2: ALL (Format Rekap Hasil Pekerjaan, ADM/Investor, Bon Operasional, Profit & Pembayaran).
     * Mengunci posisi F24 (TOTAL HASIL) dan D34 (ENTERTEINT) agar sheet ALL RINCIAN dapat merujuk langsung.
     */
    private function susunSheetAll(
        Worksheet $sheet,
        array $d,
        array $coordsLampiran,
        array $coordsAllRincian,
        array $coordsGaji
    ): array {
        $sheet->setShowGridLines(true);
        $sheet->getPageSetup()->setFitToWidth(1)->setFitToHeight(0);

        $tim = $d['tim'] ?? null;
        $periode = (string) ($d['labelPeriode'] ?? '');
        $nomorDrone = $tim?->drone?->nomor_drone ?? 'UNIT';
        $luasSpk = (float) ($d['totalLuasSpk'] ?? 0);
        $luasRealisasi = (float) ($d['totalLuasRealisasi'] ?? 0);
        $persenAdm = (float) ($d['persenAdm'] ?? 5.0);
        $persenInvestor = (float) ($d['persenInvestor'] ?? 15.0);
        $nilaiMapping = (float) ($d['totalNilaiMapping'] ?? 0);
        $tarifEnterteint = (float) ($d['biayaEnterteintPerHa'] ?? 10000);
        $tarifBonusBos = (float) ($d['tarifBonusBosPerHa'] ?? 0);

        $sheet->setCellValue('D2', strtoupper($periode));
        $sheet->getStyle('D2')->getFont()->setBold(true)->setSize(12)->setColor(new Color('0B2E24'));

        $this->isiInfoHeaderKlasik($sheet, 'B', 'C', 'D', [
            ['Jenis Pekerjaan', 'HAMA PENYAKIT VIA DRONE', true],
            ['SPK No', 'PAB', false],
            ['Sub', 'DRONE ' . $nomorDrone, false],
            ['Periode', strtoupper($periode), false],
            ['Rute', $tim?->distrik?->nama_distrik ?? '-', false],
        ], 4);

        // Blok HASIL PEKERJAAN (Baris 11-16)
        $sheet->setCellValue('B11', 'HASIL PEKERJAAN');
        $sheet->getStyle('B11')->getFont()->setBold(true);

        $luasTagihRef = ! empty($coordsLampiran['cellLuasSpk']) && $luasSpk > 0
            ? "='LAMPIRAN'!{$coordsLampiran['cellLuasSpk']}"
            : (! empty($coordsLampiran['cellLuasRealisasi']) ? "='LAMPIRAN'!{$coordsLampiran['cellLuasRealisasi']}" : $luasRealisasi);

        $hasMappingCell = ! empty($coordsLampiran['cellTotalMapping']);
        $pokokFormula = ! empty($coordsLampiran['cellTotalNilai'])
            ? ($nilaiMapping > 0 && $hasMappingCell
                ? "='LAMPIRAN'!{$coordsLampiran['cellTotalNilai']}-'LAMPIRAN'!{$coordsLampiran['cellTotalMapping']}"
                : "='LAMPIRAN'!{$coordsLampiran['cellTotalNilai']}")
            : (float) ($d['totalNilaiPokok'] ?? 0);

        $sheet->setCellValue('B13', 'UNIT PEKERJAAN TIM DRONE ' . $nomorDrone);
        $sheet->setCellValue('D13', $luasTagihRef);
        $sheet->setCellValue('E13', 'Ha');
        $sheet->setCellValue('G13', $pokokFormula);
        $sheet->getStyle('D13')->getNumberFormat()->setFormatCode('0.00');
        $sheet->getStyle('G13')->getNumberFormat()->setFormatCode('#,##0');

        $sheet->setCellValue('B16', 'TOTAL');
        $sheet->setCellValue('D16', '=D13');
        $sheet->setCellValue('E16', 'Ha');
        $sheet->setCellValue('G16', '=G13');
        $sheet->getStyle('B16:G16')->getFont()->setBold(true);
        $sheet->getStyle('D16')->getNumberFormat()->setFormatCode('0.00');
        $sheet->getStyle('G16')->getNumberFormat()->setFormatCode('#,##0');
        $this->gayaTabel($sheet, 'G16', 'C5E0B4', true, '94A3B8');

        // Blok HASIL / PPH & ADM / INVESTOR / TOTAL HASIL (Baris 20-24, warna #E2F0D9; khusus hasil bersih pokok)
        $sheet->mergeCells('F20:G20');
        $sheet->mergeCells('F21:G21');
        $sheet->mergeCells('F22:G22');
        $sheet->mergeCells('F23:G23');
        $sheet->mergeCells('B24:E24');
        $sheet->mergeCells('F24:G24');

        $sheet->setCellValue('B20', 'HASIL');
        $sheet->setCellValue('F20', '=G13');
        $sheet->setCellValue('B21', 'PPH & ADM');
        $sheet->setCellValue('E21', $persenAdm / 100.0);
        $sheet->setCellValue('F21', '=F20*E21');
        $sheet->setCellValue('B22', 'INVESTOR');
        $sheet->setCellValue('E22', $persenInvestor / 100.0);
        $sheet->setCellValue('F22', '=F20*E22');

        $sheet->setCellValue('B24', 'TOTAL HASIL');
        $sheet->setCellValue('F24', '=F20-F21-F22');

        $this->gayaTabel($sheet, 'B20:G24', 'E2F0D9', true, '94A3B8');
        $sheet->getStyle('B24')->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $sheet->getStyle('E21:E22')->getNumberFormat()->setFormatCode('0%');
        $sheet->getStyle('F20:F24')->getNumberFormat()->setFormatCode('#,##0');

        // Blok INCLUDE HARGA MAPPING di bawah TOTAL HASIL (Baris 26 berwarna kuning #FFFF00 bila ada Mapping)
        $cellIncludeMapping = null;
        $rBonHeader = 26;
        if ($nilaiMapping > 0) {
            $luasMappingDisplay = (float) ($d['totalLuasMapping'] ?? 0);
            $tarifMappingDisplay = $luasMappingDisplay > 0 ? round($nilaiMapping / $luasMappingDisplay) : 30000;
            $sheet->mergeCells('D26:E26');
            $sheet->setCellValue('B26', 'INCLUDE HARGA MAPPING (' . strtoupper($periode) . ')');
            $sheet->setCellValue('C26', ':');
            $sheet->setCellValue('D26', number_format($luasMappingDisplay, 2, ',', '.') . ' Ha * Rp. ' . number_format($tarifMappingDisplay, 0, ',', '.'));
            $sheet->setCellValue('F26', '=');
            $sheet->setCellValue('G26', $hasMappingCell ? "='LAMPIRAN'!{$coordsLampiran['cellTotalMapping']}" : $nilaiMapping);
            $this->gayaTabel($sheet, 'B26:G26', 'FFFF00', true, '94A3B8');
            $sheet->getStyle('D26:F26')->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            $sheet->getStyle('G26')->getNumberFormat()->setFormatCode('#,##0');
            $sheet->getRowDimension(26)->setRowHeight(22);
            $cellIncludeMapping = 'G26';
            $rBonHeader = 28;
        }

        // Blok BON OPERASIONAL
        $sheet->setCellValue("B{$rBonHeader}", 'BON OPERASIONAL');
        $sheet->getStyle("B{$rBonHeader}")->getFont()->setBold(true);

        $valEnterteint = ! empty($coordsLampiran['cellLuasRealisasi'])
            ? "='LAMPIRAN'!{$coordsLampiran['cellLuasRealisasi']}*{$tarifEnterteint}"
            : (float) ($d['totalEnterteint'] ?? 0);

        $barisBon = [
            ['operasional', 'Operasional', ! empty($coordsAllRincian['cellOps']) ? "='ALL RINCIAN'!{$coordsAllRincian['cellOps']}" : (float) ($d['totalOperasional'] ?? 0)],
            ['sparepart', 'Sparepart', ! empty($coordsAllRincian['cellSparepart']) ? "='ALL RINCIAN'!{$coordsAllRincian['cellSparepart']}" : (float) ($d['totalSparepart'] ?? 0)],
            ['kasbon', 'Bon Dana Cash', ! empty($coordsAllRincian['cellKasbon']) ? "='ALL RINCIAN'!{$coordsAllRincian['cellKasbon']}" : (float) ($d['totalKasbonKru'] ?? 0)],
            ['gaji', 'Gaji', ! empty($coordsAllRincian['cellGaji']) ? "='ALL RINCIAN'!{$coordsAllRincian['cellGaji']}" : (float) ($d['totalGajiTim'] ?? 0)],
            ['kantin', 'Bon Kantin', ! empty($coordsAllRincian['cellKantin']) ? "='ALL RINCIAN'!{$coordsAllRincian['cellKantin']}" : (float) ($d['totalRansumKantin'] ?? 0)],
            ['rental_mobil', 'RENTAL MOBIL', ! empty($coordsAllRincian['cellRentalMobil']) ? "='ALL RINCIAN'!{$coordsAllRincian['cellRentalMobil']}" : (float) ($d['totalRentalMobil'] ?? 0)],
            ['rental_ketek', 'RENTAL KETEK', ! empty($coordsAllRincian['cellRentalKetek']) ? "='ALL RINCIAN'!{$coordsAllRincian['cellRentalKetek']}" : (float) ($d['totalRentalKetek'] ?? 0)],
            ['enterteint', 'Enterteint (ADM Rp. ' . number_format($tarifEnterteint, 0, ',', '.') . ')', $valEnterteint], // Baris 34
        ];

        $opsExtras = [
            ['upah_langsir', 'Upah Langsir', 'cellUpahLangsir', (float) ($d['totalUpahLangsir'] ?? 0)],
            ['klaim_mapping', 'Klaim Jasa Mapping', 'cellMapping', (float) ($d['totalKlaimMapping'] ?? 0)],
            ['bonus_bos', 'Bonus Bos / Enterteint Tambahan', 'cellBonusBos', (float) ($d['totalBonusBos'] ?? 0)],
            ['bon_pribadi', 'Bon Pribadi Owner', 'cellBonPribadi', (float) ($d['totalBonPribadi'] ?? 0)],
            ['lain_lain', 'Lain-lain', 'cellLainLain', (float) ($d['totalLainLain'] ?? 0)],
            ['angsuran_mobil', 'Angsuran Mobil', 'cellAngsuran', (float) ($d['totalAngsuranMobil'] ?? 0)],
            ['aset', 'Aset', 'cellAset', (float) ($d['totalAset'] ?? 0)],
            ['maintenance', 'Maintenance', 'cellMaintenance', (float) ($d['totalMaintenance'] ?? 0)],
            ['ujroh', 'Ujroh', 'cellUjroh', (float) ($d['totalUjroh'] ?? 0)],
        ];
        foreach ($opsExtras as [$kExtra, $lblExtra, $coordKey, $nomExtra]) {
            if ($nomExtra > 0 || ! empty($coordsAllRincian[$coordKey])) {
                if ($nomExtra > 0) {
                    $valExtra = ! empty($coordsAllRincian[$coordKey])
                        ? "='ALL RINCIAN'!{$coordsAllRincian[$coordKey]}"
                        : $nomExtra;
                    $barisBon[] = [$kExtra, $lblExtra, $valExtra];
                }
            }
        }

        $r = $rBonHeader + 1;
        $rBonStart = $r;
        $cellBiaya = [];
        foreach ($barisBon as $item) {
            $sheet->setCellValue("B{$r}", $item[1]);
            $sheet->setCellValue("C{$r}", ':');
            $sheet->setCellValue("D{$r}", $item[2]);
            $sheet->getStyle("D{$r}")->getNumberFormat()->setFormatCode('#,##0');
            $sheet->getRowDimension($r)->setRowHeight(20);
            $cellBiaya[$item[0]] = "D{$r}";
            $r++;
        }
        $rBonEnd = $r - 1;
        $rTotalBon = $r + 1;
        $sheet->setCellValue("G{$rTotalBon}", "=SUM(D{$rBonStart}:D{$rBonEnd})");
        $sheet->getStyle("G{$rTotalBon}")->getFont()->setBold(true);
        $sheet->getStyle("G{$rTotalBon}")->getNumberFormat()->setFormatCode('#,##0');

        // PROFIT DRONE BERTUAH (#A9D18E green)
        $rProfit = $rTotalBon + 2;
        $sheet->mergeCells("B{$rProfit}:E{$rProfit}");
        $sheet->mergeCells("F{$rProfit}:G{$rProfit}");
        $sheet->setCellValue("B{$rProfit}", 'PROFIT DRONE BERTUAH');
        $sheet->setCellValue("F{$rProfit}", $cellIncludeMapping !== null ? "=F24+{$cellIncludeMapping}-G{$rTotalBon}" : "=F24-G{$rTotalBon}");
        $this->gayaTabel($sheet, "B{$rProfit}:G{$rProfit}", 'A9D18E', true, '64748B');
        $sheet->getStyle("F{$rProfit}")->getNumberFormat()->setFormatCode('#,##0');
        $sheet->getRowDimension($rProfit)->setRowHeight(23);

        $r = $rProfit;
        $rProfitFinal = $rProfit;
        $cellHutangAwal = null;
        $cellBayarHutang = null;
        $cellHutangAkhir = null;

        if (($d['hutangModalAwal'] ?? 0) > 0) {
            $rHutangAwal = $r + 1;
            $rBayarHutang = $r + 2;
            $rHutangAkhir = $r + 3;
            $rProfitFinal = $r + 4;
            $cellHutangAwal = "F{$rHutangAwal}";
            $cellBayarHutang = "F{$rBayarHutang}";
            $cellHutangAkhir = "F{$rHutangAkhir}";

            foreach ([
                ['Rolling Hutang Modal Awal Unit', -(float) $d['hutangModalAwal']],
                ['Pelunasan Hutang Modal Bulan Ini', "=-MIN(ABS(F{$rHutangAwal}),MAX(0,F{$rProfit}))"],
                ['Sisa Saldo Hutang Modal Akhir', "=ABS(F{$rHutangAwal})+F{$rBayarHutang}"],
                ['SISA PROFIT SETELAH HUTANG MODAL', "=F{$rProfit}+F{$rBayarHutang}"],
            ] as $bh) {
                $r++;
                $sheet->mergeCells("B{$r}:E{$r}");
                $sheet->mergeCells("F{$r}:G{$r}");
                $sheet->setCellValue("B{$r}", $bh[0]);
                $sheet->setCellValue("F{$r}", $bh[1]);
                $this->gayaTabel($sheet, "B{$r}:G{$r}", 'FEF3C7', true, 'D97706');
                $sheet->getStyle("F{$r}")->getNumberFormat()->setFormatCode('#,##0');
            }
        }

        $splitCoords = [];
        if (($d['skemaProfitSplit'] ?? Tim::SPLIT_STANDAR) === Tim::SPLIT_CUSTOM) {
            $pctOwner = (float) ($d['persenSplitOwner'] ?? 50);
            $pctPengelola = (float) ($d['persenSplitPengelola'] ?? 25);
            $pctKas = (float) ($d['persenSplitKasUnit'] ?? 25);
            foreach ([
                ['owner', 'Profit Split Owner (' . number_format($pctOwner, 0) . '%)', "=MAX(0,F{$rProfitFinal})*({$pctOwner}/100)"],
                ['pengelola', 'Profit Split Pengelola (' . number_format($pctPengelola, 0) . '%)', "=MAX(0,F{$rProfitFinal})*({$pctPengelola}/100)"],
                ['kas', 'Profit Split Kas Unit (' . number_format($pctKas, 0) . '%)', "=MAX(0,F{$rProfitFinal})*({$pctKas}/100)"],
            ] as $bs) {
                $r++;
                $sheet->mergeCells("B{$r}:E{$r}");
                $sheet->mergeCells("F{$r}:G{$r}");
                $sheet->setCellValue("B{$r}", $bs[1]);
                $sheet->setCellValue("F{$r}", $bs[2]);
                $this->gayaTabel($sheet, "B{$r}:G{$r}", 'E0E7FF', true, '6366F1');
                $sheet->getStyle("F{$r}")->getNumberFormat()->setFormatCode('#,##0');
                $splitCoords[$bs[0]] = "F{$r}";
            }
        }

        // Blok PEMBAYARAN ringkas di bawah Profit (format ALL lama)
        $r += 2;
        $sheet->mergeCells("B{$r}:G{$r}");
        $sheet->setCellValue("B{$r}", 'PEMBAYARAN DRONE ' . $nomorDrone);
        $this->gayaTabel($sheet, "B{$r}:G{$r}", 'A9D18E', true, '64748B');

        $r += 2;
        $rBayarStart = $r;
        $bayarRows = [
            ['GAJI', "={$cellBiaya['gaji']}"],
            ['BON KANTIN', "={$cellBiaya['kantin']}"],
            ['RENTAL', "={$cellBiaya['rental_mobil']}+{$cellBiaya['rental_ketek']}" . (! empty($cellBiaya['upah_langsir']) ? "+{$cellBiaya['upah_langsir']}" : '')],
            ['ENTERTEINT', "={$cellBiaya['enterteint']}"],
        ];
        foreach ($bayarRows as $br) {
            $sheet->setCellValue("B{$r}", $br[0]);
            $sheet->setCellValue("C{$r}", ':');
            $sheet->setCellValue("D{$r}", $br[1]);
            $sheet->getStyle("D{$r}")->getNumberFormat()->setFormatCode('#,##0');
            $r++;
        }
        $rBayarEnd = $r - 1;
        $sheet->mergeCells("B{$r}:E{$r}");
        $sheet->mergeCells("F{$r}:G{$r}");
        $sheet->setCellValue("B{$r}", 'TOTAL PEMBAYARAN');
        $sheet->setCellValue("F{$r}", "=SUM(D{$rBayarStart}:D{$rBayarEnd})");
        $this->gayaTabel($sheet, "B{$r}:G{$r}", 'A9D18E', true, '64748B');
        $sheet->getStyle("F{$r}")->getNumberFormat()->setFormatCode('#,##0');

        // Rekap Piutang Owner bila ada
        $sisaPiutang = (float) ($d['sisaPiutangBulanLalu'] ?? 0);
        $bonPribadi = (float) ($d['bonPribadi'] ?? ($d['totalBonPribadi'] ?? 0));
        if ($sisaPiutang > 0 || $bonPribadi > 0) {
            $r += 2;
            $sheet->setCellValue("B{$r}", 'PIUTANG OWNER BULAN LALU');
            $sheet->setCellValue("C{$r}", ':');
            $sheet->setCellValue("D{$r}", -$sisaPiutang);
            $sheet->getStyle("D{$r}")->getNumberFormat()->setFormatCode('#,##0');
            $r++;
            $sheet->setCellValue("B{$r}", 'SISA SALDO PIUTANG OWNER');
            $sheet->setCellValue("C{$r}", ':');
            $sheet->setCellValue("D{$r}", '=D' . ($r - 1) . (! empty($cellBiaya['bon_pribadi']) ? "-{$cellBiaya['bon_pribadi']}" : ''));
            $sheet->getStyle("B{$r}:D{$r}")->getFont()->setBold(true);
            $sheet->getStyle("D{$r}")->getNumberFormat()->setFormatCode('#,##0');
        }

        // Tanda Tangan
        $rTtd = $r + 2;
        $sheet->mergeCells("B{$rTtd}:C{$rTtd}");
        $sheet->mergeCells("E{$rTtd}:G{$rTtd}");
        $sheet->mergeCells('B' . ($rTtd + 5) . ':C' . ($rTtd + 5));
        $sheet->mergeCells('E' . ($rTtd + 5) . ':G' . ($rTtd + 5));
        $sheet->mergeCells('B' . ($rTtd + 6) . ':C' . ($rTtd + 6));
        $sheet->mergeCells('E' . ($rTtd + 6) . ':G' . ($rTtd + 6));
        $namaOwner = trim((string) ($tim?->drone?->nama_pemilik ?? '')) ?: 'REDI PRABOWO';
        $this->gayaBlokTtd($sheet, $rTtd, 'B', 'E', $namaOwner, 'ADMIN / OWNER', 'Tiara', 'Drone Bertuah');

        $sheet->getColumnDimension('A')->setWidth(6);
        $sheet->getColumnDimension('B')->setWidth(38);
        $sheet->getColumnDimension('C')->setWidth(2);
        $sheet->getColumnDimension('D')->setWidth(24);
        $sheet->getColumnDimension('E')->setWidth(12);
        $sheet->getColumnDimension('F')->setWidth(14);
        $sheet->getColumnDimension('G')->setWidth(22);

        return [
            'cellHasilBersih' => 'F24',
            'cellIncludeMapping' => $cellIncludeMapping,
            'cellEnterteint' => $cellBiaya['enterteint'],
            'cellTotalPengeluaran' => "G{$rTotalBon}",
            'cellProfitBersih' => "F{$rProfit}",
            'cellProfitFinal' => "F{$rProfitFinal}",
            'cellHutangAwal' => $cellHutangAwal,
            'cellBayarHutang' => $cellBayarHutang,
            'cellHutangAkhir' => $cellHutangAkhir,
            'cellBiaya' => $cellBiaya,
            'splitCoords' => $splitCoords,
        ];
    }

    /**
     * SHEET 3: LAMPIRAN (Format LAMPIRAN HASIL PEKERJAAN DRONE Klasik + Kolom Q Tersembunyi untuk Kategori Premi).
     */
    private function susunSheetLampiran(
        Worksheet $sheet,
        $daftarBarisRealisasi,
        string $periode,
        bool $tampilkanHarga,
        float $totalLuasSpk,
        float $totalLuasRealisasi,
        float $totalNilai,
        ?Tim $tim = null,
        float $persenInvestor = 15.0,
        float $persenBersihUnit = 80.0,
        float $persenAdm = 5.0,
        float $totalNilaiMapping = 0.0
    ): array {
        $sheet->setShowGridLines(true);
        $sheet->getPageSetup()->setOrientation(PageSetup::ORIENTATION_LANDSCAPE);
        $sheet->getPageSetup()->setFitToWidth(1)->setFitToHeight(0);

        $nomorDrone = $tim?->drone?->nomor_drone ?? 'UNIT';
        $kolomAkhir = $tampilkanHarga ? 'P' : 'O';

        $sheet->mergeCells("B2:{$kolomAkhir}2");
        $sheet->setCellValue('B2', 'LAMPIRAN HASIL PEKERJAAN DRONE ' . $nomorDrone);
        $sheet->getStyle('B2')->getFont()->setBold(true)->setSize(13)->setColor(new Color('0B2E24'));
        $sheet->getRowDimension(2)->setRowHeight(24);

        $this->isiInfoHeaderKlasik($sheet, 'B', 'C', 'E', [
            ['JENIS PERKERJAAN', 'HAMA PENYAKIT VIA DRONE', true],
            ['SPK NO', 'PAB', false],
            ['SUB', 'DRONE BERTUAH ' . $nomorDrone, false],
            ['PERIODE', strtoupper($periode), false],
            ['RUTE', $tim?->distrik?->nama_distrik ?? '-', false],
        ], 4);

        // Header Kolom di Baris 11 (#A9D18E green)
        $sheet->mergeCells('B11:C11');
        $headers = [
            'B11' => 'KETERANGAN',
            'D11' => 'TGL',
            'E11' => 'SPK',
            'F11' => 'LUAS SPK',
            'G11' => 'PETAK',
            'H11' => 'LUAS',
            'I11' => 'Ha',
            'J11' => 'PEKERJAAN',
            'K11' => $tampilkanHarga ? 'HARGA' : 'PILOT',
            'L11' => $tampilkanHarga ? '' : 'HELPER',
            'M11' => $tampilkanHarga ? 'TOTAL' : 'STATUS',
            'N11' => 'SELISIH',
            'O11' => 'CHECK',
        ];
        if ($tampilkanHarga) {
            $headers['P11'] = 'JASA MAPPING';
            $headers['Q11'] = 'KATEGORI';
            $headers['R11'] = 'COPILOT';
        }
        foreach ($headers as $cell => $text) {
            $sheet->setCellValue($cell, $text);
        }
        $this->gayaTabel($sheet, "B11:{$kolomAkhir}11", 'A9D18E', true, '64748B');
        $sheet->getStyle("B11:{$kolomAkhir}11")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $sheet->getRowDimension(11)->setRowHeight(26);

        if ($tampilkanHarga) {
            $sheet->getColumnDimension('Q')->setVisible(false);
            $sheet->getColumnDimension('R')->setVisible(false);
        }

        $barisMulaiData = 12;
        $barisIndex = 12;
        foreach ($daftarBarisRealisasi as $idx => $row) {
            $d = $row['detail'];
            $laporan = $d->laporan;
            $spk = $laporan?->spk;

            $luasSpkDisplay = (float) $row['luas_spk'];
            $luasRealisasi = (float) $row['luas_realisasi'];
            $tarifTotalSatuan = (float) $row['tarif_total'];
            $subtotal = (float) $row['subtotal_tagihan'];

            $namaPekerjaan = $d->jenisPekerjaan?->nama_pekerjaan ?? '-';
            if ($d->perlu_mapping) {
                $namaPekerjaan .= ' (+Mapping)';
            }

            $sheet->setCellValue("D{$barisIndex}", $d->tanggal_pekerjaan ? $d->tanggal_pekerjaan->format('d/m/Y') : '-');
            $sheet->setCellValue("E{$barisIndex}", $spk?->nomor_spk ?? '-');
            $sheet->setCellValue("F{$barisIndex}", $luasSpkDisplay > 0 ? $luasSpkDisplay : 0);
            $sheet->setCellValue("G{$barisIndex}", $d->petak?->kode_petak ?? ($d->kode_petak_manual ?: '-'));
            $sheet->setCellValue("H{$barisIndex}", $luasRealisasi);
            $sheet->setCellValue("I{$barisIndex}", 'Ha');
            $sheet->setCellValue("J{$barisIndex}", $namaPekerjaan);

            if ($tampilkanHarga) {
                $sheet->setCellValue("K{$barisIndex}", $tarifTotalSatuan);
                $sheet->setCellValue("L{$barisIndex}", '=');
                $luasTagihPokokRow = (float) ($row['luas_tagih_pokok'] ?? 0);
                if (! empty($row['is_pending'])) {
                    $sheet->setCellValue("M{$barisIndex}", 0);
                } elseif ($luasSpkDisplay > 0 && abs($luasTagihPokokRow - $luasSpkDisplay) < 0.01) {
                    $sheet->setCellValue("M{$barisIndex}", "=F{$barisIndex}*K{$barisIndex}");
                } elseif ($luasTagihPokokRow > 0 && abs($luasTagihPokokRow - $luasRealisasi) < 0.01) {
                    $sheet->setCellValue("M{$barisIndex}", "=H{$barisIndex}*K{$barisIndex}");
                } else {
                    $sheet->setCellValue("M{$barisIndex}", $subtotal);
                }
                $sheet->setCellValue("N{$barisIndex}", "=H{$barisIndex}-F{$barisIndex}");
                $sheet->setCellValue("O{$barisIndex}", $row['check_label']);

                $tarifMapRow = (float) ($row['tarif_mapping'] ?? 0);
                $luasMapRow = (float) ($row['luas_tagih_mapping'] ?? 0);
                if (! empty($row['is_pending']) || ! $d->perlu_mapping || $luasMapRow <= 0 || $tarifMapRow <= 0) {
                    $sheet->setCellValue("P{$barisIndex}", 0);
                } elseif ($luasSpkDisplay > 0 && abs($luasMapRow - $luasSpkDisplay) < 0.01) {
                    $sheet->setCellValue("P{$barisIndex}", "=F{$barisIndex}*{$tarifMapRow}");
                } elseif (abs($luasMapRow - $luasRealisasi) < 0.01) {
                    $sheet->setCellValue("P{$barisIndex}", "=H{$barisIndex}*{$tarifMapRow}");
                } else {
                    $sheet->setCellValue("P{$barisIndex}", (float) ($row['subtotal_mapping'] ?? 0));
                }
                $sheet->setCellValue("Q{$barisIndex}", (string) ($row['kategori_app'] ?? 'umum'));
                $copilotLampiran = trim((string) ($laporan?->nama_copilot ?? ''));
                $sheet->setCellValue("R{$barisIndex}", ($copilotLampiran !== '' && strtoupper($copilotLampiran) !== 'VACANT') ? $copilotLampiran : '-');

                $sheet->getStyle("K{$barisIndex}")->getNumberFormat()->setFormatCode('#,##0');
                $sheet->getStyle("M{$barisIndex}")->getNumberFormat()->setFormatCode('#,##0');
                $sheet->getStyle("P{$barisIndex}")->getNumberFormat()->setFormatCode('#,##0');
                $sheet->getStyle("L{$barisIndex}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            } else {
                $sheet->setCellValue("K{$barisIndex}", $laporan?->nama_pilot ?? '-');
                $sheet->setCellValue("L{$barisIndex}", $laporan?->nama_helper ?? '-');
                $sheet->setCellValue("M{$barisIndex}", $laporan?->status_laporan ?? '-');
                $sheet->setCellValue("N{$barisIndex}", "=H{$barisIndex}-F{$barisIndex}");
                $sheet->setCellValue("O{$barisIndex}", $row['check_label']);
            }

            $sheet->getStyle("F{$barisIndex}")->getNumberFormat()->setFormatCode('#,##0.00');
            $sheet->getStyle("H{$barisIndex}")->getNumberFormat()->setFormatCode('#,##0.00');
            $sheet->getStyle("N{$barisIndex}")->getNumberFormat()->setFormatCode('#,##0.00');
            $sheet->getStyle("D{$barisIndex}:E{$barisIndex}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            $sheet->getStyle("G{$barisIndex}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            $sheet->getStyle("I{$barisIndex}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            $sheet->getStyle("O{$barisIndex}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);

            $bg = ! empty($row['is_pending']) ? 'FEF3C7' : ($idx % 2 === 1 ? 'F8FAFC' : 'FFFFFF');
            $this->gayaTabel($sheet, "B{$barisIndex}:{$kolomAkhir}{$barisIndex}", $bg, false, 'CBD5E1');
            $sheet->getRowDimension($barisIndex)->setRowHeight(20);
            $barisIndex++;
        }

        $barisAkhirData = $barisIndex - 1;
        $adaBarisData = $barisAkhirData >= $barisMulaiData;
        if ($adaBarisData) {
            $sheet->mergeCells("B{$barisMulaiData}:C{$barisAkhirData}");
            $sheet->setCellValue("B{$barisMulaiData}", 'Unit Drone ' . $nomorDrone);
            $sheet->getStyle("B{$barisMulaiData}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER)->setVertical(Alignment::VERTICAL_CENTER);
            $sheet->getStyle("B{$barisMulaiData}")->getFont()->setBold(true);
        }

        // Baris *GRANDTOTAL (#FFFF00 yellow bold)
        $barisTotal = $adaBarisData ? ($barisAkhirData + 2) : 13;
        $sheet->mergeCells("B{$barisTotal}:E{$barisTotal}");
        $sheet->setCellValue("B{$barisTotal}", '*GRANDTOTAL');
        $sheet->setCellValue("F{$barisTotal}", $adaBarisData ? "=SUM(F{$barisMulaiData}:F{$barisAkhirData})" : $totalLuasSpk);
        $sheet->setCellValue("H{$barisTotal}", $adaBarisData ? "=SUM(H{$barisMulaiData}:H{$barisAkhirData})" : $totalLuasRealisasi);
        $sheet->setCellValue("I{$barisTotal}", 'Ha');
        $sheet->setCellValue("N{$barisTotal}", $adaBarisData ? "=SUM(N{$barisMulaiData}:N{$barisAkhirData})" : 0);

        if ($tampilkanHarga) {
            $sheet->setCellValue("L{$barisTotal}", '=');
            $sheet->setCellValue("M{$barisTotal}", $adaBarisData ? "=SUM(M{$barisMulaiData}:M{$barisAkhirData})" : $totalNilai);
            $sheet->setCellValue("P{$barisTotal}", $adaBarisData ? "=SUM(P{$barisMulaiData}:P{$barisAkhirData})" : $totalNilaiMapping);
            $sheet->getStyle("M{$barisTotal}")->getNumberFormat()->setFormatCode('#,##0');
            $sheet->getStyle("P{$barisTotal}")->getNumberFormat()->setFormatCode('#,##0');
            $sheet->getStyle("L{$barisTotal}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        }

        $sheet->getStyle("F{$barisTotal}")->getNumberFormat()->setFormatCode('#,##0.00');
        $sheet->getStyle("H{$barisTotal}")->getNumberFormat()->setFormatCode('#,##0.00');
        $sheet->getStyle("N{$barisTotal}")->getNumberFormat()->setFormatCode('#,##0.00');
        $this->gayaTabel($sheet, "B{$barisTotal}:{$kolomAkhir}{$barisTotal}", 'FFFF00', true, '64748B');
        $sheet->getRowDimension($barisTotal)->setRowHeight(23);

        $rSpray = $barisTotal + 5;
        $rSpread = $barisTotal + 6;
        $rUmum = $barisTotal + 7;
        if ($tampilkanHarga) {
            // Blok LUASAN DRONE & BASIS PREMI KRU (sesuai LAMPIRAN klasik)
            $rLuasHdr = $barisTotal + 3;
            $sheet->mergeCells("B{$rLuasHdr}:G{$rLuasHdr}");
            $sheet->setCellValue("B{$rLuasHdr}", 'LUASAN DRONE ' . $nomorDrone . ' (BASIS PREMI KRU)');
            $colPremiRef = ($tim?->basis_premi_kru === Tim::BASIS_PREMI_SPK && $totalLuasSpk > 0) ? 'F' : 'H';
            $sheet->setCellValue("H{$rLuasHdr}", "={$colPremiRef}{$barisTotal}");
            $sheet->setCellValue("I{$rLuasHdr}", 'Ha');
            $sheet->setCellValue("M{$rLuasHdr}", "=M{$barisTotal}");
            $sheet->getStyle("H{$rLuasHdr}")->getNumberFormat()->setFormatCode('#,##0.00');
            $sheet->getStyle("M{$rLuasHdr}")->getNumberFormat()->setFormatCode('#,##0');
            $this->gayaTabel($sheet, "B{$rLuasHdr}:{$kolomAkhir}{$rLuasHdr}", 'FFFF00', true, '64748B');

            $premiRows = [
                [$rSpray, 'SPRAYING', $adaBarisData ? "=SUMIF(\$Q\${$barisMulaiData}:\$Q\${$barisAkhirData},\"spraying\",{$colPremiRef}{$barisMulaiData}:{$colPremiRef}{$barisAkhirData})" : 0],
                [$rSpread, 'SPREADING', $adaBarisData ? "=SUMIF(\$Q\${$barisMulaiData}:\$Q\${$barisAkhirData},\"spreading\",{$colPremiRef}{$barisMulaiData}:{$colPremiRef}{$barisAkhirData})" : 0],
                [$rUmum, 'PEKERJAAN LAIN / UMUM', $adaBarisData ? "=SUMIF(\$Q\${$barisMulaiData}:\$Q\${$barisAkhirData},\"umum\",{$colPremiRef}{$barisMulaiData}:{$colPremiRef}{$barisAkhirData})" : 0],
            ];
            foreach ($premiRows as [$rPrm, $lblPrm, $valPrm]) {
                $sheet->setCellValue("B{$rPrm}", $lblPrm);
                $sheet->setCellValue("C{$rPrm}", ':');
                $sheet->setCellValue("H{$rPrm}", $valPrm);
                $sheet->setCellValue("I{$rPrm}", 'Ha');
                $sheet->getStyle("H{$rPrm}")->getNumberFormat()->setFormatCode('#,##0.00');
                $this->gayaTabel($sheet, "B{$rPrm}:I{$rPrm}", null, false, 'E2E8F0');
            }

            $rNote = $rUmum + 2;
            $sheet->setCellValue("B{$rNote}", 'NOTE :');
            $sheet->getStyle("B{$rNote}")->getFont()->setBold(true);
            $namaOwner = trim((string) ($tim?->drone?->nama_pemilik ?? '')) ?: 'REDI PRABOWO';
            $this->gayaBlokTtd($sheet, $rNote + 2, 'B', 'L', $namaOwner, 'Admin / Owner', 'Tiara', 'Drone Bertuah');
        }

        $widths = ['A' => 4, 'B' => 18, 'C' => 3, 'D' => 12, 'E' => 18, 'F' => 12, 'G' => 14, 'H' => 12, 'I' => 5, 'J' => 22, 'K' => 15, 'L' => 4, 'M' => 18, 'N' => 11, 'O' => 24, 'P' => 18];
        foreach ($widths as $col => $w) {
            $sheet->getColumnDimension($col)->setWidth($w);
        }

        return [
            'barisTotal' => $barisTotal,
            'barisMulaiData' => $adaBarisData ? $barisMulaiData : null,
            'barisAkhirData' => $adaBarisData ? $barisAkhirData : null,
            'colPremiRef' => $tampilkanHarga ? $colPremiRef : 'H',
            'cellLuasSpk' => "F{$barisTotal}",
            'cellLuasRealisasi' => "H{$barisTotal}",
            'cellTotalNilai' => "M{$barisTotal}",
            'cellTotalMapping' => "P{$barisTotal}",
            'cellLuasSpraying' => $tampilkanHarga ? "H{$rSpray}" : null,
            'cellLuasSpreading' => $tampilkanHarga ? "H{$rSpread}" : null,
            'cellLuasUmum' => $tampilkanHarga ? "H{$rUmum}" : null,
        ];
    }

    /**
     * SHEET 7: GAJI (Format Slip Gaji Bersebelahan: PENDAPATAN di Kiri, POTONGAN di Kanan dari KASBON!).
     */
    private function susunSheetGaji(
        Worksheet $sheet,
        ?Tim $tim,
        string $periode,
        array $daftarSlipKru,
        int $jumlahKruRansum = 3,
        float $totalGajiTim = 0.0,
        float $totalDefisitGajiKru = 0.0,
        bool $adaKantinKhusus = false,
        array $coordsLampiran = [],
        array $coordsKasbon = []
    ): array {
        $sheet->setShowGridLines(true);
        $sheet->getPageSetup()->setFitToWidth(1)->setFitToHeight(0);

        $labelBagianRansum = $adaKantinKhusus
            ? 'Bon Kantin / Ransum'
            : ('Bon Ransum (1/' . max(1, $jumlahKruRansum) . ' Bagian)');

        $hasPremiRef = ! empty($coordsLampiran['cellLuasSpraying']) && ! empty($coordsLampiran['cellLuasSpreading']) && ! empty($coordsLampiran['cellLuasUmum']);
        $r = 3;
        $slipCoords = [];
        $bagianTransferRumus = [];

        foreach ($daftarSlipKru as $slip) {
            $sheet->mergeCells("B{$r}:F{$r}");
            $judulHeader = 'SLIP GAJI — ' . $slip['jabatan'] . (! empty($slip['rekening_bank']) ? ' [' . $slip['rekening_bank'] . ']' : '');
            $sheet->setCellValue("B{$r}", $judulHeader);
            $sheet->getStyle("B{$r}")->getFont()->setBold(true)->setSize(12)->setColor(new Color('0B2E24'));
            $r += 2;

            $premiTotalRef = $hasPremiRef
                ? "='LAMPIRAN'!{$coordsLampiran['cellLuasSpraying']}+'LAMPIRAN'!{$coordsLampiran['cellLuasSpreading']}+'LAMPIRAN'!{$coordsLampiran['cellLuasUmum']}"
                : (float) ($slip['premi'] ?? 0);

            if ($hasPremiRef && ! empty($slip['copilot_parsial']) && ! empty($coordsLampiran['barisMulaiData']) && ! empty($coordsLampiran['barisAkhirData'])) {
                $rM = $coordsLampiran['barisMulaiData'];
                $rA = $coordsLampiran['barisAkhirData'];
                $cP = $coordsLampiran['colPremiRef'] ?? 'H';
                $premiTotalRef = "=SUMIF('LAMPIRAN'!\$R\${$rM}:\$R\${$rA},\"<>-\",'LAMPIRAN'!{$cP}{$rM}:{$cP}{$rA})";
            }

            $this->isiInfoHeaderKlasik($sheet, 'B', 'C', 'D', [
                ['Nama', strtoupper((string) $slip['nama']), true],
                ['Status', $slip['jabatan'], true],
                ['Bulan', strtoupper($periode), true],
            ], $r);
            $rPremiInfo = $r + 3;
            $sheet->setCellValue("B{$rPremiInfo}", 'Premi');
            $sheet->setCellValue("C{$rPremiInfo}", ':');
            $sheet->setCellValue("D{$rPremiInfo}", $hasPremiRef ? $premiTotalRef : 0);
            $sheet->setCellValue("E{$rPremiInfo}", 'Ha');
            $sheet->getStyle("B{$rPremiInfo}:E{$rPremiInfo}")->getFont()->setBold(true);
            $sheet->getStyle("D{$rPremiInfo}")->getNumberFormat()->setFormatCode('#,##0.00');

            $rHeader = $rPremiInfo + 2;
            $sheet->mergeCells("B{$rHeader}:C{$rHeader}");
            $sheet->setCellValue("B{$rHeader}", 'PENDAPATAN');
            $sheet->setCellValue("D{$rHeader}", 'JUMLAH (Rp)');
            $sheet->setCellValue("E{$rHeader}", 'POTONGAN');
            $sheet->setCellValue("F{$rHeader}", 'JUMLAH (Rp)');
            $this->gayaTabel($sheet, "B{$rHeader}:F{$rHeader}", 'E2F0D9', true, '94A3B8');
            $sheet->getStyle("D{$rHeader}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);
            $sheet->getStyle("F{$rHeader}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);
            $sheet->getRowDimension($rHeader)->setRowHeight(22);

            // Daftar baris kiri (PENDAPATAN)
            $pendapatanRows = [];
            if (! empty($slip['pokok_label'])) {
                $pendapatanRows[] = [$slip['pokok_label'], $slip['pokok']];
            }
            if (! empty($slip['makan_label'])) {
                $pendapatanRows[] = [$slip['makan_label'], $slip['makan']];
            }
            foreach ($slip['premi_items'] ?? [['label' => $slip['premi_label'], 'nominal' => $slip['premi']]] as $pItem) {
                $valPremi = $pItem['nominal'];
                if ($hasPremiRef && ! empty($pItem['is_borongan'])) {
                    $fKey = $pItem['formula_key'] ?? '';
                    $tarifItem = (float) ($pItem['tarif'] ?? 0);
                    if ($fKey === 'spraying') {
                        $valPremi = "='LAMPIRAN'!{$coordsLampiran['cellLuasSpraying']}*{$tarifItem}";
                    } elseif ($fKey === 'spreading') {
                        $valPremi = "='LAMPIRAN'!{$coordsLampiran['cellLuasSpreading']}*{$tarifItem}";
                    } elseif ($fKey === 'umum') {
                        $valPremi = "='LAMPIRAN'!{$coordsLampiran['cellLuasUmum']}*{$tarifItem}";
                    } elseif ($fKey === 'total_premi') {
                        $valPremi = "=D{$rPremiInfo}*{$tarifItem}";
                    } elseif ($fKey === 'bonus_capaian') {
                        $tHa = (float) ($pItem['target_bonus_ha'] ?? 400);
                        $bNom = (float) ($pItem['bonus_nominal'] ?? 0);
                        $valPremi = "=IF(D{$rPremiInfo}>{$tHa},{$bNom},0)";
                    }
                }
                $pendapatanRows[] = [$pItem['label'], $valPremi];
            }

            // Daftar baris kanan (POTONGAN -> merujuk langsung ke KASBON!)
            $potonganRows = [];
            $cellKbCash = $coordsKasbon['kasbonCells'][$slip['nama']] ?? null;
            $potonganRows[] = [
                $slip['is_admin'] ? 'Potongan Kasbon / Bon Cash' : 'Bon Dana Cash',
                $cellKbCash ? "='KASBON'!{$cellKbCash}" : (float) $slip['kasbon'],
            ];
            if (($slip['min_hasil_lalu'] ?? 0) > 0) {
                $cellMinHasil = $coordsKasbon['minHasilCells'][$slip['nama']] ?? null;
                $potonganRows[] = [
                    'Potongan Min Hasil Bulan Lalu',
                    $cellMinHasil ? "='KASBON'!{$cellMinHasil}" : (float) $slip['min_hasil_lalu'],
                ];
            }
            if (! $slip['is_admin'] && $slip['jabatan'] !== 'PENGURUS KETEK') {
                $cellRansumKru = $coordsKasbon['ransumKruCells'][$slip['nama']] ?? null;
                $potonganRows[] = [
                    $labelBagianRansum,
                    $cellRansumKru ? "='KASBON'!{$cellRansumKru}" : (float) $slip['ransum'],
                ];
            }

            $jumlahBarisIsi = max(count($pendapatanRows), count($potonganRows), 1);
            $rStart = $rHeader + 1;
            $rEnd = $rStart + $jumlahBarisIsi - 1;
            for ($i = 0; $i < $jumlahBarisIsi; $i++) {
                $cur = $rStart + $i;
                $sheet->mergeCells("B{$cur}:C{$cur}");
                if (isset($pendapatanRows[$i])) {
                    $sheet->setCellValue("B{$cur}", $pendapatanRows[$i][0]);
                    $sheet->setCellValue("D{$cur}", $pendapatanRows[$i][1]);
                    $sheet->getStyle("D{$cur}")->getNumberFormat()->setFormatCode('#,##0');
                }
                if (isset($potonganRows[$i])) {
                    $sheet->setCellValue("E{$cur}", $potonganRows[$i][0]);
                    $sheet->setCellValue("F{$cur}", $potonganRows[$i][1]);
                    $sheet->getStyle("F{$cur}")->getNumberFormat()->setFormatCode('#,##0');
                }
                $this->gayaTabel($sheet, "B{$cur}:F{$cur}", $i % 2 === 1 ? 'F8FAFC' : 'FFFFFF', false, 'CBD5E1');
                $sheet->getRowDimension($cur)->setRowHeight(20);
            }

            $rKotor = $rEnd + 1;
            $sheet->mergeCells("B{$rKotor}:C{$rKotor}");
            $sheet->setCellValue("B{$rKotor}", 'Gaji Kotor');
            $sheet->setCellValue("D{$rKotor}", "=SUM(D{$rStart}:D{$rEnd})");
            $sheet->setCellValue("E{$rKotor}", 'Total Potongan');
            $sheet->setCellValue("F{$rKotor}", "=SUM(F{$rStart}:F{$rEnd})");
            $this->gayaTabel($sheet, "B{$rKotor}:F{$rKotor}", 'F1F5F9', true, '94A3B8');
            $sheet->getStyle("D{$rKotor}")->getNumberFormat()->setFormatCode('#,##0');
            $sheet->getStyle("F{$rKotor}")->getNumberFormat()->setFormatCode('#,##0');
            $sheet->getRowDimension($rKotor)->setRowHeight(21);

            $rBersih = $rKotor + 1;
            $sheet->mergeCells("B{$rBersih}:E{$rBersih}");
            $isDefisit = $slip['gaji_bersih'] < 0;
            $sheet->setCellValue("B{$rBersih}", $isDefisit ? 'Gaji Bersih (Defisit / Piutang — Transfer Rp 0)' : 'Gaji Bersih');
            $sheet->setCellValue("F{$rBersih}", "=D{$rKotor}-F{$rKotor}");
            $this->gayaTabel($sheet, "B{$rBersih}:F{$rBersih}", $isDefisit ? 'FEE2E2' : 'A9D18E', true, '64748B');
            $sheet->getStyle("F{$rBersih}")->getNumberFormat()->setFormatCode('#,##0');
            $sheet->getRowDimension($rBersih)->setRowHeight(22);

            $slipCoords[] = [
                'jabatan' => $slip['jabatan'],
                'nama' => $slip['nama'],
                'rekening_bank' => $slip['rekening_bank'] ?? null,
                'is_admin' => $slip['is_admin'],
                'gaji_bersih' => $slip['gaji_bersih'],
                'cellGajiBersih' => "F{$rBersih}",
            ];
            $bagianTransferRumus[] = "MAX(0,F{$rBersih})";
            $r = $rBersih + 3;
        }

        $rGrandTotal = $r;
        $sheet->mergeCells("B{$r}:E{$r}");
        $labelTotalGaji = 'TOTAL GAJI TIM DIBAYARKAN (TRANSFER KANTOR)';
        if ($totalDefisitGajiKru > 0) {
            $labelTotalGaji .= ' · Defisit/Piutang Kru: Rp ' . number_format($totalDefisitGajiKru, 0, ',', '.');
        }
        $sheet->setCellValue("B{$r}", $labelTotalGaji);
        $sheet->setCellValue("F{$r}", $bagianTransferRumus !== [] ? '=' . implode('+', $bagianTransferRumus) : $totalGajiTim);
        $this->gayaTabel($sheet, "B{$r}:F{$r}", 'C5E0B4', true, '059669');
        $sheet->getStyle("F{$r}")->getNumberFormat()->setFormatCode('#,##0');
        $sheet->getRowDimension($r)->setRowHeight(25);

        $sheet->getColumnDimension('A')->setWidth(5);
        $sheet->getColumnDimension('B')->setWidth(36);
        $sheet->getColumnDimension('C')->setWidth(3);
        $sheet->getColumnDimension('D')->setWidth(22);
        $sheet->getColumnDimension('E')->setWidth(28);
        $sheet->getColumnDimension('F')->setWidth(22);

        return [
            'cellTotalGajiTim' => "F{$rGrandTotal}",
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
    /**
     * SHEET 5: OPS (Format Rincian Operasional + BBM Terverifikasi, Sparepart, Dana Kasbon, & Rental/Biaya Lain).
     */
    private function susunSheetOps(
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

        $nomorDrone = $tim?->drone?->nomor_drone ?? 'UNIT';
        $bulanTeks = strtoupper(explode(' ', trim($periode))[0] ?: $periode);
        $sheet->getColumnDimension('H')->setVisible(false);

        // --- TABEL 1: RINCIAN OPERASIONAL (+ BBM Terverifikasi) ---
        $sheet->mergeCells('C1:F2');
        $sheet->setCellValue('C1', 'RINCIAN OPERASIONAL ' . $nomorDrone . ' — ' . strtoupper($periode));
        $sheet->getStyle('C1')->getFont()->setBold(true)->setSize(12)->setColor(new Color('0B2E24'));

        foreach (['B4' => 'BULAN', 'C4' => 'TGL', 'D4' => 'KETERANGAN', 'E4' => 'JUMLAH', 'F4' => 'YTD', 'G4' => 'ALL YTD'] as $c => $t) {
            $sheet->setCellValue($c, $t);
        }
        $this->gayaTabel($sheet, 'B4:G4', 'C5E0B4', true, '64748B');
        $sheet->getStyle('B4:G4')->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $sheet->getRowDimension(4)->setRowHeight(24);

        $ops = $pengeluaran->where('kategori_biaya', PengeluaranOperasionalUnit::OPERASIONAL_LAPANGAN);
        $opsStart = 5;
        $r = 5;
        foreach ($ops as $p) {
            $ytdFormula = $r === $opsStart ? "=E{$r}" : "=F" . ($r - 1) . "+E{$r}";
            $sheet->setCellValue("B{$r}", $r === $opsStart ? $bulanTeks : '');
            $sheet->setCellValue("C{$r}", $p->tanggal_transaksi ? $p->tanggal_transaksi->format('d/m/Y') : '-');
            $sheet->setCellValue("D{$r}", $p->keterangan . ($p->nomor_bukti_pi ? " [{$p->nomor_bukti_pi}]" : ''));
            $sheet->setCellValue("E{$r}", (float) $p->nominal);
            $sheet->setCellValue("F{$r}", $ytdFormula);
            $sheet->getStyle("C{$r}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            $sheet->getStyle("E{$r}:F{$r}")->getNumberFormat()->setFormatCode('#,##0');
            $this->gayaTabel($sheet, "B{$r}:G{$r}", $r % 2 === 0 ? 'F8FAFC' : 'FFFFFF', false, 'CBD5E1');
            $sheet->getRowDimension($r)->setRowHeight(20);
            $r++;
        }
        foreach ($bbm as $b) {
            $ytdFormula = $r === $opsStart ? "=E{$r}" : "=F" . ($r - 1) . "+E{$r}";
            $sheet->setCellValue("B{$r}", $r === $opsStart ? $bulanTeks : '');
            $sheet->setCellValue("C{$r}", $b->tanggal_transaksi ? $b->tanggal_transaksi->format('d/m/Y') : '-');
            $sheet->setCellValue("D{$r}", 'BBM ' . ($b->jenisBbm?->nama_bbm ?? 'Solar') . ' (' . number_format((float) $b->jumlah_liter, 2, ',', '.') . ' L) — Terverifikasi');
            $sheet->setCellValue("E{$r}", (float) $b->total_biaya);
            $sheet->setCellValue("F{$r}", $ytdFormula);
            $sheet->getStyle("C{$r}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            $sheet->getStyle("E{$r}:F{$r}")->getNumberFormat()->setFormatCode('#,##0');
            $this->gayaTabel($sheet, "B{$r}:G{$r}", $r % 2 === 0 ? 'F8FAFC' : 'FFFFFF', false, 'CBD5E1');
            $sheet->getRowDimension($r)->setRowHeight(20);
            $r++;
        }
        $opsEnd = $r - 1;
        $rOpsTotal = $r;
        $sheet->setCellValue("B{$r}", 'TOTAL OPERASIONAL');
        $sheet->setCellValue("G{$r}", $opsEnd >= $opsStart ? "=SUM(E{$opsStart}:E{$opsEnd})" : 0);
        $this->gayaTabel($sheet, "B{$r}:G{$r}", 'C5E0B4', true, '64748B');
        $sheet->getStyle("G{$r}")->getNumberFormat()->setFormatCode('#,##0');
        $sheet->getRowDimension($r)->setRowHeight(22);

        // --- TABEL 2: RINCIAN SPAREPART ---
        $r += 2;
        $sheet->mergeCells("C{$r}:F{$r}");
        $sheet->setCellValue("C{$r}", 'RINCIAN SPAREPART ' . $nomorDrone . ' DRONE');
        $sheet->getStyle("C{$r}")->getFont()->setBold(true)->setSize(11)->setColor(new Color('0B2E24'));
        $r++;
        foreach (["B{$r}" => 'BULAN', "C{$r}" => 'NO PI', "D{$r}" => 'KETERANGAN', "E{$r}" => 'JUMLAH', "F{$r}" => 'YTD', "G{$r}" => 'ALL YTD'] as $c => $t) {
            $sheet->setCellValue($c, $t);
        }
        $this->gayaTabel($sheet, "B{$r}:G{$r}", 'C5E0B4', true, '64748B');
        $sheet->getStyle("B{$r}:G{$r}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $sheet->getRowDimension($r)->setRowHeight(24);

        $r++;
        $spStart = $r;
        $sp = $pengeluaran->where('kategori_biaya', PengeluaranOperasionalUnit::SPAREPART);
        foreach ($sp as $s) {
            $ytdFormula = $r === $spStart ? "=E{$r}" : "=F" . ($r - 1) . "+E{$r}";
            $sheet->setCellValue("B{$r}", $r === $spStart ? $bulanTeks : '');
            $sheet->setCellValue("C{$r}", $s->nomor_bukti_pi ?? '-');
            $sheet->setCellValue("D{$r}", $s->keterangan);
            $sheet->setCellValue("E{$r}", (float) $s->nominal);
            $sheet->setCellValue("F{$r}", $ytdFormula);
            $sheet->getStyle("C{$r}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            $sheet->getStyle("E{$r}:F{$r}")->getNumberFormat()->setFormatCode('#,##0');
            $this->gayaTabel($sheet, "B{$r}:G{$r}", $r % 2 === 0 ? 'F8FAFC' : 'FFFFFF', false, 'CBD5E1');
            $sheet->getRowDimension($r)->setRowHeight(20);
            $r++;
        }
        $spEnd = $r - 1;
        $rSpTotal = $r;
        $sheet->setCellValue("B{$r}", 'TOTAL SPAREPART');
        $sheet->setCellValue("G{$r}", $spEnd >= $spStart ? "=SUM(E{$spStart}:E{$spEnd})" : 0);
        $this->gayaTabel($sheet, "B{$r}:G{$r}", 'C5E0B4', true, '64748B');
        $sheet->getStyle("G{$r}")->getNumberFormat()->setFormatCode('#,##0');
        $sheet->getRowDimension($r)->setRowHeight(22);

        // --- TABEL 3: RINCIAN DANA KASBON ---
        $r += 2;
        $sheet->mergeCells("C{$r}:F{$r}");
        $sheet->setCellValue("C{$r}", 'RINCIAN DANA KASBON ' . $nomorDrone);
        $sheet->getStyle("C{$r}")->getFont()->setBold(true)->setSize(11)->setColor(new Color('0B2E24'));
        $r++;
        foreach (["B{$r}" => 'BULAN', "C{$r}" => 'TGL', "D{$r}" => 'KETERANGAN', "E{$r}" => 'JUMLAH', "F{$r}" => 'YTD', "G{$r}" => 'ALL YTD', "H{$r}" => 'KODE SLIP'] as $c => $t) {
            $sheet->setCellValue($c, $t);
        }
        $this->gayaTabel($sheet, "B{$r}:G{$r}", 'C5E0B4', true, '64748B');
        $sheet->getStyle("B{$r}:G{$r}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $sheet->getRowDimension($r)->setRowHeight(24);

        $r++;
        $kbStart = $r;
        foreach ($kasbon as $k) {
            $isMinLalu = ($k->jenis_potongan ?? KasbonPersonil::POTONGAN_KASBON_CASH) === KasbonPersonil::POTONGAN_MIN_HASIL_BULAN_LALU;
            $ownerSlipNama = $kasbonResolvedOwners[$k->id] ?? $k->nama_personil;
            $kodeSlip = ($isMinLalu ? 'MIN_HASIL|' : 'KASBON_CASH|') . $ownerSlipNama;
            $ytdFormula = $r === $kbStart ? "=E{$r}" : "=F" . ($r - 1) . "+E{$r}";

            $sheet->setCellValue("B{$r}", $r === $kbStart ? $bulanTeks : '');
            $sheet->setCellValue("C{$r}", $k->tanggal_kasbon ? $k->tanggal_kasbon->format('d/m/Y') : '-');
            $sheet->setCellValue("D{$r}", $k->nama_personil . ' (' . strtoupper($k->peran_kru) . ') — ' . ($k->keterangan ?? 'Kasbon'));
            $sheet->setCellValue("E{$r}", (float) $k->jumlah_kasbon);
            $sheet->setCellValue("F{$r}", $ytdFormula);
            $sheet->setCellValue("H{$r}", $kodeSlip);
            $sheet->getStyle("C{$r}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            $sheet->getStyle("E{$r}:F{$r}")->getNumberFormat()->setFormatCode('#,##0');
            $this->gayaTabel($sheet, "B{$r}:G{$r}", $r % 2 === 0 ? 'F8FAFC' : 'FFFFFF', false, 'CBD5E1');
            $sheet->getRowDimension($r)->setRowHeight(20);
            $r++;
        }
        $kbEnd = $r - 1;
        $rKbTotal = $r;
        $sheet->setCellValue("B{$r}", 'TOTAL KASBON');
        $sheet->setCellValue("G{$r}", $kbEnd >= $kbStart ? "=SUMIF(H{$kbStart}:H{$kbEnd},\"KASBON_CASH*\",E{$kbStart}:E{$kbEnd})" : 0);
        $this->gayaTabel($sheet, "B{$r}:G{$r}", 'C5E0B4', true, '64748B');
        $sheet->getStyle("G{$r}")->getNumberFormat()->setFormatCode('#,##0');
        $sheet->getRowDimension($r)->setRowHeight(22);

        // --- TABEL 4: RENTAL MOBIL, RENTAL KETEK, UPAH LANGSIR & BIAYA KHUSUS ---
        $r += 2;
        $sheet->mergeCells("C{$r}:F{$r}");
        $sheet->setCellValue("C{$r}", 'RINCIAN RENTAL, TRANSPORTASI & BIAYA LAINNYA');
        $sheet->getStyle("C{$r}")->getFont()->setBold(true)->setSize(11)->setColor(new Color('0B2E24'));
        $r++;
        foreach (["B{$r}" => 'TANGGAL', "C{$r}" => 'KATEGORI', "D{$r}" => 'KETERANGAN', "E{$r}" => 'JUMLAH', "F{$r}" => 'YTD', "G{$r}" => 'ALL YTD'] as $c => $t) {
            $sheet->setCellValue($c, $t);
        }
        $this->gayaTabel($sheet, "B{$r}:G{$r}", 'C5E0B4', true, '64748B');
        $sheet->getStyle("B{$r}:G{$r}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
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
        foreach ($lainOps as $lItem) {
            $ytdFormula = $r === $t4Start ? "=E{$r}" : "=F" . ($r - 1) . "+E{$r}";
            $ketVendor = trim((string) ($lItem->nama_vendor ?? '')) !== '' ? ' [Vendor: ' . $lItem->nama_vendor . ']' : '';
            $sheet->setCellValue("B{$r}", $lItem->tanggal_transaksi ? $lItem->tanggal_transaksi->format('d/m/Y') : '-');
            $sheet->setCellValue("C{$r}", ucwords(str_replace('_', ' ', $lItem->kategori_biaya)));
            $sheet->setCellValue("D{$r}", $lItem->keterangan . $ketVendor);
            $sheet->setCellValue("E{$r}", (float) $lItem->nominal);
            $sheet->setCellValue("F{$r}", $ytdFormula);
            $sheet->getStyle("B{$r}:C{$r}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            $sheet->getStyle("E{$r}:F{$r}")->getNumberFormat()->setFormatCode('#,##0');
            $this->gayaTabel($sheet, "B{$r}:G{$r}", $r % 2 === 0 ? 'F8FAFC' : 'FFFFFF', false, 'CBD5E1');
            $sheet->getRowDimension($r)->setRowHeight(20);
            $r++;
        }
        $t4End = $r - 1;
        $rT4Total = $r;
        $sheet->setCellValue("B{$r}", 'TOTAL LAINNYA');
        $sheet->setCellValue("G{$r}", $t4End >= $t4Start ? "=SUM(E{$t4Start}:E{$t4End})" : 0);
        $this->gayaTabel($sheet, "B{$r}:G{$r}", 'C5E0B4', true, '64748B');
        $sheet->getStyle("G{$r}")->getNumberFormat()->setFormatCode('#,##0');
        $sheet->getRowDimension($r)->setRowHeight(22);

        foreach (['A' => 5, 'B' => 16, 'C' => 18, 'D' => 56, 'E' => 18, 'F' => 18, 'G' => 20] as $col => $w) {
            $sheet->getColumnDimension($col)->setWidth($w);
        }

        return [
            'cellOpsTotal' => "G{$rOpsTotal}",
            'cellSpTotal' => "G{$rSpTotal}",
            'cellKbTotal' => "G{$rKbTotal}",
            'cellT4Total' => "G{$rT4Total}",
            'kbStart' => $kbStart,
            'kbEnd' => $kbEnd,
            't4Start' => $t4Start,
            't4End' => $t4End,
        ];
    }

    /**
     * SHEET 6: KASBON (Blok #FFC000 Kasbon Dana Cash, Min Hasil Lalu, & Bon Kantin/Ransum per Vendor).
     */
    private function susunSheetKasbon(
        Worksheet $sheet,
        ?Tim $tim,
        string $periode,
        $pengeluaran,
        array $daftarSlipKru,
        array $daftarKruRansum,
        int $jumlahKruRansum,
        array $rekapVendorKantin,
        array $ransumResolvedTargets,
        array $coordsOps,
        int $jumlahHelperAktif = 1,
        float $totalMinHasilLalu = 0.0
    ): array {
        $sheet->setShowGridLines(true);
        $sheet->getPageSetup()->setOrientation(PageSetup::ORIENTATION_LANDSCAPE);
        $sheet->getPageSetup()->setFitToWidth(1)->setFitToHeight(0);

        $hasKbRef = ! empty($coordsOps['kbStart']) && ! empty($coordsOps['kbEnd']) && $coordsOps['kbEnd'] >= $coordsOps['kbStart'];

        $buatBoxAmber = function (string $colNama, string $colJml, int $rowJudul, string $judul, array $items) use ($sheet): array {
            $sheet->mergeCells("{$colNama}{$rowJudul}:{$colJml}" . ($rowJudul + 1));
            $sheet->setCellValue("{$colNama}{$rowJudul}", $judul);
            $sheet->getStyle("{$colNama}{$rowJudul}")->getFont()->setBold(true)->setSize(11);
            $sheet->getStyle("{$colNama}{$rowJudul}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_LEFT);

            $rHdr = $rowJudul + 2;
            $sheet->setCellValue("{$colNama}{$rHdr}", 'NAMA');
            $sheet->setCellValue("{$colJml}{$rHdr}", 'JUMLAH');
            $this->gayaTabel($sheet, "{$colNama}{$rHdr}:{$colJml}{$rHdr}", 'FFC000', true, '64748B');
            $sheet->getStyle("{$colJml}{$rHdr}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);
            $sheet->getRowDimension($rHdr)->setRowHeight(21);

            $rStart = $rHdr + 1;
            $r = $rStart;
            $cellMap = [];
            foreach ($items as [$key, $label, $val]) {
                $sheet->setCellValue("{$colNama}{$r}", $label);
                $sheet->setCellValue("{$colJml}{$r}", $val);
                $sheet->getStyle("{$colJml}{$r}")->getNumberFormat()->setFormatCode('#,##0');
                $this->gayaTabel($sheet, "{$colNama}{$r}:{$colJml}{$r}", 'FFFFFF', false, 'CBD5E1');
                $sheet->getRowDimension($r)->setRowHeight(20);
                $cellMap[$key] = "{$colJml}{$r}";
                $r++;
            }
            $rEnd = $r - 1;
            $sheet->setCellValue("{$colNama}{$r}", 'TOTAL');
            $sheet->setCellValue("{$colJml}{$r}", $rEnd >= $rStart ? "=SUM({$colJml}{$rStart}:{$colJml}{$rEnd})" : 0);
            $this->gayaTabel($sheet, "{$colNama}{$r}:{$colJml}{$r}", 'FFC000', true, '64748B');
            $sheet->getStyle("{$colJml}{$r}")->getNumberFormat()->setFormatCode('#,##0');
            $sheet->getRowDimension($r)->setRowHeight(21);

            return [
                'cellTotal' => "{$colJml}{$r}",
                'cells' => $cellMap,
                'nextRow' => $r + 2,
            ];
        };

        // 1. Box Kiri (B:C): KASBON DANA CASH
        $kbCashItems = [];
        foreach ($daftarSlipKru as $slip) {
            if ($slip['is_admin'] && (float) ($slip['kasbon'] ?? 0) <= 0) {
                continue;
            }
            $valKb = (float) ($slip['kasbon'] ?? 0);
            if (! $slip['is_admin'] && $hasKbRef) {
                $isHelper = str_starts_with((string) ($slip['jabatan'] ?? ''), 'HELPER');
                $valKb = "=SUMIF('OPS'!\$H\${$coordsOps['kbStart']}:\$H\${$coordsOps['kbEnd']},\"KASBON_CASH|{$slip['nama']}\",'OPS'!\$E\${$coordsOps['kbStart']}:\$E\${$coordsOps['kbEnd']})";
                if ($isHelper && $jumlahHelperAktif > 1) {
                    $valKb .= "+(SUMIF('OPS'!\$H\${$coordsOps['kbStart']}:\$H\${$coordsOps['kbEnd']},\"KASBON_CASH|__SHARED_HELPER__\",'OPS'!\$E\${$coordsOps['kbStart']}:\$E\${$coordsOps['kbEnd']})/{$jumlahHelperAktif})";
                }
            }
            $kbCashItems[] = [$slip['nama'], strtoupper((string) $slip['nama']) . ' (' . $slip['jabatan'] . ')', $valKb];
        }
        $boxKbCash = $buatBoxAmber('B', 'C', 2, 'KASBON DANA CASH', $kbCashItems);
        $rKiri = $boxKbCash['nextRow'];

        // 2. Box Kiri lanjutan (jika ada): POTONGAN MIN HASIL BULAN LALU
        $minHasilCells = [];
        if ($totalMinHasilLalu > 0) {
            $minItems = [];
            foreach ($daftarSlipKru as $slip) {
                if (($slip['min_hasil_lalu'] ?? 0) <= 0) {
                    continue;
                }
                $valMin = (float) $slip['min_hasil_lalu'];
                if ($hasKbRef) {
                    $isHelper = str_starts_with((string) ($slip['jabatan'] ?? ''), 'HELPER');
                    $valMin = "=SUMIF('OPS'!\$H\${$coordsOps['kbStart']}:\$H\${$coordsOps['kbEnd']},\"MIN_HASIL|{$slip['nama']}\",'OPS'!\$E\${$coordsOps['kbStart']}:\$E\${$coordsOps['kbEnd']})";
                    if ($isHelper && $jumlahHelperAktif > 1) {
                        $valMin .= "+(SUMIF('OPS'!\$H\${$coordsOps['kbStart']}:\$H\${$coordsOps['kbEnd']},\"MIN_HASIL|__SHARED_HELPER__\",'OPS'!\$E\${$coordsOps['kbStart']}:\$E\${$coordsOps['kbEnd']})/{$jumlahHelperAktif})";
                    }
                }
                $minItems[] = [$slip['nama'], strtoupper((string) $slip['nama']), $valMin];
            }
            $boxMin = $buatBoxAmber('B', 'C', $rKiri, 'POTONGAN MIN HASIL BULAN LALU', $minItems);
            $minHasilCells = $boxMin['cells'];
            $rKiri = $boxMin['nextRow'];
        }

        // 3. Box Kanan (E:F) & lanjutan: BON KANTIN / RANSUM per Vendor
        $ransumItemsAll = $pengeluaran->where('kategori_biaya', PengeluaranOperasionalUnit::RANSUM_KANTIN);
        $vendorDefs = $rekapVendorKantin !== []
            ? $rekapVendorKantin
            : [['nama_vendor' => 'Kantin / Dapur Umum', 'bank_vendor' => null, 'no_rekening_vendor' => null, 'atas_nama_vendor' => null]];

        $rKanan = 2;
        $vendorCoords = [];
        $ransumCellsPerKru = [];
        foreach ($daftarKruRansum as $k) {
            $ransumCellsPerKru[$k['nama']] = [];
        }

        foreach ($vendorDefs as $idxV => $vk) {
            $vName = $vk['nama_vendor'];
            $vItems = $ransumItemsAll->filter(fn ($p) => (trim((string) ($p->nama_vendor ?? '')) ?: 'Kantin / Dapur Umum') === $vName);
            $perKruVendor = array_fill_keys(array_column($daftarKruRansum, 'nama'), 0.0);

            foreach ($vItems as $item) {
                $nom = (float) $item->nominal;
                $resolved = $ransumResolvedTargets[$item->id] ?? [];
                if ($resolved === []) {
                    $share = $nom / max(1, count($daftarKruRansum));
                    foreach ($perKruVendor as $kNama => $_) {
                        $perKruVendor[$kNama] += $share;
                    }
                } elseif (($item->mode_pembebanan_kantin ?? PengeluaranOperasionalUnit::MODE_KANTIN_PATUNGAN) === PengeluaranOperasionalUnit::MODE_KANTIN_PERORANGAN) {
                    if (isset($perKruVendor[$resolved[0]])) {
                        $perKruVendor[$resolved[0]] += $nom;
                    }
                } else {
                    $share = $nom / max(1, count($resolved));
                    foreach ($resolved as $rNama) {
                        if (isset($perKruVendor[$rNama])) {
                            $perKruVendor[$rNama] += $share;
                        }
                    }
                }
            }

            $rowsBox = [];
            foreach ($daftarKruRansum as $k) {
                $rowsBox[] = [$k['nama'], strtoupper((string) $k['nama']) . ' (' . ucwords(strtolower($k['jabatan'])) . ')', $perKruVendor[$k['nama']] ?? 0.0];
            }

            $judulBox = str_starts_with(strtoupper($vName), 'BON') ? strtoupper($vName) : 'BON ' . strtoupper($vName);
            $boxV = $buatBoxAmber('E', 'F', $rKanan, $judulBox, $rowsBox);
            $rKanan = $boxV['nextRow'];

            foreach ($boxV['cells'] as $kNama => $cellRef) {
                $ransumCellsPerKru[$kNama][] = $cellRef;
            }

            $rekTeks = trim((string) ($vk['bank_vendor'] ?? '') . ' ' . (string) ($vk['no_rekening_vendor'] ?? ''));
            if (! empty($vk['atas_nama_vendor'])) {
                $rekTeks .= ' (a.n. ' . $vk['atas_nama_vendor'] . ')';
            }
            $vendorCoords[] = [
                'nama_vendor' => $vName,
                'rekening' => trim($rekTeks) ?: '-',
                'cellTotal' => $boxV['cellTotal'],
            ];
        }

        // 4. Box Rekap Total Bon Kantin per Kru (di kolom Kiri bawah agar GAJI tinggal mereferensi 1 sel per kru!)
        $rekapRansumItems = [];
        foreach ($daftarKruRansum as $k) {
            $refs = $ransumCellsPerKru[$k['nama']] ?? [];
            $formula = $refs !== [] ? '=' . implode('+', $refs) : 0;
            $rekapRansumItems[] = [$k['nama'], strtoupper((string) $k['nama']), $formula];
        }
        $boxRekapRansum = $buatBoxAmber('B', 'C', $rKiri, 'TOTAL POTONGAN KANTIN PER KRU', $rekapRansumItems);

        foreach (['A' => 4, 'B' => 30, 'C' => 20, 'D' => 6, 'E' => 30, 'F' => 20] as $col => $w) {
            $sheet->getColumnDimension($col)->setWidth($w);
        }

        return [
            'cellTotalKasbon' => $boxKbCash['cellTotal'],
            'cellTotalRansum' => $boxRekapRansum['cellTotal'],
            'kasbonCells' => $boxKbCash['cells'],
            'minHasilCells' => $minHasilCells,
            'ransumKruCells' => $boxRekapRansum['cells'],
            'vendors' => $vendorCoords,
        ];
    }

    /**
     * SHEET 8: ALL RINCIAN (Ringkasan Rincian OPS, Pembayaran Kantor dari GAJI/KASBON, & Rekap Profit Berwarna).
     */
    private function susunSheetAllRincian(
        Worksheet $sheet,
        array $d,
        array $coordsOps,
        array $coordsKasbon,
        array $coordsGaji,
        array $coordsLampiran
    ): array {
        $sheet->setShowGridLines(true);
        $sheet->getPageSetup()->setOrientation(PageSetup::ORIENTATION_PORTRAIT);
        $sheet->getPageSetup()->setFitToWidth(1)->setFitToHeight(0);

        $tim = $d['tim'] ?? null;
        $periode = (string) ($d['labelPeriode'] ?? '');
        $nomorDrone = $tim?->drone?->nomor_drone ?? 'UNIT';

        $sheet->mergeCells('E2:H2');
        $sheet->setCellValue('C2', 'DRONE BERTUAH');
        $sheet->setCellValue('E2', 'BAP');
        $this->gayaTabel($sheet, 'C2:H2', 'C5E0B4', true, '64748B');
        $sheet->getRowDimension(2)->setRowHeight(24);

        $this->isiInfoHeaderKlasik($sheet, 'C', 'D', 'E', [
            ['Jenis Pekerjaan', 'HAMA PENYAKIT VIA DRONE', true],
            ['SPK No', 'PAB', false],
            ['Sub', 'DRONE BERTUAH ' . $nomorDrone, false],
            ['Periode', strtoupper($periode), false],
            ['Rute', $tim?->distrik?->nama_distrik ?? '-', false],
        ], 4);

        // Header Kolom (#BDD7EE blue)
        $sheet->setCellValue('C10', 'Rincian');
        $sheet->setCellValue('D10', ':');
        $sheet->getStyle('C10:D10')->getFont()->setBold(true);
        foreach (['E10' => 'Keterangan', 'F10' => 'Nominal', 'G10' => 'Total', 'H10' => 'Total Seluruh'] as $c => $t) {
            $sheet->setCellValue($c, $t);
        }
        $this->gayaTabel($sheet, 'E10:H10', 'BDD7EE', true, '64748B');
        $sheet->getRowDimension(10)->setRowHeight(23);

        $sumifOps = function (string $kategoriJudul, float $fallback) use ($coordsOps) {
            if (! empty($coordsOps) && ($coordsOps['t4End'] ?? -1) >= ($coordsOps['t4Start'] ?? 0)) {
                return "=SUMIF('OPS'!C{$coordsOps['t4Start']}:C{$coordsOps['t4End']},\"{$kategoriJudul}\",'OPS'!E{$coordsOps['t4Start']}:E{$coordsOps['t4End']})";
            }

            return $fallback;
        };

        // --- BLOK 1: RINCIAN (OPS, Aset, Maintenance, Biaya Khusus, Sparepart, Bon Dana Cash) ---
        $r = 12;
        $rOpGroupStart = $r;
        $rOps = $r;
        $sheet->setCellValue("E{$r}", 'Operasional');
        $sheet->setCellValue("F{$r}", ! empty($coordsOps['cellOpsTotal']) ? "='OPS'!{$coordsOps['cellOpsTotal']}" : (float) ($d['totalOperasional'] ?? 0));
        $r++;

        $rAset = $r;
        $sheet->setCellValue("E{$r}", 'Aset');
        $sheet->setCellValue("F{$r}", $sumifOps('Aset', (float) ($d['totalAset'] ?? 0)));
        $r++;

        $rMaint = $r;
        $sheet->setCellValue("E{$r}", 'Maintenance');
        $sheet->setCellValue("F{$r}", $sumifOps('Maintenance', (float) ($d['totalMaintenance'] ?? 0)));
        $r++;

        $cellAngsuran = null;
        if (($d['totalAngsuranMobil'] ?? 0) > 0) {
            $cellAngsuran = "F{$r}";
            $sheet->setCellValue("E{$r}", 'Angsuran Mobil');
            $sheet->setCellValue("F{$r}", $sumifOps('Angsuran Mobil', (float) $d['totalAngsuranMobil']));
            $r++;
        }
        $cellUjroh = null;
        if (($d['totalUjroh'] ?? 0) > 0) {
            $cellUjroh = "F{$r}";
            $sheet->setCellValue("E{$r}", 'Ujroh');
            $sheet->setCellValue("F{$r}", $sumifOps('Ujroh', (float) $d['totalUjroh']));
            $r++;
        }
        $cellLainLain = null;
        if (($d['totalLainLain'] ?? 0) > 0) {
            $cellLainLain = "F{$r}";
            $sheet->setCellValue("E{$r}", 'Lain-lain Operasional');
            $sheet->setCellValue("F{$r}", $sumifOps('Lain Lain', (float) $d['totalLainLain']));
            $r++;
        }
        $rOpGroupEnd = $r - 1;
        $sheet->setCellValue("G{$rOpGroupStart}", "=SUM(F{$rOpGroupStart}:F{$rOpGroupEnd})");
        $sheet->getStyle("G{$rOpGroupStart}")->getFont()->setBold(true);
        $sheet->getStyle("G{$rOpGroupStart}")->getNumberFormat()->setFormatCode('#,##0');

        $rSp = $r;
        $sheet->setCellValue("E{$r}", 'Sparepart');
        $sheet->setCellValue("F{$r}", ! empty($coordsOps['cellSpTotal']) ? "='OPS'!{$coordsOps['cellSpTotal']}" : (float) ($d['totalSparepart'] ?? 0));
        $sheet->setCellValue("G{$r}", "=F{$r}");
        $sheet->getStyle("G{$r}")->getFont()->setBold(true);
        $r++;

        $rKb = $r;
        $sheet->setCellValue("E{$r}", 'Bon Dana Cash Tim Drone');
        $sheet->setCellValue("F{$r}", ! empty($coordsOps['cellKbTotal']) ? "='OPS'!{$coordsOps['cellKbTotal']}" : (float) ($d['totalKasbonKru'] ?? 0));
        $sheet->setCellValue("G{$r}", "=F{$r}");
        $sheet->getStyle("G{$r}")->getFont()->setBold(true);
        $r++;

        $sheet->getStyle("F{$rOpGroupStart}:G{$rKb}")->getNumberFormat()->setFormatCode('#,##0');
        $this->gayaTabel($sheet, "E{$rOpGroupStart}:H{$rKb}", 'FFFFFF', false, 'CBD5E1');

        $rRincianTotal = $r;
        $sheet->setCellValue("E{$r}", 'TOTAL RINCIAN OPERASIONAL & KASBON');
        $sheet->setCellValue("H{$r}", "=SUM(G{$rOpGroupStart}:G{$rKb})");
        $this->gayaTabel($sheet, "E{$r}:H{$r}", 'C5E0B4', true, '64748B');
        $sheet->getStyle("H{$r}")->getNumberFormat()->setFormatCode('#,##0');
        $sheet->getRowDimension($r)->setRowHeight(23);

        // --- BLOK 2: PEMBAYARAN (Gaji Tim, Enterteint, Bon Kantin, Rental, Mapping/Bonus) ---
        $r += 2;
        $sheet->setCellValue("C{$r}", 'Pembayaran');
        $sheet->setCellValue("D{$r}", ':');
        $sheet->getStyle("C{$r}:D{$r}")->getFont()->setBold(true);

        $r++;
        $sheet->setCellValue("E{$r}", 'Gaji Tim :');
        $sheet->getStyle("E{$r}")->getFont()->setBold(true);
        $rGajiStart = $r + 1;
        $slipRefs = $coordsGaji['slips'] ?? [];
        foreach ($d['daftarSlipKru'] ?? [] as $idxSlip => $slip) {
            $r++;
            $labelKru = $slip['is_admin'] ? 'ADM TIARA' : strtoupper($slip['jabatan']) . ' (' . strtoupper((string) $slip['nama']) . ')';
            $valSlip = ! empty($slipRefs[$idxSlip]['cellGajiBersih'])
                ? "=MAX(0,'GAJI'!{$slipRefs[$idxSlip]['cellGajiBersih']})"
                : (float) $slip['gaji_dibayar'];
            $sheet->setCellValue("E{$r}", $labelKru);
            $sheet->setCellValue("F{$r}", $valSlip);
            $sheet->getStyle("F{$r}")->getNumberFormat()->setFormatCode('#,##0');
        }
        $rGajiEnd = $r;
        $r++;
        $rGajiTotal = $r;
        $sheet->setCellValue("E{$r}", 'Subtotal Gaji Tim');
        $sheet->setCellValue("G{$r}", $rGajiEnd >= $rGajiStart ? "=SUM(F{$rGajiStart}:F{$rGajiEnd})" : 0);
        $this->gayaTabel($sheet, "E{$rGajiStart}:H{$r}", null, false, 'CBD5E1');
        $sheet->getStyle("E{$r}:G{$r}")->getFont()->setBold(true);
        $sheet->getStyle("G{$r}")->getNumberFormat()->setFormatCode('#,##0');

        // Enterteint (dihitung langsung dari total realisasi LAMPIRAN * tarif enterteint unit)
        $r += 2;
        $sheet->setCellValue("E{$r}", 'ENTERTEINT :');
        $sheet->getStyle("E{$r}")->getFont()->setBold(true);
        $r++;
        $rEntRow = $r;
        $tarifEnterteintRincian = (float) ($d['biayaEnterteintPerHa'] ?? 10000);
        $sheet->setCellValue("E{$r}", 'Enterteint bulan ' . strtoupper($periode));
        $sheet->setCellValue("F{$r}", ! empty($coordsLampiran['cellLuasRealisasi']) ? "='LAMPIRAN'!{$coordsLampiran['cellLuasRealisasi']}*{$tarifEnterteintRincian}" : (float) ($d['totalEnterteint'] ?? 0));
        $sheet->getStyle("F{$r}")->getNumberFormat()->setFormatCode('#,##0');
        $r++;
        $rEntTotal = $r;
        $sheet->setCellValue("G{$r}", "=F{$rEntRow}");
        $sheet->getStyle("G{$r}")->getFont()->setBold(true);
        $sheet->getStyle("G{$r}")->getNumberFormat()->setFormatCode('#,##0');
        $this->gayaTabel($sheet, "E{$rEntRow}:H{$r}", null, false, 'CBD5E1');

        // Bon Kantin / Ransum (merujuk KASBON! per vendor)
        $r += 2;
        $sheet->setCellValue("E{$r}", 'BON KANTIN / RANSUM :');
        $sheet->getStyle("E{$r}")->getFont()->setBold(true);
        $rKantinStart = $r + 1;
        $vendors = $coordsKasbon['vendors'] ?? [];
        if ($vendors !== []) {
            foreach ($vendors as $v) {
                $r++;
                $sheet->setCellValue("E{$r}", 'Bon ' . $v['nama_vendor']);
                $sheet->setCellValue("F{$r}", "='KASBON'!{$v['cellTotal']}");
                $sheet->getStyle("F{$r}")->getNumberFormat()->setFormatCode('#,##0');
            }
        } else {
            $r++;
            $sheet->setCellValue("E{$r}", 'Bon Ransum & Kantin');
            $sheet->setCellValue("F{$r}", (float) ($d['totalRansumKantin'] ?? 0));
            $sheet->getStyle("F{$r}")->getNumberFormat()->setFormatCode('#,##0');
        }
        $rKantinEnd = $r;
        $r++;
        $rKantinTotal = $r;
        $sheet->setCellValue("E{$r}", 'Subtotal Bon Kantin');
        $sheet->setCellValue("G{$r}", "=SUM(F{$rKantinStart}:F{$rKantinEnd})");
        $this->gayaTabel($sheet, "E{$rKantinStart}:H{$r}", null, false, 'CBD5E1');
        $sheet->getStyle("E{$r}:G{$r}")->getFont()->setBold(true);
        $sheet->getStyle("G{$r}")->getNumberFormat()->setFormatCode('#,##0');

        // Rental Mobil, Rental Ketek, Upah Langsir
        $r += 2;
        $rRentalMobil = $r;
        $sheet->setCellValue("E{$r}", 'RENTAL MOBIL');
        $sheet->setCellValue("F{$r}", $sumifOps('Rental Mobil', (float) ($d['totalRentalMobil'] ?? 0)));
        $r++;
        $rRentalKetek = $r;
        $sheet->setCellValue("E{$r}", 'RENTAL KETEK');
        $sheet->setCellValue("F{$r}", $sumifOps('Rental Ketek', (float) ($d['totalRentalKetek'] ?? 0)));
        $r++;
        $rUpahLangsir = $r;
        $sheet->setCellValue("E{$r}", 'UPAH LANGSIR');
        $sheet->setCellValue("F{$r}", $sumifOps('Upah Langsir', (float) ($d['totalUpahLangsir'] ?? 0)));
        $r++;
        $rRentalTotal = $r;
        $sheet->setCellValue("E{$r}", 'Subtotal Rental & Langsir');
        $sheet->setCellValue("G{$r}", "=SUM(F{$rRentalMobil}:F{$rUpahLangsir})");
        $this->gayaTabel($sheet, "E{$rRentalMobil}:H{$r}", null, false, 'CBD5E1');
        $sheet->getStyle("F{$rRentalMobil}:G{$r}")->getNumberFormat()->setFormatCode('#,##0');
        $sheet->getStyle("E{$r}:G{$r}")->getFont()->setBold(true);

        // Pos Tambahan bila > 0 (Mapping, Bonus Bos, Bon Pribadi)
        $extraSumTerms = [];
        $cellMapping = null;
        if (($d['totalKlaimMapping'] ?? 0) > 0) {
            $r += 2;
            $cellMapping = "F{$r}";
            $sheet->setCellValue("E{$r}", 'Klaim Jasa Mapping');
            $sheet->setCellValue("F{$r}", ! empty($coordsLampiran['cellTotalMapping']) ? "='LAMPIRAN'!{$coordsLampiran['cellTotalMapping']}" : (float) $d['totalKlaimMapping']);
            $sheet->setCellValue("G{$r}", "=F{$r}");
            $this->gayaTabel($sheet, "E{$r}:H{$r}", null, true, 'CBD5E1');
            $sheet->getStyle("F{$r}:G{$r}")->getNumberFormat()->setFormatCode('#,##0');
            $extraSumTerms[] = "G{$r}";
        }
        $cellBonusBos = null;
        if (($d['totalBonusBos'] ?? 0) > 0) {
            $r++;
            $cellBonusBos = "F{$r}";
            $tarifBonusBos = (float) ($d['tarifBonusBosPerHa'] ?? 0);
            $sheet->setCellValue("E{$r}", 'Bonus Bos / Enterteint Tambahan');
            $sheet->setCellValue("F{$r}", ! empty($coordsLampiran['cellLuasRealisasi']) ? "='LAMPIRAN'!{$coordsLampiran['cellLuasRealisasi']}*{$tarifBonusBos}" : (float) $d['totalBonusBos']);
            $sheet->setCellValue("G{$r}", "=F{$r}");
            $this->gayaTabel($sheet, "E{$r}:H{$r}", null, true, 'CBD5E1');
            $sheet->getStyle("F{$r}:G{$r}")->getNumberFormat()->setFormatCode('#,##0');
            $extraSumTerms[] = "G{$r}";
        }
        $cellBonPribadi = null;
        if (($d['totalBonPribadi'] ?? 0) > 0) {
            $r++;
            $cellBonPribadi = "F{$r}";
            $sheet->setCellValue("E{$r}", 'Bon Pribadi Owner');
            $sheet->setCellValue("F{$r}", $sumifOps('Bon Pribadi', (float) $d['totalBonPribadi']));
            $sheet->setCellValue("G{$r}", "=F{$r}");
            $this->gayaTabel($sheet, "E{$r}:H{$r}", null, true, 'CBD5E1');
            $sheet->getStyle("F{$r}:G{$r}")->getNumberFormat()->setFormatCode('#,##0');
            $extraSumTerms[] = "G{$r}";
        }

        $r += 2;
        $rBayarTotal = $r;
        $sheet->mergeCells("E{$r}:G{$r}");
        $sheet->setCellValue("E{$r}", 'TOTAL PEMBAYARAN');
        $bayarParts = ["G{$rGajiTotal}", "G{$rKantinTotal}", "G{$rRentalTotal}", "G{$rEntTotal}"];
        foreach ($extraSumTerms as $et) {
            $bayarParts[] = $et;
        }
        $sheet->setCellValue("H{$r}", '=' . implode('+', $bayarParts));
        $this->gayaTabel($sheet, "E{$r}:H{$r}", 'C5E0B4', true, '64748B');
        $sheet->getStyle("H{$r}")->getNumberFormat()->setFormatCode('#,##0');
        $sheet->getRowDimension($r)->setRowHeight(23);

        // --- BLOK 3: REKAP AKHIR BERWARNA (Persis ALL RINCIAN R51-R55) ---
        $r += 2;
        $rHas = $r;
        $rOpsR = $r + 1;
        $rBay = $r + 2;
        $rEntR = $r + 3;
        $rProf = $r + 4;

        $sheet->setCellValue("E{$rHas}", 'HASIL');
        $sheet->setCellValue("F{$rHas}", (($d['totalNilaiMapping'] ?? 0) > 0) ? "='ALL'!F24+'ALL'!G26" : "='ALL'!F24");
        $this->gayaTabel($sheet, "E{$rHas}:F{$rHas}", 'B5C6E8', true, '64748B');

        $sheet->setCellValue("E{$rOpsR}", 'Operasional & Bon Dana Cash');
        $sheet->setCellValue("F{$rOpsR}", "=H{$rRincianTotal}");
        $this->gayaTabel($sheet, "E{$rOpsR}:F{$rOpsR}", 'FFE699', true, '64748B');

        $bayaranExEnt = ["G{$rGajiTotal}", "G{$rKantinTotal}", "G{$rRentalTotal}"];
        foreach ($extraSumTerms as $et) {
            $bayaranExEnt[] = $et;
        }
        $sheet->setCellValue("E{$rBay}", 'BAYARAN');
        $sheet->setCellValue("F{$rBay}", '=' . implode('+', $bayaranExEnt));
        $this->gayaTabel($sheet, "E{$rBay}:F{$rBay}", 'F4B184', true, '64748B');

        $sheet->setCellValue("E{$rEntR}", 'ENTERTEINT');
        $sheet->setCellValue("F{$rEntR}", "=G{$rEntTotal}");
        $this->gayaTabel($sheet, "E{$rEntR}:F{$rEntR}", 'EDEDED', true, '64748B');

        $sheet->setCellValue("E{$rProf}", 'PROFIT');
        $sheet->setCellValue("F{$rProf}", "=F{$rHas}-F{$rOpsR}-F{$rBay}-F{$rEntR}");
        $this->gayaTabel($sheet, "E{$rProf}:F{$rProf}", 'A9D18E', true, '64748B');
        $sheet->getStyle("F{$rHas}:F{$rProf}")->getNumberFormat()->setFormatCode('#,##0');

        $sheet->setCellValue('E' . ($rProf + 2), 'Noted :');
        $sheet->getStyle('E' . ($rProf + 2))->getFont()->setBold(true);
        $sheet->setCellValue('F' . ($rProf + 5), 'Made by,');
        $sheet->setCellValue('F' . ($rProf + 9), 'Tiara');
        $sheet->getStyle('F' . ($rProf + 9))->getFont()->setBold(true);

        foreach (['A' => 4, 'B' => 4, 'C' => 20, 'D' => 2, 'E' => 42, 'F' => 20, 'G' => 20, 'H' => 22] as $col => $w) {
            $sheet->getColumnDimension($col)->setWidth($w);
        }

        return [
            'cellOps' => "F{$rOps}",
            'cellAset' => "F{$rAset}",
            'cellMaintenance' => "F{$rMaint}",
            'cellAngsuran' => $cellAngsuran,
            'cellUjroh' => $cellUjroh,
            'cellLainLain' => $cellLainLain,
            'cellSparepart' => "F{$rSp}",
            'cellKasbon' => "F{$rKb}",
            'cellRincianOps' => "H{$rRincianTotal}",
            'cellGaji' => "G{$rGajiTotal}",
            'cellEnterteint' => "G{$rEntTotal}",
            'cellKantin' => "G{$rKantinTotal}",
            'cellRentalMobil' => "F{$rRentalMobil}",
            'cellRentalKetek' => "F{$rRentalKetek}",
            'cellUpahLangsir' => "F{$rUpahLangsir}",
            'cellRental' => "G{$rRentalTotal}",
            'cellMapping' => $cellMapping,
            'cellBonusBos' => $cellBonusBos,
            'cellBonPribadi' => $cellBonPribadi,
            'cellTotalBayar' => "H{$rBayarTotal}",
            'cellProfit' => "F{$rProf}",
        ];
    }

    /**
     * SHEET 9: PENGAJUAN (Format Rekap Pengajuan Transfer Finance dari ALL RINCIAN & ALL).
     */
    private function susunSheetPengajuan(
        Worksheet $sheet,
        array $d,
        array $coordsAllRincian,
        array $coordsAll
    ): void {
        $sheet->setShowGridLines(true);
        $sheet->getPageSetup()->setOrientation(PageSetup::ORIENTATION_PORTRAIT);
        $sheet->getPageSetup()->setFitToWidth(1)->setFitToHeight(0);

        $tim = $d['tim'] ?? null;
        $nomorDrone = $tim?->drone?->nomor_drone ?? 'UNIT';
        $namaOwner = trim((string) ($tim?->drone?->nama_pemilik ?? '')) ?: 'PEMILIK UNIT';

        $sheet->mergeCells('B2:D3');
        $sheet->setCellValue('B2', 'REKAP PEMBAYARAN DRONE ' . $nomorDrone . ' (' . strtoupper($namaOwner) . ')');
        $sheet->getStyle('B2')->getFont()->setBold(true)->setSize(12)->setColor(new Color('0B2E24'));

        foreach (['B5' => 'KETERANGAN', 'C5' => 'NOMINAL', 'D5' => 'KETERANGAN2'] as $c => $t) {
            $sheet->setCellValue($c, $t);
        }
        $this->gayaTabel($sheet, 'B5:D5', 'E2F0D9', true, '64748B');
        $sheet->getStyle('C5')->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);
        $sheet->getRowDimension(5)->setRowHeight(23);

        $vendorRekList = [];
        foreach ($d['rekapVendorKantin'] ?? [] as $vk) {
            $rek = trim((string) ($vk['bank_vendor'] ?? '') . ' ' . (string) ($vk['no_rekening_vendor'] ?? ''));
            $vendorRekList[] = $vk['nama_vendor'] . ($rek !== '' ? " ({$rek})" : '');
        }
        $ketKantin = $vendorRekList !== [] ? implode('; ', $vendorRekList) : 'Transfer Warung / Kantin';

        $rows = [
            ['GAJI TIM ' . $nomorDrone, ! empty($coordsAllRincian['cellGaji']) ? "='ALL RINCIAN'!{$coordsAllRincian['cellGaji']}" : (float) ($d['totalGajiTim'] ?? 0), 'Gaji Bersih Kru & Admin'],
            ['ENTERTEINT', ! empty($coordsAllRincian['cellEnterteint']) ? "='ALL RINCIAN'!{$coordsAllRincian['cellEnterteint']}" : (float) ($d['totalEnterteint'] ?? 0), 'Koordinasi Lapangan'],
            ['BON KANTIN', ! empty($coordsAllRincian['cellKantin']) ? "='ALL RINCIAN'!{$coordsAllRincian['cellKantin']}" : (float) ($d['totalRansumKantin'] ?? 0), $ketKantin],
            ['RENTAL', ! empty($coordsAllRincian['cellRental']) ? "='ALL RINCIAN'!{$coordsAllRincian['cellRental']}" : (float) (($d['totalRentalMobil'] ?? 0) + ($d['totalRentalKetek'] ?? 0) + ($d['totalUpahLangsir'] ?? 0)), 'Rental Mobil, Ketek & Langsir'],
            ['OPERASIONAL', ! empty($coordsAllRincian['cellRincianOps']) ? "='ALL RINCIAN'!{$coordsAllRincian['cellRincianOps']}" : (float) ($d['totalRincian'] ?? 0), 'Operasional, BBM, Sparepart & Kasbon'],
        ];

        if (($d['totalKlaimMapping'] ?? 0) > 0 && ! empty($coordsAllRincian['cellMapping'])) {
            $rows[] = ['KLAIM JASA MAPPING', "='ALL RINCIAN'!{$coordsAllRincian['cellMapping']}", 'Payment Mapping'];
        }
        if (($d['totalBonusBos'] ?? 0) > 0 && ! empty($coordsAllRincian['cellBonusBos'])) {
            $rows[] = ['BONUS BOS', "='ALL RINCIAN'!{$coordsAllRincian['cellBonusBos']}", 'Bonus Lapangan'];
        }

        if (($d['skemaProfitSplit'] ?? Tim::SPLIT_STANDAR) === Tim::SPLIT_CUSTOM && ! empty($coordsAll['splitCoords'])) {
            $sc = $coordsAll['splitCoords'];
            $rows[] = ['PROFIT SPLIT OWNER (' . strtoupper($namaOwner) . ')', "='ALL'!{$sc['owner']}", 'Bagian Owner'];
            $rows[] = ['PROFIT SPLIT PENGELOLA', "='ALL'!{$sc['pengelola']}", 'Bagian Pengelola Lapangan'];
            $rows[] = ['PROFIT SPLIT KAS UNIT', "='ALL'!{$sc['kas']}", 'Cadangan Kas Unit'];
        } elseif (! empty($coordsAll['cellProfitFinal'])) {
            $rows[] = ['PROFIT ' . $nomorDrone . ' (' . strtoupper($namaOwner) . ')', "=MAX(0,'ALL'!{$coordsAll['cellProfitFinal']})", 'Sisa Profit Bersih Unit'];
        }

        $r = 6;
        $rStart = 6;
        foreach ($rows as $row) {
            $sheet->setCellValue("B{$r}", $row[0]);
            $sheet->setCellValue("C{$r}", $row[1]);
            $sheet->setCellValue("D{$r}", $row[2]);
            $sheet->getStyle("C{$r}")->getNumberFormat()->setFormatCode('#,##0');
            $this->gayaTabel($sheet, "B{$r}:D{$r}", 'FFFFFF', true, 'CBD5E1');
            $sheet->getStyle("D{$r}")->getFont()->setBold(false);
            $sheet->getRowDimension($r)->setRowHeight(22);
            $r += 2;
        }

        $rGrand = $r + 1;
        $sheet->setCellValue("B{$rGrand}", '*GRANDTOTAL');
        $sheet->setCellValue("C{$rGrand}", "=SUM(C{$rStart}:C" . ($rGrand - 1) . ')');
        $sheet->setCellValue("D{$rGrand}", 'Total Pengajuan Transfer (' . strtoupper((string) ($d['labelPeriode'] ?? '')) . ')');
        $this->gayaTabel($sheet, "B{$rGrand}:D{$rGrand}", 'FFFF00', true, '64748B');
        $sheet->getStyle("C{$rGrand}")->getNumberFormat()->setFormatCode('#,##0');
        $sheet->getRowDimension($rGrand)->setRowHeight(25);

        foreach (['A' => 5, 'B' => 38, 'C' => 24, 'D' => 44] as $col => $w) {
            $sheet->getColumnDimension($col)->setWidth($w);
        }
    }

    /**
     * SHEET 4 (Kondisional): HUTANG MODAL (Kartu Rolling Hutang Modal Unit Drone).
     */
    private function susunSheetHutangModal(Worksheet $sheet, array $d, array $coordsAll): void
    {
        $sheet->setShowGridLines(true);
        $sheet->getPageSetup()->setFitToWidth(1)->setFitToHeight(0);

        $tim = $d['tim'] ?? null;
        $nomorDrone = $tim?->drone?->nomor_drone ?? 'UNIT';
        $periode = (string) ($d['labelPeriode'] ?? '');

        $sheet->setCellValue('B2', 'DRONE BERTUAH');
        $sheet->setCellValue('D2', 'HUTANG MODAL');
        $sheet->getStyle('B2:D2')->getFont()->setBold(true)->setSize(12)->setColor(new Color('0B2E24'));

        $this->isiInfoHeaderKlasik($sheet, 'B', 'C', 'D', [
            ['Jenis Pekerjaan', 'HAMA PENYAKIT VIA DRONE', true],
            ['SPK No', 'PAB', false],
            ['Sub', 'DRONE BERTUAH ' . $nomorDrone, false],
            ['Periode', strtoupper($periode), false],
            ['Tipe', $tim?->drone?->tipe_drone ?? '-', false],
        ], 4);

        $cellProfit = $coordsAll['cellProfitBersih'] ?? null;
        $cellHutangAwal = $coordsAll['cellHutangAwal'] ?? null;
        $cellBayarHutang = $coordsAll['cellBayarHutang'] ?? null;
        $cellHutangAkhir = $coordsAll['cellHutangAkhir'] ?? null;

        $rHdr = 10;
        $sheet->mergeCells("B{$rHdr}:E{$rHdr}");
        $sheet->setCellValue("B{$rHdr}", 'KARTU ROLLING HUTANG MODAL UNIT');
        $this->gayaTabel($sheet, "B{$rHdr}:E{$rHdr}", 'C5E0B4', true, '64748B');

        $rows = [
            ['Saldo Hutang Modal Awal Periode', $cellHutangAwal ? "=ABS('ALL'!{$cellHutangAwal})" : (float) ($d['hutangModalAwal'] ?? 0), 'Kewajiban Awal Bulan', 'FFFFFF'],
            ['Profit Bersih Unit Sebelum Potong Hutang', $cellProfit ? "='ALL'!{$cellProfit}" : (float) ($d['profitBersihDrone'] ?? 0), 'Dari Sheet ALL', 'F8FAFC'],
            ['Pelunasan Hutang Modal Bulan Ini', $cellBayarHutang ? "='ALL'!{$cellBayarHutang}" : -(float) ($d['bayarHutangModal'] ?? 0), 'Otomatis Saat Profit > 0', 'FEF3C7'],
            ['SISA SALDO HUTANG MODAL AKHIR', $cellHutangAkhir ? "='ALL'!{$cellHutangAkhir}" : '=D11+D13', 'Dibawa Roll-Over Bulan Depan', 'FEE2E2'],
            ['SISA PROFIT BERSIH SETELAH HUTANG MODAL', '=D12+D13', 'Net Profit Final Dibagikan', 'E2F0D9'],
            ['STATUS KEWAJIBAN HUTANG MODAL', '=IF(D14<=0,"LUNAS / TIDAK ADA TUNGGAKAN","ROLL-OVER KE BULAN DEPAN")', 'Status Closing', 'E0E7FF'],
        ];

        $r = 11;
        foreach ($rows as $row) {
            $sheet->setCellValue("B{$r}", $row[0]);
            $sheet->setCellValue("C{$r}", ':');
            $sheet->setCellValue("D{$r}", $row[1]);
            $sheet->setCellValue("E{$r}", $row[2]);
            if ($r < 16) {
                $sheet->getStyle("D{$r}")->getNumberFormat()->setFormatCode('#,##0');
            }
            $this->gayaTabel($sheet, "B{$r}:E{$r}", $row[3], $r >= 13, 'CBD5E1');
            $sheet->getRowDimension($r)->setRowHeight(22);
            $r++;
        }

        foreach (['A' => 4, 'B' => 42, 'C' => 2, 'D' => 26, 'E' => 30] as $col => $w) {
            $sheet->getColumnDimension($col)->setWidth($w);
        }
    }
}
