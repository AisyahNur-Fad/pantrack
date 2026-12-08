@extends('layouts.app')

@section('judul', 'Detail Laporan & Persetujuan Atasan')

@section('konten')
    @php
        $st = $ekspor->status_persetujuan ?? \App\Models\EksporLaporan::STATUS_DRAFT;
        $badgeClass = match ($st) {
            'disetujui' => 'lencana--hijau',
            'menunggu_persetujuan' => 'lencana--kuning',
            'perlu_revisi' => 'lencana--merah',
            default => 'lencana--netral',
        };
        $nomorDrone = $ekspor->drone?->nomor_drone ?? $ekspor->tim?->drone?->nomor_drone ?? '-';
        $periodeLabel = Carbon\Carbon::create($ekspor->periode_tahun, $ekspor->periode_bulan, 1)->translatedFormat('F Y');
    @endphp

    <x-halaman-kepala
        judul="Detail Laporan Unit {{ $nomorDrone }} — {{ $periodeLabel }}"
        deskripsi="Periksa rincian pendapatan, potongan bagi hasil, biaya operasional, gaji kru, serta realisasi pekerjaan sebelum menyetujui (Approve) atau meminta revisi."
        ikon="bi-file-earmark-check">
        <div class="d-flex gap-2 flex-wrap">
            <a href="{{ route('atasan.laporan.index') }}" class="tombol tombol--garis">
                <i class="bi bi-arrow-left"></i> Kembali ke Daftar
            </a>
            <a href="{{ route('ekspor.unduh', $ekspor) }}" class="tombol tombol--garis">
                <i class="bi bi-file-earmark-excel teks-sukses"></i> Unduh Excel
            </a>
            <a href="{{ route('ekspor.unduh-pdf', $ekspor) }}" class="tombol tombol--garis">
                <i class="bi bi-file-earmark-pdf teks-bahaya"></i> Unduh PDF
            </a>
        </div>
    </x-halaman-kepala>

    {{-- Banner Status & Panel Keputusan Atasan --}}
    <div class="kartu mb-4" style="border-left: 5px solid {{ $st === 'disetujui' ? '#16a34a' : ($st === 'perlu_revisi' ? '#dc2626' : '#d97706') }};">
        <div class="kartu__badan p-4 flex justify-between items-center flex-wrap gap-4">
            <div>
                <div class="flex items-center gap-2 flex-wrap mb-1">
                    <span class="lencana {{ $badgeClass }}">{{ $ekspor->label_status_persetujuan }}</span>
                    <strong class="text-slate-900">{{ $ekspor->nama_berkas }}</strong>
                </div>
                <div class="teks-kecil text-slate-600">
                    Tim: <strong>{{ $ekspor->tim?->nama_tim ?? '-' }}</strong>
                    &bull; Distrik: <strong>{{ $ekspor->distrik?->nama_distrik ?? $ekspor->tim?->distrik?->nama_distrik ?? '-' }}</strong>
                    &bull; Pilot: <strong>{{ $rekap['namaPilot'] ?? $ekspor->tim?->kepalaTim?->nama_lengkap ?? '-' }}</strong>
                </div>
                <div class="teks-sangat-kecil teks-pudar mt-1">
                    Dibuat/Diajukan Admin: <strong>{{ $ekspor->pengaju?->nama_lengkap ?? $ekspor->pengekspor?->nama_lengkap ?? 'Admin' }}</strong>
                    ({{ ($ekspor->waktu_pengajuan ?? $ekspor->waktu_ekspor)?->translatedFormat('d M Y, H:i') }} WIB)
                    @if ($st === 'disetujui' && $ekspor->penyetuju)
                        &bull; Disetujui oleh <strong>{{ $ekspor->penyetuju->nama_lengkap }}</strong> pada {{ $ekspor->waktu_persetujuan?->translatedFormat('d M Y, H:i') }} WIB
                    @endif
                </div>
                @if ($ekspor->catatan_atasan)
                    <div class="teks-kecil text-rose-700 mt-2">
                        <i class="bi bi-chat-left-text"></i> <strong>Catatan Atasan:</strong> {{ $ekspor->catatan_atasan }}
                    </div>
                @endif
            </div>

            <div>
                @if ($st === 'disetujui')
                    <span class="lencana lencana--hijau" style="font-size: 13px; padding: 8px 14px;">
                        <i class="bi bi-patch-check-fill me-1"></i> Laporan Sudah Disetujui (Approved)
                    </span>
                @else
                    <div class="flex gap-2 flex-wrap">
                        <form method="POST" action="{{ route('ekspor.persetujuan-atasan', $ekspor) }}">
                            @csrf
                            <input type="hidden" name="tindakan" value="setujui">
                            <button type="submit" class="tombol tombol--utama">
                                <i class="bi bi-check-lg"></i> Approve (Setujui Laporan)
                            </button>
                        </form>
                        <button type="button"
                                class="tombol tombol--garis teks-bahaya"
                                onclick="document.getElementById('dialog-revisi-detail').showModal()">
                            <i class="bi bi-arrow-counterclockwise"></i> Tolak / Minta Revisi
                        </button>
                    </div>
                @endif
            </div>
        </div>
    </div>

    {{-- 4 Ringkasan Angka Kunci --}}
    <div class="kpi-grid--4 mb-4">
        <div class="kartu-kpi kartu-kpi--hijau">
            <div class="kartu-kpi__label">Realisasi Pekerjaan</div>
            <div class="kartu-kpi__nilai">{{ number_format($rekap['totalLuasRealisasi'] ?? 0, 2, ',', '.') }} <small>Ha</small></div>
            <div class="teks-sangat-kecil teks-pudar mt-1">Target SPK: {{ number_format($rekap['totalLuasSpk'] ?? 0, 2, ',', '.') }} Ha</div>
        </div>
        <div class="kartu-kpi kartu-kpi--biru">
            <div class="kartu-kpi__label">Total Hasil Bersih Unit</div>
            <div class="kartu-kpi__nilai" style="font-size: 18px;">Rp {{ number_format($rekap['hasilBersihPekerjaan'] ?? 0, 0, ',', '.') }}</div>
            <div class="teks-sangat-kecil teks-pudar mt-1">
                Pokok Rp {{ number_format($rekap['totalNilaiPokok'] ?? 0, 0, ',', '.') }}
                @if (($rekap['totalNilaiMapping'] ?? 0) > 0)
                    + Mapping Rp {{ number_format($rekap['totalNilaiMapping'], 0, ',', '.') }}
                @endif
            </div>
        </div>
        <div class="kartu-kpi kartu-kpi--kuning">
            <div class="kartu-kpi__label">Total Biaya &amp; Gaji</div>
            <div class="kartu-kpi__nilai" style="font-size: 18px;">Rp {{ number_format($rekap['totalPengeluaranBon'] ?? 0, 0, ',', '.') }}</div>
            <div class="teks-sangat-kecil teks-pudar mt-1">Termasuk Gaji Tim &amp; Enterteint</div>
        </div>
        <div class="kartu-kpi kartu-kpi--aksen">
            <div class="kartu-kpi__label">Profit Bersih Drone</div>
            <div class="kartu-kpi__nilai" style="font-size: 18px; color: {{ ($rekap['profitBersihDrone'] ?? 0) < 0 ? '#dc2626' : '#059669' }};">
                Rp {{ number_format($rekap['profitBersihDrone'] ?? 0, 0, ',', '.') }}
            </div>
            <div class="teks-sangat-kecil teks-pudar mt-1">Sesuai Sheet ALL &amp; ALL RINCIAN</div>
        </div>
    </div>

    {{-- Grid 2 Kolom: Rincian BAP & Bon Operasional --}}
    <div class="grid grid-cols-1 lg:grid-cols-2 gap-4 mb-4">
        {{-- Kolom Kiri: Perhitungan Hasil BAP --}}
        <div class="kartu">
            <div class="kartu__kepala">
                <h3 class="kartu__judul"><i class="bi bi-calculator teks-utama"></i> Rincian Pendapatan &amp; Bagi Hasil (ALL)</h3>
            </div>
            <div class="tabel-bungkus">
                <table class="tabel">
                    <tbody>
                        <tr>
                            <td>Hasil Pekerjaan Pokok</td>
                            <td class="angka teks-tebal">Rp {{ number_format($rekap['totalNilaiPokok'] ?? 0, 0, ',', '.') }}</td>
                        </tr>
                        <tr>
                            <td>Potongan PPH &amp; ADM ({{ number_format($rekap['persenAdm'] ?? 5, 0) }}%)</td>
                            <td class="angka text-rose-700">- Rp {{ number_format($rekap['adm5Persen'] ?? 0, 0, ',', '.') }}</td>
                        </tr>
                        <tr>
                            <td>Potongan Investor ({{ number_format($rekap['persenInvestor'] ?? 15, 0) }}%)</td>
                            <td class="angka text-rose-700">- Rp {{ number_format($rekap['investor15Persen'] ?? 0, 0, ',', '.') }}</td>
                        </tr>
                        <tr style="background: #f0fdf4;">
                            <td class="teks-tebal">TOTAL HASIL BERSIH UNIT ({{ number_format($rekap['persenBersihUnit'] ?? 80, 0) }}%)</td>
                            <td class="angka teks-tebal text-emerald-700">Rp {{ number_format($rekap['hasilBersihPekerjaan'] ?? 0, 0, ',', '.') }}</td>
                        </tr>
                        @if (($rekap['totalNilaiMapping'] ?? 0) > 0)
                            <tr style="background: #fef9c3;">
                                <td class="teks-tebal">Include Harga Mapping ({{ number_format($rekap['totalLuasMapping'] ?? 0, 2, ',', '.') }} Ha)</td>
                                <td class="angka teks-tebal">Rp {{ number_format($rekap['totalNilaiMapping'], 0, ',', '.') }}</td>
                            </tr>
                        @endif
                    </tbody>
                </table>
            </div>
        </div>

        {{-- Kolom Kanan: Rincian Bon Operasional --}}
        <div class="kartu">
            <div class="kartu__kepala">
                <h3 class="kartu__judul"><i class="bi bi-receipt teks-utama"></i> Rincian Bon Operasional &amp; Pembayaran</h3>
            </div>
            <div class="tabel-bungkus">
                <table class="tabel">
                    <tbody>
                        @php
                            $posBiaya = [
                                ['Operasional Lapangan &amp; BBM', $rekap['totalOperasional'] ?? 0],
                                ['Sparepart', $rekap['totalSparepart'] ?? 0],
                                ['Bon Dana Cash (Kasbon Kru)', $rekap['totalKasbonKru'] ?? 0],
                                ['Gaji Tim (Kru &amp; ADM)', $rekap['totalGajiTim'] ?? 0],
                                ['Bon Kantin / Ransum', $rekap['totalRansumKantin'] ?? 0],
                                ['Rental Mobil', $rekap['totalRentalMobil'] ?? 0],
                                ['Rental Ketek', $rekap['totalRentalKetek'] ?? 0],
                                ['Upah Langsir', $rekap['totalUpahLangsir'] ?? 0],
                                ['Enterteint', $rekap['totalEnterteint'] ?? 0],
                                ['Klaim Jasa Mapping', $rekap['totalKlaimMapping'] ?? 0],
                                ['Bonus Bos', $rekap['totalBonusBos'] ?? 0],
                                ['Biaya Khusus (Aset/Maint./Angsuran/Ujroh)', $rekap['totalBiayaKhusus'] ?? 0],
                                ['Lain-lain Operasional', $rekap['totalLainLain'] ?? 0],
                                ['Bon Pribadi Owner', $rekap['totalBonPribadi'] ?? 0],
                            ];
                        @endphp
                        @foreach ($posBiaya as [$labelPos, $nilaiPos])
                            @if ($nilaiPos > 0 || in_array($labelPos, ['Operasional Lapangan &amp; BBM', 'Gaji Tim (Kru &amp; ADM)', 'Enterteint'], true))
                                <tr>
                                    <td>{!! $labelPos !!}</td>
                                    <td class="angka">Rp {{ number_format($nilaiPos, 0, ',', '.') }}</td>
                                </tr>
                            @endif
                        @endforeach
                        <tr style="background: #f8fafc;">
                            <td class="teks-tebal">TOTAL BON OPERASIONAL</td>
                            <td class="angka teks-tebal">Rp {{ number_format($rekap['totalPengeluaranBon'] ?? 0, 0, ',', '.') }}</td>
                        </tr>
                        <tr style="background: {{ ($rekap['profitBersihDrone'] ?? 0) < 0 ? '#fef2f2' : '#ecfdf5' }};">
                            <td class="teks-tebal">PROFIT DRONE BERTUAH</td>
                            <td class="angka teks-tebal" style="color: {{ ($rekap['profitBersihDrone'] ?? 0) < 0 ? '#dc2626' : '#059669' }};">
                                Rp {{ number_format($rekap['profitBersihDrone'] ?? 0, 0, ',', '.') }}
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    {{-- Tabel Rincian Slip Gaji Kru --}}
    <div class="kartu mb-4">
        <div class="kartu__kepala">
            <h3 class="kartu__judul"><i class="bi bi-people teks-utama"></i> Rincian Slip Gaji Kru &amp; ADM</h3>
        </div>
        <div class="tabel-bungkus">
            <table class="tabel">
                <thead>
                    <tr>
                        <th>Jabatan</th>
                        <th>Nama Personil</th>
                        <th class="angka">Pendapatan Kotor</th>
                        <th class="angka">Potongan Kasbon/Ransum</th>
                        <th class="angka">Gaji Bersih</th>
                        <th class="angka">Gaji Dibayar</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($rekap['daftarSlipKru'] ?? [] as $slip)
                        <tr>
                            <td><span class="lencana lencana--netral">{{ $slip['jabatan'] }}</span></td>
                            <td class="teks-tebal">{{ $slip['nama'] }}</td>
                            <td class="angka">Rp {{ number_format($slip['pendapatan_kotor'], 0, ',', '.') }}</td>
                            <td class="angka text-rose-700">Rp {{ number_format($slip['total_potongan'], 0, ',', '.') }}</td>
                            <td class="angka" style="color: {{ $slip['gaji_bersih'] < 0 ? '#dc2626' : '#0f172a' }};">
                                Rp {{ number_format($slip['gaji_bersih'], 0, ',', '.') }}
                            </td>
                            <td class="angka teks-tebal">Rp {{ number_format($slip['gaji_dibayar'], 0, ',', '.') }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </div>

    {{-- Tabel Rincian Realisasi Pekerjaan --}}
    <div class="kartu mb-4">
        <div class="kartu__kepala">
            <h3 class="kartu__judul"><i class="bi bi-clipboard2-data teks-utama"></i> Rincian Lampiran Pekerjaan ({{ count($rekap['daftarBarisRealisasi'] ?? []) }} baris)</h3>
        </div>
        <div class="tabel-bungkus">
            <table class="tabel">
                <thead>
                    <tr>
                        <th>Tanggal</th>
                        <th>No. SPK</th>
                        <th>Petak</th>
                        <th>Pekerjaan</th>
                        <th class="angka">Luas SPK</th>
                        <th class="angka">Realisasi</th>
                        <th class="angka">Tagihan Pokok</th>
                        <th class="angka">Mapping</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($rekap['daftarBarisRealisasi'] ?? [] as $row)
                        @php $d = $row['detail']; @endphp
                        <tr>
                            <td>{{ $d->tanggal_pekerjaan ? $d->tanggal_pekerjaan->format('d/m/Y') : '-' }}</td>
                            <td>{{ $d->laporan?->spk?->nomor_spk ?? '-' }}</td>
                            <td class="teks-tebal">{{ $d->petak?->kode_petak ?? ($d->kode_petak_manual ?: '-') }}</td>
                            <td>{{ $d->jenisPekerjaan?->nama_pekerjaan ?? '-' }}</td>
                            <td class="angka">{{ number_format($row['luas_spk'], 2, ',', '.') }} Ha</td>
                            <td class="angka">{{ number_format($row['luas_realisasi'], 2, ',', '.') }} Ha</td>
                            <td class="angka">Rp {{ number_format($row['subtotal_pokok'], 0, ',', '.') }}</td>
                            <td class="angka">Rp {{ number_format($row['subtotal_mapping'], 0, ',', '.') }}</td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="8" class="text-center teks-pudar p-4">Tidak ada baris realisasi pekerjaan pada periode ini.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>

    {{-- Dialog Tolak / Minta Revisi --}}
    <dialog id="dialog-revisi-detail" class="modal-konfirmasi" style="max-width: 480px; width: 92%; border: none; border-radius: 14px; padding: 0; box-shadow: 0 20px 40px rgba(15,23,42,0.2);">
        <form method="POST" action="{{ route('ekspor.persetujuan-atasan', $ekspor) }}" style="padding: 22px;">
            @csrf
            <input type="hidden" name="tindakan" value="revisi">
            <div class="flex items-center justify-between mb-3">
                <h4 class="font-bold text-slate-900 mb-0"><i class="bi bi-arrow-counterclockwise text-rose-600 me-1"></i> Tolak / Minta Revisi ke Admin</h4>
                <button type="button" class="tombol tombol--garis tombol--kecil" onclick="document.getElementById('dialog-revisi-detail').close()">&times;</button>
            </div>
            <p class="teks-kecil teks-pudar mb-2">Berkas: <strong>{{ $ekspor->nama_berkas }}</strong></p>
            <div class="mb-3">
                <label for="catatan_atasan_detail" class="label">Catatan Revisi untuk Admin <span class="text-rose-600">*</span></label>
                <textarea id="catatan_atasan_detail" name="catatan_atasan" rows="3" class="masukan" required placeholder="Tuliskan alasan atau bagian yang perlu diperbaiki Admin..."></textarea>
            </div>
            <div class="flex justify-end gap-2">
                <button type="button" class="tombol tombol--garis" onclick="document.getElementById('dialog-revisi-detail').close()">Batal</button>
                <button type="submit" class="tombol tombol--utama" style="background: #dc2626; border-color: #dc2626;">Kirim Permintaan Revisi</button>
            </div>
        </form>
    </dialog>
@endsection
