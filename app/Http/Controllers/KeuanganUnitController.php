<?php

namespace App\Http\Controllers;

use App\Models\KasbonPersonil;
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
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Pengelolaan Keuangan, Bon Operasional & Kasbon Kru Unit Drone.
 * Khusus Admin untuk mencatat pengeluaran unit sebelum diekspor ke format resmi 7-Sheet.
 */
class KeuanganUnitController extends Controller
{
    public function __construct(private readonly RiwayatAktivitasService $aktivitas) {}

    public function index(Request $request): View
    {
        $this->pastikanAksesAdmin();

        $bulan = (int) $request->input('bulan', now()->month);
        $tahun = (int) $request->input('tahun', now()->year);
        $timId = $request->input('tim_id');

        $daftarTim = Tim::where('status_tim', 'aktif')->with('drone')->orderBy('nama_tim')->get();
        if (! $timId && $daftarTim->isNotEmpty()) {
            $timId = $daftarTim->first()->id;
        }

        $daftarPengeluaran = PengeluaranOperasionalUnit::query()
            ->when($timId, fn ($q) => $q->where('tim_id', $timId))
            ->where('periode_bulan', $bulan)
            ->where('periode_tahun', $tahun)
            ->with(['tim.drone', 'penginput'])
            ->orderBy('tanggal_transaksi')
            ->get();

        $daftarKasbon = KasbonPersonil::query()
            ->when($timId, fn ($q) => $q->where('tim_id', $timId))
            ->where('periode_bulan', $bulan)
            ->where('periode_tahun', $tahun)
            ->with(['tim.drone', 'penginput'])
            ->orderBy('tanggal_kasbon')
            ->get();

        // Ambil transaksi BBM terverifikasi otomatis dari modul BBM untuk menghindari dobel catat
        $daftarBbm = TransaksiBbm::query()
            ->when($timId, fn ($q) => $q->where('tim_id', $timId))
            ->whereMonth('tanggal_transaksi', $bulan)
            ->whereYear('tanggal_transaksi', $tahun)
            ->where('status_verifikasi', TransaksiBbm::TERVERIFIKASI)
            ->where('jenis_transaksi', TransaksiBbm::PENERIMAAN)
            ->with(['jenisBbm', 'tim.drone'])
            ->orderBy('tanggal_transaksi')
            ->get();
        $totalBbmOtomatis = (float) $daftarBbm->sum('total_biaya');

        // Ringkasan nominal per kategori
        $totalOperasional = (float) $daftarPengeluaran->where('kategori_biaya', PengeluaranOperasionalUnit::OPERASIONAL_LAPANGAN)->sum('nominal');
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
        $totalKasbonKru = (float) $daftarKasbon->sum('jumlah_kasbon');

        $rekapVendorKantin = $daftarPengeluaran
            ->where('kategori_biaya', PengeluaranOperasionalUnit::RANSUM_KANTIN)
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
            ->values();

        $timTerpilih = $daftarTim->firstWhere('id', (int) $timId);

        // Status penutupan periode (closing)
        $penutupanPeriode = PenutupanPeriode::query()
            ->where('periode_bulan', $bulan)
            ->where('periode_tahun', $tahun)
            ->when($timId, function ($q) use ($timId) {
                $q->where(function ($sub) use ($timId) {
                    $sub->where('tim_id', $timId)->orWhereNull('tim_id');
                });
            })
            ->with(['penutup', 'pembuka'])
            ->first();

        $isTerkunci = $penutupanPeriode?->status === PenutupanPeriode::STATUS_TERKUNCI;

        return view('keuangan.index', compact(
            'daftarTim', 'timId', 'timTerpilih', 'bulan', 'tahun',
            'daftarPengeluaran', 'daftarKasbon', 'daftarBbm', 'totalBbmOtomatis',
            'totalOperasional', 'totalSparepart', 'totalRansumKantin',
            'totalRentalMobil', 'totalRentalKetek', 'totalUpahLangsir',
            'totalBonPribadi', 'totalLainLain', 'totalAngsuranMobil',
            'totalAset', 'totalMaintenance', 'totalUjroh', 'totalBiayaKhusus',
            'totalKasbonKru', 'rekapVendorKantin', 'penutupanPeriode', 'isTerkunci'
        ));
    }

