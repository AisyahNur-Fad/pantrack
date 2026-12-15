@php
    $atasan = $ringkasan['atasan'] ?? [];
    $distrikList = $ringkasan['rekapDistrik'] ?? collect();
    $maxDistrikHa = max(1, $distrikList->max(fn ($d) => max($d->luas_target, $d->luas_realisasi)));
    $momLuas = $atasan['pertumbuhanLuasMoM'] ?? null;
    $momHasil = $atasan['pertumbuhanHasilMoM'] ?? null;
    $approvalStats = $atasan['ringkasanApproval'] ?? ['menunggu' => 0, 'disetujui' => 0, 'revisi' => 0, 'draft' => 0, 'total' => 0];
    $daftarLaporanPeriode = $atasan['daftarLaporanPeriode'] ?? collect();
    $rekapPerUnit = $atasan['rekapPerUnit'] ?? [];
    $rekapUnitMap = $atasan['rekapUnitMap'] ?? [];
@endphp

<div class="pekerja-atas-wadah">
    {{-- Welcome Banner Atasan (Ringkas & Rapi) --}}
    <div class="sapaan-modern">
        <div class="sapaan-modern__konten">
            <span class="sapaan-modern__peran">
                <i class="bi bi-person-badge"></i> {{ $pengguna->label_peran }} (Mode Pantau &amp; Persetujuan)
            </span>
            <h1 class="sapaan-modern__judul" style="margin-bottom: 4px;">{{ $sapaanWaktu }}, {{ $pengguna->nama_lengkap }}!</h1>
            <p class="sapaan-modern__deskripsi" style="margin-bottom: 0;">
                Pantau pendapatan &amp; profit bersih seluruh unit drone serta setujui laporan operasional Admin.
            </p>
        </div>
        <a href="{{ route('atasan.laporan.index', ['bulan' => $bulan, 'tahun' => $tahun]) }}" class="sapaan-modern__aksi">
            <i class="bi bi-check2-square"></i>
            <span>Laporan &amp; Persetujuan ({{ $approvalStats['menunggu'] ?? 0 }} Menunggu)</span>
        </a>
    </div>

    {{-- 3 Kartu Eksekutif Cepat (Header Berwarna & Proporsional) --}}
    <div class="antrean-grid antrean-grid--pekerja">
        <div class="kartu-antrean kartu-antrean--kuning kartu-antrean--berkepala">
            <div class="kartu-antrean__kepala">
                <span class="kartu-antrean__label">Capaian Target SPK</span>
                <div class="kartu-antrean__ikon"><i class="bi bi-graph-up-arrow"></i></div>
            </div>
            <div class="kartu-antrean__badan">
                <div class="kartu-antrean__nilai" style="margin: 0;">{{ $atasan['persenKetercapaian'] ?? 0 }}%</div>
                <div class="kartu-antrean__tautan whitespace-nowrap">Target: {{ $format($atasan['luasTargetSpk'] ?? $ringkasan['luasTargetSpk']) }} Ha</div>
            </div>
        </div>

        <div class="kartu-antrean kartu-antrean--biru kartu-antrean--berkepala">
            <div class="kartu-antrean__kepala">
                <span class="kartu-antrean__label">Efisiensi BBM</span>
                <div class="kartu-antrean__ikon"><i class="bi bi-droplet-half"></i></div>
            </div>
            <div class="kartu-antrean__badan">
                <div class="kartu-antrean__nilai" style="margin: 0;">{{ $atasan['rasioBbmPerHa'] ?? 0 }} <small style="font-size: 13px;">L/Ha</small></div>
                <div class="kartu-antrean__tautan whitespace-nowrap">
                    @if (isset($atasan['deltaRasioBbm']) && $atasan['deltaRasioBbm'] != 0)
                        {{ $atasan['deltaRasioBbm'] > 0 ? '+'.$atasan['deltaRasioBbm'] : $atasan['deltaRasioBbm'] }} L vs bln lalu
                    @else
                        Rasio Pemakaian Armada
                    @endif
                </div>
            </div>
        </div>

        <a href="{{ route('atasan.laporan.index', ['bulan' => $bulan, 'tahun' => $tahun]) }}" class="kartu-antrean kartu-antrean--hijau kartu-antrean--berkepala" title="Buka Persetujuan Laporan">
            <div class="kartu-antrean__kepala">
                <span class="kartu-antrean__label">Persetujuan Laporan</span>
                <div class="kartu-antrean__ikon"><i class="bi bi-check2-square"></i></div>
            </div>
            <div class="kartu-antrean__badan">
                <div class="kartu-antrean__nilai" style="margin: 0;">{{ $approvalStats['menunggu'] ?? 0 }} <small style="font-size: 13px;">Menunggu</small></div>
                <div class="kartu-antrean__tautan whitespace-nowrap">{{ $approvalStats['disetujui'] ?? 0 }} disetujui &middot; {{ $approvalStats['total'] ?? 0 }} arsip</div>
            </div>
        </a>
    </div>
