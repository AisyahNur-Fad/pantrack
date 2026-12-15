@php
    $admin = $ringkasan['admin'] ?? [];
    $distrikList = $ringkasan['rekapDistrik'] ?? collect();
    $maxDistrikHa = max(1, $distrikList->max(fn ($d) => max($d->luas_target, $d->luas_realisasi)));
    $rekapTimList = ($ringkasan['rekapTim'] ?? collect())->sortByDesc('luas')->values();
    $maxTimHa = max(1, (float) ($rekapTimList->max('luas') ?? 0));
    $totalLuasTim = max(0, (float) $rekapTimList->sum('luas'));
    $anomaliBbm = $admin['anomaliBbm'] ?? [];
    $droneServis = $admin['droneMendekatiServis'] ?? collect();
    $spkMenunggu = (int) ($ringkasan['menunggu']['spk'] ?? 0);
    $bbmMenunggu = (int) ($ringkasan['menunggu']['bbm'] ?? 0);
    $isTerkunci = (bool) ($admin['isTerkunci'] ?? false);

    $safetyRatio = $admin['kasbonSafetyRatio'] ?? 0;
    $safetyStatus = $admin['kasbonSafetyStatus'] ?? 'aman';
    $badgeColor = match($safetyStatus) {
        'aman' => 'badge--hijau',
        'waspada' => 'badge--kuning',
        default => 'badge--merah',
    };
    $statusLabel = match($safetyStatus) {
        'aman' => 'Rasio Kasbon Aman (≤ 40%)',
        'waspada' => 'Rasio Kasbon Waspada (40-70%)',
        default => 'Rasio Kasbon Kritis (> 70%)',
    };
@endphp

{{-- 1. Header Periode Ringkas --}}
<div class="admin-kepala-bar">
    <div class="admin-kepala-judul-grup">
        <h1 class="admin-kepala-judul">Ringkasan Finansial &amp; Operasional</h1>
        <p class="admin-kepala-sub">
            {{ $sapaanWaktu }}, <strong>{{ $pengguna->nama_lengkap }}</strong> &middot; Pemantauan periode <strong>{{ $periode }}</strong>
        </p>
    </div>

    <div class="admin-kontrol-kanan">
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
</div>

{{-- Peringatan Radar Anomali Konsumsi BBM (> 1.50 L/Ha) --}}
@if (!empty($anomaliBbm))
    <div class="kartu-peringatan-klasik kartu-peringatan-klasik--bahaya">
        <div class="kartu-peringatan-klasik__kepala">
            <h3 class="kartu-peringatan-klasik__judul text-rose-800">
                <i class="bi bi-shield-exclamation text-rose-600"></i>
                Radar Anomali Rasio BBM: {{ count($anomaliBbm) }} Tim Melebihi Batas Wajar (&gt; 1.50 L/Ha)
            </h3>
            <span class="badge badge--merah">Perhatian Finansial</span>
        </div>
        <div class="kartu-peringatan-klasik__badan">
            <p class="text-xs text-rose-800 mb-3 font-medium">
                Tim berikut terdeteksi menggunakan bahan bakar genset di atas standar normal (1.20 L/Ha). Periksa kondisi genset atau verifikasi ulang bukti struk BBM:
            </p>
            <div class="grid-kolom-2">
                @foreach ($anomaliBbm as $anomali)
                    <div class="kartu-peringatan-klasik__item">
                        <div class="kartu-peringatan-klasik__item-konten">
                            <div class="font-bold text-slate-800 text-sm">{{ $anomali['nama_tim'] }}</div>
                            <div class="text-xs text-slate-500 mt-0.5">
                                Luas: <strong>{{ $format($anomali['luas_ha']) }} Ha</strong> &middot; BBM: <strong>{{ number_format($anomali['total_liter'], 1, ',', '.') }} L</strong>
                            </div>
                        </div>
                        <div class="text-right">
                            <div class="font-extrabold text-rose-600 text-sm">{{ $anomali['rasio_l_per_ha'] }} L/Ha</div>
                            <div class="text-xs text-rose-500 font-semibold">+{{ $anomali['kelebihan_persen'] }}% dari wajar</div>
                        </div>
                    </div>
                @endforeach
            </div>
        </div>
    </div>
@endif

