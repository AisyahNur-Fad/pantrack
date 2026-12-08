@extends('layouts.guest')

@section('judul', 'Masuk')

@push('gaya')
<style>
    /* Kunci tinggi satu layar penuh dan cegah scrollbar di seluruh browser */
    html, body {
        height: 100vh !important;
        max-height: 100vh !important;
        margin: 0 !important;
        padding: 0 !important;
        overflow: hidden !important;
    }

    .login-page-shell {
        position: relative;
        height: 100vh;
        width: 100%;
        overflow: hidden;
        display: flex;
        align-items: center;
        justify-content: center;
        padding: 16px;
        background: #072118;
        font-family: 'Plus Jakarta Sans', 'Inter', system-ui, sans-serif;
    }

    /* Card Login Utama (Mengikuti Referensi Bersih + Aksen Atas Emerald) */
    .login-card-modern {
        position: relative;
        z-index: 10;
        width: 100%;
        max-width: 430px;
        background: rgba(252, 253, 253, 0.97);
        backdrop-filter: blur(20px) saturate(160%);
        -webkit-backdrop-filter: blur(20px) saturate(160%);
        border-radius: 24px;
        border: 1px solid rgba(255, 255, 255, 0.95);
        border-top: 4px solid #10b981;
        box-shadow: 0 25px 60px -15px rgba(0, 0, 0, 0.42), 0 0 0 1px rgba(255, 255, 255, 0.5);
        padding: 24px 28px 22px;
        box-sizing: border-box;
        transition: transform 0.25s ease, box-shadow 0.25s ease;
    }
    @media (min-width: 640px) {
        .login-card-modern {
            max-width: 444px;
            padding: 28px 34px 24px;
        }
    }

    /* Baris Logo PT. Panlibata (Ringkas di Bagian Atas Card) */
    .login-brand-bar {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 12px;
        padding-bottom: 14px;
        margin-bottom: 16px;
        border-bottom: 1px solid #eef2f6;
    }
    .login-brand-link {
        display: flex;
        align-items: center;
        gap: 10px;
        text-decoration: none;
    }
    .login-brand-logo {
        width: 38px;
        height: 38px;
        object-fit: contain;
        flex-shrink: 0;
        transition: transform 0.2s ease;
    }
    .login-brand-link:hover .login-brand-logo {
        transform: scale(1.05);
    }
    .login-brand-title {
        display: block;
        font-size: 15px;
        font-weight: 800;
        letter-spacing: 0.06em;
        color: #0f172a;
        line-height: 1.15;
    }
    .login-brand-sub {
        display: block;
        font-size: 10px;
        font-weight: 700;
        letter-spacing: 0.05em;
        text-transform: uppercase;
        color: #047857;
        margin-top: 2px;
    }
    .login-home-link {
        display: inline-flex;
        align-items: center;
        gap: 5px;
        font-size: 12px;
        font-weight: 600;
        color: #059669;
        text-decoration: none;
        transition: color 0.15s ease;
        white-space: nowrap;
    }
    .login-home-link:hover {
        color: #047857;
    }

    /* Pill Badge Otorisasi Sistem */
    .login-auth-pill {
        display: inline-flex;
        align-items: center;
        gap: 6px;
        padding: 5px 12px;
        border-radius: 9999px;
        background: #dcfce7;
        color: #047857;
        font-size: 12px;
        font-weight: 600;
        line-height: 1;
        margin-bottom: 12px;
    }
    .login-auth-pill i {
        font-size: 12.5px;
    }

    /* Judul & Subjudul */
    .login-card-heading {
        font-size: 25px;
        font-weight: 800;
        color: #0f172a;
        letter-spacing: -0.02em;
        line-height: 1.2;
        margin: 0 0 6px;
    }
    .login-card-subtitle {
        font-size: 13.5px;
        color: #64748b;
        line-height: 1.5;
        margin: 0 0 18px;
    }

    /* Form & Label */
    .login-form-stack {
        display: flex;
        flex-direction: column;
        gap: 15px;
    }
    .login-field-group {
        display: flex;
        flex-direction: column;
        gap: 6px;
        text-align: left;
    }
    .login-label-row {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 8px;
    }
    .login-field-label {
        font-size: 11px;
        font-weight: 700;
        letter-spacing: 0.05em;
        text-transform: uppercase;
        color: #1e293b;
        margin: 0;
    }
    .login-forgot-btn {
        background: transparent;
        border: none;
        padding: 0;
        font-size: 12px;
        font-weight: 600;
        color: #059669;
        cursor: pointer;
        transition: color 0.15s ease;
    }
    .login-forgot-btn:hover {
        color: #047857;
        text-decoration: underline;
    }

    /* Input Wrapper Presisi */
    .login-input-wrapper {
        position: relative;
        display: flex;
        align-items: stretch;
        width: 100%;
        height: 46px;
        background: #ffffff;
        border: 1.5px solid #e2e8f0;
        border-radius: 12px;
        box-sizing: border-box;
        transition: border-color 0.2s ease, box-shadow 0.2s ease;
        overflow: hidden;
    }
    .login-input-wrapper:hover {
        border-color: #cbd5e1;
    }
    .login-input-wrapper:focus-within {
        border-color: #059669 !important;
        box-shadow: 0 0 0 3.5px rgba(16, 185, 129, 0.16) !important;
        background: #ffffff !important;
    }
    .login-input-wrapper--error {
        border-color: #ef4444 !important;
        box-shadow: 0 0 0 3px rgba(239, 68, 68, 0.14) !important;
    }

    /* Ikon Kiri Emerald */
    .login-input-icon {
        width: 44px;
        display: flex;
        align-items: center;
        justify-content: center;
        flex-shrink: 0;
        color: #059669;
        font-size: 1.05rem;
        pointer-events: none;
    }
    .login-input-wrapper--error .login-input-icon {
        color: #ef4444;
    }

    /* Elemen Input */
    .login-input-field {
        flex: 1;
        height: 100%;
        width: 100%;
        border: none !important;
        outline: none !important;
        background: transparent !important;
        padding: 0 12px 0 0 !important;
        margin: 0 !important;
        font-size: 14px !important;
        font-weight: 500 !important;
        color: #0f172a !important;
        box-shadow: none !important;
        box-sizing: border-box !important;
    }
    .login-input-field::placeholder {
        color: #94a3b8 !important;
        font-weight: 400 !important;
    }
    .login-input-field:-webkit-autofill,
    .login-input-field:-webkit-autofill:hover,
    .login-input-field:-webkit-autofill:focus,
    .login-input-field:-webkit-autofill:active {
        -webkit-box-shadow: 0 0 0 1000px #ffffff inset !important;
        -webkit-text-fill-color: #0f172a !important;
        transition: background-color 5000s ease-in-out 0s !important;
    }

    /* Tombol Tampilkan / Sembunyikan Sandi */
    .login-input-action {
        width: 44px;
        height: 100%;
        display: flex;
        align-items: center;
        justify-content: center;
        flex-shrink: 0;
        background: transparent;
        border: none;
        color: #64748b;
        font-size: 1.05rem;
        cursor: pointer;
        outline: none;
        padding: 0;
        margin: 0;
        transition: color 0.15s ease, background-color 0.15s ease;
    }
    .login-input-action:hover {
        color: #0f172a;
        background: rgba(241, 245, 249, 0.7);
    }

    /* Checkbox Ingat Saya */
    .login-remember-row {
        display: flex;
        align-items: center;
        gap: 9px;
        margin-top: -2px;
    }
    .login-remember-check {
        width: 16px;
        height: 16px;
        border-radius: 4px;
        border: 1.5px solid #cbd5e1;
        accent-color: #05875a;
        cursor: pointer;
        margin: 0;
        flex-shrink: 0;
    }
    .login-remember-label {
        font-size: 12.5px;
        color: #475569;
        cursor: pointer;
        user-select: none;
    }

    /* Tombol Masuk Sistem (Rounded Rectangle Solid Emerald) */
    .login-btn-submit {
        width: 100%;
        height: 48px;
        display: flex;
        align-items: center;
        justify-content: center;
        gap: 10px;
        background: #05875a;
        color: #ffffff;
        font-size: 15px;
        font-weight: 700;
        border-radius: 12px;
        border: none;
        box-shadow: 0 6px 18px -4px rgba(5, 135, 90, 0.45);
        cursor: pointer;
        transition: background-color 0.2s ease, transform 0.15s ease, box-shadow 0.2s ease;
        text-decoration: none;
        margin-top: 2px;
    }
    .login-btn-submit:hover {
        background: #047857;
        transform: translateY(-1px);
        box-shadow: 0 10px 22px -4px rgba(4, 120, 87, 0.5);
    }
    .login-btn-submit:active {
        transform: translateY(0);
    }
    .login-btn-submit i {
        font-size: 16px;
        transition: transform 0.2s ease;
    }
    .login-btn-submit:hover i {
        transform: translateX(3px);
    }

    /* Footer Keamanan di Bawah Tombol */
    .login-security-footer {
        display: flex;
        align-items: center;
        justify-content: center;
        gap: 6px;
        margin-top: 18px;
        font-size: 12px;
        color: #64748b;
        text-align: center;
    }
    .login-security-footer i {
        color: #059669;
        font-size: 13.5px;
        flex-shrink: 0;
    }

    /* Kotak Bantuan Lupa Sandi & Notifikasi */
    .login-inline-alert {
        display: flex;
        align-items: flex-start;
        gap: 8px;
        padding: 10px 12px;
        border-radius: 10px;
        font-size: 12px;
        line-height: 1.45;
        background: #ecfdf5;
        border: 1px solid #a7f3d0;
        color: #065f46;
        margin-bottom: 14px;
    }
    .login-error-text {
        display: inline-flex;
        align-items: center;
        gap: 5px;
        font-size: 12px;
        font-weight: 500;
        color: #dc2626;
        margin-top: 2px;
    }