    public function createPengeluaran(Request $request): View|RedirectResponse
    {
        $this->pastikanAksesAdmin();

        $daftarTim = Tim::where('status_tim', 'aktif')->with(['drone', 'kepalaTim', 'anggota.pengguna'])->orderBy('nama_tim')->get();
        $kategoriBiaya = PengeluaranOperasionalUnit::kategoriBiaya();
        $timId = $request->input('tim_id', $daftarTim->first()?->id);
        $bulan = (int) $request->input('bulan', now()->month);
        $tahun = (int) $request->input('tahun', now()->year);

        if (PenutupanPeriode::apakahTerkunci($bulan, $tahun, $timId ? (int) $timId : null)) {
            return redirect()->route('keuangan.index', compact('timId', 'bulan', 'tahun'))
                ->with('galat', "Periode pembukuan bulan {$bulan}/{$tahun} telah ditutup (terkunci). Pembukuan harus dibuka kembali terlebih dahulu jika ingin menambah pengeluaran baru.");
        }

        return view('keuangan.form-pengeluaran', [
            'pengeluaran' => null,
            'daftarTim' => $daftarTim,
            'kategoriBiaya' => $kategoriBiaya,
            'kruPerTim' => $this->susunKruPerTim($daftarTim),
            'timId' => $timId,
            'bulan' => $bulan,
            'tahun' => $tahun,
        ]);
    }

    public function storePengeluaran(Request $request): RedirectResponse
    {
        $this->pastikanAksesAdmin();

        $data = $this->validasiPengeluaran($request);

        if (PenutupanPeriode::apakahTerkunci((int) $data['periode_bulan'], (int) $data['periode_tahun'], (int) $data['tim_id'])) {
            return back()->withInput()->with('galat', "Periode pembukuan bulan {$data['periode_bulan']}/{$data['periode_tahun']} telah ditutup (terkunci). Penambahan pengeluaran operasional baru dinonaktifkan.");
        }

        $path = null;
        if ($request->hasFile('lampiran_nota')) {
            $path = $request->file('lampiran_nota')->store('lampiran/keuangan', 'public');
        }

        $payloadKantin = $this->olahPayloadKantin($request, $data);

        $pengeluaran = PengeluaranOperasionalUnit::create([
            'tim_id' => $data['tim_id'],
            'periode_bulan' => $data['periode_bulan'],
            'periode_tahun' => $data['periode_tahun'],
            'tanggal_transaksi' => $data['tanggal_transaksi'],
            'kategori_biaya' => $data['kategori_biaya'],
            'keterangan' => $data['keterangan'],
            'nominal' => $data['nominal'],
            'nomor_bukti_pi' => $data['nomor_bukti_pi'] ?? null,
            'nama_vendor' => $data['nama_vendor'] ?? null,
            'bank_vendor' => $data['bank_vendor'] ?? null,
            'no_rekening_vendor' => $data['no_rekening_vendor'] ?? null,
            'atas_nama_vendor' => $data['atas_nama_vendor'] ?? null,
            'mode_pembebanan_kantin' => $payloadKantin['mode'],
            'target_personil_kantin' => $payloadKantin['target'],
            'lampiran_nota' => $path,
            'diinput_oleh' => Auth::id(),
        ]);

        $this->aktivitas->catat(
            'Mencatat Pengeluaran Unit',
            $pengeluaran,
            "Kategori: {$pengeluaran->kategori_biaya}, Nominal: Rp " . number_format($pengeluaran->nominal, 0, ',', '.')
        );

        return redirect()->route('keuangan.index', [
            'tim_id' => $data['tim_id'],
            'bulan' => $data['periode_bulan'],
            'tahun' => $data['periode_tahun'],
        ])->with('sukses', 'Pengeluaran operasional unit berhasil dicatat.');
    }

    public function editPengeluaran(PengeluaranOperasionalUnit $pengeluaran): View|RedirectResponse
    {
        $this->pastikanAksesAdmin();

        if (PenutupanPeriode::apakahTerkunci($pengeluaran->periode_bulan, $pengeluaran->periode_tahun, $pengeluaran->tim_id)) {
            return redirect()->route('keuangan.index', [
                'tim_id' => $pengeluaran->tim_id,
                'bulan' => $pengeluaran->periode_bulan,
                'tahun' => $pengeluaran->periode_tahun,
            ])->with('galat', 'Pengeluaran ini berada pada periode pembukuan yang telah ditutup. Silakan buka kembali periode untuk mengubah data.');
        }

        $daftarTim = Tim::where('status_tim', 'aktif')->with(['drone', 'kepalaTim', 'anggota.pengguna'])->orderBy('nama_tim')->get();
        $kategoriBiaya = PengeluaranOperasionalUnit::kategoriBiaya();

        return view('keuangan.form-pengeluaran', [
            'pengeluaran' => $pengeluaran,
            'daftarTim' => $daftarTim,
            'kategoriBiaya' => $kategoriBiaya,
            'kruPerTim' => $this->susunKruPerTim($daftarTim),
            'timId' => $pengeluaran->tim_id,
            'bulan' => $pengeluaran->periode_bulan,
            'tahun' => $pengeluaran->periode_tahun,
        ]);
    }