</div>

{{-- Header Bagian Periode & Form Filter --}}
<div class="dasbor-bagian-kepala">
    <div>
        <h2 class="dasbor-bagian-judul">Ringkasan Eksekutif & Kinerja Makro</h2>
        <p class="dasbor-bagian-sub">Performa produktivitas dan estimasi finansial periode <strong>{{ $periode }}</strong></p>
    </div>

    <form method="GET" class="filter-periode-modern">
        <select name="bulan" data-kirim-otomatis aria-label="Bulan">
            @foreach (range(1, 12) as $b)
                <option value="{{ $b }}" @selected($b === $bulan)>{{ $namaBulan($b) }}</option>
            @endforeach
        </select>
        <span class="teks-pudar">/</span>
        <select name="tahun" data-kirim-otomatis aria-label="Tahun">
            @foreach (range(now()->year + 1, now()->year - 5) as $t)
                <option value="{{ $t }}" @selected($t === $tahun)>{{ $t }}</option>
            @endforeach
        </select>
        <button type="submit" class="tombol-filter"><i class="bi bi-funnel"></i> Terapkan</button>
    </form>
</div>

{{-- 4 Executive Metric Cards dengan Pertumbuhan MoM --}}
<div class="kpi-grid--4">
    <div class="kartu-kpi kartu-kpi--hijau">
        <div class="kartu-kpi__atas">
            <div class="kartu-kpi__ikon-box"><i class="bi bi-check2-circle"></i></div>
            <span class="kartu-kpi__tag">
                @if ($momLuas !== null)
                    <span style="color: {{ $momLuas >= 0 ? '#10b981' : '#ef4444' }};">
                        <i class="bi {{ $momLuas >= 0 ? 'bi-arrow-up-right' : 'bi-arrow-down-right' }}"></i>
                        {{ $momLuas > 0 ? '+'.$momLuas : $momLuas }}% MoM
                    </span>
                @else
                    Realisasi
                @endif
            </span>
        </div>
        <div>
            <div class="kartu-kpi__label">Total Luas Realisasi</div>
            <div class="kartu-kpi__nilai">{{ $format($atasan['luasRealisasi'] ?? $ringkasan['luasRealisasi']) }} <small>Ha</small></div>
        </div>
        <div class="kartu-kpi__bawah">
            <div class="kartu-kpi__keterangan"><span>MTD: {{ $format($ringkasan['luasBulanBerjalan']) }} Ha</span><i class="bi bi-graph-up"></i></div>
            <div class="kartu-kpi__progres"><div class="kartu-kpi__progres-isi" style="width: 85%;"></div></div>
        </div>
    </div>

    <div class="kartu-kpi kartu-kpi--kuning">
        <div class="kartu-kpi__atas">
            <div class="kartu-kpi__ikon-box"><i class="bi bi-cash-coin"></i></div>
            <span class="kartu-kpi__tag">
                @if ($momHasil !== null)
                    <span style="color: {{ $momHasil >= 0 ? '#10b981' : '#ef4444' }};">
                        <i class="bi {{ $momHasil >= 0 ? 'bi-arrow-up-right' : 'bi-arrow-down-right' }}"></i>
                        {{ $momHasil > 0 ? '+'.$momHasil : $momHasil }}% MoM
                    </span>
                @else
                    Pendapatan
                @endif
            </span>
        </div>
        <div>
            <div class="kartu-kpi__label">Total Nilai Pekerjaan</div>
            <div class="kartu-kpi__nilai" title="Rp {{ number_format($atasan['totalNilai'] ?? $ringkasan['totalNilaiRealisasi'], 0, ',', '.') }}"><small class="admin-kpi-kartu__prefix">Rp</small>{{ number_format($atasan['totalNilai'] ?? $ringkasan['totalNilaiRealisasi'], 0, ',', '.') }}</div>
        </div>
        <div class="kartu-kpi__bawah">
            <div class="kartu-kpi__keterangan"><span>Bruto seluruh distrik</span><i class="bi bi-calculator"></i></div>
            <div class="kartu-kpi__progres"><div class="kartu-kpi__progres-isi" style="width: 75%;"></div></div>
        </div>
    </div>

    <div class="kartu-kpi kartu-kpi--biru">
        <div class="kartu-kpi__atas">
            <div class="kartu-kpi__ikon-box"><i class="bi bi-shield-check"></i></div>
            <span class="kartu-kpi__tag">BAP 80%</span>
        </div>
        <div>
            <div class="kartu-kpi__label">Hasil Bersih 80% (BAP)</div>
            <div class="kartu-kpi__nilai" title="Rp {{ number_format($atasan['hasilBersih80'] ?? 0, 0, ',', '.') }}"><small class="admin-kpi-kartu__prefix">Rp</small>{{ number_format($atasan['hasilBersih80'] ?? 0, 0, ',', '.') }}</div>
        </div>
        <div class="kartu-kpi__bawah">
            <div class="kartu-kpi__keterangan"><span>Porsi unit (Investor 15% · Adm 5%)</span><i class="bi bi-pie-chart"></i></div>
            <div class="kartu-kpi__progres"><div class="kartu-kpi__progres-isi" style="width: 80%;"></div></div>
        </div>
    </div>

    <div class="kartu-kpi kartu-kpi--aksen">
        <div class="kartu-kpi__atas">
            <div class="kartu-kpi__ikon-box"><i class="bi bi-trophy"></i></div>
            <span class="kartu-kpi__tag">{{ $atasan['marginProfitPersen'] ?? 0 }}% Margin</span>
        </div>
        <div>
            <div class="kartu-kpi__label">Estimasi Profit Bersih</div>
            <div class="kartu-kpi__nilai" style="color: {{ ($atasan['totalProfitBersih'] ?? 0) < 0 ? '#dc2626' : '#0f172a' }};" title="Rp {{ number_format($atasan['totalProfitBersih'] ?? ($atasan['estimasiProfitBersih'] ?? 0), 0, ',', '.') }}">
                <small class="admin-kpi-kartu__prefix">Rp</small>{{ number_format($atasan['totalProfitBersih'] ?? ($atasan['estimasiProfitBersih'] ?? 0), 0, ',', '.') }}
            </div>
        </div>
        <div class="kartu-kpi__bawah">
            <div class="kartu-kpi__keterangan"><span>Biaya &amp; Gaji: Rp {{ number_format($atasan['totalPengeluaranBon'] ?? 0, 0, ',', '.') }}</span><i class="bi bi-stars"></i></div>
            <div class="kartu-kpi__progres"><div class="kartu-kpi__progres-isi" style="width: {{ max(0, min(100, $atasan['marginProfitPersen'] ?? 70)) }}%;"></div></div>
        </div>
    </div>
