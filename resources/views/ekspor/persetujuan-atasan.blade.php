@extends('layouts.app')

@section('judul', 'Laporan & Persetujuan Atasan')

@section('konten')
    <x-halaman-kepala
        judul="Laporan &amp; Persetujuan Atasan"
        deskripsi="Pantau seluruh laporan operasional dari Admin — pisahkan laporan yang sudah disetujui maupun yang belum disetujui, unduh berkas pratinjau, lalu lakukan Approve atau minta revisi."
        ikon="bi-file-earmark-check">
        <a href="{{ route('dashboard') }}" class="tombol tombol--garis">
            <i class="bi bi-speedometer2"></i> Kembali ke Dashboard
        </a>
    </x-halaman-kepala>

    {{-- 4 Kartu Ringkasan Status Persetujuan --}}
    <div class="antrean-grid mb-4" style="grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));">
        <a href="{{ route('atasan.laporan.index', ['status' => 'all', 'bulan' => $bulan, 'tahun' => $tahun, 'tim_id' => $timId]) }}"
           class="kartu-antrean" style="text-decoration: none; color: inherit; border-left: 4px solid #64748b;">
            <div>
                <div class="kartu-antrean__ikon"><i class="bi bi-files"></i></div>
                <div class="kartu-antrean__label">Semua Laporan</div>
                <div class="kartu-antrean__nilai">{{ $ringkasanStatus['semua'] ?? 0 }}</div>
            </div>
            <div class="kartu-antrean__tautan">Klik untuk tampilkan semua</div>
        </a>

        <a href="{{ route('atasan.laporan.index', ['status' => 'belum_disetujui', 'bulan' => $bulan, 'tahun' => $tahun, 'tim_id' => $timId]) }}"
           class="kartu-antrean kartu-antrean--kuning" style="text-decoration: none; color: inherit;">
            <div>
                <div class="kartu-antrean__ikon"><i class="bi bi-hourglass-split"></i></div>
                <div class="kartu-antrean__label">Belum Disetujui</div>
                <div class="kartu-antrean__nilai">{{ $ringkasanStatus['belum_disetujui'] ?? 0 }}</div>
            </div>
            <div class="kartu-antrean__tautan">{{ $ringkasanStatus['menunggu'] ?? 0 }} menunggu · {{ $ringkasanStatus['revisi'] ?? 0 }} revisi</div>
        </a>

        <a href="{{ route('atasan.laporan.index', ['status' => 'disetujui', 'bulan' => $bulan, 'tahun' => $tahun, 'tim_id' => $timId]) }}"
           class="kartu-antrean kartu-antrean--hijau" style="text-decoration: none; color: inherit;">
            <div>
                <div class="kartu-antrean__ikon"><i class="bi bi-patch-check"></i></div>
                <div class="kartu-antrean__label">Sudah Disetujui</div>
                <div class="kartu-antrean__nilai">{{ $ringkasanStatus['disetujui'] ?? 0 }}</div>
            </div>
            <div class="kartu-antrean__tautan">Arsip terverifikasi Atasan</div>
        </a>

        <a href="{{ route('atasan.laporan.index', ['status' => 'perlu_revisi', 'bulan' => $bulan, 'tahun' => $tahun, 'tim_id' => $timId]) }}"
           class="kartu-antrean kartu-antrean--biru" style="text-decoration: none; color: inherit;">
            <div>
                <div class="kartu-antrean__ikon"><i class="bi bi-arrow-counterclockwise"></i></div>
                <div class="kartu-antrean__label">Perlu Revisi Admin</div>
                <div class="kartu-antrean__nilai">{{ $ringkasanStatus['revisi'] ?? 0 }}</div>
            </div>
            <div class="kartu-antrean__tautan">Dikembalikan untuk perbaikan</div>
        </a>
    </div>

    {{-- Filter Status, Unit, Bulan & Tahun --}}
    <div class="kartu mb-4">
        <div class="kartu__badan">
            <form method="GET" action="{{ route('atasan.laporan.index') }}" class="grid-form align-items-end">
                <x-field label="Status Persetujuan" for="status">
                    <select id="status" name="status" class="masukan" onchange="this.form.submit()">
                        <option value="all" @selected($status === 'all')>Semua Status ({{ $ringkasanStatus['semua'] ?? 0 }})</option>
                        <option value="belum_disetujui" @selected($status === 'belum_disetujui')>Belum Disetujui ({{ $ringkasanStatus['belum_disetujui'] ?? 0 }})</option>
                        <option value="menunggu_persetujuan" @selected($status === 'menunggu_persetujuan')>Menunggu Persetujuan ({{ $ringkasanStatus['menunggu'] ?? 0 }})</option>
                        <option value="disetujui" @selected($status === 'disetujui')>Sudah Disetujui ({{ $ringkasanStatus['disetujui'] ?? 0 }})</option>
                        <option value="perlu_revisi" @selected($status === 'perlu_revisi')>Perlu Revisi Admin ({{ $ringkasanStatus['revisi'] ?? 0 }})</option>
                        <option value="draft" @selected($status === 'draft')>Draft Admin ({{ $ringkasanStatus['draft'] ?? 0 }})</option>
                    </select>
                </x-field>

                <x-field label="Unit Drone" for="tim_id">
                    <select id="tim_id" name="tim_id" class="masukan" onchange="this.form.submit()">
                        <option value="">Semua Unit Drone</option>
                        @foreach ($daftarTim as $t)
                            <option value="{{ $t->id }}" @selected((string) $timId === (string) $t->id)>
                                Unit {{ $t->drone?->nomor_drone ?? '-' }} &bull; {{ $t->nama_tim }}
                            </option>
                        @endforeach
                    </select>
                </x-field>

                <x-field label="Bulan" for="bulan">
                    <select id="bulan" name="bulan" class="masukan" onchange="this.form.submit()">
                        <option value="">Semua Bulan</option>
                        @for ($m = 1; $m <= 12; $m++)
                            <option value="{{ $m }}" @selected((int) $bulan === $m)>
                                {{ Carbon\Carbon::create(2026, $m, 1)->translatedFormat('F') }}
                            </option>
                        @endfor
                    </select>
                </x-field>

                <x-field label="Tahun" for="tahun">
                    <select id="tahun" name="tahun" class="masukan" onchange="this.form.submit()">
                        <option value="">Semua Tahun</option>
                        @for ($y = now()->year - 1; $y <= now()->year + 1; $y++)
                            <option value="{{ $y }}" @selected((int) $tahun === $y)>{{ $y }}</option>
                        @endfor
                    </select>
                </x-field>

                <div class="form-grup flex gap-2">
                    <button type="submit" class="tombol tombol--utama">
                        <i class="bi bi-funnel"></i> Filter
                    </button>
                    <a href="{{ route('atasan.laporan.index') }}" class="tombol tombol--garis">Reset</a>
                </div>
            </form>
        </div>
    </div>

    {{-- Daftar Laporan Operasional dari Admin --}}
    <div class="kartu">
        <div class="kartu__kepala flex justify-between items-center flex-wrap gap-2">
            <div>
                <h3 class="kartu__judul"><i class="bi bi-list-check teks-utama"></i> Daftar Laporan Operasional Unit</h3>
                <p class="teks-pudar teks-kecil mb-0">Menampilkan status persetujuan setiap berkas laporan yang sudah dibuat Admin (hanya pantau, unduh, &amp; setujui).</p>
            </div>
            <span class="lencana lencana--netral">{{ $daftarLaporan->total() }} Laporan</span>
        </div>

        <div class="tabel-bungkus">
            <table class="tabel">
                <thead>
                    <tr>
                        <th>Unit &amp; Berkas</th>
                        <th>Periode</th>
                        <th>Dibuat / Diajukan Admin</th>
                        <th class="angka">Pendapatan</th>
                        <th class="angka">Profit Bersih</th>
                        <th>Status Persetujuan</th>
                        <th>Pratinjau</th>
                        <th class="aksi">Detail</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($daftarLaporan as $lap)
                        @php
                            $st = $lap->status_persetujuan ?? \App\Models\EksporLaporan::STATUS_DRAFT;
                            $badgeClass = match ($st) {
                                'disetujui' => 'lencana--hijau',
                                'menunggu_persetujuan' => 'lencana--kuning',
                                'perlu_revisi' => 'lencana--merah',
                                default => 'lencana--netral',
                            };
                            $kunciRekap = $lap->tim_id ? ($lap->tim_id . '-' . $lap->periode_bulan . '-' . $lap->periode_tahun) : null;
                            $metric = $kunciRekap ? ($rekapKeuanganMap[$kunciRekap] ?? null) : null;
                        @endphp
                        <tr>
                            <td style="min-width: 210px; max-width: 280px;">
                                <div class="teks-tebal text-slate-900">
                                    Unit {{ $lap->drone?->nomor_drone ?? $lap->tim?->drone?->nomor_drone ?? '-' }}
                                    &bull; {{ $lap->tim?->nama_tim ?? 'Semua Unit' }}
                                </div>
                                <small class="teks-pudar d-block" style="word-break: break-word;">{{ $lap->nama_berkas }} ({{ $lap->jumlah_baris }} baris)</small>
                            </td>
                            <td>{{ Carbon\Carbon::create($lap->periode_tahun, $lap->periode_bulan, 1)->translatedFormat('F Y') }}</td>
                            <td>
                                <div>{{ $lap->pengaju?->nama_lengkap ?? $lap->pengekspor?->nama_lengkap ?? 'Admin' }}</div>
                                <small class="teks-pudar">{{ ($lap->waktu_pengajuan ?? $lap->waktu_ekspor)?->translatedFormat('d M Y, H:i') }} WIB</small>
                            </td>
                            <td class="angka font-semibold">
                                {{ $metric ? 'Rp ' . number_format($metric['pendapatan'], 0, ',', '.') : '-' }}
                            </td>
                            <td class="angka teks-tebal" style="color: {{ ($metric['profit'] ?? 0) < 0 ? '#dc2626' : '#059669' }};">
                                {{ $metric ? 'Rp ' . number_format($metric['profit'], 0, ',', '.') : '-' }}
                            </td>
                            <td>
                                <span class="lencana {{ $badgeClass }}">{{ $lap->label_status_persetujuan }}</span>
                                @if ($st === 'disetujui' && $lap->penyetuju)
                                    <div class="teks-sangat-kecil teks-pudar mt-1">
                                        Oleh {{ $lap->penyetuju->nama_lengkap }} &bull; {{ $lap->waktu_persetujuan?->translatedFormat('d M Y H:i') }}
                                    </div>
                                @elseif ($lap->catatan_atasan)
                                    <div class="teks-sangat-kecil teks-bahaya mt-1">Catatan: {{ $lap->catatan_atasan }}</div>
                                @endif
                            </td>
                            <td>
                                <div class="d-inline-flex gap-1">
                                    <a href="{{ route('ekspor.unduh', $lap) }}" class="tombol tombol--garis tombol--kecil" title="Unduh Excel">
                                        <i class="bi bi-file-earmark-excel teks-sukses"></i> Excel
                                    </a>
                                    <a href="{{ route('ekspor.unduh-pdf', $lap) }}" class="tombol tombol--garis tombol--kecil" title="Unduh PDF">
                                        <i class="bi bi-file-earmark-pdf teks-bahaya"></i> PDF
                                    </a>
                                </div>
                            </td>
                            <td class="aksi">
                                <a href="{{ route('atasan.laporan.show', $lap) }}" class="tombol tombol--utama tombol--kecil" title="Lihat rincian lengkap &amp; tentukan persetujuan">
                                    <i class="bi bi-eye"></i> Detail
                                </a>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="8">
                                <x-kosong ikon="bi-file-earmark-check" judul="Tidak Ada Laporan yang Cocok">
                                    Belum ada laporan dengan filter status/periode yang dipilih.
                                </x-kosong>
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        @if ($daftarLaporan->hasPages())
            <div class="kartu__kaki">
                {{ $daftarLaporan->links() }}
            </div>
        @endif
    </div>
@endsection
