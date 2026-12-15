{{-- Navbar atas: tombol menu (mobile), judul halaman, tanggal, dan menu pengguna. --}}
@php
    $pengguna = auth()->user();
    $jumlahNotif = (int) ($totalAntreanNotif ?? 0);
    $labelNotifBase = $pengguna->adalahAtasan() ? 'Laporan Menunggu Persetujuan' : 'Antrean Pemeriksaan';
    $labelNotif = $jumlahNotif > 0 ? "{$labelNotifBase} ({$jumlahNotif})" : $labelNotifBase;
@endphp
<header class="navbar">
    <button type="button" class="navbar__menu" data-sidebar-toggle aria-label="Buka menu mobile">
        <i class="bi bi-list"></i>
    </button>

    <button type="button" class="navbar__ciut-tombol sembunyi-mobile" data-sidebar-ciut-toggle title="Ciutkan / Perluas Sidebar (Ctrl+B)">
        <i class="bi bi-text-indent-left"></i>
    </button>

    <div class="navbar__judul">PANTRACK <span class="teks-pudar">/</span> <strong>@yield('judul', 'Dashboard')</strong></div>

    <div class="navbar__ruang"></div>

    <div class="navbar__tanggal">
        <i class="bi bi-calendar3"></i>
        {{ now()->translatedFormat('l, d F Y') }}
    </div>

    <a href="{{ $pengguna->adalahAtasan() ? route('atasan.laporan.index', ['status' => 'belum_disetujui']) : route('realisasi.index') }}"
       class="navbar__notif-tombol"
       title="{{ $labelNotif }}"
       aria-label="{{ $labelNotif }}">
        <i class="bi bi-bell" aria-hidden="true"></i>
        @if ($jumlahNotif > 0)
            <span class="navbar__notif-titik" aria-hidden="true"></span>
        @endif
    </a>

    <div class="dropdown" data-dropdown>
        <button type="button" class="pengguna-tombol" data-dropdown-tombol aria-haspopup="true" aria-expanded="false">
            <span class="avatar">{{ $pengguna->inisial }}</span>
            <span class="pengguna-tombol__teks">
                <span class="pengguna-tombol__nama">{{ $pengguna->nama_lengkap }}</span>
                <span class="pengguna-tombol__peran">{{ $pengguna->label_peran }}</span>
            </span>
            <i class="bi bi-chevron-down teks-pudar"></i>
        </button>

        <div class="dropdown__menu" role="menu">
            <div class="dropdown__info">
                <strong>{{ $pengguna->nama_lengkap }}</strong>
                <span>{{ '@'.$pengguna->nama_pengguna }} · {{ $pengguna->label_peran }}</span>
            </div>
            <a href="{{ route('profil.index') }}" class="dropdown__tautan" role="menuitem">
                <i class="bi bi-person-gear"></i> Profil & Ganti Kata Sandi
            </a>
            <form method="POST" action="{{ route('logout') }}">
                @csrf
                <button type="submit" class="dropdown__aksi" role="menuitem">
                    <i class="bi bi-box-arrow-right"></i> Keluar
                </button>
            </form>
        </div>

    </div>
</header>