    public function updatePengeluaran(Request $request, PengeluaranOperasionalUnit $pengeluaran): RedirectResponse
    {
        $this->pastikanAksesAdmin();

        $data = $this->validasiPengeluaran($request);

        if (PenutupanPeriode::apakahTerkunci($pengeluaran->periode_bulan, $pengeluaran->periode_tahun, $pengeluaran->tim_id) ||
            PenutupanPeriode::apakahTerkunci((int) $data['periode_bulan'], (int) $data['periode_tahun'], (int) $data['tim_id'])) {
            return back()->withInput()->with('galat', 'Tidak dapat memperbarui pengeluaran pada periode pembukuan yang telah ditutup.');
        }

        $path = $pengeluaran->lampiran_nota;
        if ($request->hasFile('lampiran_nota')) {
            if ($path && Storage::disk('public')->exists($path)) {
                Storage::disk('public')->delete($path);
            }
            $path = $request->file('lampiran_nota')->store('lampiran/keuangan', 'public');
        }

        $payloadKantin = $this->olahPayloadKantin($request, $data);

        $pengeluaran->update([
            'tim_id' => $data['tim_id'],
            'periode_bulan' => $data['periode_bulan'],
            'periode_tahun' => $data['periode_tahun'],
            'tanggal_transaksi' => $data['tanggal_transaksi'],
            'kategori_biaya' => $data['kategori_biaya'],
            'keterangan' => $data['keterangan'],
            'nominal' => $data['nominal'],
            'nomor_bukti_pi' => $data['nomor_bukti_pi'] ?? null,
            'nama_vendor' => $data['nama_vendor'] ?? null,
            'bank_vendor' => $data['bank_vendor'] ?? null,
            'no_rekening_vendor' => $data['no_rekening_vendor'] ?? null,
            'atas_nama_vendor' => $data['atas_nama_vendor'] ?? null,
            'mode_pembebanan_kantin' => $payloadKantin['mode'],
            'target_personil_kantin' => $payloadKantin['target'],
            'lampiran_nota' => $path,
        ]);

        $this->aktivitas->catat(
            'Memperbarui Pengeluaran Unit',
            $pengeluaran,
            "Nominal: Rp " . number_format($pengeluaran->nominal, 0, ',', '.')
        );

        return redirect()->route('keuangan.index', [
            'tim_id' => $data['tim_id'],
            'bulan' => $data['periode_bulan'],
            'tahun' => $data['periode_tahun'],
        ])->with('sukses', 'Pengeluaran operasional unit berhasil diperbarui.');
    }

    public function destroyPengeluaran(PengeluaranOperasionalUnit $pengeluaran): RedirectResponse
    {
        $this->pastikanAksesAdmin();

        $timId = $pengeluaran->tim_id;
        $bulan = $pengeluaran->periode_bulan;
        $tahun = $pengeluaran->periode_tahun;

        if (PenutupanPeriode::apakahTerkunci($bulan, $tahun, $timId)) {
            return back()->with('galat', 'Tidak dapat menghapus pengeluaran pada periode pembukuan yang telah ditutup.');
        }

        if ($pengeluaran->lampiran_nota && Storage::disk('public')->exists($pengeluaran->lampiran_nota)) {
            Storage::disk('public')->delete($pengeluaran->lampiran_nota);
        }

        $pengeluaran->delete();

        $this->aktivitas->catat('Menghapus Pengeluaran Unit', null, "Keterangan: {$pengeluaran->keterangan}");

        return redirect()->route('keuangan.index', compact('timId', 'bulan', 'tahun'))
            ->with('sukses', 'Pengeluaran berhasil dihapus.');
    }

    public function createKasbon(Request $request): View|RedirectResponse
    {
        $this->pastikanAksesAdmin();

        $daftarTim = Tim::where('status_tim', 'aktif')->with(['drone', 'anggota'])->orderBy('nama_tim')->get();
        $timId = $request->input('tim_id', $daftarTim->first()?->id);
        $bulan = (int) $request->input('bulan', now()->month);
        $tahun = (int) $request->input('tahun', now()->year);

        if (PenutupanPeriode::apakahTerkunci($bulan, $tahun, $timId ? (int) $timId : null)) {
            return redirect()->route('keuangan.index', compact('timId', 'bulan', 'tahun'))
                ->with('galat', "Periode pembukuan bulan {$bulan}/{$tahun} telah ditutup (closing). Kasbon personil periode ini tetap terhitung dalam pembukuan, namun penambahan kasbon baru dilarang.");
        }

        return view('keuangan.form-kasbon', [
            'kasbon' => null,
            'daftarTim' => $daftarTim,
            'timId' => $timId,
            'bulan' => $bulan,
            'tahun' => $tahun,
        ]);
    }