</style>
@endpush

@section('konten')
<main class="login-page-shell">
    {{-- Latar Belakang Perkebunan Sawit PANTRACK --}}
    <div class="absolute inset-0 z-0">
        <img src="{{ asset('storage/images/login.jpg') }}"
             alt="PANTRACK Drone Agrikultur Perkebunan Sawit"
             class="w-full h-full object-cover object-center filter brightness-[0.92] contrast-[1.05]">
    </div>
    <div class="absolute inset-0 z-0 bg-gradient-to-b from-black/45 via-black/25 to-[#072118]/70 pointer-events-none"></div>
    <div class="absolute inset-0 z-0 bg-[radial-gradient(ellipse_at_center,rgba(16,185,129,0.15),transparent_70%)] pointer-events-none"></div>

    {{-- Card Login --}}
    <div class="login-card-modern">

        {{-- Identitas Logo PT. Panlibata Andalas Bertuah --}}
        <div class="login-brand-bar">
            <a href="{{ route('landing') }}" class="login-brand-link">
                <img src="{{ asset('storage/images/logo.png') }}"
                     alt="Logo PT. Panlibata Andalas Bertuah"
                     class="login-brand-logo">
                <div>
                    <span class="login-brand-title">PANTRACK</span>
                    <span class="login-brand-sub">PT. Panlibata Andalas Bertuah</span>
                </div>
            </a>
            <a href="{{ route('landing') }}" class="login-home-link">
                <i class="bi bi-arrow-left"></i>
                <span>Beranda</span>
            </a>
        </div>

        {{-- Badge Otorisasi Sistem --}}
        <div class="login-auth-pill">
            <i class="bi bi-lock"></i>
            <span>Otorisasi Sistem</span>
        </div>

        {{-- Judul & Deskripsi --}}
        <h1 class="login-card-heading">Masuk ke Akun</h1>
        <p class="login-card-subtitle">
            Masukkan username atau email terdaftar beserta kata sandi Anda.
        </p>

        {{-- Notifikasi Info (Misal Logout) --}}
        @if (session('info'))
            <div class="login-inline-alert" role="status">
                <i class="bi bi-info-circle-fill" style="color: #059669; margin-top: 2px; flex-shrink: 0;"></i>
                <div>{{ session('info') }}</div>
            </div>
        @endif

        {{-- Info Bantuan Lupa Kata Sandi (Tersembunyi Awalnya) --}}
        <div id="info-lupa-sandi" class="login-inline-alert" style="display: none;" role="note">
            <i class="bi bi-shield-exclamation" style="color: #059669; margin-top: 2px; flex-shrink: 0;"></i>
            <div>Untuk pemulihan atau reset kata sandi, silakan hubungi <strong>Administrator PT. Panlibata Andalas Bertuah</strong>.</div>
        </div>

        {{-- Formulir Login --}}
        <form class="login-form-stack" method="POST" action="{{ route('login.proses') }}">
            @csrf

            {{-- Username atau Email --}}
            <div class="login-field-group">
                <label for="nama_pengguna" class="login-field-label">Username atau Email</label>
                <div class="login-input-wrapper {{ $errors->has('nama_pengguna') ? 'login-input-wrapper--error' : '' }}">
                    <div class="login-input-icon">
                        <i class="bi bi-person"></i>
                    </div>
                    <input type="text"
                           id="nama_pengguna"
                           name="nama_pengguna"
                           value="{{ old('nama_pengguna') }}"
                           autocomplete="username"
                           autofocus
                           required
                           placeholder="Contoh: admin atau nama@pantrack.id"
                           class="login-input-field">
                </div>
                @error('nama_pengguna')
                    <span class="login-error-text">
                        <i class="bi bi-exclamation-circle-fill"></i> {{ $message }}
                    </span>
                @enderror
            </div>

            {{-- Kata Sandi --}}
            <div class="login-field-group">
                <div class="login-label-row">
                    <label for="kata_sandi" class="login-field-label">Kata Sandi</label>
                    <button type="button" id="btn-lupa-sandi" class="login-forgot-btn">
                        Lupa kata sandi?
                    </button>
                </div>
                <div class="login-input-wrapper {{ $errors->has('kata_sandi') ? 'login-input-wrapper--error' : '' }}">
                    <div class="login-input-icon">
                        <i class="bi bi-lock"></i>
                    </div>
                    <input type="password"
                           id="kata_sandi"
                           name="kata_sandi"
                           autocomplete="current-password"
                           required
                           placeholder="••••••••"
                           class="login-input-field">
                    <button type="button"
                            class="login-input-action"
                            data-lihat-sandi="#kata_sandi"
                            aria-label="Tampilkan kata sandi"
                            tabindex="-1">
                        <i class="bi bi-eye"></i>
                    </button>
                </div>
                @error('kata_sandi')
                    <span class="login-error-text">
                        <i class="bi bi-exclamation-circle-fill"></i> {{ $message }}
                    </span>
                @enderror
            </div>

            {{-- Ingat Saya --}}
            <div class="login-remember-row">
                <input type="checkbox" id="ingat_saya" name="ingat_saya" value="1" class="login-remember-check">
                <label for="ingat_saya" class="login-remember-label">Ingat saya di perangkat ini</label>
            </div>

            {{-- Tombol Masuk --}}
            <button type="submit" class="login-btn-submit" data-cegah-ganda>
                <span>Masuk ke Sistem</span>
                <i class="bi bi-arrow-right"></i>
            </button>
        </form>

        {{-- Footer Keamanan --}}
        <div class="login-security-footer">
            <i class="bi bi-shield-check"></i>
            <span>Enkripsi SSL 256-Bit &bull; Keamanan Data Terjamin</span>
        </div>
    </div>
</main>
@endsection

@push('skrip')
<script>
    (function () {
        const btnLupa = document.getElementById('btn-lupa-sandi');
        const boxLupa = document.getElementById('info-lupa-sandi');
        if (btnLupa && boxLupa) {
            btnLupa.addEventListener('click', function () {
                boxLupa.style.display = boxLupa.style.display === 'none' ? 'flex' : 'none';
            });
        }

        const inputUser = document.getElementById('nama_pengguna');
        const checkIngat = document.getElementById('ingat_saya');
        const storageKey = 'pantrack_saved_username';
        if (inputUser && checkIngat) {
            try {
                const saved = localStorage.getItem(storageKey);
                if (saved && !inputUser.value) {
                    inputUser.value = saved;
                    checkIngat.checked = true;
                }
                const form = inputUser.closest('form');
                if (form) {
                    form.addEventListener('submit', function () {
                        if (checkIngat.checked && inputUser.value.trim()) {
                            localStorage.setItem(storageKey, inputUser.value.trim());
                        } else {
                            localStorage.removeItem(storageKey);
                        }
                    });
                }
            } catch (e) {}
        }
    })();
</script>
@endpush
