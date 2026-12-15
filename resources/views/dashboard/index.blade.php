@extends('layouts.app')

@section('judul', 'Dashboard')

@php
    $format = fn ($angka) => number_format((float) $angka, 2, ',', '.');
    $namaBulan = fn (int $b) => \Carbon\Carbon::create(2000, $b, 1)->translatedFormat('F');
    $periode = $namaBulan($bulan).' '.$tahun;

    $jam = (int) now()->format('H');
    $sapaanWaktu = match (true) {
        $jam >= 4 && $jam < 11 => 'Selamat Pagi',
        $jam >= 11 && $jam < 15 => 'Selamat Siang',
        $jam >= 15 && $jam < 18 => 'Selamat Sore',
        default => 'Selamat Malam',
    };

    $statusLaporan = \App\Models\LaporanRealisasi::statusLaporan();
    $totalLaporan = array_sum($ringkasan['laporanPerStatus']);
    $jumlahDisetujui = $ringkasan['laporanPerStatus']['disetujui'] ?? 0;
    $persenDisetujui = $totalLaporan > 0 ? (int) round(($jumlahDisetujui / $totalLaporan) * 100) : 0;

    // Kalkulasi Arsitektur Multi-Segment Donut SVG
    $kelilingDonut = 282.74; // 2 * pi * 45
    $donutSegmen = [];
    $offsetAkumulasi = 0;
    $warnaStatusHex = [
        'disetujui' => '#10b981',
        'menunggu_pemeriksaan' => '#f59e0b',
        'perlu_perbaikan' => '#3b82f6',
        'draf' => '#94a3b8',
        'ditolak' => '#ef4444',
    ];

    foreach ($statusLaporan as $kode => $label) {
        $jml = $ringkasan['laporanPerStatus'][$kode] ?? 0;
        $persen = $totalLaporan > 0 ? ($jml / $totalLaporan) * 100 : 0;
        $stroke = ($persen / 100) * $kelilingDonut;
        $donutSegmen[$kode] = [
            'label' => $label,
            'jumlah' => $jml,
            'persen' => round($persen, 1),
            'stroke' => $stroke,
            'offset' => -$offsetAkumulasi,
            'warna' => $warnaStatusHex[$kode] ?? '#cbd5e1',
        ];
        $offsetAkumulasi += $stroke;
    }
@endphp

@section('konten')
@php
    $isAdminView = $pengguna->adalahAdmin();
    $isFullWidthView = true;
@endphp
<div class="{{ $isFullWidthView ? 'dasbor-penuh' : 'dasbor-grid' }} animasi-masuk">

    {{-- ==================== KOLOM KIRI (UTAMA) ==================== --}}
    <div class="dasbor-utama" @if ($isFullWidthView) style="width: 100%;" @endif>

        {{-- Partial Dashboard Sesuai Peran Pengguna --}}
        @if ($pengguna->adalahPekerjaLapangan())
            @include('dashboard.partials.pekerja')
        @elseif ($pengguna->adalahKepalaLapangan())
            @include('dashboard.partials.kepala')
        @elseif ($isAdminView)
            @include('dashboard.partials.admin')
        @else
            @include('dashboard.partials.atasan')
        @endif

        {{-- Banner Aksi Bawah Ekspor (Untuk Kepala & Atasan) --}}
        @if (!$pengguna->adalahPekerjaLapangan() && !$isAdminView)
            <div class="banner-tujuan">
                <div class="banner-tujuan__kiri">
                    <div class="banner-tujuan__ikon"><i class="bi bi-file-earmark-bar-graph"></i></div>
                    <div>
                        <div class="banner-tujuan__judul">{{ $pengguna->adalahAtasan() ? 'Laporan & Persetujuan Atasan' : 'Laporan Operasional Unit Drone' }}</div>
                        <div class="banner-tujuan__sub">Rekapitulasi operasional dan finansial per unit drone mencakup realisasi kerja, BBM, kas operasional, slip gaji kru, dan BAP resmi.</div>
                    </div>
                </div>
                <a href="{{ $pengguna->adalahAtasan() ? route('atasan.laporan.index') : route('ekspor.index') }}" class="banner-tujuan__tombol">
                    <span>{{ $pengguna->adalahAtasan() ? 'Cek Status & Approve' : 'Buka Laporan' }}</span>
                    <i class="bi bi-arrow-right"></i>
                </a>
            </div>
        @endif

    </div>

    {{-- ==================== KOLOM KANAN (SIDEBAR WIDGETS NON-ADMIN & NON-PEKERJA) ==================== --}}
    @if (!$isFullWidthView)
        <div class="dasbor-samping">
            @include('dashboard.partials.sidebar-info')
        </div>
    @endif

</div>
@endsection