{{-- 3. Baris 6 Kartu KPI Seimbang dalam 1 Baris Penuh --}}
<div class="admin-kpi-6">
    <a href="{{ route('ekspor.index', ['bulan' => $bulan, 'tahun' => $tahun]) }}" class="admin-kpi-kartu">
        <div class="admin-kpi-kartu__atas">
            <span class="admin-kpi-kartu__label">Total Nilai Pekerjaan</span>
            <span class="admin-kpi-kartu__ikon" style="background: #fef3c7; color: #b45309;"><i class="bi bi-cash-coin"></i></span>
        </div>
        <div class="admin-kpi-kartu__nilai" title="Rp {{ number_format($ringkasan['totalNilaiRealisasi'] ?? 0, 0, ',', '.') }}"><small class="admin-kpi-kartu__prefix">Rp</small>{{ number_format($ringkasan['totalNilaiRealisasi'] ?? 0, 0, ',', '.') }}</div>
        <div class="admin-kpi-kartu__sub" style="color: #05875a; font-weight: 600;">
            {{ $format($ringkasan['luasRealisasi']) }} Ha disetujui
        </div>
    </a>

    <a href="{{ route('keuangan.index', ['bulan' => $bulan, 'tahun' => $tahun]) }}" class="admin-kpi-kartu">
        <div class="admin-kpi-kartu__atas">
            <span class="admin-kpi-kartu__label">Pengeluaran Bon Unit</span>
            <span class="admin-kpi-kartu__ikon" style="background: #f1f5f9; color: #475569;"><i class="bi bi-receipt"></i></span>
        </div>
        <div class="admin-kpi-kartu__nilai" title="Rp {{ number_format($admin['totalPengeluaranBon'] ?? 0, 0, ',', '.') }}"><small class="admin-kpi-kartu__prefix">Rp</small>{{ number_format($admin['totalPengeluaranBon'] ?? 0, 0, ',', '.') }}</div>
        <div class="admin-kpi-kartu__sub">Rental, sparepart &amp; ops</div>
    </a>

    <a href="{{ route('keuangan.index', ['bulan' => $bulan, 'tahun' => $tahun]) }}" class="admin-kpi-kartu">
        <div class="admin-kpi-kartu__atas">
            <span class="admin-kpi-kartu__label">Kasbon Belum Lunas</span>
            <span class="admin-kpi-kartu__ikon" style="background: #eff6ff; color: #2563eb;"><i class="bi bi-person-lines-fill"></i></span>
        </div>
        <div class="admin-kpi-kartu__nilai" title="Rp {{ number_format($admin['kasbonBelumLunas'] ?? 0, 0, ',', '.') }}"><small class="admin-kpi-kartu__prefix">Rp</small>{{ number_format($admin['kasbonBelumLunas'] ?? 0, 0, ',', '.') }}</div>
        <div class="admin-kpi-kartu__sub">Bulan ini: Rp {{ number_format($admin['totalKasbonPeriode'] ?? 0, 0, ',', '.') }}</div>
    </a>

    <a href="{{ route('master.drone.index') }}" class="admin-kpi-kartu">
        <div class="admin-kpi-kartu__atas">
            <span class="admin-kpi-kartu__label">Drone Aktif Beroperasi</span>
            <span class="admin-kpi-kartu__ikon" style="background: #ecfdf5; color: #059669;"><i class="bi bi-cpu"></i></span>
        </div>
        <div class="admin-kpi-kartu__nilai">{{ $admin['droneAktif'] ?? 0 }} <small class="admin-kpi-kartu__satuan">/ {{ $admin['totalDrone'] ?? 0 }} Unit</small></div>
        <div class="admin-kpi-kartu__sub" style="color: {{ $droneServis->isNotEmpty() ? '#d97706' : '#05875a' }}; font-weight: 600;">
            {{ $droneServis->isNotEmpty() ? $droneServis->count() . ' unit mendekati servis' : 'Semua unit siap terbang' }}
        </div>
    </a>

    <a href="{{ route('bbm.index', ['status_verifikasi' => 'menunggu']) }}" class="admin-kpi-kartu">
        <div class="admin-kpi-kartu__atas">
            <span class="admin-kpi-kartu__label">Antrean Verifikasi</span>
            <span class="admin-kpi-kartu__ikon" style="background: #fef2f2; color: #dc2626;"><i class="bi bi-hourglass-split"></i></span>
        </div>
        <div class="admin-kpi-kartu__nilai">{{ $spkMenunggu + $bbmMenunggu }} <small class="admin-kpi-kartu__satuan">Menunggu</small></div>
        <div class="admin-kpi-kartu__sub">{{ $spkMenunggu }} SPK &middot; {{ $bbmMenunggu }} transaksi BBM</div>
    </a>

    <a href="{{ route('keuangan.index', ['bulan' => $bulan, 'tahun' => $tahun]) }}" class="admin-kpi-kartu">
        <div class="admin-kpi-kartu__atas">
            <span class="admin-kpi-kartu__label">Periode Buku</span>
            <span class="admin-kpi-kartu__ikon" style="background: {{ $isTerkunci ? '#fef2f2' : '#ecfdf5' }}; color: {{ $isTerkunci ? '#dc2626' : '#059669' }};">
                <i class="bi {{ $isTerkunci ? 'bi-lock-fill' : 'bi-unlock' }}"></i>
            </span>
        </div>
        <div class="admin-kpi-kartu__nilai" data-max-size="16" style="font-size: 16px;" title="{{ $periode }}">{{ $periode }}</div>
        <div class="admin-kpi-kartu__sub">
            <span class="badge {{ $isTerkunci ? 'badge--merah' : 'badge--hijau' }}" style="font-size: 10.5px;">
                {{ $isTerkunci ? 'TERKUNCI (CLOSED)' : 'TERBUKA (OPEN)' }}
            </span>
        </div>
    </a>