    public function storeKasbon(Request $request): RedirectResponse
    {
        $this->pastikanAksesAdmin();

        $data = $request->validate([
            'tim_id' => ['required', 'exists:tim,id'],
            'periode_bulan' => ['required', 'integer', 'between:1,12'],
            'periode_tahun' => ['required', 'integer', 'min:2020', 'max:2035'],
            'tanggal_kasbon' => ['required', 'date'],
            'nama_personil' => ['required', 'string', 'max:150'],
            'peran_kru' => ['required', Rule::in(array_keys(KasbonPersonil::peranKru()))],
            'jenis_potongan' => ['nullable', Rule::in(array_keys(KasbonPersonil::jenisPotongan()))],
            'jumlah_kasbon' => ['required', 'numeric', 'min:1'],
            'keterangan' => ['nullable', 'string', 'max:255'],
            'status_lunas' => ['nullable', 'boolean'],
        ]);

        if (PenutupanPeriode::apakahTerkunci((int) $data['periode_bulan'], (int) $data['periode_tahun'], (int) $data['tim_id'])) {
            return back()->withInput()->with('galat', "Periode pembukuan bulan {$data['periode_bulan']}/{$data['periode_tahun']} telah ditutup (closing). Kasbon yang telah ada tetap terhitung dalam pembukuan, namun penambahan kasbon baru dilarang karena periode sudah ditutup.");
        }

        $kasbon = KasbonPersonil::create([
            'tim_id' => $data['tim_id'],
            'periode_bulan' => $data['periode_bulan'],
            'periode_tahun' => $data['periode_tahun'],
            'tanggal_kasbon' => $data['tanggal_kasbon'],
            'nama_personil' => $data['nama_personil'],
            'peran_kru' => $data['peran_kru'],
            'jenis_potongan' => $data['jenis_potongan'] ?? KasbonPersonil::POTONGAN_KASBON_CASH,
            'jumlah_kasbon' => $data['jumlah_kasbon'],
            'keterangan' => $data['keterangan'] ?? null,
            'status_lunas' => $request->boolean('status_lunas', false),
            'diinput_oleh' => Auth::id(),
        ]);

        $this->aktivitas->catat(
            'Mencatat Kasbon Personil',
            $kasbon,
            "{$kasbon->nama_personil} ({$kasbon->peran_kru}): Rp " . number_format($kasbon->jumlah_kasbon, 0, ',', '.')
        );

        return redirect()->route('keuangan.index', [
            'tim_id' => $data['tim_id'],
            'bulan' => $data['periode_bulan'],
            'tahun' => $data['periode_tahun'],
        ])->with('sukses', 'Kasbon personil berhasil dicatat.');
    }

    public function editKasbon(KasbonPersonil $kasbon): View|RedirectResponse
    {
        $this->pastikanAksesAdmin();

        if (PenutupanPeriode::apakahTerkunci($kasbon->periode_bulan, $kasbon->periode_tahun, $kasbon->tim_id)) {
            return redirect()->route('keuangan.index', [
                'tim_id' => $kasbon->tim_id,
                'bulan' => $kasbon->periode_bulan,
                'tahun' => $kasbon->periode_tahun,
            ])->with('galat', 'Kasbon ini berada pada periode pembukuan yang telah ditutup. Silakan buka kembali periode untuk mengubah data.');
        }

        $daftarTim = Tim::where('status_tim', 'aktif')->with('drone')->orderBy('nama_tim')->get();

        return view('keuangan.form-kasbon', [
            'kasbon' => $kasbon,
            'daftarTim' => $daftarTim,
            'timId' => $kasbon->tim_id,
            'bulan' => $kasbon->periode_bulan,
            'tahun' => $kasbon->periode_tahun,
        ]);
    }

