@extends('layouts.app')

@section('judul', 'Laporan Operasional Unit Drone')

@section('konten')
    <x-halaman-kepala
        judul="Laporan Operasional Unit Drone"
        deskripsi="Penerbitan buku besar operasional (Excel) dan Berita Acara Pembayaran (PDF) resmi per unit drone operasional PT. Panlibata Andalas Bertuah."
        ikon="bi-file-earmark-bar-graph">
    </x-halaman-kepala>

    {{-- Filter Periode & Unit Drone --}}
    <div class="kartu mb-4">
        <div class="kartu__badan">
            <form method="GET" action="{{ route('ekspor.index') }}" class="grid-form align-items-end" id="form-filter">
                <x-field label="Unit Drone Operasional" for="tim_id" :wajib="true">
                    <select id="tim_id" name="tim_id" class="masukan" onchange="this.form.submit()">
                        @foreach ($daftarTim as $t)
                            <option value="{{ $t->id }}" @selected((string) $timId === (string) $t->id)>
                                Unit {{ $t->drone?->nomor_drone ?? '-' }} &bull; {{ $t->nama_tim }} (Pilot: {{ $t->kepalaTim?->nama_lengkap ?? '-' }})
                            </option>
                        @endforeach
                    </select>
                </x-field>

                <x-field label="Periode Bulan" for="bulan">
                    <select id="bulan" name="bulan" class="masukan" onchange="this.form.submit()">
                        @for ($m = 1; $m <= 12; $m++)
                            <option value="{{ $m }}" @selected($bulan === $m)>
                                Bulan {{ Carbon\Carbon::create(2026, $m, 1)->translatedFormat('F') }}
                            </option>
                        @endfor
                    </select>
                </x-field>

                <x-field label="Periode Tahun" for="tahun">
                    <select id="tahun" name="tahun" class="masukan" onchange="this.form.submit()">
                        @for ($y = now()->year - 1; $y <= now()->year + 1; $y++)
                            <option value="{{ $y }}" @selected($tahun === $y)>{{ $y }}</option>
                        @endfor
                    </select>
                </x-field>

                <div class="form-grup">
                    <button type="submit" class="tombol tombol--garis w-100">
                        <i class="bi bi-arrow-repeat"></i> Perbarui Data
                    </button>
                </div>
            </form>
        </div>
    </div>

    {{-- Banner Status & Identitas Unit Drone --}}
    @if ($timTerpilih)
        <div class="kartu mb-4" style="border-left: 5px solid #10b981; background: linear-gradient(to right, #f0fdf4, #ffffff);">
            <div class="kartu__badan p-3 flex-antara item-tengah flex-wrap gap-3">
                <div class="flex item-tengah gap-3">
                    <div style="width: 44px; height: 44px; border-radius: 50%; background: #dcfce7; color: #059669; display: flex; align-items: center; justify-content: center; font-size: 22px; flex-shrink: 0;">
                        <i class="bi bi-cpu-fill"></i>
                    </div>
                    <div>
                        <div class="flex item-tengah gap-2 mb-1 flex-wrap">
                            <strong style="font-size: 15px; color: #065f46;">
                                Unit Drone {{ $timTerpilih->drone?->nomor_drone ?? '-' }} &bull; {{ $timTerpilih->nama_tim }}
                            </strong>
                            <span class="lencana lencana--hijau">
                                <i class="bi bi-check-circle"></i> {{ $timTerpilih->drone?->tipe_drone ?? 'Aktif' }}
                            </span>
                            <span class="lencana lencana--netral">
                                Investor: {{ number_format($timTerpilih->persentase_investor ?? 15, 0) }}%
                            </span>
                        </div>
                        <p class="teks-kecil mb-0" style="color: #14532d;">
                            Pilot Penanggung Jawab: <strong>{{ $timTerpilih->kepalaTim?->nama_lengkap ?? 'Kru Lapangan' }}</strong>
                            &bull; Distrik: <strong>{{ $timTerpilih->distrik?->nama_distrik ?? 'Seluruh Wilayah' }}</strong>
                            &bull; Periode: <strong>{{ Carbon\Carbon::create(2026, $bulan, 1)->translatedFormat('F') }} {{ $tahun }}</strong>
                        </p>
                    </div>
                </div>
                <div>
                    @if ($jumlahSiapEkspor > 0)
                        <span class="lencana lencana--hijau" style="font-size: 12px; padding: 6px 12px;">
                            <i class="bi bi-patch-check-fill me-1"></i> Data Siap Diterbitkan
                        </span>
                    @else
                        <span class="lencana lencana--kuning" style="font-size: 12px; padding: 6px 12px;">
                            <i class="bi bi-exclamation-circle me-1"></i> Belum Ada Tiket Disetujui
                        </span>
                    @endif
                </div>
            </div>
        </div>
    @endif

    {{-- Kartu Metrik Kinerja Unit Drone Periode Ini --}}
    <div class="grid-form mb-4">
        <div class="kartu kartu--pudar p-3">
            <span class="teks-pudar teks-kecil d-block">Luas Realisasi Disetujui</span>
            <strong class="teks-besar teks-utama">{{ number_format($totalLuasSiapEkspor, 2, ',', '.') }} Ha</strong>
            <small class="teks-pudar d-block mt-1">Total capaian tiket disetujui</small>
        </div>

        <div class="kartu kartu--pudar p-3">
            <span class="teks-pudar teks-kecil d-block">Tiket Penerbangan SPK</span>
            <strong class="teks-besar" style="color: #0284c7;">{{ number_format($jumlahSiapEkspor, 0, ',', '.') }} Tiket</strong>
            <small class="teks-pudar d-block mt-1">Laporan realisasi terverifikasi</small>
        </div>

        <div class="kartu kartu--pudar p-3">
            <span class="teks-pudar teks-kecil d-block">Konsumsi BBM Unit</span>
            <strong class="teks-besar" style="color: #ea580c;">{{ number_format($totalBbmLiter, 1, ',', '.') }} Liter</strong>
            <small class="teks-pudar d-block mt-1">BBM operasional terverifikasi</small>
        </div>

        <div class="kartu kartu--pudar p-3">
            <span class="teks-pudar teks-kecil d-block">Kas Operasional Unit</span>
            <strong class="teks-besar" style="color: #16a34a;">Rp {{ number_format($totalPengeluaranOps, 0, ',', '.') }}</strong>
            <small class="teks-pudar d-block mt-1">Total pengeluaran kas unit</small>
        </div>
    </div>

    {{-- Panel Penerbitan Dokumen Resmi Unit Drone --}}
    <div class="kartu mb-4">
        <div class="kartu__kepala">
            <div>
                <h3 class="kartu__judul"><i class="bi bi-file-earmark-arrow-down teks-utama"></i> Penerbitan Dokumen Resmi Unit Drone</h3>
                <p class="teks-pudar teks-kecil mb-0 mt-0.5">Pilih format berkas yang ingin diterbitkan untuk unit drone ini.</p>
            </div>
            <div>
                <label class="kotak-centang d-inline-flex align-items-center gap-2 kursor-pointer mb-0">
                    <input type="checkbox" form="form-ekspor" id="tampilkan_harga" name="tampilkan_harga" value="1" @checked($tampilkanHarga)>
                    <span class="teks-kecil teks-tebal">Sertakan Rincian Harga & Nilai Kontrak</span>
                </label>
            </div>
        </div>
        <div class="kartu__badan">
            <form method="POST" action="{{ route('ekspor.proses') }}" id="form-ekspor">
                @csrf
                <input type="hidden" name="tim_id" value="{{ $timTerpilih?->id }}">
                <input type="hidden" name="bulan" value="{{ $bulan }}">
                <input type="hidden" name="tahun" value="{{ $tahun }}">
                <input type="hidden" name="tanggal_mulai" value="{{ $tanggalMulai }}">
                <input type="hidden" name="tanggal_selesai" value="{{ $tanggalSelesai }}">

                <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(280px, 1fr)); gap: 1.25rem;">
                    {{-- Panel Excel --}}
                    <div class="p-3 rounded border" style="background: #f0fdf4; border-color: #bbf7d0 !important; display: flex; flex-direction: column; justify-content: space-between;">
                        <div>
                            <div class="d-flex align-items-center gap-2 mb-2">
                                <i class="bi bi-file-earmark-excel-fill teks-sukses fs-5"></i>
                                <strong style="font-size: 15px; color: #166534;">Buku Besar Excel (.xlsx)</strong>
                            </div>
                            <p class="teks-kecil text-slate-600 mb-3" style="line-height: 1.45;">
                                Format laporan operasional lengkap 8-Sheet (Cover, Rekap Profit, Realisasi, Slip Gaji, Kas Ops, Kantin, BAP, &amp; Pengajuan Transfer) dengan rumus Excel aktif antar-sheet.
                            </p>
                        </div>
                        <button type="submit" name="format" value="excel" class="tombol tombol--utama w-100" @disabled($jumlahSiapEkspor == 0)>
                            <i class="bi bi-file-earmark-excel me-1"></i> Unduh Berkas Excel (.xlsx)
                        </button>
                    </div>

                    {{-- Panel PDF --}}
                    <div class="p-3 rounded border" style="background: #fef2f2; border-color: #fecaca !important; display: flex; flex-direction: column; justify-content: space-between;">
                        <div>
                            <div class="d-flex align-items-center gap-2 mb-2">
                                <i class="bi bi-file-earmark-pdf-fill teks-bahaya fs-5"></i>
                                <strong style="font-size: 15px; color: #991b1b;">Berita Acara Pembayaran PDF (.pdf)</strong>
                            </div>
                            <p class="teks-kecil text-slate-600 mb-3" style="line-height: 1.45;">
                                Format cetak resmi A4 Landscape dengan tabel rapi, watermark perusahaan, dan lembar tanda tangan pengesahan sah.
                            </p>
                        </div>
                        <button type="submit" name="format" value="pdf" class="tombol tombol--garis teks-bahaya w-100" style="border-color: #ef4444; background: #ffffff;" @disabled($jumlahSiapEkspor == 0)>
                            <i class="bi bi-file-earmark-pdf me-1"></i> Unduh Berkas PDF (.pdf)
                        </button>
                    </div>
                </div>
            </form>
        </div>
    </div>

    {{-- Tabel Riwayat Penerbitan Laporan (Audit Trail) --}}
    <div class="kartu">
        <div class="kartu__kepala">
            <div>
                <h3 class="kartu__judul"><i class="bi bi-clock-history teks-utama"></i> Riwayat Arsip Dokumen Diterbitkan (Audit Trail)</h3>
                <p class="teks-pudar teks-kecil mb-0 mt-0.5">Seluruh berkas yang pernah digenerate tersimpan aman dan dapat diunduh ulang kapan saja.</p>
            </div>
            <span class="lencana lencana--netral">{{ $riwayatEkspor->total() }} Arsip Tersedia</span>
        </div>

        <div class="tabel-bungkus">
            <table class="tabel">
                <thead>
                    <tr>
                        <th style="width: 50px;">No</th>
                        <th>Nama Berkas Dokumen</th>
                        <th>Periode</th>
                        <th>Diterbitkan Oleh</th>
                        <th>Waktu Terbit</th>
                        <th class="angka">Jumlah Data</th>
                        <th class="aksi">Unduh Ulang</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($riwayatEkspor as $r)
                        <tr>
                            <td class="teks-pudar">{{ $riwayatEkspor->firstItem() + $loop->index }}</td>
                            <td class="teks-tebal">
                                <div class="d-flex align-items-center gap-2">
                                    <i class="bi {{ str_ends_with(strtolower($r->nama_berkas), '.pdf') ? 'bi-file-earmark-pdf teks-bahaya' : 'bi-file-earmark-excel teks-sukses' }} fs-5"></i>
                                    <div>
                                        @php
                                            $namaBersih = preg_replace('/^Laporan_7Sheet_/', 'Laporan Operasional Drone ', $r->nama_berkas);
                                            $namaBersih = str_replace('_', ' ', $namaBersih);
                                        @endphp
                                        <div style="font-size: 13.5px; color: #0f172a; line-height: 1.3;">
                                            {{ $namaBersih }}
                                        </div>
                                        <small class="teks-pudar d-block" style="font-size: 11px; font-weight: normal;">
                                            Berkas: {{ $r->nama_berkas }}
                                            @if ($r->drone || $r->tim)
                                                &bull; Unit {{ $r->drone?->nomor_drone ?? $r->tim?->drone?->nomor_drone ?? '-' }} ({{ $r->tim?->nama_tim ?? '-' }})
                                            @endif
                                        </small>
                                    </div>
                                </div>
                            </td>
                            <td>{{ Carbon\Carbon::create($r->periode_tahun, $r->periode_bulan, 1)->translatedFormat('F Y') }}</td>
                            <td>
                                <span class="d-inline-flex align-items-center gap-1">
                                    <i class="bi bi-person-circle teks-pudar teks-sangat-kecil"></i>
                                    {{ $r->pengekspor?->nama_lengkap ?? '—' }}
                                </span>
                            </td>
                            <td class="teks-kecil teks-pudar">{{ $r->waktu_ekspor ? $r->waktu_ekspor->translatedFormat('d M Y, H:i') : '-' }} WIB</td>
                            <td class="angka teks-tebal">{{ number_format($r->jumlah_baris, 0, ',', '.') }} baris</td>
                            <td class="aksi">
                                <div class="d-inline-flex gap-1">
                                    <a href="{{ route('ekspor.unduh', $r) }}" class="tombol tombol--garis tombol--kecil" title="Unduh Ulang Excel (.xlsx)">
                                        <i class="bi bi-file-earmark-excel teks-sukses me-1"></i> Excel
                                    </a>
                                    <a href="{{ route('ekspor.unduh-pdf', $r) }}" class="tombol tombol--garis tombol--kecil" title="Unduh Ulang PDF (.pdf)">
                                        <i class="bi bi-file-earmark-pdf teks-bahaya me-1"></i> PDF
                                    </a>
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="7">
                                <x-kosong ikon="bi-file-earmark-bar-graph" judul="Belum Ada Riwayat Laporan">
                                    Pilih unit drone di atas, lalu klik tombol "Unduh Berkas" untuk menerbitkan berkas laporan pertama.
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