</div>

{{-- Widget Komposisi Omset & Skema Bagi Hasil Resmi BAP --}}
<div class="admin-panel-kartu" style="height: auto;">
    <div class="admin-panel-kartu__kepala admin-panel-kartu__kepala--teal">
        <div class="admin-panel-kartu__judul-wrap">
            <span class="admin-panel-kartu__ikon" style="background: #ffffff; color: #0d9488; box-shadow: 0 1px 2px rgba(15, 23, 42, 0.06);">
                <i class="bi bi-pie-chart-fill"></i>
            </span>
            <div>
                <h3 class="admin-panel-kartu__judul">Struktur Pendapatan &amp; Distribusi Hasil BAP Resmi (80% / 15% / 5%)</h3>
                <p class="admin-panel-kartu__sub">Komposisi omset pokok vs mapping dan pembagian kontrak resmi</p>
            </div>
        </div>
        <span class="lencana lencana--hijau whitespace-nowrap">{{ $periode }}</span>
    </div>
    <div class="admin-panel-kartu__badan" style="padding: 16px 20px;">
        <div class="bap-distribusi-grid">
            {{-- Kolom Kiri: Breakdown Pekerjaan Pokok vs Mapping Add-on --}}
            <div class="panel-klasik">
                <div class="text-xs font-bold text-slate-700 mb-2 flex justify-between items-center">
                    <span>Komposisi Sumber Pendapatan</span>
                    <span class="text-emerald-700 font-extrabold">Rp {{ number_format($atasan['totalNilai'] ?? 0, 0, ',', '.') }}</span>
                </div>
                {{-- Stacked Bar Omset --}}
                <div style="background: #e2e8f0; height: 10px; border-radius: 999px; overflow: hidden; display: flex; margin-bottom: 12px;">
                    <div style="width: {{ $atasan['persenPokok'] ?? 100 }}%; height: 100%; background: #10b981;" title="Pokok: {{ $atasan['persenPokok'] ?? 100 }}%"></div>
                    <div style="width: {{ $atasan['persenMapping'] ?? 0 }}%; height: 100%; background: #0284c7;" title="Mapping: {{ $atasan['persenMapping'] ?? 0 }}%"></div>
                </div>
                <div class="grid grid-cols-2 gap-3 text-xs">
                    <div style="background: #ffffff; border: 1px solid #e2e8f0; border-radius: 8px; padding: 8px 12px;">
                        <span class="text-slate-500 flex items-center gap-1.5"><span class="w-2 h-2 rounded-full bg-emerald-500 inline-block"></span> Aplikasi Pokok:</span>
                        <div class="font-extrabold text-slate-800 text-sm mt-0.5">Rp {{ number_format($atasan['nilaiPokok'] ?? 0, 0, ',', '.') }}</div>
                        <div class="text-slate-400 text-xs">{{ $atasan['persenPokok'] ?? 100 }}% kontribusi</div>
                    </div>
                    <div style="background: #ffffff; border: 1px solid #e2e8f0; border-radius: 8px; padding: 8px 12px;">
                        <span class="text-slate-500 flex items-center gap-1.5"><span class="w-2 h-2 rounded-full bg-sky-500 inline-block"></span> Mapping Add-on:</span>
                        <div class="font-extrabold text-slate-800 text-sm mt-0.5">Rp {{ number_format($atasan['nilaiMapping'] ?? 0, 0, ',', '.') }}</div>
                        <div class="text-slate-400 text-xs">{{ $atasan['persenMapping'] ?? 0 }}% kontribusi</div>
                    </div>
                </div>
            </div>

            {{-- Kolom Kanan: Distribusi Bagi Hasil BAP 80/15/5 --}}
            <div class="panel-klasik">
                <div class="text-xs font-bold text-slate-700 mb-2 flex justify-between items-center">
                    <span>Distribusi Berita Acara Pembayaran (BAP)</span>
                    <span class="text-slate-400 font-normal">Standar Kontrak Resmi</span>
                </div>
                <div style="display: flex; flex-direction: column; gap: 8px;">
                    <div style="display: flex; justify-content: space-between; align-items: center; background: #ffffff; border: 1px solid #d1fae5; border-radius: 8px; padding: 6px 12px; font-size: 12px;">
                        <span class="font-semibold text-emerald-900"><i class="bi bi-check-circle-fill text-emerald-600 mr-1"></i> Unit Operasional (80%)</span>
                        <span class="font-bold text-emerald-700">Rp {{ number_format($atasan['hasilBersih80'] ?? 0, 0, ',', '.') }}</span>
                    </div>
                    <div style="display: flex; justify-content: space-between; align-items: center; background: #ffffff; border: 1px solid #e2e8f0; border-radius: 8px; padding: 6px 12px; font-size: 12px;">
                        <span class="font-semibold text-slate-700"><i class="bi bi-people-fill text-blue-600 mr-1"></i> Investor / Pemilik Modal (15%)</span>
                        <span class="font-bold text-slate-700">Rp {{ number_format($atasan['investor15'] ?? 0, 0, ',', '.') }}</span>
                    </div>
                    <div style="display: flex; justify-content: space-between; align-items: center; background: #ffffff; border: 1px solid #e2e8f0; border-radius: 8px; padding: 6px 12px; font-size: 12px;">
                        <span class="font-semibold text-slate-700"><i class="bi bi-building text-amber-600 mr-1"></i> Administrasi PT (5%)</span>
                        <span class="font-bold text-slate-700">Rp {{ number_format($atasan['admPt5'] ?? 0, 0, ',', '.') }}</span>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