    public function updateKasbon(Request $request, KasbonPersonil $kasbon): RedirectResponse
    {
        $this->pastikanAksesAdmin();

        $data = $request->validate([
            'tim_id' => ['required', 'exists:tim,id'],
            'periode_bulan' => ['required', 'integer', 'between:1,12'],
            'periode_tahun' => ['required', 'integer', 'min:2020', 'max:2035'],
            'tanggal_kasbon' => ['required', 'date'],
            'nama_personil' => ['required', 'string', 'max:150'],
            'peran_kru' => ['required', Rule::in(array_keys(KasbonPersonil::peranKru()))],
            'jenis_potongan' => ['nullable', Rule::in(array_keys(KasbonPersonil::jenisPotongan()))],
            'jumlah_kasbon' => ['required', 'numeric', 'min:1'],
            'keterangan' => ['nullable', 'string', 'max:255'],
            'status_lunas' => ['nullable', 'boolean'],
        ]);

        if (PenutupanPeriode::apakahTerkunci($kasbon->periode_bulan, $kasbon->periode_tahun, $kasbon->tim_id) ||
            PenutupanPeriode::apakahTerkunci((int) $data['periode_bulan'], (int) $data['periode_tahun'], (int) $data['tim_id'])) {
            return back()->withInput()->with('galat', 'Tidak dapat memperbarui kasbon pada periode pembukuan yang telah ditutup.');
        }

        $kasbon->update([
            'tim_id' => $data['tim_id'],
            'periode_bulan' => $data['periode_bulan'],
            'periode_tahun' => $data['periode_tahun'],
            'tanggal_kasbon' => $data['tanggal_kasbon'],
            'nama_personil' => $data['nama_personil'],
            'peran_kru' => $data['peran_kru'],
            'jenis_potongan' => $data['jenis_potongan'] ?? $kasbon->jenis_potongan ?? KasbonPersonil::POTONGAN_KASBON_CASH,
            'jumlah_kasbon' => $data['jumlah_kasbon'],
            'keterangan' => $data['keterangan'] ?? null,
            'status_lunas' => $request->boolean('status_lunas', false),
        ]);

        $this->aktivitas->catat(
            'Memperbarui Kasbon Personil',
            $kasbon,
            "{$kasbon->nama_personil}: Rp " . number_format($kasbon->jumlah_kasbon, 0, ',', '.')
        );

        return redirect()->route('keuangan.index', [
            'tim_id' => $data['tim_id'],
            'bulan' => $data['periode_bulan'],
            'tahun' => $data['periode_tahun'],
        ])->with('sukses', 'Kasbon personil berhasil diperbarui.');
    }

    public function toggleLunasKasbon(KasbonPersonil $kasbon): RedirectResponse
    {
        $this->pastikanAksesAdmin();

        if (PenutupanPeriode::apakahTerkunci($kasbon->periode_bulan, $kasbon->periode_tahun, $kasbon->tim_id)) {
            return back()->with('galat', 'Tidak dapat mengubah status kasbon pada periode pembukuan yang telah ditutup.');
        }

        $kasbon->status_lunas = ! $kasbon->status_lunas;
        $kasbon->save();

        $statusTeks = $kasbon->status_lunas ? 'Lunas / Terpotong Gaji' : 'Belum Terpotong';
        $this->aktivitas->catat('Ubah Status Kasbon', $kasbon, "Status kasbon {$kasbon->nama_personil} diubah menjadi {$statusTeks}");

        return back()->with('sukses', "Status kasbon personil {$kasbon->nama_personil} berhasil diubah: {$statusTeks}.");
    }

    public function destroyKasbon(KasbonPersonil $kasbon): RedirectResponse
    {
        $this->pastikanAksesAdmin();

        $timId = $kasbon->tim_id;
        $bulan = $kasbon->periode_bulan;
        $tahun = $kasbon->periode_tahun;

        if (PenutupanPeriode::apakahTerkunci($bulan, $tahun, $timId)) {
            return back()->with('galat', 'Tidak dapat menghapus kasbon pada periode pembukuan yang telah ditutup.');
        }

        $kasbon->delete();

        $this->aktivitas->catat('Menghapus Kasbon Personil', null, "Nama: {$kasbon->nama_personil}");

        return redirect()->route('keuangan.index', compact('timId', 'bulan', 'tahun'))
            ->with('sukses', 'Kasbon berhasil dihapus.');
    }

