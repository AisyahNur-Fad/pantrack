{{-- Widget 1: Stok BBM per Tim --}}
<div class="admin-panel-kartu" style="height: auto;">
    <div class="admin-panel-kartu__kepala admin-panel-kartu__kepala--teal" style="min-height: 62px; padding: 12px 16px;">
        <div class="admin-panel-kartu__judul-wrap">
            <span class="admin-panel-kartu__ikon" style="width: 32px; height: 32px; font-size: 15px; background: #ffffff; color: #0d9488; box-shadow: 0 1px 2px rgba(15, 23, 42, 0.06);">
                <i class="bi bi-fuel-pump"></i>
            </span>
            <h3 class="admin-panel-kartu__judul" style="font-size: 14px;">Stok BBM per Tim</h3>
        </div>
        @if (!$pengguna->adalahPekerjaLapangan() && !$pengguna->adalahAtasan())
            <a href="{{ route('bbm.index') }}" class="text-xs font-bold text-emerald-700 hover:underline whitespace-nowrap shrink-0">Kelola →</a>
        @endif
    </div>
    <div class="admin-panel-kartu__badan" style="padding: 14px;">
        @forelse ($ringkasan['ringkasanBbm'] as $b)
            @if ($loop->first) <div class="bbm-daftar"> @endif
            <div class="bbm-item">
                <div class="bbm-item__tim">
                    <div class="bbm-item__ikon"><i class="bi bi-droplet-half"></i></div>
                    <div>
                        <div class="bbm-item__nama">{{ $b['tim']->nama_tim }}</div>
                        <div class="bbm-item__sub">Saldo Resmi Tangki</div>
                    </div>
                </div>
                <div class="bbm-item__saldo">
                    <div class="bbm-item__saldo-nilai">{{ number_format($b['saldo'], 2, ',', '.') }} L</div>
                    <div class="bbm-item__aliran">
                        <span class="teks-sukses" title="Masuk bulan ini">+{{ number_format($b['penerimaan_bulan_ini'], 1, ',', '.') }}L</span>
                        <span class="teks-pudar">/</span>
                        <span class="teks-bahaya" title="Penggunaan bulan ini">-{{ number_format($b['penggunaan_bulan_ini'], 1, ',', '.') }}L</span>
                    </div>
                </div>
            </div>
            @if ($loop->last) </div> @endif
        @empty
            <x-kosong rapat ikon="bi-fuel-pump" judul="Belum ada data BBM tim" />
        @endforelse
    </div>
</div>

