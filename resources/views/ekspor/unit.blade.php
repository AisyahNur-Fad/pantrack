@extends('layouts.app')

@section('judul', 'Unit ' . ($timTerpilih->drone?->nomor_drone ?? '-') . ' — ' . $periodeModel->labelNama())

@section('konten')
    @php
        $namaPeriode = $periodeModel->labelNama();
        $adaTiketSiap = $jumlahSiapEkspor > 0;
        $syaratKeuanganLengkap = $adaTiketSiap && $isPeriodeTerkunci;
    @endphp

    {{-- Breadcrumb Navigasi Piramid 3 Level --}}
    <div class="flex flex-wrap items-center justify-between gap-3 mb-4">
        <nav class="flex items-center gap-2 text-xs font-semibold text-slate-500 flex-wrap" aria-label="Breadcrumb">
            <a href="{{ route('ekspor.index') }}" class="hover:text-emerald-700">Laporan Operasional</a>
            <span>/</span>
            <a href="{{ route('ekspor.periode.show', $periodeModel) }}" class="hover:text-emerald-700">{{ $namaPeriode }}</a>
            <span>/</span>
            <span class="text-slate-900 font-bold">Unit {{ $timTerpilih->drone?->nomor_drone ?? '-' }} &middot; {{ $timTerpilih->nama_tim }}</span>
        </nav>

        <a href="{{ route('ekspor.periode.show', $periodeModel) }}" class="tombol tombol--garis tombol--kecil">
            <i class="bi bi-arrow-left"></i> Kembali ke Rekap Unit
        </a>
    </div>

    <x-halaman-kepala
        :judul="'Unit ' . ($timTerpilih->drone?->nomor_drone ?? '-') . ' · ' . $timTerpilih->nama_tim"
        :deskripsi="'Pilot: ' . ($timTerpilih->kepalaTim?->nama_lengkap ?? '-') . ' · Distrik: ' . ($timTerpilih->distrik?->nama_distrik ?? '-') . ' · ' . $namaPeriode"
        ikon="bi-file-earmark-bar-graph">
        <div class="flex flex-wrap items-center gap-2">
            @if ($isPeriodeTerkunci)
                <span class="lencana lencana--hijau" style="padding: 8px 12px;"><i class="bi bi-lock-fill"></i> Closing (CLOSED)</span>
            @else
                <span class="lencana lencana--kuning" style="padding: 8px 12px;"><i class="bi bi-unlock"></i> Belum Closing (OPEN)</span>
                <a href="{{ route('keuangan.index', ['tim_id' => $timTerpilih->id, 'bulan' => $bulan, 'tahun' => $tahun]) }}" class="tombol tombol--garis tombol--kecil">
                    <i class="bi bi-wallet2"></i> Closing Unit di Keuangan
                </a>
            @endif
        </div>
    </x-halaman-kepala>

    {{-- 4 KPI Unit Pada Periode Ini --}}
    <div class="kpi-grid--4 mb-4">
        <div class="kartu-kpi kartu-kpi--hijau">
            <div class="kartu-kpi__label">Realisasi Disetujui</div>
            <div class="kartu-kpi__nilai" style="font-size: 18px;">{{ number_format($totalLuasSiapEkspor, 2, ',', '.') }} <small>Ha</small></div>
        </div>
        <div class="kartu-kpi kartu-kpi--biru">
            <div class="kartu-kpi__label">Tiket SPK Disetujui</div>
            <div class="kartu-kpi__nilai" style="font-size: 18px;">{{ number_format($jumlahSiapEkspor, 0, ',', '.') }} <small>Tiket</small></div>
        </div>
        <div class="kartu-kpi kartu-kpi--kuning">
            <div class="kartu-kpi__label">Konsumsi BBM Unit</div>
            <div class="kartu-kpi__nilai" style="font-size: 18px;">{{ number_format($totalBbmLiter, 1, ',', '.') }} <small>L</small></div>
        </div>
        <div class="kartu-kpi kartu-kpi--aksen">
            <div class="kartu-kpi__label">Kas Operasional</div>
            <div class="kartu-kpi__nilai" style="font-size: 18px;"><small class="admin-kpi-kartu__prefix">Rp</small>{{ number_format($totalPengeluaranOps, 0, ',', '.') }}</div>
        </div>
    </div>

    {{-- 2 Jalur Berdampingan: Laporan Keuangan Bulanan Resmi & Cek Lampiran Kapan Pun --}}
    <div class="grid grid-cols-1 lg:grid-cols-2 gap-4 mb-4">
        <div class="kartu {{ $syaratKeuanganLengkap ? '' : 'kartu--terkunci' }}">
            <div class="kartu__kepala {{ $syaratKeuanganLengkap ? 'kartu__kepala--emerald' : 'kartu__kepala--abu' }} flex justify-between items-center flex-wrap gap-2" style="padding: 14px 18px;">
                <div>
                    <h3 class="kartu__judul">
                        <i class="bi {{ $syaratKeuanganLengkap ? 'bi-calendar2-check teks-utama' : 'bi-lock-fill text-slate-500' }}"></i>
                        Laporan Keuangan Bulanan Resmi
                    </h3>
                    <p class="teks-pudar teks-sangat-kecil mb-0 mt-0.5">
                        Siklus penuh <strong>{{ $namaPeriode }}</strong> &bull; Alur: ① Closing → ② Terbitkan → ③ Ajukan ke Atasan
                    </p>
                </div>
                @if (! $syaratKeuanganLengkap)
                    <span class="lencana lencana--abu" title="Selesaikan syarat di bawah untuk membuka fitur ini">
                        <i class="bi bi-lock-fill"></i> Terkunci
                    </span>
                @endif
            </div>
            <div class="kartu__badan" style="padding: 16px 18px;">
                @if (! $syaratKeuanganLengkap)
                    <div class="mb-3 p-3 rounded-xl border border-slate-200 bg-white/80 text-xs text-slate-600 space-y-1.5">
                        <div class="font-semibold text-slate-700">Syarat penerbitan belum terpenuhi:</div>
                        <div class="flex items-center justify-between gap-2 flex-wrap">
                            <span>
                                <i class="bi {{ $adaTiketSiap ? 'bi-check-circle-fill text-emerald-600' : 'bi-circle text-slate-400' }}"></i>
                                Ada tiket realisasi disetujui ({{ $jumlahSiapEkspor }} tiket)
                            </span>
                            @if (! $adaTiketSiap)
                                <a href="{{ route('realisasi.index', ['tim_id' => $timTerpilih->id, 'bulan' => $bulan, 'tahun' => $tahun]) }}" class="font-semibold text-emerald-700 hover:underline">Cek Realisasi →</a>
                            @endif
                        </div>
                        <div class="flex items-center justify-between gap-2 flex-wrap">
                            <span>
                                <i class="bi {{ $isPeriodeTerkunci ? 'bi-check-circle-fill text-emerald-600' : 'bi-lock text-slate-400' }}"></i>
                                Periode keuangan sudah Closing (CLOSED)
                            </span>
                            @if (! $isPeriodeTerkunci)
                                <a href="{{ route('ekspor.periode.show', $periodeModel) }}" class="font-semibold text-emerald-700 hover:underline">Tutup di Detail Periode →</a>
                            @endif
                        </div>
                    </div>
                @endif

                <form method="POST" action="{{ route('ekspor.proses') }}" id="form-ekspor">
                    @csrf
                    <input type="hidden" name="tim_id" value="{{ $timTerpilih->id }}">
                    <input type="hidden" name="bulan" value="{{ $bulan }}">
                    <input type="hidden" name="tahun" value="{{ $tahun }}">
                    <input type="hidden" name="tampilkan_harga" value="1">

                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                        <button type="submit"
                                name="format"
                                value="excel"
                                class="tombol {{ $syaratKeuanganLengkap ? 'tombol--utama' : 'tombol--pudar' }} w-full"
                                @disabled(! $syaratKeuanganLengkap)>
                            <i class="bi {{ $syaratKeuanganLengkap ? 'bi-file-earmark-excel' : 'bi-lock' }} mr-1"></i> Terbitkan Buku Besar (.xlsx)
                        </button>
                        <button type="submit"
                                name="format"
                                value="pdf"
                                class="tombol {{ $syaratKeuanganLengkap ? 'tombol--garis teks-bahaya' : 'tombol--pudar' }} w-full"
                                style="{{ $syaratKeuanganLengkap ? 'border-color: #ef4444;' : '' }}"
                                @disabled(! $syaratKeuanganLengkap)>
                            <i class="bi {{ $syaratKeuanganLengkap ? 'bi-file-earmark-pdf' : 'bi-lock' }} mr-1"></i> Terbitkan PDF BAP (.pdf)
                        </button>
                    </div>
                </form>
            </div>
        </div>

        <div class="kartu">
            <div class="kartu__kepala kartu__kepala--blue flex justify-between items-center flex-wrap gap-2" style="padding: 14px 18px;">
                <div>
                    <h3 class="kartu__judul"><i class="bi bi-clipboard2-check text-sky-600"></i> Cek Lampiran Realisasi Kapan Pun (Tanpa Harga)</h3>
                    <p class="teks-pudar teks-sangat-kecil mb-0 mt-0.5">
                        Pantau progres petak &amp; Ha harian/mingguan tanpa memengaruhi arsip keuangan bulanan.
                    </p>
                </div>
                <a href="{{ route('lampiran.cek', ['tim_id' => $timTerpilih->id, 'bulan' => $bulan, 'tahun' => $tahun]) }}" class="tombol tombol--garis tombol--kecil">
                    <i class="bi bi-eye mr-1"></i> Lihat di Web
                </a>
            </div>
            <div class="kartu__badan" style="padding: 16px 18px;">
                <form method="GET" action="{{ route('lampiran.cek.unduh') }}" class="flex flex-wrap items-end gap-2">
                    <input type="hidden" name="tim_id" value="{{ $timTerpilih->id }}">
                    <input type="hidden" name="bulan" value="{{ $bulan }}">
                    <input type="hidden" name="tahun" value="{{ $tahun }}">
                    <div style="flex: 1; min-width: 130px;">
                        <label for="cek_tgl_mulai" class="teks-sangat-kecil teks-pudar block mb-1">Dari Tanggal</label>
                        <input type="date" id="cek_tgl_mulai" name="tanggal_mulai" value="{{ $tanggalMulai }}" class="masukan" style="padding: 7px 10px;">
                    </div>
                    <div style="flex: 1; min-width: 130px;">
                        <label for="cek_tgl_selesai" class="teks-sangat-kecil teks-pudar block mb-1">Sampai Tanggal</label>
                        <input type="date" id="cek_tgl_selesai" name="tanggal_selesai" value="{{ $tanggalSelesai }}" class="masukan" style="padding: 7px 10px;">
                    </div>
                    <div class="flex gap-2">
                        <button type="submit" name="format" value="excel" class="tombol tombol--utama tombol--kecil" style="background: #0284c7; border-color: #0284c7;">
                            <i class="bi bi-file-earmark-excel mr-1"></i> Excel
                        </button>
                        <button type="submit" name="format" value="pdf" class="tombol tombol--garis teks-bahaya tombol--kecil">
                            <i class="bi bi-file-earmark-pdf mr-1"></i> PDF
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    {{-- Riwayat Arsip Dokumen Unit Pada Periode Ini --}}
    <div class="kartu">
        <div class="kartu__kepala kartu__kepala--indigo flex justify-between items-center flex-wrap gap-2">
            <div>
                <h3 class="kartu__judul"><i class="bi bi-clock-history" style="color: #4f46e5;"></i> Riwayat Arsip Dokumen Unit ({{ $namaPeriode }})</h3>
                <p class="teks-pudar teks-kecil mb-0 mt-0.5">Arsip keuangan bulanan unit ini yang telah diterbitkan.</p>
            </div>
            <span class="lencana lencana--netral">{{ $riwayatEkspor->total() }} Arsip</span>
        </div>

        <div class="tabel-bungkus">
            <table class="tabel">
                <thead>
                    <tr>
                        <th>Nama Berkas</th>
                        <th>Penerbit &amp; Waktu</th>
                        <th>Status Atasan</th>
                        <th class="aksi">Aksi &amp; Unduh</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($riwayatEkspor as $r)
                        @php
                            $st = $r->status_persetujuan ?? \App\Models\EksporLaporan::STATUS_DRAFT;
                            $stKelas = match ($st) {
                                'disetujui' => 'lencana--hijau',
                                'menunggu_persetujuan' => 'lencana--kuning',
                                'perlu_revisi' => 'lencana--merah',
                                default => 'lencana--netral',
                            };
                        @endphp
                        <tr>
                            <td>
                                <div class="flex items-center gap-2">
                                    <i class="bi {{ str_ends_with(strtolower($r->nama_berkas), '.pdf') ? 'bi-file-earmark-pdf teks-bahaya' : 'bi-file-earmark-excel teks-sukses' }}"></i>
                                    <span class="teks-kecil font-semibold text-slate-800" style="word-break: break-word;">{{ $r->nama_berkas }}</span>
                                </div>
                                <small class="teks-pudar">{{ number_format($r->jumlah_baris, 0, ',', '.') }} baris data</small>
                            </td>
                            <td>
                                <div class="teks-kecil text-slate-800">{{ $r->pengekspor?->nama_lengkap ?? '—' }}</div>
                                <small class="teks-pudar">{{ $r->waktu_ekspor ? $r->waktu_ekspor->translatedFormat('d M Y, H:i') : '-' }} WIB</small>
                            </td>
                            <td>
                                <span class="lencana {{ $stKelas }}">{{ $r->label_status_persetujuan }}</span>
                                @if ($r->catatan_atasan)
                                    <div class="teks-sangat-kecil teks-bahaya mt-1">{{ $r->catatan_atasan }}</div>
                                @endif
                            </td>
                            <td class="aksi">
                                <div class="inline-flex gap-1 flex-wrap justify-end">
                                    @if (in_array($st, ['draft', 'perlu_revisi'], true))
                                        <form method="POST" action="{{ route('ekspor.ajukan', $r) }}">
                                            @csrf
                                            <button type="submit"
                                                    class="tombol {{ $isPeriodeTerkunci ? 'tombol--utama' : 'tombol--pudar' }} tombol--kecil"
                                                    @disabled(! $isPeriodeTerkunci)>
                                                <i class="bi bi-send mr-1"></i> Ajukan
                                            </button>
                                        </form>
                                    @endif
                                    <a href="{{ route('ekspor.unduh', $r) }}" class="tombol tombol--garis tombol--kecil" title="Unduh Excel (.xlsx)">
                                        <i class="bi bi-file-earmark-excel teks-sukses"></i> Excel
                                    </a>
                                    <a href="{{ route('ekspor.unduh-pdf', $r) }}" class="tombol tombol--garis tombol--kecil" title="Unduh PDF (.pdf)">
                                        <i class="bi bi-file-earmark-pdf teks-bahaya"></i> PDF
                                    </a>
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="4">
                                <x-kosong ikon="bi-file-earmark-bar-graph" judul="Belum Ada Arsip Unit Pada Periode Ini">
                                    Setelah syarat Closing &amp; Tiket Disetujui lengkap, klik tombol Terbitkan di atas untuk membuat arsip.
                                </x-kosong>
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        @if ($riwayatEkspor->hasPages())
            <div class="kartu__kaki">
                {{ $riwayatEkspor->links() }}
            </div>
        @endif
    </div>
@endsection