    public function tutupPeriode(Request $request): RedirectResponse
    {
        $this->pastikanAksesAdmin();

        $data = $request->validate([
            'tim_id' => ['nullable', 'exists:tim,id'],
            'periode_bulan' => ['required', 'integer', 'between:1,12'],
            'periode_tahun' => ['required', 'integer', 'min:2020', 'max:2035'],
            'catatan' => ['nullable', 'string', 'max:255'],
        ]);

        $timId = ! empty($data['tim_id']) ? (int) $data['tim_id'] : null;
        $bulan = (int) $data['periode_bulan'];
        $tahun = (int) $data['periode_tahun'];
        $eksporService = app(EksporExcelService::class);

        $ringkasanRollover = [];
        $penutupan = null;

        DB::transaction(function () use ($timId, $bulan, $tahun, $data, $eksporService, &$penutupan, &$ringkasanRollover) {
            $penutupan = PenutupanPeriode::updateOrCreate(
                [
                    'tim_id' => $timId,
                    'periode_bulan' => $bulan,
                    'periode_tahun' => $tahun,
                ],
                [
                    'status' => PenutupanPeriode::STATUS_TERKUNCI,
                    'ditutup_oleh' => Auth::id(),
                    'waktu_tutup' => Carbon::now(),
                    'catatan' => $data['catatan'] ?? 'Penutupan periode pembukuan bulanan unit.',
                ]
            );

            $targetTims = $timId
                ? Tim::where('id', $timId)->get()
                : Tim::where('status_tim', Tim::STATUS_AKTIF)->get();

            foreach ($targetTims as $timItem) {
                $catatanTim = $this->prosesRolloverPenutupanTim($timItem, $bulan, $tahun, $penutupan, $eksporService);
                if ($catatanTim !== null) {
                    $ringkasanRollover[] = $catatanTim;
                }
            }
        });

        $infoRollover = $ringkasanRollover !== [] ? ' Roll-over otomatis: ' . implode(' | ', $ringkasanRollover) : '';

        $this->aktivitas->catat(
            'Tutup Periode Pembukuan',
            $penutupan,
            "Periode {$bulan}/{$tahun} berhasil ditutup dan dikunci.{$infoRollover}"
        );

        return redirect()->route('keuangan.index', [
            'tim_id' => $timId,
            'bulan' => $bulan,
            'tahun' => $tahun,
        ])->with('sukses', "Periode pembukuan bulan {$bulan}/{$tahun} telah resmi ditutup (closing). Kasbon dan pengeluaran tetap masuk dalam pembukuan, penambahan data baru dikunci.{$infoRollover}");
    }

    public function bukaPeriode(Request $request): RedirectResponse
    {
        $this->pastikanAksesAdmin();

        $data = $request->validate([
            'tim_id' => ['nullable', 'exists:tim,id'],
            'periode_bulan' => ['required', 'integer', 'between:1,12'],
            'periode_tahun' => ['required', 'integer', 'min:2020', 'max:2035'],
            'alasan_buka' => ['required', 'string', 'min:5', 'max:255'],
        ]);

        $timId = ! empty($data['tim_id']) ? (int) $data['tim_id'] : null;
        $bulan = (int) $data['periode_bulan'];
        $tahun = (int) $data['periode_tahun'];

        $daftarPenutupan = PenutupanPeriode::where('periode_bulan', $bulan)
            ->where('periode_tahun', $tahun)
            ->when($timId, function ($q) use ($timId) {
                $q->where(function ($sub) use ($timId) {
                    $sub->where('tim_id', $timId)->orWhereNull('tim_id');
                });
            })
            ->get();

        DB::transaction(function () use ($daftarPenutupan, $data) {
            foreach ($daftarPenutupan as $penutupan) {
                if ($penutupan->tim_id && $penutupan->hutang_modal_awal !== null) {
                    Tim::where('id', $penutupan->tim_id)->update([
                        'hutang_modal_awal' => (float) $penutupan->hutang_modal_awal,
                    ]);
                }

                // Bersihkan entri carry-over otomatis yang pernah dibuat saat penutupan ini
                KasbonPersonil::where('sumber_rollover_id', $penutupan->id)->delete();

                $penutupan->update([
                    'status' => PenutupanPeriode::STATUS_TERBUKA,
                    'dibuka_oleh' => Auth::id(),
                    'waktu_buka' => Carbon::now(),
                    'alasan_buka' => $data['alasan_buka'],
                ]);
            }
        });

        if ($daftarPenutupan->isNotEmpty()) {
            $this->aktivitas->catat(
                'Buka Kembali Periode Pembukuan',
                $daftarPenutupan->first(),
                "Periode {$bulan}/{$tahun} dibuka kembali (saldo roll-over ikut dikembalikan). Alasan: {$data['alasan_buka']}"
            );
        }

        return redirect()->route('keuangan.index', [
            'tim_id' => $timId,
            'bulan' => $bulan,
            'tahun' => $tahun,
        ])->with('sukses', "Periode pembukuan bulan {$bulan}/{$tahun} berhasil dibuka kembali beserta pengembalian saldo roll-over periode tersebut.");
    }