{{-- 1. Grafik Batang Komparasi Target vs Realisasi Per Distrik --}}
<div class="admin-panel-kartu" style="height: auto;">
    <div class="admin-panel-kartu__kepala admin-panel-kartu__kepala--indigo">
        <div class="admin-panel-kartu__judul-wrap">
            <span class="admin-panel-kartu__ikon" style="background: #ffffff; color: #4f46e5; box-shadow: 0 1px 2px rgba(15, 23, 42, 0.06);">
                <i class="bi bi-bar-chart-line"></i>
            </span>
            <div>
                <h3 class="admin-panel-kartu__judul">Kinerja Target vs Realisasi per Distrik (Ha)</h3>
                <p class="admin-panel-kartu__sub">Perbandingan target SPK terhadap realisasi disetujui</p>
            </div>
        </div>
    </div>
    <div class="chart-kartu__badan">
        @if ($distrikList->isEmpty())
            <x-kosong rapat ikon="bi-geo-alt" judul="Belum ada data distrik periode ini" />
        @else
            <div class="chart-kartu__legenda" style="justify-content: flex-end; margin-bottom: 12px;">
                <span class="chart-kartu__legenda-item chart-kartu__legenda-item--target">Target SPK</span>
                <span class="chart-kartu__legenda-item chart-kartu__legenda-item--realisasi">Realisasi Disetujui</span>
            </div>
            <div class="chart-komparasi-area">
                <div class="chart-komparasi-grid">
                    @foreach ($distrikList as $d)
                        @php
                            $tinggiTarget = min(100, max(8, round(($d->luas_target / $maxDistrikHa) * 100)));
                            $tinggiRealisasi = min(100, max(8, round(($d->luas_realisasi / $maxDistrikHa) * 100)));
                            $persenCapaian = $d->luas_target > 0 ? round(($d->luas_realisasi / $d->luas_target) * 100) : 0;
                        @endphp
                        <div class="chart-komparasi-kolom" title="{{ $d->nama }}: Target {{ $format($d->luas_target) }} Ha, Realisasi {{ $format($d->luas_realisasi) }} Ha ({{ $persenCapaian }}%)">
                            <div class="chart-komparasi-batang-group">
                                <div class="chart-batang chart-batang--target" style="height: {{ $tinggiTarget }}%;">
                                    <span class="chart-batang-nilai">{{ $format($d->luas_target) }}</span>
                                </div>
                                <div class="chart-batang chart-batang--realisasi" style="height: {{ $tinggiRealisasi }}%;">
                                    <span class="chart-batang-nilai">{{ $format($d->luas_realisasi) }}</span>
                                </div>
                            </div>
                            <div class="chart-komparasi-label">{{ $d->nama }}</div>
                            <div class="chart-komparasi-sub {{ $persenCapaian >= 100 ? 'text-emerald-700' : 'text-blue-600' }}">{{ $persenCapaian }}%</div>
                        </div>
                    @endforeach
                </div>
            </div>
        @endif
    </div>
