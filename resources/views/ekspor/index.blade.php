@extends('layouts.app')

@section('judul', 'Laporan Operasional Unit Drone')

@section('konten')
    @php
        $namaPeriode = Carbon\Carbon::create(2026, $bulan, 1)->translatedFormat('F') . ' ' . $tahun;
    @endphp

    <x-halaman-kepala
        judul="Laporan Operasional Unit Drone"
        deskripsi="Terbitkan laporan keuangan bulanan resmi (8-Sheet &amp; BAP PDF) atau pantau lampiran kerja lapangan kapan pun."
        ikon="bi-file-earmark-bar-graph">
    </x-halaman-kepala>

    {{-- 1. Bar Filter & Strip Identitas Unit (Ringkas Menyatu) --}}
    <div class="kartu mb-4">
        <div class="kartu__badan" style="padding: 16px 20px;">
            <form method="GET" action="{{ route('ekspor.index') }}" class="grid-form items-end mb-3" id="form-filter">
                <input type="hidden" name="status_arsip" value="{{ $statusArsip }}">
                <x-field label="Unit Drone Operasional" for="tim_id" :wajib="true">
                    <select id="tim_id" name="tim_id" class="masukan" onchange="this.form.submit()">
                        @foreach ($daftarTim as $t)
                            <option value="{{ $t->id }}" @selected((string) $timId === (string) $t->id)>
                                Unit {{ $t->drone?->nomor_drone ?? '-' }} &bull; {{ $t->nama_tim }} ({{ $t->kepalaTim?->nama_lengkap ?? '-' }})
                            </option>
                        @endforeach
                    </select>
                </x-field>

                <x-field label="Bulan" for="bulan">
                    <select id="bulan" name="bulan" class="masukan" onchange="this.form.submit()">
                        @for ($m = 1; $m <= 12; $m++)
                            <option value="{{ $m }}" @selected($bulan === $m)>
                                {{ Carbon\Carbon::create(2026, $m, 1)->translatedFormat('F') }}
                            </option>
                        @endfor
                    </select>
                </x-field>

                <x-field label="Tahun" for="tahun">
                    <select id="tahun" name="tahun" class="masukan" onchange="this.form.submit()">
                        @for ($y = now()->year - 1; $y <= now()->year + 1; $y++)
                            <option value="{{ $y }}" @selected($tahun === $y)>{{ $y }}</option>
                        @endfor
                    </select>
                </x-field>
            </form>

            @if ($timTerpilih)
                <div class="flex justify-between items-center flex-wrap gap-2 pt-3" style="border-top: 1px dashed #cbd5e1;">
                    <div class="flex items-center gap-2 flex-wrap text-xs text-slate-700">
                        <span class="font-bold text-emerald-800"><i class="bi bi-cpu-fill me-1"></i> Unit {{ $timTerpilih->drone?->nomor_drone ?? '-' }}</span>
                        <span>&bull; Pilot: <strong>{{ $timTerpilih->kepalaTim?->nama_lengkap ?? '-' }}</strong></span>
                        <span>&bull; Distrik: <strong>{{ $timTerpilih->distrik?->kode_distrik ?? '-' }}</strong></span>
                        <span>&bull; Investor: <strong>{{ number_format($timTerpilih->persentase_investor ?? 15, 0) }}%</strong></span>
                    </div>
                    <div class="flex items-center gap-2 flex-wrap">
                        @if ($jumlahSiapEkspor > 0)
                            <span class="lencana lencana--hijau"><i class="bi bi-patch-check-fill me-1"></i> Data Siap ({{ $jumlahSiapEkspor }} Tiket)</span>
                        @else
                            <span class="lencana lencana--kuning"><i class="bi bi-exclamation-circle me-1"></i> Belum Ada Tiket Disetujui</span>
                        @endif

                        @if ($isPeriodeTerkunci)
                            <span class="lencana lencana--hijau"><i class="bi bi-lock-fill me-1"></i> Closing (CLOSED)</span>
                        @else
                            <span class="lencana lencana--kuning"><i class="bi bi-unlock me-1"></i> Belum Closing (OPEN)</span>
                            <a href="{{ route('keuangan.index', ['tim_id' => $timTerpilih->id, 'bulan' => $bulan, 'tahun' => $tahun]) }}" class="tombol tombol--garis tombol--kecil">
                                <i class="bi bi-wallet2 me-1"></i> Tutup Periode
                            </a>
                        @endif
                    </div>
                </div>
            @endif
        </div>
    </div>

    {{-- 2. Empat Ringkasan Kinerja Unit (1 Baris Padat) --}}
    <div class="kpi-grid--4 mb-4">
        <div class="kartu-kpi kartu-kpi--hijau" style="padding: 14px 16px;">
            <div class="kartu-kpi__label">Realisasi Disetujui</div>
            <div class="kartu-kpi__nilai" style="font-size: 18px;">{{ number_format($totalLuasSiapEkspor, 2, ',', '.') }} <small>Ha</small></div>
        </div>
        <div class="kartu-kpi kartu-kpi--biru" style="padding: 14px 16px;">
            <div class="kartu-kpi__label">Tiket SPK Disetujui</div>
            <div class="kartu-kpi__nilai" style="font-size: 18px;">{{ number_format($jumlahSiapEkspor, 0, ',', '.') }} <small>Tiket</small></div>
        </div>
        <div class="kartu-kpi kartu-kpi--kuning" style="padding: 14px 16px;">
            <div class="kartu-kpi__label">Konsumsi BBM Unit</div>
            <div class="kartu-kpi__nilai" style="font-size: 18px;">{{ number_format($totalBbmLiter, 1, ',', '.') }} <small>L</small></div>
        </div>
        <div class="kartu-kpi kartu-kpi--aksen" style="padding: 14px 16px;">
            <div class="kartu-kpi__label">Kas Operasional</div>
            <div class="kartu-kpi__nilai" style="font-size: 18px;">Rp {{ number_format($totalPengeluaranOps, 0, ',', '.') }}</div>
        </div>
    </div>

    {{-- 3. Dua Jalur Berdampingan: Kiri (Keuangan Bulanan) & Kanan (Cek Lampiran Kapan Pun) --}}
    <div class="grid grid-cols-1 lg:grid-cols-2 gap-4 mb-4">
        {{-- Kolom Kiri: Terbitkan Keuangan Bulanan Resmi --}}
        @php
            $adaTiketSiap = $jumlahSiapEkspor > 0;
            $syaratKeuanganLengkap = $adaTiketSiap && $isPeriodeTerkunci;
        @endphp
        <div class="kartu {{ $syaratKeuanganLengkap ? '' : 'kartu--terkunci' }}">
            <div class="kartu__kepala {{ $syaratKeuanganLengkap ? 'kartu__kepala--emerald' : 'kartu__kepala--abu' }} flex justify-between items-center flex-wrap gap-2" style="padding: 14px 18px;">
                <div>
                    <h3 class="kartu__judul">
                        <i class="bi {{ $syaratKeuanganLengkap ? 'bi-calendar2-check teks-utama' : 'bi-lock-fill text-slate-500' }}"></i>
                        Laporan Keuangan Bulanan Resmi
                    </h3>
                    <p class="teks-pudar teks-sangat-kecil mb-0 mt-0.5">
                        Siklus penuh <strong>{{ $namaPeriode }}</strong> &bull; Alur: ① Closing Keuangan → ② Terbitkan → ③ Ajukan ke Atasan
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
                                <a href="{{ route('realisasi.index', ['tim_id' => $timTerpilih?->id, 'bulan' => $bulan, 'tahun' => $tahun]) }}" class="font-semibold text-emerald-700 hover:underline">Cek Realisasi →</a>
                            @endif
                        </div>
                        <div class="flex items-center justify-between gap-2 flex-wrap">
                            <span>
                                <i class="bi {{ $isPeriodeTerkunci ? 'bi-check-circle-fill text-emerald-600' : 'bi-lock text-slate-400' }}"></i>
                                Periode keuangan sudah Closing (CLOSED)
                            </span>
                            @if (! $isPeriodeTerkunci && $timTerpilih)
                                <a href="{{ route('keuangan.index', ['tim_id' => $timTerpilih->id, 'bulan' => $bulan, 'tahun' => $tahun]) }}" class="font-semibold text-emerald-700 hover:underline">Closing Sekarang →</a>
                            @endif
                        </div>
                    </div>
                @endif

                <form method="POST" action="{{ route('ekspor.proses') }}" id="form-ekspor">
                    @csrf
                    <input type="hidden" name="tim_id" value="{{ $timTerpilih?->id }}">
                    <input type="hidden" name="bulan" value="{{ $bulan }}">
                    <input type="hidden" name="tahun" value="{{ $tahun }}">
                    <input type="hidden" name="tampilkan_harga" value="1">

                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                        <button type="submit"
                                name="format"
                                value="excel"
                                class="tombol {{ $syaratKeuanganLengkap ? 'tombol--utama' : 'tombol--pudar' }} w-full"
                                @disabled(! $syaratKeuanganLengkap)
                                title="{{ $syaratKeuanganLengkap ? 'Terbitkan Buku Besar Bulanan (.xlsx)' : 'Terkunci: Pastikan ada tiket disetujui dan periode sudah Closing' }}">
                            <i class="bi {{ $syaratKeuanganLengkap ? 'bi-file-earmark-excel' : 'bi-lock' }} mr-1"></i> Terbitkan Buku Besar Bulanan (.xlsx)
                        </button>
                        <button type="submit"
                                name="format"
                                value="pdf"
                                class="tombol {{ $syaratKeuanganLengkap ? 'tombol--garis teks-bahaya' : 'tombol--pudar' }} w-full"
                                style="{{ $syaratKeuanganLengkap ? 'border-color: #ef4444;' : '' }}"
                                @disabled(! $syaratKeuanganLengkap)
                                title="{{ $syaratKeuanganLengkap ? 'Terbitkan PDF BAP (.pdf)' : 'Terkunci: Pastikan ada tiket disetujui dan periode sudah Closing' }}">
                            <i class="bi {{ $syaratKeuanganLengkap ? 'bi-file-earmark-pdf' : 'bi-lock' }} mr-1"></i> Terbitkan PDF BAP (.pdf)
                        </button>
                    </div>
                </form>
            </div>
        </div>

        {{-- Kolom Kanan: Cek Lampiran Realisasi Kapan Pun (Tanpa Harga) --}}
        <div class="kartu">
            <div class="kartu__kepala kartu__kepala--blue flex justify-between items-center flex-wrap gap-2" style="padding: 14px 18px;">
                <div>
                    <h3 class="kartu__judul"><i class="bi bi-clipboard2-check text-sky-600"></i> Cek Lampiran Realisasi Kapan Pun (Tanpa Harga)</h3>
                    <p class="teks-pudar teks-sangat-kecil mb-0 mt-0.5">
                        Pantau progres petak &amp; Ha harian/mingguan tanpa memengaruhi arsip keuangan bulanan.
                    </p>
                </div>
                <a href="{{ route('lampiran.cek', ['tim_id' => $timTerpilih?->id, 'bulan' => $bulan, 'tahun' => $tahun]) }}" class="tombol tombol--garis tombol--kecil">
                    <i class="bi bi-eye mr-1"></i> Lihat di Web
                </a>
            </div>
            <div class="kartu__badan" style="padding: 16px 18px;">
                <form method="GET" action="{{ route('lampiran.cek.unduh') }}" class="flex flex-wrap items-end gap-2">
                    <input type="hidden" name="tim_id" value="{{ $timTerpilih?->id }}">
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

    {{-- 4. Tabel Riwayat Arsip Dokumen Bulanan (Ramping & Tanpa Pengulangan Teks) --}}
    <div class="kartu">
        <div class="kartu__kepala kartu__kepala--indigo flex justify-between items-center flex-wrap gap-2">
            <div>
                <h3 class="kartu__judul"><i class="bi bi-clock-history" style="color: #4f46e5;"></i> Riwayat Arsip Dokumen Diterbitkan (Audit Trail)</h3>
                <p class="teks-pudar teks-kecil mb-0 mt-0.5">Arsip keuangan bulanan resmi. Tombol Ajukan aktif setelah unit berstatus Closing.</p>
            </div>
            <div class="flex items-center gap-2 flex-wrap">
                <form method="GET" action="{{ route('ekspor.index') }}" class="inline-flex items-center gap-1">
                    <input type="hidden" name="tim_id" value="{{ $timId }}">
                    <input type="hidden" name="bulan" value="{{ $bulan }}">
                    <input type="hidden" name="tahun" value="{{ $tahun }}">
                    <select name="status_arsip" class="masukan" style="padding: 6px 10px; font-size: 12.5px; width: auto;" onchange="this.form.submit()" aria-label="Filter status arsip">
                        <option value="all" @selected($statusArsip === 'all')>Semua Status</option>
                        <option value="draft" @selected($statusArsip === 'draft')>Draft Admin</option>
                        <option value="menunggu_persetujuan" @selected($statusArsip === 'menunggu_persetujuan')>Menunggu Atasan</option>
                        <option value="disetujui" @selected($statusArsip === 'disetujui')>Disetujui Atasan</option>
                        <option value="perlu_revisi" @selected($statusArsip === 'perlu_revisi')>Perlu Revisi</option>
                    </select>
                </form>

                <form method="POST" action="{{ route('ekspor.ajukan-periode') }}">
                    @csrf
                    <input type="hidden" name="bulan" value="{{ $bulan }}">
                    <input type="hidden" name="tahun" value="{{ $tahun }}">
                    <button type="submit" class="tombol tombol--utama tombol--kecil" title="Ajukan seluruh laporan Draft/Revisi bulan ini yang sudah Closing ke Atasan">
                        <i class="bi bi-send-check me-1"></i> Ajukan yang Closed ({{ Carbon\Carbon::create(2026, $bulan, 1)->translatedFormat('M Y') }})
                    </button>
                </form>
                <span class="lencana lencana--netral">{{ $riwayatEkspor->total() }} Arsip</span>
            </div>
        </div>

        <div class="tabel-bungkus">
            <table class="tabel">
                <thead>
                    <tr>
                        <th>Unit &amp; Periode</th>
                        <th>Nama Berkas</th>
                        <th>Penerbit &amp; Waktu</th>
                        <th>Closing</th>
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
                            $kunciClosing = $r->periode_bulan . '-' . $r->periode_tahun . '-' . ($r->tim_id ?? 0);
                            $sudahClosing = ! empty($statusTerkunciMap[$kunciClosing]);
                        @endphp
                        <tr>
                            <td style="min-width: 190px;">
                                <div class="teks-tebal text-slate-900">
                                    Unit {{ $r->drone?->nomor_drone ?? $r->tim?->drone?->nomor_drone ?? '-' }} ({{ $r->tim?->nama_tim ?? '-' }})
                                </div>
                                <small class="teks-pudar">{{ Carbon\Carbon::create($r->periode_tahun, $r->periode_bulan, 1)->translatedFormat('F Y') }} &middot; {{ number_format($r->jumlah_baris, 0, ',', '.') }} baris</small>
                            </td>
                            <td style="min-width: 210px; max-width: 280px;">
                                <div class="flex items-center gap-2">
                                    <i class="bi {{ str_ends_with(strtolower($r->nama_berkas), '.pdf') ? 'bi-file-earmark-pdf teks-bahaya' : 'bi-file-earmark-excel teks-sukses' }}"></i>
                                    <span class="teks-kecil text-slate-800" style="word-break: break-word;">{{ $r->nama_berkas }}</span>
                                </div>
                            </td>
                            <td>
                                <div class="teks-kecil text-slate-800">{{ $r->pengekspor?->nama_lengkap ?? '—' }}</div>
                                <small class="teks-pudar">{{ $r->waktu_ekspor ? $r->waktu_ekspor->translatedFormat('d M Y, H:i') : '-' }} WIB</small>
                            </td>
                            <td>
                                <span class="lencana {{ $sudahClosing ? 'lencana--hijau' : 'lencana--netral' }}">
                                    <i class="bi {{ $sudahClosing ? 'bi-lock-fill' : 'bi-unlock' }} me-1"></i>{{ $sudahClosing ? 'CLOSED' : 'OPEN' }}
                                </span>
                            </td>
                            <td>
                                <span class="lencana {{ $stKelas }}">{{ $r->label_status_persetujuan }}</span>
                                @if ($r->catatan_atasan)
                                    <div class="teks-sangat-kecil teks-bahaya mt-1">{{ $r->catatan_atasan }}</div>
                                @endif
                            </td>
                            <td class="aksi">
                                <div class="d-inline-flex gap-1 flex-wrap justify-content-end">
                                    @if (in_array($st, ['draft', 'perlu_revisi'], true))
                                        <form method="POST" action="{{ route('ekspor.ajukan', $r) }}">
                                            @csrf
                                            <button type="submit"
                                                    class="tombol {{ $sudahClosing ? 'tombol--utama' : 'tombol--pudar' }} tombol--kecil"
                                                    @disabled(! $sudahClosing)
                                                    title="{{ $sudahClosing ? 'Ajukan ke Atasan untuk persetujuan' : 'Tutup Periode (Closing) di menu Keuangan terlebih dahulu' }}">
                                                <i class="bi bi-send me-1"></i> Ajukan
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
                            <td colspan="6">
                                <x-kosong ikon="bi-file-earmark-bar-graph" judul="Belum Ada Riwayat Laporan Bulanan">
                                    Terbitkan laporan keuangan bulanan di atas atau ubah filter status arsip.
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