    /**
     * Menghitung dan memindahkan otomatis sisa Hutang Modal serta defisit gaji kru (Min Hasil)
     * ke periode bulan berikutnya saat admin menutup periode.
     */
    private function prosesRolloverPenutupanTim(
        Tim $timItem,
        int $bulan,
        int $tahun,
        PenutupanPeriode $penutupanUtama,
        EksporExcelService $eksporService
    ): ?string {
        $d = $eksporService->siapkanDataRekapitulasi($bulan, $tahun, null, $timItem->id);
        $hutangAwal = (float) ($d['hutangModalAwal'] ?? 0);
        $bayarHutang = (float) ($d['bayarHutangModal'] ?? 0);
        $hutangAkhir = (float) ($d['hutangModalAkhir'] ?? 0);

        $penutupanTim = ((int) $penutupanUtama->tim_id === (int) $timItem->id)
            ? $penutupanUtama
            : PenutupanPeriode::updateOrCreate(
                [
                    'tim_id' => $timItem->id,
                    'periode_bulan' => $bulan,
                    'periode_tahun' => $tahun,
                ],
                [
                    'status' => PenutupanPeriode::STATUS_TERKUNCI,
                    'ditutup_oleh' => Auth::id(),
                    'waktu_tutup' => Carbon::now(),
                    'catatan' => $penutupanUtama->catatan,
                ]
            );

        // Hapus dulu tagihan roll-over lama dari penutupan ini agar idempotent bila ditutup ulang
        KasbonPersonil::where('sumber_rollover_id', $penutupanTim->id)->delete();

        if ($hutangAwal > 0) {
            $timItem->update(['hutang_modal_awal' => $hutangAkhir]);
        }

        $nextPeriod = Carbon::create($tahun, $bulan, 1)->addMonth();
        $nextBulan = (int) $nextPeriod->month;
        $nextTahun = (int) $nextPeriod->year;
        $jumlahDefisitKru = 0;
        $totalDefisitNominal = 0.0;

        foreach ($d['daftarSlipKru'] ?? [] as $slip) {
            $gajiBersih = (float) ($slip['gaji_bersih'] ?? 0);
            if ($gajiBersih >= -0.005) {
                continue;
            }
            $jabatan = strtoupper((string) ($slip['jabatan'] ?? ''));
            $peranKru = match (true) {
                str_contains($jabatan, 'CO-PILOT') || str_contains($jabatan, 'COPILOT') => KasbonPersonil::CO_PILOT,
                str_contains($jabatan, 'PILOT') => KasbonPersonil::PILOT,
                str_contains($jabatan, 'KETEK') => KasbonPersonil::PENGURUS_KETEK,
                str_contains($jabatan, 'HELPER') => KasbonPersonil::HELPER,
                default => KasbonPersonil::LAINNYA,
            };
            $nominalDefisit = round(abs($gajiBersih), 2);
            KasbonPersonil::create([
                'tim_id' => $timItem->id,
                'nama_personil' => $slip['nama'],
                'peran_kru' => $peranKru,
                'jenis_potongan' => KasbonPersonil::POTONGAN_MIN_HASIL_BULAN_LALU,
                'tanggal_kasbon' => $nextPeriod->toDateString(),
                'periode_bulan' => $nextBulan,
                'periode_tahun' => $nextTahun,
                'jumlah_kasbon' => $nominalDefisit,
                'keterangan' => "Auto roll-over defisit gaji {$bulan}/{$tahun}",
                'status_lunas' => false,
                'sumber_rollover_id' => $penutupanTim->id,
                'diinput_oleh' => Auth::id(),
            ]);
            $jumlahDefisitKru++;
            $totalDefisitNominal += $nominalDefisit;
        }

        $bagianCatatan = [];
        if ($hutangAwal > 0) {
            $bagianCatatan[] = 'Hutang Modal ' . number_format($hutangAwal, 0, ',', '.') . ' -> ' . number_format($hutangAkhir, 0, ',', '.');
        }
        if ($jumlahDefisitKru > 0) {
            $bagianCatatan[] = "{$jumlahDefisitKru} defisit kru (" . number_format($totalDefisitNominal, 0, ',', '.') . ") -> {$nextBulan}/{$nextTahun}";
        }

        $ringkas = $bagianCatatan !== [] ? ($timItem->nama_tim . ': ' . implode(', ', $bagianCatatan)) : null;

        $penutupanTim->update([
            'hutang_modal_awal' => $hutangAwal,
            'bayar_hutang_modal' => $bayarHutang,
            'hutang_modal_akhir' => $hutangAkhir,
            'catatan_rollover' => $ringkas,
        ]);

        return $ringkas;
    }