</div>

{{-- 2. Dua Kolom: Status Laporan Multi-Segment Donut & Produktivitas Tiap Tim --}}
<div class="dasbor-split-bawah">
    {{-- Status Donut Multi-Segment --}}
    <div class="admin-panel-kartu">
        <div class="admin-panel-kartu__kepala admin-panel-kartu__kepala--amber">
            <div class="admin-panel-kartu__judul-wrap">
                <span class="admin-panel-kartu__ikon" style="background: #ffffff; color: #d97706; box-shadow: 0 1px 2px rgba(15, 23, 42, 0.06);">
                    <i class="bi bi-pie-chart-fill"></i>
                </span>
                <div>
                    <h3 class="admin-panel-kartu__judul">Status Laporan Realisasi</h3>
                    <p class="admin-panel-kartu__sub">Periode {{ $periode }}</p>
                </div>
            </div>
            <span class="text-xs font-semibold text-emerald-700 whitespace-nowrap shrink-0">
                Total: {{ $totalLaporan }} Laporan
            </span>
        </div>
        <div class="chart-kartu__badan">
            @if ($totalLaporan === 0)
                <x-kosong rapat ikon="bi-clipboard2" judul="Belum ada laporan pada periode ini" />
            @else
                <div class="chart-donut-wadah">
                    <div class="chart-donut-lingkaran">
                        <svg viewBox="0 0 120 120" class="chart-donut-svg">
                            <circle cx="60" cy="60" r="45" fill="none" stroke="#eef3f0" stroke-width="12" />
                            @foreach ($donutSegmen as $kode => $seg)
                                @if ($seg['stroke'] > 0)
                                    <circle cx="60" cy="60" r="45" fill="none"
                                            stroke="{{ $seg['warna'] }}"
                                            stroke-width="12"
                                            stroke-dasharray="{{ $seg['stroke'] }} {{ $kelilingDonut - $seg['stroke'] }}"
                                            stroke-dashoffset="{{ $seg['offset'] }}"
                                            class="chart-donut-segment"
                                            title="{{ $seg['label'] }}: {{ $seg['jumlah'] }} laporan ({{ $seg['persen'] }}%)" />
                                @endif
                            @endforeach
                        </svg>
                        <div class="chart-donut-tengah">
                            <span class="chart-donut-tengah__persen">{{ $persenDisetujui }}%</span>
                            <span class="chart-donut-tengah__label">Disetujui</span>
                        </div>
                    </div>
                    <div class="chart-donut-daftar">
                        @foreach ($donutSegmen as $kode => $seg)
                            <div class="chart-donut-baris">
                                <span class="chart-donut-baris__label">
                                    <span class="chart-donut-baris__titik" style="background: {{ $seg['warna'] }};"></span>
                                    {{ $seg['label'] }}
                                </span>
                                <span class="chart-donut-baris__nilai">
                                    <strong>{{ $seg['jumlah'] }}</strong>
                                    <span class="chart-donut-baris__persen">{{ $seg['persen'] }}%</span>
                                </span>
                            </div>
                        @endforeach
                    </div>
                </div>

                {{-- Proportional Stacked Bar --}}
                <div class="chart-bar-tumpuk" title="Distribusi Status Laporan">
                    @foreach ($donutSegmen as $kode => $seg)
                        @if ($seg['persen'] > 0)
                            <div class="chart-bar-tumpuk__segmen"
                                 style="width: {{ $seg['persen'] }}%; background: {{ $seg['warna'] }}; height: 100%;"
                                 title="{{ $seg['label'] }}: {{ $seg['jumlah'] }} laporan ({{ $seg['persen'] }}%)"></div>
                        @endif
                    @endforeach
                </div>
            @endif
        </div>
    </div>

    {{-- Tabel Ringkas Produktivitas Tiap Tim Lapangan --}}
    <div class="admin-panel-kartu">
        <div class="admin-panel-kartu__kepala admin-panel-kartu__kepala--blue">
            <div class="admin-panel-kartu__judul-wrap">
                <span class="admin-panel-kartu__ikon" style="background: #ffffff; color: #2563eb; box-shadow: 0 1px 2px rgba(15, 23, 42, 0.06);">
                    <i class="bi bi-people-fill"></i>
                </span>
                <div>
                    <h3 class="admin-panel-kartu__judul">Produktivitas Tiap Tim Lapangan</h3>
                    <p class="admin-panel-kartu__sub">Rekap petak &amp; luas disetujui {{ $periode }}</p>
                </div>
            </div>
        </div>
        <div class="admin-panel-kartu__badan" style="padding: 0;">
            @forelse ($ringkasan['rekapTim'] as $baris)
                @if ($loop->first)
                    <div class="tabel-bungkus"><table class="tabel-mini-modern"><thead><tr><th>Tim</th><th class="angka">Baris Petak</th><th class="angka">Realisasi (Ha)</th></tr></thead><tbody>
                @endif
                <tr>
                    <td class="font-bold text-slate-800">{{ $baris->nama }}</td>
                    <td class="angka text-slate-500">{{ $baris->jumlah_baris }} baris</td>
                    <td class="angka font-bold text-emerald-700">{{ $format($baris->luas) }} Ha</td>
                </tr>
                @if ($loop->last)</tbody></table></div>@endif
            @empty
                <x-kosong rapat ikon="bi-people" judul="Belum ada data tim periode ini" />
            @endforelse
        </div>
    </div>
