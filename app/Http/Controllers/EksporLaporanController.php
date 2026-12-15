<?php

namespace App\Http\Controllers;

use App\Models\DetailRealisasi;
use App\Models\Distrik;
use App\Models\Drone;
use App\Models\EksporLaporan;
use App\Models\KasbonPersonil;
use App\Models\LaporanRealisasi;
use App\Models\PengeluaranOperasionalUnit;
use App\Models\PenutupanPeriode;
use App\Models\Tim;
use App\Models\TransaksiBbm;
use App\Services\EksporExcelService;
use App\Services\RiwayatAktivitasService;
use Carbon\Carbon;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Pengelolaan Ekspor Laporan Excel Realisasi (FR-24, FR-25).
 * Khusus Admin dan Atasan (Atasan hanya dapat mengunduh & memberi persetujuan).
 */
class EksporLaporanController extends Controller
{
    public function __construct(
        private readonly EksporExcelService $eksporService,
        private readonly RiwayatAktivitasService $aktivitas
    ) {}

    /**
     * Level 1 Piramid: Tabel Monitoring & Manajemen Periode Bulanan.
     */
    public function index(Request $request): View
    {
        PenutupanPeriode::tutupOtomatisYangJatuhTempo();

        $statusFilter = (string) $request->input('status', 'semua');
        $tahunFilter = $request->filled('tahun') ? (int) $request->input('tahun') : null;
        $cari = trim((string) $request->input('cari', ''));

        $semuaMaster = PenutupanPeriode::masterPeriode()
            ->with(['penutup', 'pembuka'])
            ->orderByDesc('periode_tahun')
            ->orderByDesc('periode_bulan')
            ->get();

        $ringkasanPeriode = [
            'total' => $semuaMaster->count(),
            'terbuka' => $semuaMaster->where('status', PenutupanPeriode::STATUS_TERBUKA)->count(),
            'terkunci' => $semuaMaster->where('status', PenutupanPeriode::STATUS_TERKUNCI)->count(),
            'menunggu_atasan' => EksporLaporan::where('opsi_harga', true)
                ->whereNull('tanggal_mulai')
                ->whereNull('tanggal_selesai')
                ->where('status_persetujuan', EksporLaporan::STATUS_MENUNGGU)
                ->count(),
        ];

        $daftarPeriode = $semuaMaster->filter(function (PenutupanPeriode $p) use ($statusFilter, $tahunFilter, $cari) {
            if ($statusFilter === 'terbuka' && $p->status !== PenutupanPeriode::STATUS_TERBUKA) {
                return false;
            }
            if ($statusFilter === 'terkunci' && $p->status !== PenutupanPeriode::STATUS_TERKUNCI) {
                return false;
            }
            if ($tahunFilter && $p->periode_tahun !== $tahunFilter) {
                return false;
            }
            if ($cari !== '' && ! str_contains(mb_strtolower($p->labelNama()), mb_strtolower($cari))) {
                return false;
            }
            return true;
        })->values();

        $jumlahUnitAktif = Tim::where('status_tim', 'aktif')->count();

        // Agregasi statistik operasional lintas periode tanpa N+1
        $realisasiPerPeriode = DB::table('laporan_realisasi as l')
            ->leftJoin('detail_realisasi as d', 'd.laporan_realisasi_id', '=', 'l.id')
            ->where('l.status_laporan', LaporanRealisasi::DISETUJUI)
            ->groupBy('l.periode_tahun', 'l.periode_bulan')
            ->selectRaw('l.periode_tahun, l.periode_bulan, COUNT(DISTINCT l.tim_id) as unit_aktif, COUNT(DISTINCT l.id) as jumlah_tiket, COALESCE(SUM(d.luas_realisasi_ha), 0) as total_ha')
            ->get()
            ->keyBy(fn ($r) => $r->periode_tahun . '-' . $r->periode_bulan);

        $arsipPerPeriode = EksporLaporan::query()
            ->where('opsi_harga', true)
            ->whereNull('tanggal_mulai')
            ->whereNull('tanggal_selesai')
            ->groupBy('periode_tahun', 'periode_bulan')
            ->selectRaw("periode_tahun, periode_bulan, COUNT(*) as total_arsip, SUM(CASE WHEN status_persetujuan = 'disetujui' THEN 1 ELSE 0 END) as disetujui, SUM(CASE WHEN status_persetujuan = 'menunggu_persetujuan' THEN 1 ELSE 0 END) as menunggu")
            ->get()
            ->keyBy(fn ($r) => $r->periode_tahun . '-' . $r->periode_bulan);

        $daftarTahun = $semuaMaster->pluck('periode_tahun')
            ->push(now()->year)
            ->unique()
            ->sortDesc()
            ->values();

        return view('ekspor.index', compact(
            'daftarPeriode',
            'ringkasanPeriode',
            'statusFilter',
            'tahunFilter',
            'cari',
            'daftarTahun',
            'jumlahUnitAktif',
            'realisasiPerPeriode',
            'arsipPerPeriode'
        ));
    }