    private function validasiPengeluaran(Request $request): array
    {
        return $request->validate([
            'tim_id' => ['required', 'exists:tim,id'],
            'periode_bulan' => ['required', 'integer', 'between:1,12'],
            'periode_tahun' => ['required', 'integer', 'min:2020', 'max:2035'],
            'tanggal_transaksi' => ['required', 'date'],
            'kategori_biaya' => ['required', Rule::in(array_keys(PengeluaranOperasionalUnit::kategoriBiaya()))],
            'keterangan' => ['required', 'string', 'max:255'],
            'nominal' => ['required', 'numeric', 'min:1'],
            'nomor_bukti_pi' => ['nullable', 'string', 'max:100'],
            'nama_vendor' => ['nullable', 'string', 'max:120'],
            'bank_vendor' => ['nullable', 'string', 'max:80'],
            'no_rekening_vendor' => ['nullable', 'string', 'max:60'],
            'atas_nama_vendor' => ['nullable', 'string', 'max:120'],
            'mode_pembebanan_kantin' => ['nullable', Rule::in(array_keys(PengeluaranOperasionalUnit::modePembebananKantin()))],
            'target_personil_kantin' => ['nullable', 'array'],
            'target_personil_kantin.*' => ['nullable', 'string', 'max:120'],
            'target_personil_kantin_tambahan' => ['nullable', 'string', 'max:255'],
            'lampiran_nota' => ['nullable', 'file', 'mimes:jpg,jpeg,png,pdf', 'max:5120'],
        ]);
    }

    /**
     * Normalisasi mode pembebanan (patungan vs perorangan) dan daftar nama kru peserta bon kantin.
     *
     * @return array{mode: ?string, target: ?array<int, string>}
     */
    private function olahPayloadKantin(Request $request, array $data): array
    {
        if ($data['kategori_biaya'] !== PengeluaranOperasionalUnit::RANSUM_KANTIN) {
            return ['mode' => null, 'target' => null];
        }

        $mode = $data['mode_pembebanan_kantin'] ?? PengeluaranOperasionalUnit::MODE_KANTIN_PATUNGAN;
        $target = collect($data['target_personil_kantin'] ?? []);

        if (! empty($data['target_personil_kantin_tambahan'])) {
            $tambahan = collect(explode(',', (string) $data['target_personil_kantin_tambahan']))
                ->map(fn ($s) => trim($s));
            $target = $target->merge($tambahan);
        }

        $bersih = $target
            ->map(fn ($nama) => trim((string) $nama))
            ->filter()
            ->unique()
            ->values()
            ->all();

        if ($mode === PengeluaranOperasionalUnit::MODE_KANTIN_PERORANGAN && count($bersih) > 1) {
            $bersih = [$bersih[0]];
        }

        return [
            'mode' => $mode,
            'target' => $bersih !== [] ? $bersih : null,
        ];
    }

    /**
     * Daftar nama kru per tim untuk pemilihan peserta patungan/perorangan bon kantin.
     *
     * @param  \Illuminate\Support\Collection<int, Tim>  $daftarTim
     * @return array<int, array<int, array{nama: string, label: string}>>
     */
    private function susunKruPerTim($daftarTim): array
    {
        $hasil = [];
        foreach ($daftarTim as $t) {
            $kru = [];
            if ($t->kepalaTim) {
                $kru[] = [
                    'nama' => $t->kepalaTim->nama_lengkap,
                    'label' => $t->kepalaTim->nama_lengkap . ' (Pilot)',
                ];
            }
            foreach ($t->anggota as $anggota) {
                $namaAnggota = trim((string) ($anggota->pengguna?->nama_lengkap ?: $anggota->nama_anggota));
                if ($namaAnggota !== '' && ! collect($kru)->contains(fn ($item) => strcasecmp($item['nama'], $namaAnggota) === 0)) {
                    $jabLabel = \App\Models\AnggotaTim::jabatanTim()[$anggota->jabatan_tim] ?? $anggota->jabatan_tim;
                    $kru[] = [
                        'nama' => $namaAnggota,
                        'label' => $namaAnggota . ' (' . $jabLabel . ')',
                    ];
                }
            }
            $hasil[$t->id] = $kru;
        }

        return $hasil;
    }

    private function pastikanAksesAdmin(): void
    {
        $pengguna = Auth::user();
        if (! $pengguna || (! $pengguna->adalahAdmin() && ! $pengguna->punyaPeran(\App\Models\Peran::ATASAN))) {
            abort(403, 'Hanya Admin atau Atasan yang berwenang mengelola keuangan dan bon unit operasional.');
        }
    }
}