</div>

{{-- 3. Rekap Total Keuangan Keseluruhan Per Unit Drone (Mode Pantau Atasan) --}}
<div class="admin-panel-kartu" style="height: auto;">
    <div class="admin-panel-kartu__kepala admin-panel-kartu__kepala--emerald">
        <div class="admin-panel-kartu__judul-wrap">
            <span class="admin-panel-kartu__ikon" style="background: #ffffff; color: #059669; box-shadow: 0 1px 2px rgba(15, 23, 42, 0.06);">
                <i class="bi bi-buildings"></i>
            </span>
            <div>
                <h3 class="admin-panel-kartu__judul">Ringkasan Pendapatan &amp; Profit Keseluruhan Per Unit ({{ $periode }})</h3>
                <p class="admin-panel-kartu__sub">Akumulasi pendapatan, pengeluaran bon, dan profit bersih seluruh armada</p>
            </div>
        </div>
        <span class="lencana lencana--netral whitespace-nowrap shrink-0">{{ count($rekapPerUnit) }} Unit Aktif</span>
    </div>
    <div class="admin-panel-kartu__badan" style="padding: 0;">
        @if ($rekapPerUnit === [])
            <x-kosong rapat ikon="bi-bar-chart" judul="Belum ada rekap keuangan unit pada periode ini" />
        @else
            <div class="tabel-bungkus">
                <table class="tabel-mini-modern">
                    <thead>
                        <tr>
                            <th>Unit</th>
                            <th>Distrik / Pilot</th>
                            <th class="angka">Realisasi</th>
                            <th class="angka">Total Pendapatan</th>
                            <th class="angka">Biaya &amp; Gaji</th>
                            <th class="angka">Profit Bersih</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($rekapPerUnit as $u)
                            <tr>
                                <td class="font-bold text-slate-900">Drone {{ $u['nomor_drone'] }}</td>
                                <td>{{ $u['distrik'] }} · <span class="text-slate-500">{{ $u['pilot'] }}</span></td>
                                <td class="angka">{{ number_format($u['luas_realisasi'], 2, ',', '.') }} Ha</td>
                                <td class="angka font-semibold">Rp {{ number_format($u['total_pendapatan'], 0, ',', '.') }}</td>
                                <td class="angka text-slate-600">Rp {{ number_format($u['total_pengeluaran'], 0, ',', '.') }}</td>
                                <td class="angka font-bold" style="color: {{ $u['profit_bersih'] < 0 ? '#dc2626' : '#059669' }};">
                                    Rp {{ number_format($u['profit_bersih'], 0, ',', '.') }}
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                    <tfoot>
                        <tr style="background: #f8fafc; font-weight: 700;">
                            <td colspan="2">TOTAL KESELURUHAN SEMUA UNIT</td>
                            <td class="angka">{{ number_format($atasan['luasRealisasi'] ?? 0, 2, ',', '.') }} Ha</td>
                            <td class="angka">Rp {{ number_format($atasan['totalNilai'] ?? 0, 0, ',', '.') }}</td>
                            <td class="angka">Rp {{ number_format($atasan['totalPengeluaranBon'] ?? 0, 0, ',', '.') }}</td>
                            <td class="angka" style="color: {{ ($atasan['totalProfitBersih'] ?? 0) < 0 ? '#dc2626' : '#059669' }};">
                                Rp {{ number_format($atasan['totalProfitBersih'] ?? 0, 0, ',', '.') }}
                            </td>
                        </tr>
                    </tfoot>
                </table>
            </div>
        @endif
    </div>