</div>

{{-- 4. Grid Card Besar Sama Tinggi & Lebar (2 Kolom) --}}
<div class="admin-dua-panel">

    {{-- 1. Kesehatan Finansial Kru & Rasio Keamanan Kasbon --}}
    <div class="admin-panel-kartu">
        <div class="admin-panel-kartu__kepala admin-panel-kartu__kepala--emerald">
            <div class="admin-panel-kartu__judul-wrap">
                <span class="admin-panel-kartu__ikon" style="background: #ffffff; color: #059669; box-shadow: 0 1px 2px rgba(15, 23, 42, 0.06);">
                    <i class="bi bi-shield-check"></i>
                </span>
                <div>
                    <h3 class="admin-panel-kartu__judul">Kesehatan Finansial Kru & Rasio Keamanan Kasbon</h3>
                    <p class="admin-panel-kartu__sub">Perbandingan kewajiban kasbon berjalan terhadap plafon premi terbang kru</p>
                </div>
            </div>
        </div>

        <div class="admin-panel-kartu__badan">
            <div style="margin-bottom: 10px;">
                <span class="badge {{ $badgeColor }}">
                    <i class="bi bi-check-circle-fill"></i> {{ $statusLabel }}
                </span>
            </div>
            <div class="admin-baris-daftar">
                <div class="admin-baris-item">
                    <div class="admin-baris-item__kiri">
                        <div class="admin-baris-item__judul">Total Kasbon Belum Lunas</div>
                        <div class="admin-baris-item__ket">
                            Pilot: Rp {{ number_format($admin['kasbonPilot'] ?? 0, 0, ',', '.') }} &middot; Helper: Rp {{ number_format($admin['kasbonHelper'] ?? 0, 0, ',', '.') }}
                        </div>
                    </div>
                    <span class="admin-baris-item__chip" style="background: #fef2f2; color: #b91c1c;">
                        Rp {{ number_format($admin['kasbonBelumLunas'] ?? 0, 0, ',', '.') }}
                    </span>
                </div>

                <div class="admin-baris-item">
                    <div class="admin-baris-item__kiri">
                        <div class="admin-baris-item__judul">Estimasi Hak Premi Terbang Kru</div>
                        <div class="admin-baris-item__ket">Plafon penjamin potongan slip gaji kru periode {{ $periode }}</div>
                    </div>
                    <span class="admin-baris-item__chip" style="background: #ecfdf5; color: #047857;">
                        Rp {{ number_format($admin['totalHakPremiKru'] ?? 0, 0, ',', '.') }}
                    </span>
                </div>

                <div class="admin-baris-item" style="flex-direction: column; align-items: stretch; gap: 8px;">
                    <div class="flex justify-between items-center text-xs font-bold">
                        <span class="text-slate-700">Rasio Kasbon terhadap Premi</span>
                        <span class="{{ $safetyStatus === 'aman' ? 'text-emerald-700' : ($safetyStatus === 'waspada' ? 'text-amber-600' : 'text-rose-600') }}">
                            {{ $safetyRatio }}%
                        </span>
                    </div>
                    <div style="background: #e2e8f0; height: 9px; border-radius: 999px; overflow: hidden;">
                        <div style="width: {{ min(100, $safetyRatio) }}%; height: 100%; background: {{ $safetyStatus === 'aman' ? '#10b981' : ($safetyStatus === 'waspada' ? '#f59e0b' : '#ef4444') }}; border-radius: 999px; transition: width 0.6s ease;"></div>
                    </div>
                    <div class="text-xs text-slate-500">
                        {{ $safetyStatus === 'aman' ? 'Kru memiliki margin penghasilan aman setelah potongan kasbon.' : 'Kru mendekati batas maksimal pinjaman. Batasi pengajuan kasbon baru.' }}
                    </div>
                </div>
            </div>
        </div>
    </div>

    {{-- 2. Antrean BBM Menunggu Verifikasi --}}
    <div class="admin-panel-kartu">
        <div class="admin-panel-kartu__kepala admin-panel-kartu__kepala--rose">
            <div class="admin-panel-kartu__judul-wrap">
                <span class="admin-panel-kartu__ikon" style="background: #ffffff; color: #dc2626; box-shadow: 0 1px 2px rgba(15, 23, 42, 0.06);">
                    <i class="bi bi-fuel-pump"></i>
                </span>
                <div>
                    <h3 class="admin-panel-kartu__judul">Antrean BBM Menunggu Verifikasi</h3>
                    <p class="admin-panel-kartu__sub">Validasi nota bahan bakar sebelum masuk pembukuan unit</p>
                </div>
            </div>
            <a href="{{ route('bbm.index', ['status_verifikasi' => 'menunggu']) }}" class="text-xs font-bold text-emerald-700 hover:underline whitespace-nowrap shrink-0">Semua BBM →</a>
        </div>
        <div class="admin-panel-kartu__badan" style="padding: 0;">
            @forelse ($admin['transaksiBbmMenunggu'] ?? [] as $tBbm)
                @if ($loop->first)
                    <div class="tabel-bungkus"><table class="tabel-mini-modern"><thead><tr><th>Tim &amp; Armada</th><th class="angka">Liter / Biaya</th><th class="angka">Aksi</th></tr></thead><tbody>
                @endif
                <tr>
                    <td>
                        <div class="font-bold text-slate-800">{{ $tBbm->tim->nama_tim ?? '-' }}</div>
                        <div class="text-xs text-slate-400">
                            {{ $tBbm->tanggal_transaksi?->translatedFormat('d M Y') }} &middot;
                            {{ $tBbm->jenisBbm->nama_bbm ?? 'Solar Genset' }}
                            @if (!empty($tBbm->nomor_struk_nota))
                                &middot; Nota: {{ $tBbm->nomor_struk_nota }}
                            @endif
                        </div>
                    </td>
                    <td class="angka">
                        <div class="font-bold text-slate-700">{{ number_format($tBbm->jumlah_liter, 1, ',', '.') }} L</div>
                        <div class="text-xs text-slate-500">Rp {{ number_format($tBbm->total_biaya ?? 0, 0, ',', '.') }}</div>
                    </td>
                    <td class="angka">
                        <a href="{{ route('bbm.show', $tBbm->id) }}" class="tombol tombol--garis tombol--kecil" style="padding: 5px 12px; font-size: 11.5px; white-space: nowrap;">
                            <i class="bi bi-shield-check"></i> Verifikasi
                        </a>
                    </td>
                </tr>
                @if ($loop->last)</tbody></table></div>@endif
            @empty
                <x-kosong rapat ikon="bi-check-all" judul="Semua transaksi BBM sudah diverifikasi" />
            @endforelse
        </div>
    </div>

    {{-- 3. Grafik Kinerja Target vs Realisasi per Distrik --}}
    <div class="admin-panel-kartu">
        <div class="admin-panel-kartu__kepala admin-panel-kartu__kepala--indigo">
            <div class="admin-panel-kartu__judul-wrap">
                <span class="admin-panel-kartu__ikon" style="background: #ffffff; color: #4f46e5; box-shadow: 0 1px 2px rgba(15, 23, 42, 0.06);">
                    <i class="bi bi-bar-chart-line"></i>
                </span>
                <div>
                    <h3 class="admin-panel-kartu__judul">Kinerja Target vs Realisasi per Distrik (Ha)</h3>
                    <p class="admin-panel-kartu__sub">{{ $totalLaporan }} total laporan &middot; {{ $jumlahDisetujui }} disetujui ({{ $persenDisetujui }}%)</p>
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

    {{-- 4. Kasbon Personil Terbaru --}}
    <div class="admin-panel-kartu">
        <div class="admin-panel-kartu__kepala admin-panel-kartu__kepala--blue">
            <div class="admin-panel-kartu__judul-wrap">
                <span class="admin-panel-kartu__ikon" style="background: #ffffff; color: #2563eb; box-shadow: 0 1px 2px rgba(15, 23, 42, 0.06);">
                    <i class="bi bi-cash-stack"></i>
                </span>
                <div>
                    <h3 class="admin-panel-kartu__judul">Kasbon Personil Terbaru</h3>
                    <p class="admin-panel-kartu__sub">Pinjaman kru tercatat pada periode {{ $periode }}</p>
                </div>
            </div>
            <a href="{{ route('keuangan.index', ['bulan' => $bulan, 'tahun' => $tahun]) }}" class="text-xs font-bold text-emerald-700 hover:underline whitespace-nowrap shrink-0">Kelola Kasbon →</a>
        </div>
        <div class="admin-panel-kartu__badan" style="padding: 0;">
            @forelse ($admin['kasbonTerbaru'] ?? [] as $k)
                @if ($loop->first)
                    <div class="tabel-bungkus"><table class="tabel-mini-modern"><thead><tr><th>Personil</th><th>Jumlah</th><th class="angka">Status</th></tr></thead><tbody>
                @endif
                <tr>
                    <td>
                        <div class="font-bold text-slate-800">{{ $k->nama_personil }}</div>
                        <div class="text-xs text-slate-400">{{ $k->tim->nama_tim ?? '-' }} &middot; {{ ucfirst($k->peran_kru) }}</div>
                    </td>
                    <td class="font-bold text-slate-700">Rp {{ number_format($k->jumlah_kasbon, 0, ',', '.') }}</td>
                    <td class="angka">
                        <span class="badge {{ $k->status_lunas ? 'badge--sukses' : 'badge--kuning' }}" style="font-size: 11px;">
                            {{ $k->status_lunas ? 'Lunas' : 'Belum Lunas' }}
                        </span>
                    </td>
                </tr>
                @if ($loop->last)</tbody></table></div>@endif
            @empty
                <x-kosong rapat ikon="bi-cash" judul="Belum ada catatan kasbon pada periode ini" />
            @endforelse
        </div>
    </div>

    {{-- 5. Grafik Donut Distribusi Status Laporan Realisasi --}}
    <div class="admin-panel-kartu">
        <div class="admin-panel-kartu__kepala admin-panel-kartu__kepala--amber">
            <div class="admin-panel-kartu__judul-wrap">
                <span class="admin-panel-kartu__ikon" style="background: #ffffff; color: #d97706; box-shadow: 0 1px 2px rgba(15, 23, 42, 0.06);">
                    <i class="bi bi-pie-chart-fill"></i>
                </span>
                <div>
                    <h3 class="admin-panel-kartu__judul">Distribusi Status Laporan Realisasi</h3>
                    <p class="admin-panel-kartu__sub">{{ $totalLaporan }} laporan tercatat pada periode {{ $periode }}</p>
                </div>
            </div>
            <a href="{{ route('realisasi.index', ['bulan' => $bulan, 'tahun' => $tahun]) }}" class="text-xs font-bold text-emerald-700 hover:underline whitespace-nowrap shrink-0">Semua Laporan →</a>
        </div>
        <div class="chart-kartu__badan">
            @if ($totalLaporan === 0)
                <x-kosong rapat ikon="bi-clipboard2" judul="Belum ada laporan realisasi pada periode ini" />
            @else
                <div class="chart-donut-wadah">
                    <div class="chart-donut-lingkaran">
                        <svg viewBox="0 0 120 120" class="chart-donut-svg">
                            <circle cx="60" cy="60" r="45" fill="none" stroke="#eef3f0" stroke-width="12" />
                            @foreach ($donutSegmen as $kode => $seg)
                                @if ($seg['stroke'] > 0)
                                    <a href="{{ route('realisasi.index', ['status' => $kode, 'bulan' => $bulan, 'tahun' => $tahun]) }}"
                                       aria-label="Lihat laporan {{ $seg['label'] }} ({{ $seg['jumlah'] }} laporan)">
                                        <circle cx="60" cy="60" r="45" fill="none"
                                                stroke="{{ $seg['warna'] }}"
                                                stroke-width="12"
                                                stroke-dasharray="{{ $seg['stroke'] }} {{ $kelilingDonut - $seg['stroke'] }}"
                                                stroke-dashoffset="{{ $seg['offset'] }}"
                                                class="chart-donut-segment"
                                                title="{{ $seg['label'] }}: {{ $seg['jumlah'] }} laporan ({{ $seg['persen'] }}%)" />
                                    </a>
                                @endif
                            @endforeach
                        </svg>
                        <a href="{{ route('realisasi.index', ['status' => 'disetujui', 'bulan' => $bulan, 'tahun' => $tahun]) }}"
                           class="chart-donut-tengah"
                           style="text-decoration: none; pointer-events: auto; cursor: pointer;"
                           title="Lihat laporan berstatus Disetujui">
                            <span class="chart-donut-tengah__persen">{{ $persenDisetujui }}%</span>
                            <span class="chart-donut-tengah__label">Disetujui</span>
                        </a>
                    </div>

                    <div class="chart-donut-daftar">
                        @foreach ($donutSegmen as $kode => $seg)
                            <a href="{{ route('realisasi.index', ['status' => $kode, 'bulan' => $bulan, 'tahun' => $tahun]) }}"
                               class="chart-donut-baris chart-donut-baris--tautan"
                               title="Buka daftar laporan {{ $seg['label'] }} ({{ $seg['jumlah'] }} laporan)">
                                <span class="chart-donut-baris__label">
                                    <span class="chart-donut-baris__titik" style="background: {{ $seg['warna'] }};"></span>
                                    {{ $seg['label'] }}
                                </span>
                                <span class="chart-donut-baris__nilai">
                                    <strong>{{ $seg['jumlah'] }}</strong>
                                    <span class="chart-donut-baris__persen">{{ $seg['persen'] }}%</span>
                                    <i class="bi bi-chevron-right text-slate-400 ms-1" style="font-size: 11px;"></i>
                                </span>
                            </a>
                        @endforeach
                    </div>
                </div>

                <div class="chart-bar-tumpuk" title="Distribusi Status Laporan">
                    @foreach ($donutSegmen as $kode => $seg)
                        @if ($seg['persen'] > 0)
                            <a href="{{ route('realisasi.index', ['status' => $kode, 'bulan' => $bulan, 'tahun' => $tahun]) }}"
                               class="chart-bar-tumpuk__segmen"
                               style="width: {{ $seg['persen'] }}%; background: {{ $seg['warna'] }}; display: block; height: 100%; cursor: pointer;"
                               title="{{ $seg['label'] }}: {{ $seg['jumlah'] }} laporan ({{ $seg['persen'] }}%)"></a>
                        @endif
                    @endforeach
                </div>
            @endif
        </div>
    </div>

    {{-- 6. Grafik Batang Horizontal Realisasi Pekerjaan per Tim --}}
    <div class="admin-panel-kartu">
        <div class="admin-panel-kartu__kepala admin-panel-kartu__kepala--teal">
            <div class="admin-panel-kartu__judul-wrap">
                <span class="admin-panel-kartu__ikon" style="background: #ffffff; color: #0d9488; box-shadow: 0 1px 2px rgba(15, 23, 42, 0.06);">
                    <i class="bi bi-bar-chart-steps"></i>
                </span>
                <div>
                    <h3 class="admin-panel-kartu__judul">Realisasi Pekerjaan per Tim / Armada (Ha)</h3>
                    <p class="admin-panel-kartu__sub">Total {{ $format($totalLuasTim) }} Ha dari {{ $rekapTimList->count() }} tim aktif periode {{ $periode }}</p>
                </div>
            </div>
            <a href="{{ route('ekspor.index', ['bulan' => $bulan, 'tahun' => $tahun]) }}" class="text-xs font-bold text-emerald-700 hover:underline whitespace-nowrap shrink-0">Rekap Unit →</a>
        </div>
        <div class="chart-kartu__badan">
            @if ($rekapTimList->isEmpty())
                <x-kosong rapat ikon="bi-diagram-3" judul="Belum ada realisasi tim disetujui periode ini" />
            @else
                <div class="admin-hbar-daftar">
                    @foreach ($rekapTimList as $timItem)
                        @php
                            $persenBar = min(100, max(4, round(($timItem->luas / $maxTimHa) * 100)));
                            $porsiTim = $totalLuasTim > 0 ? round(($timItem->luas / $totalLuasTim) * 100, 1) : 0;
                        @endphp
                        <div class="admin-hbar-item" title="{{ $timItem->nama }}: {{ $format($timItem->luas) }} Ha ({{ $timItem->jumlah_baris }} entri)">
                            <div class="admin-hbar-atas">
                                <span class="admin-hbar-nama">{{ $timItem->nama }}</span>
                                <span class="admin-hbar-meta">
                                    {{ $format($timItem->luas) }} Ha
                                    <small>({{ $porsiTim }}% &middot; {{ $timItem->jumlah_baris }} entri)</small>
                                </span>
                            </div>
                            <div class="admin-hbar-trek">
                                <div class="admin-hbar-isi" style="width: {{ $persenBar }}%;"></div>
                            </div>
                        </div>
                    @endforeach
                </div>
            @endif
        </div>
    </div>