{{-- Widget 3: Quick Links Sesuai Peran --}}
<div class="tautan-cepat-box">
    <div class="tautan-cepat-box__judul">Tautan Cepat</div>
    <div class="tautan-cepat-grid">
        @if ($pengguna->adalahPekerjaLapangan())
            <a href="{{ route('realisasi.create') }}" class="tautan-cepat-item tautan-cepat-item--hijau" title="Input Realisasi">
                <div class="tautan-cepat-item__ikon"><i class="bi bi-plus-circle"></i></div>
                <span class="tautan-cepat-item__label">Input Lap</span>
            </a>
            <a href="{{ route('bbm.create') }}" class="tautan-cepat-item tautan-cepat-item--kuning" title="Catat BBM">
                <div class="tautan-cepat-item__ikon"><i class="bi bi-fuel-pump"></i></div>
                <span class="tautan-cepat-item__label">Bon BBM</span>
            </a>
            <a href="{{ route('spk.index') }}" class="tautan-cepat-item tautan-cepat-item--biru" title="Daftar SPK Tim">
                <div class="tautan-cepat-item__ikon"><i class="bi bi-file-earmark-text"></i></div>
                <span class="tautan-cepat-item__label">SPK Tim</span>
            </a>
            <a href="{{ route('profil.index') }}" class="tautan-cepat-item tautan-cepat-item--ungu" title="Profil & Akun">
                <div class="tautan-cepat-item__ikon"><i class="bi bi-person-gear"></i></div>
                <span class="tautan-cepat-item__label">Profil</span>
            </a>
        @elseif ($pengguna->adalahKepalaLapangan())
            <a href="{{ route('spk.create') }}" class="tautan-cepat-item tautan-cepat-item--hijau" title="Buat SPK Baru">
                <div class="tautan-cepat-item__ikon"><i class="bi bi-file-earmark-plus"></i></div>
                <span class="tautan-cepat-item__label">Buat SPK</span>
            </a>
            <a href="{{ route('realisasi.index', ['status' => 'menunggu_pemeriksaan']) }}" class="tautan-cepat-item tautan-cepat-item--biru" title="Periksa Laporan">
                <div class="tautan-cepat-item__ikon"><i class="bi bi-clipboard2-check"></i></div>
                <span class="tautan-cepat-item__label">Periksa</span>
            </a>
            <a href="{{ route('master.drone.index') }}" class="tautan-cepat-item tautan-cepat-item--ungu" title="Armada Drone">
                <div class="tautan-cepat-item__ikon"><i class="bi bi-cpu"></i></div>
                <span class="tautan-cepat-item__label">Drone</span>
            </a>
            <a href="{{ route('master.petak.index') }}" class="tautan-cepat-item tautan-cepat-item--kuning" title="Master Petak">
                <div class="tautan-cepat-item__ikon"><i class="bi bi-grid-3x3"></i></div>
                <span class="tautan-cepat-item__label">Petak</span>
            </a>
        @elseif ($pengguna->adalahAdmin())
            <a href="{{ route('bbm.index', ['status_verifikasi' => 'menunggu']) }}" class="tautan-cepat-item tautan-cepat-item--kuning" title="Verifikasi BBM">
                <div class="tautan-cepat-item__ikon"><i class="bi bi-fuel-pump"></i></div>
                <span class="tautan-cepat-item__label">Verif BBM</span>
            </a>
            <a href="{{ route('keuangan.index') }}" class="tautan-cepat-item tautan-cepat-item--biru" title="Keuangan Unit & Kasbon">
                <div class="tautan-cepat-item__ikon"><i class="bi bi-wallet2"></i></div>
                <span class="tautan-cepat-item__label">Keuangan</span>
            </a>
            <a href="{{ route('ekspor.index') }}" class="tautan-cepat-item tautan-cepat-item--hijau" title="Laporan Operasional">
                <div class="tautan-cepat-item__ikon"><i class="bi bi-file-earmark-bar-graph"></i></div>
                <span class="tautan-cepat-item__label">Laporan</span>
            </a>
            <a href="{{ route('master.drone.index') }}" class="tautan-cepat-item tautan-cepat-item--ungu" title="Master Drone">
                <div class="tautan-cepat-item__ikon"><i class="bi bi-cpu"></i></div>
                <span class="tautan-cepat-item__label">Drone</span>
            </a>
        @else
            <a href="{{ route('lampiran.cek') }}" class="tautan-cepat-item tautan-cepat-item--hijau" title="Cek Lampiran Kapan Pun">
                <div class="tautan-cepat-item__ikon"><i class="bi bi-clipboard2-check"></i></div>
                <span class="tautan-cepat-item__label">Lampiran</span>
            </a>
            <a href="{{ route('atasan.laporan.index', ['status' => 'belum_disetujui']) }}" class="tautan-cepat-item tautan-cepat-item--kuning" title="Laporan Belum Disetujui">
                <div class="tautan-cepat-item__ikon"><i class="bi bi-hourglass-split"></i></div>
                <span class="tautan-cepat-item__label">Belum Acc</span>
            </a>
            <a href="{{ route('atasan.laporan.index', ['status' => 'disetujui']) }}" class="tautan-cepat-item tautan-cepat-item--biru" title="Laporan Sudah Disetujui">
                <div class="tautan-cepat-item__ikon"><i class="bi bi-patch-check"></i></div>
                <span class="tautan-cepat-item__label">Disetujui</span>
            </a>
            <a href="{{ route('atasan.laporan.index') }}" class="tautan-cepat-item tautan-cepat-item--ungu" title="Semua Laporan Bulanan">
                <div class="tautan-cepat-item__ikon"><i class="bi bi-file-earmark-check"></i></div>
                <span class="tautan-cepat-item__label">Semua Lap</span>
            </a>
        @endif
    </div>
</div>

