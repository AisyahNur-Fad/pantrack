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
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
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

    public function index(Request $request): View
    {
        $bulan = (int) $request->input('bulan', now()->month);
        $tahun = (int) $request->input('tahun', now()->year);
        $distrikId = $request->input('distrik_id');
        $timId = $request->input('tim_id');
        $droneId = $request->input('drone_id');
        $tanggalMulai = $request->input('tanggal_mulai');
        $tanggalSelesai = $request->input('tanggal_selesai');
        $tampilkanHarga = $request->boolean('tampilkan_harga', true);

        // Ambil seluruh tim aktif yang terhubung dengan drone dan pilot
        $daftarTim = Tim::with(['drone', 'kepalaTim', 'distrik'])
            ->where('status_tim', 'aktif')
            ->orderBy('nama_tim')
            ->get();

        // Laporan operasional dikhususkan per unit drone.
        // Jika belum memilih tim, otomatis default ke unit aktif pertama agar halaman langsung siap.
        if (! $timId && $daftarTim->isNotEmpty()) {
            $timId = $daftarTim->first()->id;
        }

        $timTerpilih = $timId
            ? ($daftarTim->firstWhere('id', $timId) ?? Tim::with(['drone', 'kepalaTim', 'distrik'])->find($timId))
            : null;

        if ($timTerpilih) {
            $droneId = $timTerpilih->drone_id;
            if (! $distrikId) {
                $distrikId = $timTerpilih->distrik_id;
            }
        }

        $distrikTerpilih = $distrikId ? Distrik::find($distrikId) : null;
        $daftarDistrik = Distrik::where('aktif', true)->orderBy('nama_distrik')->get();
        $daftarDrone = Drone::orderBy('nomor_drone')->get();

        // Data laporan disetujui yang siap diekspor pada unit drone ini
        $querySiapEkspor = LaporanRealisasi::query()
            ->where('status_laporan', LaporanRealisasi::DISETUJUI)
            ->when($tanggalMulai && $tanggalSelesai, function ($q) use ($tanggalMulai, $tanggalSelesai) {
                $q->whereHas('detail', fn ($dq) => $dq->whereBetween('tanggal_pekerjaan', [$tanggalMulai, $tanggalSelesai]));
            }, function ($q) use ($bulan, $tahun) {
                $q->where('periode_bulan', $bulan)
                    ->where('periode_tahun', $tahun);
            })
            ->when($distrikId, fn ($q) => $q->where('distrik_id', $distrikId))
            ->when($timId, fn ($q) => $q->where('tim_id', $timId))
            ->when($droneId, fn ($q) => $q->whereHas('tim', fn ($timQ) => $timQ->where('drone_id', $droneId)));

        $idLaporanSiapEkspor = (clone $querySiapEkspor)->pluck('id');
        $jumlahSiapEkspor = $idLaporanSiapEkspor->count();
        $totalLuasSiapEkspor = (float) DetailRealisasi::whereIn('laporan_realisasi_id', $idLaporanSiapEkspor)->sum('luas_realisasi_ha');

        // Statistik pendukung unit drone bulan ini
        $totalBbmLiter = 0.0;
        $totalKasbon = 0.0;
        $totalPengeluaranOps = 0.0;

        if ($timTerpilih) {
            $totalBbmLiter = (float) TransaksiBbm::where('tim_id', $timTerpilih->id)
                ->whereMonth('tanggal_transaksi', $bulan)
                ->whereYear('tanggal_transaksi', $tahun)
                ->where('status_verifikasi', TransaksiBbm::TERVERIFIKASI)
                ->where('jenis_transaksi', TransaksiBbm::PENGGUNAAN)
                ->sum('jumlah_liter');

            $totalKasbon = (float) KasbonPersonil::where('tim_id', $timTerpilih->id)
                ->where('periode_bulan', $bulan)
                ->where('periode_tahun', $tahun)
                ->sum('jumlah_kasbon');

            $totalPengeluaranOps = (float) PengeluaranOperasionalUnit::where('tim_id', $timTerpilih->id)
                ->where('periode_bulan', $bulan)
                ->where('periode_tahun', $tahun)
                ->sum('nominal');
        }

        // Riwayat ekspor bulanan resmi sebelumnya (terfilter keuangan penuh & opsional filter status)
        $statusArsip = (string) $request->input('status_arsip', 'all');
        $riwayatEkspor = EksporLaporan::with(['pengekspor', 'pengaju', 'penyetuju', 'tim.drone', 'drone', 'distrik'])
            ->where('opsi_harga', true)
            ->whereNull('tanggal_mulai')
            ->whereNull('tanggal_selesai')
            ->when(in_array($statusArsip, [
                EksporLaporan::STATUS_DRAFT,
                EksporLaporan::STATUS_MENUNGGU,
                EksporLaporan::STATUS_DISETUJUI,
                EksporLaporan::STATUS_PERLU_REVISI,
            ], true), fn ($q) => $q->where('status_persetujuan', $statusArsip))
            ->latest('id')
            ->paginate(10)
            ->withQueryString();

        $isPeriodeTerkunci = $timTerpilih
            ? PenutupanPeriode::apakahTerkunci($bulan, $tahun, (int) $timTerpilih->id)
            : false;

        $statusTerkunciMap = [];
        foreach ($riwayatEkspor as $itemArsip) {
            $kunci = $itemArsip->periode_bulan . '-' . $itemArsip->periode_tahun . '-' . ($itemArsip->tim_id ?? 0);
            if (! isset($statusTerkunciMap[$kunci])) {
                $statusTerkunciMap[$kunci] = PenutupanPeriode::apakahTerkunci(
                    (int) $itemArsip->periode_bulan,
                    (int) $itemArsip->periode_tahun,
                    $itemArsip->tim_id ? (int) $itemArsip->tim_id : null
                );
            }
        }

        return view('ekspor.index', compact(
            'riwayatEkspor', 'jumlahSiapEkspor', 'totalLuasSiapEkspor', 'totalBbmLiter', 'totalKasbon', 'totalPengeluaranOps',
            'timTerpilih', 'distrikTerpilih', 'daftarDistrik', 'daftarTim', 'daftarDrone',
            'bulan', 'tahun', 'distrikId', 'timId', 'droneId', 'tanggalMulai', 'tanggalSelesai', 'tampilkanHarga',
            'isPeriodeTerkunci', 'statusTerkunciMap', 'statusArsip'
        ));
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