</div>

@push('skrip')
<script>
(function () {
    function sesuaikanUkuranNilaiKpiAtasan() {
        const elemenNilai = document.querySelectorAll('.kpi-grid--4 .kartu-kpi__nilai');
        elemenNilai.forEach(function (el) {
            el.style.fontSize = '';
            let ukuran = parseFloat(window.getComputedStyle(el).fontSize);
            const batasMin = 12;

            while (el.scrollWidth > el.clientWidth + 1 && ukuran > batasMin) {
                ukuran -= 0.5;
                el.style.fontSize = ukuran + 'px';
            }
        });
    }

    document.addEventListener('DOMContentLoaded', sesuaikanUkuranNilaiKpiAtasan);
    window.addEventListener('resize', sesuaikanUkuranNilaiKpiAtasan);

    const gridKpi = document.querySelector('.kpi-grid--4');
    if (gridKpi && 'ResizeObserver' in window) {
        new ResizeObserver(sesuaikanUkuranNilaiKpiAtasan).observe(gridKpi);
    }
})();
</script>
@endpush

{{-- 4. Persetujuan Laporan Operasional yang Dibuat Admin --}}
<div id="persetujuan-atasan" class="admin-panel-kartu" style="height: auto;">
    <div class="admin-panel-kartu__kepala {{ ($approvalStats['menunggu'] ?? 0) > 0 ? 'admin-panel-kartu__kepala--rose' : 'admin-panel-kartu__kepala--blue' }}">
        <div class="admin-panel-kartu__judul-wrap">
            <span class="admin-panel-kartu__ikon" style="background: #ffffff; color: {{ ($approvalStats['menunggu'] ?? 0) > 0 ? '#dc2626' : '#2563eb' }}; box-shadow: 0 1px 2px rgba(15, 23, 42, 0.06);">
                <i class="bi bi-check2-circle"></i>
            </span>
            <div>
                <h3 class="admin-panel-kartu__judul">Persetujuan Laporan Operasional Admin — {{ $periode }}</h3>
                <p class="admin-panel-kartu__sub">Pantau berkas laporan yang diterbitkan Admin untuk disetujui atau direvisi</p>
            </div>
        </div>
        <div class="flex gap-2 items-center flex-wrap">
            <span class="lencana lencana--kuning">{{ $approvalStats['menunggu'] ?? 0 }} Menunggu</span>
            <span class="lencana lencana--hijau">{{ $approvalStats['disetujui'] ?? 0 }} Disetujui</span>
            <a href="{{ route('atasan.laporan.index', ['bulan' => $bulan, 'tahun' => $tahun]) }}" class="tombol tombol--garis tombol--kecil">
                <i class="bi bi-funnel"></i> Filter Sudah / Belum Disetujui
            </a>
        </div>
    </div>
    <div class="admin-panel-kartu__badan" style="padding: 0;">
        @if ($daftarLaporanPeriode->isEmpty())
            <x-kosong rapat ikon="bi-file-earmark-check" judul="Belum ada laporan operasional Admin yang diterbitkan pada periode ini" />
        @else
            <div class="tabel-bungkus">
                <table class="tabel-mini-modern">
                    <thead>
                        <tr>
                            <th>Unit &amp; Berkas</th>
                            <th>Dibuat / Diajukan Admin</th>
                            <th class="angka">Profit Bersih</th>
                            <th>Status</th>
                            <th>Berkas</th>
                            <th class="aksi">Detail</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($daftarLaporanPeriode as $lap)
                            @php
                                $statusP = $lap->status_persetujuan ?? \App\Models\EksporLaporan::STATUS_DRAFT;
                                $unitMetric = $lap->tim_id ? ($rekapUnitMap[$lap->tim_id] ?? null) : null;
                                $badgeClass = match ($statusP) {
                                    'disetujui' => 'lencana--hijau',
                                    'menunggu_persetujuan' => 'lencana--kuning',
                                    'perlu_revisi' => 'lencana--merah',
                                    default => 'lencana--netral',
                                };
                            @endphp
                            <tr>
                                <td style="min-width: 200px; max-width: 260px;">
                                    <div class="font-bold text-slate-900">
                                        Unit {{ $lap->drone?->nomor_drone ?? $lap->tim?->drone?->nomor_drone ?? '-' }}
                                        &middot; {{ $lap->tim?->nama_tim ?? 'Semua Unit' }}
                                    </div>
                                    <div class="text-xs text-slate-500" style="word-break: break-word;">{{ $lap->nama_berkas }} ({{ $lap->jumlah_baris }} baris)</div>
                                </td>
                                <td>
                                    <div>{{ $lap->pengaju?->nama_lengkap ?? $lap->pengekspor?->nama_lengkap ?? 'Admin' }}</div>
                                    <div class="text-xs text-slate-400">
                                        {{ ($lap->waktu_pengajuan ?? $lap->waktu_ekspor)?->translatedFormat('d M Y H:i') }} WIB
                                    </div>
                                </td>
                                <td class="angka font-bold" style="color: {{ ($unitMetric['profit_bersih'] ?? 0) < 0 ? '#dc2626' : '#059669' }};">
                                    {{ $unitMetric ? 'Rp ' . number_format($unitMetric['profit_bersih'], 0, ',', '.') : '-' }}
                                </td>
                                <td>
                                    <span class="lencana {{ $badgeClass }}">{{ $lap->label_status_persetujuan }}</span>
                                    @if ($lap->catatan_atasan)
                                        <div class="text-xs text-rose-600 mt-1">Catatan: {{ $lap->catatan_atasan }}</div>
                                    @endif
                                </td>
                                <td>
                                    <div class="flex gap-1">
                                        <a href="{{ route('ekspor.unduh', $lap) }}" class="tombol tombol--garis tombol--kecil" title="Lihat / Unduh Excel">
                                            <i class="bi bi-file-earmark-excel teks-sukses"></i> Excel
                                        </a>
                                        <a href="{{ route('ekspor.unduh-pdf', $lap) }}" class="tombol tombol--garis tombol--kecil" title="Lihat / Unduh PDF">
                                            <i class="bi bi-file-earmark-pdf teks-bahaya"></i> PDF
                                        </a>
                                    </div>
                                </td>
                                <td class="aksi">
                                    <a href="{{ route('atasan.laporan.show', $lap) }}" class="tombol tombol--utama tombol--kecil" title="Buka detail laporan untuk menyetujui atau meminta revisi">
                                        <i class="bi bi-eye"></i> Detail
                                    </a>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </div>
</div>

@push('skrip')
<script>
(function () {
    function sesuaikanUkuranNilaiKpiAtasan() {
        const elemenNilai = document.querySelectorAll('.kpi-grid--4 .kartu-kpi__nilai');
        elemenNilai.forEach(function (el) {
            el.style.fontSize = '';
            let ukuran = parseFloat(window.getComputedStyle(el).fontSize);
            const batasMin = 12;

            while (el.scrollWidth > el.clientWidth + 1 && ukuran > batasMin) {
                ukuran -= 0.5;
                el.style.fontSize = ukuran + 'px';
            }
        });
    }

    document.addEventListener('DOMContentLoaded', sesuaikanUkuranNilaiKpiAtasan);
    window.addEventListener('resize', sesuaikanUkuranNilaiKpiAtasan);

    const gridKpi = document.querySelector('.kpi-grid--4');
    if (gridKpi && 'ResizeObserver' in window) {
        new ResizeObserver(sesuaikanUkuranNilaiKpiAtasan).observe(gridKpi);
    }
})();
</script>
@endpush