    /** Membuat periode operasional bulanan baru (custom tanggal mulai, tutup, dan auto-closing). */
    public function storePeriode(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'periode_bulan' => ['required', 'integer', 'between:1,12'],
            'periode_tahun' => ['required', 'integer', 'between:2020,2050'],
            'nama_periode' => ['nullable', 'string', 'max:120'],
            'tanggal_mulai' => ['required', 'date'],
            'tanggal_tutup' => ['required', 'date', 'after_or_equal:tanggal_mulai'],
            'auto_close' => ['nullable', 'boolean'],
            'catatan' => ['nullable', 'string', 'max:255'],
        ], [
            'tanggal_tutup.after_or_equal' => 'Tanggal tutup harus sama atau setelah tanggal mulai.',
        ]);

        $bulan = (int) $data['periode_bulan'];
        $tahun = (int) $data['periode_tahun'];

        $duplikat = PenutupanPeriode::masterPeriode()
            ->where('periode_bulan', $bulan)
            ->where('periode_tahun', $tahun)
            ->exists();

        if ($duplikat) {
            return back()->withInput()->with('galat', "Periode bulan {$bulan}/{$tahun} sudah ada dalam daftar.");
        }

        $overlap = PenutupanPeriode::masterPeriode()
            ->whereNotNull('tanggal_mulai')
            ->whereNotNull('tanggal_tutup')
            ->whereDate('tanggal_mulai', '<=', $data['tanggal_tutup'])
            ->whereDate('tanggal_tutup', '>=', $data['tanggal_mulai'])
            ->exists();

        if ($overlap) {
            return back()->withInput()->with('galat', 'Rentang tanggal bertumpuk dengan periode lain yang sudah terdaftar.');
        }

        $namaDefault = 'Periode ' . Carbon::create($tahun, $bulan, 1)->translatedFormat('F Y');
        $autoClose = $request->boolean('auto_close', true);
        $sudahLewat = $autoClose && Carbon::parse($data['tanggal_tutup'])->lt(Carbon::today());

        $periode = PenutupanPeriode::create([
            'tim_id' => null,
            'periode_bulan' => $bulan,
            'periode_tahun' => $tahun,
            'nama_periode' => trim((string) ($data['nama_periode'] ?? '')) ?: $namaDefault,
            'tanggal_mulai' => $data['tanggal_mulai'],
            'tanggal_tutup' => $data['tanggal_tutup'],
            'auto_close' => $autoClose,
            'ditutup_otomatis' => $sudahLewat,
            'status' => $sudahLewat ? PenutupanPeriode::STATUS_TERKUNCI : PenutupanPeriode::STATUS_TERBUKA,
            'ditutup_oleh' => $sudahLewat ? null : null,
            'waktu_tutup' => $sudahLewat ? Carbon::now() : null,
            'catatan' => $data['catatan'] ?? null,
        ]);

        $this->aktivitas->catat(
            'Buat Periode Operasional',
            $periode,
            "Menambahkan {$periode->labelNama()} ({$data['tanggal_mulai']} s/d {$data['tanggal_tutup']})"
        );

        return redirect()->route('ekspor.index')
            ->with('sukses', "{$periode->labelNama()} berhasil ditambahkan.");
    }

    /** Memperbarui nama, rentang tanggal, dan pengaturan auto-closing periode. */
    public function updatePeriode(Request $request, PenutupanPeriode $periode): RedirectResponse
    {
        abort_if($periode->tim_id !== null, 404);

        $data = $request->validate([
            'nama_periode' => ['required', 'string', 'max:120'],
            'tanggal_mulai' => ['required', 'date'],
            'tanggal_tutup' => ['required', 'date', 'after_or_equal:tanggal_mulai'],
            'auto_close' => ['nullable', 'boolean'],
            'catatan' => ['nullable', 'string', 'max:255'],
        ], [
            'tanggal_tutup.after_or_equal' => 'Tanggal tutup harus sama atau setelah tanggal mulai.',
        ]);

        $overlap = PenutupanPeriode::masterPeriode()
            ->where('id', '!=', $periode->id)
            ->whereNotNull('tanggal_mulai')
            ->whereNotNull('tanggal_tutup')
            ->whereDate('tanggal_mulai', '<=', $data['tanggal_tutup'])
            ->whereDate('tanggal_tutup', '>=', $data['tanggal_mulai'])
            ->exists();

        if ($overlap) {
            return back()->withInput()->with('galat', 'Rentang tanggal bertumpuk dengan periode lain yang sudah terdaftar.');
        }

        $periode->update([
            'nama_periode' => trim($data['nama_periode']),
            'tanggal_mulai' => $data['tanggal_mulai'],
            'tanggal_tutup' => $data['tanggal_tutup'],
            'auto_close' => $request->boolean('auto_close', false),
            'catatan' => $data['catatan'] ?? null,
        ]);

        $this->aktivitas->catat(
            'Edit Periode Operasional',
            $periode,
            "Memperbarui {$periode->labelNama()} ({$data['tanggal_mulai']} s/d {$data['tanggal_tutup']})"
        );

        return back()->with('sukses', "{$periode->labelNama()} berhasil diperbarui.");
    }

    /** Mengubah status periode (Tutup / Buka Kembali) sekaligus sinkron dengan kunci unit. */
    public function toggleStatusPeriode(Request $request, PenutupanPeriode $periode): RedirectResponse
    {
        abort_if($periode->tim_id !== null, 404);

        $tutup = $periode->status !== PenutupanPeriode::STATUS_TERKUNCI;

        if ($tutup) {
            $data = $request->validate([
                'catatan' => ['nullable', 'string', 'max:255'],
            ]);

            $periode->update([
                'status' => PenutupanPeriode::STATUS_TERKUNCI,
                'ditutup_oleh' => Auth::id(),
                'waktu_tutup' => Carbon::now(),
                'ditutup_otomatis' => false,
                'catatan' => $data['catatan'] ?? $periode->catatan,
            ]);

            $this->aktivitas->catat('Tutup Periode Operasional', $periode, "Menutup {$periode->labelNama()}");

            return back()->with('sukses', "{$periode->labelNama()} kini berstatus CLOSED (Terkunci).");
        }

        $data = $request->validate([
            'alasan_buka' => ['nullable', 'string', 'max:255'],
        ]);
        $alasan = trim((string) ($data['alasan_buka'] ?? '')) ?: 'Dibuka kembali oleh Admin';

        DB::transaction(function () use ($periode, $alasan) {
            $periode->update([
                'status' => PenutupanPeriode::STATUS_TERBUKA,
                'dibuka_oleh' => Auth::id(),
                'waktu_buka' => Carbon::now(),
                'alasan_buka' => $alasan,
                'auto_close' => false,
                'ditutup_otomatis' => false,
            ]);

            // Sinkronkan juga kunci per-tim pada bulan/tahun ini agar dapat diedit kembali
            PenutupanPeriode::where('periode_bulan', $periode->periode_bulan)
                ->where('periode_tahun', $periode->periode_tahun)
                ->whereNotNull('tim_id')
                ->where('status', PenutupanPeriode::STATUS_TERKUNCI)
                ->update([
                    'status' => PenutupanPeriode::STATUS_TERBUKA,
                    'dibuka_oleh' => Auth::id(),
                    'waktu_buka' => Carbon::now(),
                    'alasan_buka' => $alasan,
                    'auto_close' => false,
                    'ditutup_otomatis' => false,
                ]);
        });

        $this->aktivitas->catat('Buka Kembali Periode Operasional', $periode, "Membuka {$periode->labelNama()}: {$alasan}");

        return back()->with('sukses', "{$periode->labelNama()} berhasil dibuka kembali (OPEN).");
    }

    /** Menghapus periode bulanan (diblokir jika masih terkunci atau sudah ada arsip laporan resmi). */
    public function destroyPeriode(PenutupanPeriode $periode): RedirectResponse
    {
        abort_if($periode->tim_id !== null, 404);

        if ($periode->status === PenutupanPeriode::STATUS_TERKUNCI) {
            return back()->with('galat', 'Periode berstatus CLOSED tidak dapat dihapus. Buka periode terlebih dahulu.');
        }

        $adaArsip = EksporLaporan::where('periode_bulan', $periode->periode_bulan)
            ->where('periode_tahun', $periode->periode_tahun)
            ->where('opsi_harga', true)
            ->exists();

        if ($adaArsip) {
            return back()->with('galat', 'Periode tidak dapat dihapus karena sudah memiliki arsip laporan keuangan resmi.');
        }

        $nama = $periode->labelNama();
        $periode->delete();

        $this->aktivitas->catat('Hapus Periode Operasional', null, "Menghapus {$nama}");

        return redirect()->route('ekspor.index')->with('sukses', "{$nama} berhasil dihapus.");
    }

    /**
     * Level 2 Piramid: Rekap Operasional Seluruh Unit Drone pada Periode Terpilih.
     */
    public function showPeriode(Request $request, PenutupanPeriode $periode): View
    {
        abort_if($periode->tim_id !== null, 404);
        PenutupanPeriode::tutupOtomatisYangJatuhTempo();
        $periode->refresh();

        $bulan = $periode->periode_bulan;
        $tahun = $periode->periode_tahun;
        $cari = trim((string) $request->input('cari', ''));
        $filterLaporan = (string) $request->input('status_laporan', 'semua');

        $daftarTim = Tim::with(['drone', 'kepalaTim', 'distrik'])
            ->where('status_tim', 'aktif')
            ->orderBy('nama_tim')
            ->get();

        // Agregasi data operasional per tim pada periode ini
        $realisasiPerTim = DB::table('laporan_realisasi as l')
            ->leftJoin('detail_realisasi as d', 'd.laporan_realisasi_id', '=', 'l.id')
            ->where('l.status_laporan', LaporanRealisasi::DISETUJUI)
            ->where('l.periode_bulan', $bulan)
            ->where('l.periode_tahun', $tahun)
            ->groupBy('l.tim_id')
            ->selectRaw('l.tim_id, COUNT(DISTINCT l.id) as jumlah_tiket, COALESCE(SUM(d.luas_realisasi_ha), 0) as total_ha')
            ->get()
            ->keyBy('tim_id');

        $bbmPerTim = TransaksiBbm::whereMonth('tanggal_transaksi', $bulan)
            ->whereYear('tanggal_transaksi', $tahun)
            ->where('status_verifikasi', TransaksiBbm::TERVERIFIKASI)
            ->where('jenis_transaksi', TransaksiBbm::PENGGUNAAN)
            ->groupBy('tim_id')
            ->selectRaw('tim_id, COALESCE(SUM(jumlah_liter), 0) as total_liter')
            ->get()
            ->keyBy('tim_id');

        $pengeluaranPerTim = PengeluaranOperasionalUnit::where('periode_bulan', $bulan)
            ->where('periode_tahun', $tahun)
            ->groupBy('tim_id')
            ->selectRaw('tim_id, COALESCE(SUM(nominal), 0) as total_nominal')
            ->get()
            ->keyBy('tim_id');

        $kunciPerTim = PenutupanPeriode::where('periode_bulan', $bulan)
            ->where('periode_tahun', $tahun)
            ->whereNotNull('tim_id')
            ->pluck('status', 'tim_id');

        $arsipTerbaruPerTim = EksporLaporan::where('periode_bulan', $bulan)
            ->where('periode_tahun', $tahun)
            ->where('opsi_harga', true)
            ->whereNull('tanggal_mulai')
            ->whereNull('tanggal_selesai')
            ->latest('id')
            ->get()
            ->groupBy('tim_id')
            ->map(fn ($group) => $group->first());

        $isGlobalTerkunci = $periode->status === PenutupanPeriode::STATUS_TERKUNCI;

        $rekapUnit = $daftarTim->map(function (Tim $tim) use (
            $realisasiPerTim,
            $bbmPerTim,
            $pengeluaranPerTim,
            $kunciPerTim,
            $arsipTerbaruPerTim,
            $isGlobalTerkunci
        ) {
            $rel = $realisasiPerTim->get($tim->id);
            $arsip = $arsipTerbaruPerTim->get($tim->id);
            $terkunciUnit = $isGlobalTerkunci || ($kunciPerTim->get($tim->id) === PenutupanPeriode::STATUS_TERKUNCI);

            return (object) [
                'tim' => $tim,
                'jumlah_tiket' => (int) ($rel->jumlah_tiket ?? 0),
                'total_ha' => (float) ($rel->total_ha ?? 0),
                'total_bbm_liter' => (float) ($bbmPerTim->get($tim->id)?->total_liter ?? 0),
                'total_kas_ops' => (float) ($pengeluaranPerTim->get($tim->id)?->total_nominal ?? 0),
                'is_terkunci' => $terkunciUnit,
                'arsip_terbaru' => $arsip,
                'status_laporan' => $arsip?->status_persetujuan ?? 'belum_terbit',
            ];
        });

        $agregat = [
            'total_ha' => $rekapUnit->sum('total_ha'),
            'total_tiket' => $rekapUnit->sum('jumlah_tiket'),
            'total_bbm' => $rekapUnit->sum('total_bbm_liter'),
            'total_kas' => $rekapUnit->sum('total_kas_ops'),
            'unit_siap' => $rekapUnit->where('jumlah_tiket', '>', 0)->count(),
            'draft_siap_ajukan' => $rekapUnit->filter(fn ($u) => $u->is_terkunci && in_array($u->status_laporan, [EksporLaporan::STATUS_DRAFT, EksporLaporan::STATUS_PERLU_REVISI], true))->count(),
        ];

        $rekapTersaring = $rekapUnit->filter(function ($u) use ($cari, $filterLaporan) {
            if ($cari !== '') {
                $needle = mb_strtolower($cari);
                $haystack = mb_strtolower(
                    $u->tim->nama_tim . ' ' . ($u->tim->drone?->nomor_drone ?? '') . ' ' . ($u->tim->kepalaTim?->nama_lengkap ?? '') . ' ' . ($u->tim->distrik?->nama_distrik ?? '')
                );
                if (! str_contains($haystack, $needle)) {
                    return false;
                }
            }
            if ($filterLaporan !== 'semua' && $u->status_laporan !== $filterLaporan) {
                return false;
            }
            return true;
        })->values();

        return view('ekspor.periode', [
            'periodeModel' => $periode,
            'rekapUnit' => $rekapTersaring,
            'agregat' => $agregat,
            'totalUnitAktif' => $daftarTim->count(),
            'cari' => $cari,
            'filterLaporan' => $filterLaporan,
        ]);
    }

    /**
     * Level 3 Piramid: Detail Ekspor & Cek Lampiran 1 Unit Drone pada Periode Terpilih.
     */
    public function showUnitPeriode(Request $request, PenutupanPeriode $periode, Tim $tim): View
    {
        abort_if($periode->tim_id !== null, 404);
        PenutupanPeriode::tutupOtomatisYangJatuhTempo();
        $periode->refresh();

        $tim->loadMissing(['drone', 'kepalaTim', 'distrik']);
        $bulan = $periode->periode_bulan;
        $tahun = $periode->periode_tahun;
        $tanggalMulai = $request->input('tanggal_mulai');
        $tanggalSelesai = $request->input('tanggal_selesai');

        $idLaporanSiapEkspor = LaporanRealisasi::query()
            ->where('status_laporan', LaporanRealisasi::DISETUJUI)
            ->where('periode_bulan', $bulan)
            ->where('periode_tahun', $tahun)
            ->where('tim_id', $tim->id)
            ->pluck('id');

        $jumlahSiapEkspor = $idLaporanSiapEkspor->count();
        $totalLuasSiapEkspor = (float) DetailRealisasi::whereIn('laporan_realisasi_id', $idLaporanSiapEkspor)->sum('luas_realisasi_ha');

        $totalBbmLiter = (float) TransaksiBbm::where('tim_id', $tim->id)
            ->whereMonth('tanggal_transaksi', $bulan)
            ->whereYear('tanggal_transaksi', $tahun)
            ->where('status_verifikasi', TransaksiBbm::TERVERIFIKASI)
            ->where('jenis_transaksi', TransaksiBbm::PENGGUNAAN)
            ->sum('jumlah_liter');

        $totalKasbon = (float) KasbonPersonil::where('tim_id', $tim->id)
            ->where('periode_bulan', $bulan)
            ->where('periode_tahun', $tahun)
            ->sum('jumlah_kasbon');

        $totalPengeluaranOps = (float) PengeluaranOperasionalUnit::where('tim_id', $tim->id)
            ->where('periode_bulan', $bulan)
            ->where('periode_tahun', $tahun)
            ->sum('nominal');

        $isPeriodeTerkunci = PenutupanPeriode::apakahTerkunci($bulan, $tahun, (int) $tim->id);

        $riwayatEkspor = EksporLaporan::with(['pengekspor', 'pengaju', 'penyetuju', 'tim.drone', 'drone', 'distrik'])
            ->where('opsi_harga', true)
            ->whereNull('tanggal_mulai')
            ->whereNull('tanggal_selesai')
            ->where('periode_bulan', $bulan)
            ->where('periode_tahun', $tahun)
            ->where('tim_id', $tim->id)
            ->latest('id')
            ->paginate(10)
            ->withQueryString();

        return view('ekspor.unit', [
            'periodeModel' => $periode,
            'timTerpilih' => $tim,
            'bulan' => $bulan,
            'tahun' => $tahun,
            'tanggalMulai' => $tanggalMulai,
            'tanggalSelesai' => $tanggalSelesai,
            'jumlahSiapEkspor' => $jumlahSiapEkspor,
            'totalLuasSiapEkspor' => $totalLuasSiapEkspor,
            'totalBbmLiter' => $totalBbmLiter,
            'totalKasbon' => $totalKasbon,
            'totalPengeluaranOps' => $totalPengeluaranOps,
            'isPeriodeTerkunci' => $isPeriodeTerkunci,
            'riwayatEkspor' => $riwayatEkspor,
        ]);
    }

    public function ekspor(Request $request): BinaryFileResponse|RedirectResponse
    {
        $data = $request->validate([
            'bulan' => ['required', 'integer', 'between:1,12'],
            'tahun' => ['required', 'integer', 'min:2020', 'max:2035'],
            'distrik_id' => ['nullable', 'exists:distrik,id'],
            'tim_id' => ['nullable', 'exists:tim,id'],
            'drone_id' => ['nullable', 'exists:drone,id'],
            'tanggal_mulai' => ['nullable', 'date'],
            'tanggal_selesai' => ['nullable', 'date'],
            'tampilkan_harga' => ['nullable', 'boolean'],
            'format' => ['nullable', 'string', 'in:excel,pdf'],
        ]);

        $format = $request->input('format', 'excel');
        $tampilkanHarga = $request->boolean('tampilkan_harga', true);
        // Laporan keuangan lengkap selalu per 1 bulan penuh; rentang tanggal parsial hanya untuk Cek Lampiran non-harga.
        $tanggalMulai = $tampilkanHarga ? null : ($data['tanggal_mulai'] ?? null);
        $tanggalSelesai = $tampilkanHarga ? null : ($data['tanggal_selesai'] ?? null);
        $catatRiwayat = $tampilkanHarga;

        if ($format === 'pdf') {
            $hasil = $this->eksporService->buatPdfRekapitulasi(
                (int) $data['bulan'],
                (int) $data['tahun'],
                ! empty($data['distrik_id']) ? (int) $data['distrik_id'] : null,
                ! empty($data['tim_id']) ? (int) $data['tim_id'] : null,
                $tanggalMulai,
                $tanggalSelesai,
                $tampilkanHarga,
                ! empty($data['drone_id']) ? (int) $data['drone_id'] : null,
                $catatRiwayat
            );

            $response = response()->download($hasil['path'], $hasil['nama'], [
                'Content-Type' => 'application/pdf',
            ]);

            return $catatRiwayat ? $response : $response->deleteFileAfterSend(true);
        }

        $hasil = $this->eksporService->buatRekapitulasi(
            (int) $data['bulan'],
            (int) $data['tahun'],
            ! empty($data['distrik_id']) ? (int) $data['distrik_id'] : null,
            ! empty($data['tim_id']) ? (int) $data['tim_id'] : null,
            $tanggalMulai,
            $tanggalSelesai,
            $tampilkanHarga,
            ! empty($data['drone_id']) ? (int) $data['drone_id'] : null,
            $catatRiwayat
        );

        $response = response()->download($hasil['path'], $hasil['nama'], [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);

        return $catatRiwayat ? $response : $response->deleteFileAfterSend(true);
    }

    public function unduh(EksporLaporan $ekspor): BinaryFileResponse
    {
        $pathAbsolut = storage_path('app/public/' . $ekspor->lokasi_berkas);

        if (! file_exists($pathAbsolut)) {
            abort(404, 'Berkas ekspor tidak ditemukan di penyimpanan server.');
        }

        return response()->download($pathAbsolut, $ekspor->nama_berkas);
    }

    public function unduhPdf(EksporLaporan $ekspor): BinaryFileResponse
    {
        $lokasiPdf = preg_replace('/\.xlsx$/i', '.pdf', $ekspor->lokasi_berkas);
        $pathPdf = storage_path('app/public/' . $lokasiPdf);

        if (! file_exists($pathPdf)) {
            $hasil = $this->eksporService->buatPdfRekapitulasi(
                (int) $ekspor->periode_bulan,
                (int) $ekspor->periode_tahun,
                $ekspor->distrik_id ? (int) $ekspor->distrik_id : null,
                $ekspor->tim_id ? (int) $ekspor->tim_id : null,
                $ekspor->tanggal_mulai?->toDateString(),
                $ekspor->tanggal_selesai?->toDateString(),
                (bool) ($ekspor->opsi_harga ?? true),
                $ekspor->drone_id ? (int) $ekspor->drone_id : null,
                false
            );
            $pathPdf = $hasil['path'];
        }

        $namaPdf = preg_replace('/\.xlsx$/i', '.pdf', $ekspor->nama_berkas);

        return response()->download($pathPdf, $namaPdf, [
            'Content-Type' => 'application/pdf',
        ]);
    }

    /** Admin mengajukan satu laporan operasional yang telah diterbitkan agar disetujui Atasan. */
    public function ajukanAtasan(EksporLaporan $ekspor): RedirectResponse
    {
        if (! Auth::user()?->adalahAdmin()) {
            abort(403, 'Hanya Admin yang dapat mengajukan laporan operasional ke Atasan.');
        }

        if ($ekspor->status_persetujuan === EksporLaporan::STATUS_DISETUJUI) {
            return back()->with('info', 'Laporan ini sudah disetujui oleh Atasan.');
        }

        if (! $ekspor->opsi_harga || $ekspor->tanggal_mulai !== null || $ekspor->tanggal_selesai !== null) {
            return back()->with('galat', 'Hanya laporan keuangan bulanan penuh yang dapat diajukan untuk persetujuan Atasan.');
        }

        if (! PenutupanPeriode::apakahTerkunci((int) $ekspor->periode_bulan, (int) $ekspor->periode_tahun, $ekspor->tim_id ? (int) $ekspor->tim_id : null)) {
            return back()->with('galat', "Periode {$ekspor->periode_bulan}/{$ekspor->periode_tahun} untuk unit ini belum ditutup (Closing). Tutup periode di menu Keuangan Unit terlebih dahulu sebelum mengajukan ke Atasan.");
        }

        $ekspor->update([
            'status_persetujuan' => EksporLaporan::STATUS_MENUNGGU,
            'diajukan_oleh' => Auth::id(),
            'waktu_pengajuan' => now(),
            'catatan_atasan' => null,
        ]);

        $this->aktivitas->catat(
            'Ajukan Laporan ke Atasan',
            $ekspor,
            "Laporan {$ekspor->nama_berkas} diajukan ke Atasan untuk persetujuan"
        );

        return back()->with('sukses', "Laporan {$ekspor->nama_berkas} berhasil diajukan ke Atasan.");
    }

    /** Admin mengajukan seluruh laporan periode terpilih yang masih berstatus Draft / Perlu Revisi. */
    public function ajukanSemuaPeriode(Request $request): RedirectResponse
    {
        if (! Auth::user()?->adalahAdmin()) {
            abort(403, 'Hanya Admin yang dapat mengajukan laporan operasional ke Atasan.');
        }

        $data = $request->validate([
            'bulan' => ['required', 'integer', 'between:1,12'],
            'tahun' => ['required', 'integer', 'between:2020,2100'],
        ]);

        $daftar = EksporLaporan::where('periode_bulan', (int) $data['bulan'])
            ->where('periode_tahun', (int) $data['tahun'])
            ->where('opsi_harga', true)
            ->whereNull('tanggal_mulai')
            ->whereNull('tanggal_selesai')
            ->whereIn('status_persetujuan', [EksporLaporan::STATUS_DRAFT, EksporLaporan::STATUS_PERLU_REVISI])
            ->get();

        if ($daftar->isEmpty()) {
            return back()->with('info', 'Tidak ada laporan keuangan bulanan berstatus Draft atau Perlu Revisi pada periode tersebut.');
        }

        $terajukan = 0;
        $terlewatiBelumTutup = 0;
        foreach ($daftar as $item) {
            if (! PenutupanPeriode::apakahTerkunci((int) $item->periode_bulan, (int) $item->periode_tahun, $item->tim_id ? (int) $item->tim_id : null)) {
                $terlewatiBelumTutup++;
                continue;
            }
            $item->update([
                'status_persetujuan' => EksporLaporan::STATUS_MENUNGGU,
                'diajukan_oleh' => Auth::id(),
                'waktu_pengajuan' => now(),
                'catatan_atasan' => null,
            ]);
            $terajukan++;
        }

        if ($terajukan === 0) {
            return back()->with('galat', "Belum ada unit yang berstatus Tutup Periode (Closing) untuk bulan {$data['bulan']}/{$data['tahun']}. Tutup periode di menu Keuangan Unit lebih dahulu.");
        }

        $this->aktivitas->catat(
            'Ajukan Massal Laporan ke Atasan',
            null,
            "Mengajukan {$terajukan} laporan keuangan bulanan periode {$data['bulan']}/{$data['tahun']} ke Atasan"
        );

        $pesanTambahan = $terlewatiBelumTutup > 0 ? " ({$terlewatiBelumTutup} laporan dilewati karena belum Tutup Periode.)" : '';

        return back()->with('sukses', "{$terajukan} laporan keuangan bulanan berhasil diajukan ke Atasan.{$pesanTambahan}");
    }

    /** Atasan menyetujui (Approve) atau meminta revisi laporan operasional yang dibuat Admin. */
    public function keputusanAtasan(Request $request, EksporLaporan $ekspor): RedirectResponse
    {
        if (! Auth::user()?->adalahAtasan()) {
            abort(403, 'Hanya Atasan yang berwenang menyetujui atau meminta revisi laporan operasional.');
        }

        $data = $request->validate([
            'tindakan' => ['required', 'in:setujui,revisi'],
            'catatan_atasan' => ['required_if:tindakan,revisi', 'nullable', 'string', 'max:500'],
        ], [
            'catatan_atasan.required_if' => 'Mohon isi catatan singkat alasan revisi untuk Admin.',
        ]);

        $disetujui = $data['tindakan'] === 'setujui';
        $ekspor->update([
            'status_persetujuan' => $disetujui ? EksporLaporan::STATUS_DISETUJUI : EksporLaporan::STATUS_PERLU_REVISI,
            'disetujui_oleh' => Auth::id(),
            'waktu_persetujuan' => now(),
            'catatan_atasan' => $data['catatan_atasan'] ?? null,
        ]);

        $this->aktivitas->catat(
            $disetujui ? 'Approve Laporan Operasional' : 'Minta Revisi Laporan Operasional',
            $ekspor,
            ($disetujui ? 'Disetujui Atasan: ' : 'Diminta Revisi Admin: ') . $ekspor->nama_berkas
        );

        return back()->with(
            'sukses',
            $disetujui
                ? "Laporan {$ekspor->nama_berkas} telah disetujui (Approved)."
                : "Laporan {$ekspor->nama_berkas} dikembalikan ke Admin untuk revisi."
        );
    }

    /** Halaman khusus Atasan untuk memantau seluruh laporan yang sudah disetujui maupun yang belum disetujui. */
    public function daftarAtasan(Request $request): View
    {
        if (! Auth::user()?->adalahAtasan()) {
            abort(403, 'Hanya Atasan yang berwenang mengakses halaman Persetujuan Laporan.');
        }

        $status = (string) $request->input('status', 'all');
        $bulan = $request->filled('bulan') ? (int) $request->input('bulan') : null;
        $tahun = $request->filled('tahun') ? (int) $request->input('tahun') : null;
        $timId = $request->filled('tim_id') ? (int) $request->input('tim_id') : null;

        $baseQuery = EksporLaporan::query()
            ->where('opsi_harga', true)
            ->whereNull('tanggal_mulai')
            ->whereNull('tanggal_selesai')
            ->when($bulan, fn ($q) => $q->where('periode_bulan', $bulan))
            ->when($tahun, fn ($q) => $q->where('periode_tahun', $tahun))
            ->when($timId, fn ($q) => $q->where('tim_id', $timId));

        $ringkasanStatus = [
            'semua' => (clone $baseQuery)->count(),
            'disetujui' => (clone $baseQuery)->where('status_persetujuan', EksporLaporan::STATUS_DISETUJUI)->count(),
            'belum_disetujui' => (clone $baseQuery)->where('status_persetujuan', '!=', EksporLaporan::STATUS_DISETUJUI)->count(),
            'menunggu' => (clone $baseQuery)->where('status_persetujuan', EksporLaporan::STATUS_MENUNGGU)->count(),
            'revisi' => (clone $baseQuery)->where('status_persetujuan', EksporLaporan::STATUS_PERLU_REVISI)->count(),
            'draft' => (clone $baseQuery)->where('status_persetujuan', EksporLaporan::STATUS_DRAFT)->count(),
        ];

        $daftarLaporan = (clone $baseQuery)
            ->with(['pengekspor', 'pengaju', 'penyetuju', 'tim.drone', 'drone', 'distrik'])
            ->when($status === 'belum_disetujui', fn ($q) => $q->where('status_persetujuan', '!=', EksporLaporan::STATUS_DISETUJUI))
            ->when(in_array($status, [
                EksporLaporan::STATUS_MENUNGGU,
                EksporLaporan::STATUS_DISETUJUI,
                EksporLaporan::STATUS_PERLU_REVISI,
                EksporLaporan::STATUS_DRAFT,
            ], true), fn ($q) => $q->where('status_persetujuan', $status))
            ->orderByRaw("CASE status_persetujuan WHEN 'menunggu_persetujuan' THEN 1 WHEN 'perlu_revisi' THEN 2 WHEN 'draft' THEN 3 WHEN 'disetujui' THEN 4 ELSE 5 END")
            ->latest('id')
            ->paginate(15)
            ->withQueryString();

        $rekapKeuanganMap = [];
        foreach ($daftarLaporan as $lap) {
            if (! $lap->tim_id) {
                continue;
            }
            $kunci = $lap->tim_id . '-' . $lap->periode_bulan . '-' . $lap->periode_tahun;
            if (! isset($rekapKeuanganMap[$kunci])) {
                $rekap = $this->eksporService->siapkanDataRekapitulasi(
                    (int) $lap->periode_bulan,
                    (int) $lap->periode_tahun,
                    null,
                    (int) $lap->tim_id,
                    null,
                    null,
                    true,
                    $lap->drone_id ? (int) $lap->drone_id : null
                );
                $rekapKeuanganMap[$kunci] = [
                    'pendapatan' => (float) ($rekap['totalNilai'] ?? 0),
                    'pengeluaran' => (float) ($rekap['totalPengeluaranBon'] ?? 0),
                    'profit' => (float) ($rekap['profitBersihDrone'] ?? 0),
                ];
            }
        }

        $daftarTim = Tim::with('drone')->orderBy('nama_tim')->get();

        return view('ekspor.persetujuan-atasan', compact(
            'daftarLaporan',
            'ringkasanStatus',
            'rekapKeuanganMap',
            'daftarTim',
            'status',
            'bulan',
            'tahun',
            'timId'
        ));
    }

    /** Halaman detail laporan operasional sebelum Atasan memutuskan Approve atau Revisi. */
    public function detailAtasan(EksporLaporan $ekspor): View
    {
        if (! Auth::user()?->adalahAtasan()) {
            abort(403, 'Hanya Atasan yang berwenang melihat detail persetujuan laporan.');
        }

        $ekspor->load(['pengekspor', 'pengaju', 'penyetuju', 'tim.drone', 'tim.distrik', 'tim.kepalaTim', 'drone', 'distrik']);

        $rekap = $this->eksporService->siapkanDataRekapitulasi(
            (int) $ekspor->periode_bulan,
            (int) $ekspor->periode_tahun,
            $ekspor->distrik_id ? (int) $ekspor->distrik_id : null,
            $ekspor->tim_id ? (int) $ekspor->tim_id : null,
            $ekspor->tanggal_mulai?->toDateString(),
            $ekspor->tanggal_selesai?->toDateString(),
            (bool) ($ekspor->opsi_harga ?? true),
            $ekspor->drone_id ? (int) $ekspor->drone_id : null
        );

        return view('ekspor.detail-atasan', compact('ekspor', 'rekap'));
    }

    /** Halaman Cek Lampiran Realisasi (dapat diakses Admin & Atasan kapan pun tanpa harga/gaji). */
    public function cekLampiran(Request $request): View
    {
        $daftarTim = Tim::with(['drone', 'kepalaTim', 'distrik'])
            ->where('status_tim', 'aktif')
            ->orderBy('nama_tim')
            ->get();

        $bulan = (int) $request->input('bulan', now()->month);
        $tahun = (int) $request->input('tahun', now()->year);
        $timId = $request->input('tim_id') ?: $daftarTim->first()?->id;
        $tanggalMulai = $request->input('tanggal_mulai');
        $tanggalSelesai = $request->input('tanggal_selesai');

        $timTerpilih = $timId
            ? ($daftarTim->firstWhere('id', $timId) ?? Tim::with(['drone', 'kepalaTim', 'distrik'])->find($timId))
            : null;

        $rekap = $this->eksporService->siapkanDataRekapitulasi(
            $bulan,
            $tahun,
            null,
            $timTerpilih?->id,
            $tanggalMulai,
            $tanggalSelesai,
            false,
            $timTerpilih?->drone_id
        );

        return view('ekspor.cek-lampiran', compact(
            'daftarTim',
            'timTerpilih',
            'bulan',
            'tahun',
            'tanggalMulai',
            'tanggalSelesai',
            'rekap'
        ));
    }

    /** Unduh Lampiran Realisasi tanpa harga kapan pun (harian/mingguan/bulan berjalan, tanpa mencatat ke arsip keuangan). */
    public function unduhCekLampiran(Request $request): BinaryFileResponse
    {
        $data = $request->validate([
            'bulan' => ['required', 'integer', 'between:1,12'],
            'tahun' => ['required', 'integer', 'between:2020,2035'],
            'tim_id' => ['nullable', 'exists:tim,id'],
            'tanggal_mulai' => ['nullable', 'date'],
            'tanggal_selesai' => ['nullable', 'date'],
            'format' => ['nullable', 'string', 'in:excel,pdf'],
        ]);

        $tim = ! empty($data['tim_id']) ? Tim::find((int) $data['tim_id']) : null;
        $format = $data['format'] ?? 'excel';

        if ($format === 'pdf') {
            $hasil = $this->eksporService->buatPdfRekapitulasi(
                (int) $data['bulan'],
                (int) $data['tahun'],
                null,
                $tim?->id,
                $data['tanggal_mulai'] ?? null,
                $data['tanggal_selesai'] ?? null,
                false,
                $tim?->drone_id,
                false
            );

            return response()->download($hasil['path'], $hasil['nama'], [
                'Content-Type' => 'application/pdf',
            ])->deleteFileAfterSend(true);
        }

        $hasil = $this->eksporService->buatRekapitulasi(
            (int) $data['bulan'],
            (int) $data['tahun'],
            null,
            $tim?->id,
            $data['tanggal_mulai'] ?? null,
            $data['tanggal_selesai'] ?? null,
            false,
            $tim?->drone_id,
            false
        );

        return response()->download($hasil['path'], $hasil['nama'], [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ])->deleteFileAfterSend(true);
    }
}