</div>

{{-- Callout Info Operasional & Efisiensi BBM --}}
<div class="admin-callout-info" style="margin-top: 20px;">
    <i class="bi bi-info-circle-fill" style="color: #05875a; font-size: 16px; margin-top: 1px;"></i>
    <div style="flex: 1;">
        <strong style="color: #0f172a; display: block; margin-bottom: 2px;">Ringkasan Operasional &amp; Efisiensi BBM Armada</strong>
        Pemakaian BBM bulan {{ $periode }} tercatat <strong>{{ number_format($admin['totalBbmLiterBulan'] ?? 0, 1, ',', '.') }} L</strong>
        (rata-rata <strong>{{ $admin['rasioArmadaBbm'] ?? 0 }} L/Ha</strong>) dengan realisasi berjalan <strong>{{ $format($ringkasan['luasBulanBerjalan']) }} Ha</strong>.
        <a href="{{ route('ekspor.index', ['bulan' => $bulan, 'tahun' => $tahun]) }}" class="font-bold text-emerald-700 hover:underline" style="margin-left: 4px;">Buka Laporan Operasional →</a>
    </div>
</div>

@push('skrip')
<script>
(function () {
    function sesuaikanUkuranNilaiKpi() {
        const elemenNilai = document.querySelectorAll('.admin-kpi-6 .admin-kpi-kartu__nilai');
        elemenNilai.forEach(function (el) {
            const maxAttr = parseFloat(el.dataset.maxSize || '');
            el.style.fontSize = Number.isFinite(maxAttr) ? maxAttr + 'px' : '';

            let ukuran = parseFloat(window.getComputedStyle(el).fontSize);
            const batasMin = 11.5;

            while (el.scrollWidth > el.clientWidth + 1 && ukuran > batasMin) {
                ukuran -= 0.5;
                el.style.fontSize = ukuran + 'px';
            }
        });
    }

    document.addEventListener('DOMContentLoaded', sesuaikanUkuranNilaiKpi);
    window.addEventListener('resize', sesuaikanUkuranNilaiKpi);

    const gridKpi = document.querySelector('.admin-kpi-6');
    if (gridKpi && 'ResizeObserver' in window) {
        new ResizeObserver(sesuaikanUkuranNilaiKpi).observe(gridKpi);
    }
})();
</script>
@endpush
