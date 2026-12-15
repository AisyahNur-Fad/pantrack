@extends('layouts.app')

@section('judul', 'Monitoring Periode & Laporan Operasional')

@section('konten')
    <x-halaman-kepala
        judul="Monitoring Periode & Laporan Operasional"
        deskripsi="Kelola periode closing bulanan, pantau progres operasional unit drone lintas bulan, dan terbitkan laporan keuangan resmi."
        ikon="bi-calendar2-range">
        <button type="button" class="tombol tombol--utama" onclick="bukaModalBuatPeriode()">
            <i class="bi bi-plus-lg"></i> Buat Periode Baru
        </button>
    </x-halaman-kepala>

    {{-- Banner Ketentuan Locking & Auto-Closing --}}
    <div class="kartu mb-4" style="border-left: 4px solid #059669; background: linear-gradient(135deg, #ecfdf5 0%, #ffffff 100%);">
        <div class="kartu__badan flex items-start gap-3" style="padding: 14px 18px;">
            <span class="inline-flex items-center justify-center w-9 h-9 rounded-lg bg-amber-100 text-amber-700 shrink-0">
                <i class="bi bi-lock-fill"></i>
            </span>
            <div class="text-xs text-slate-700 leading-relaxed">
                <strong class="text-slate-900">Ketentuan Locking &amp; Auto-Closing Periode:</strong>
                Ketika periode berstatus <span class="text-rose-700 font-bold">CLOSED (Terkunci)</span>, pencatatan kas &amp; kasbon baru dikunci agar pembukuan aman dan <strong>Laporan Keuangan Bulanan Resmi</strong> dapat diterbitkan untuk diajukan ke Atasan. Periode yang mengaktifkan <strong>Auto-Close</strong> akan terkunci otomatis setelah tanggal tutup terlewati.
            </div>
        </div>
    </div>

    {{-- 4 KPI Ringkas Lintas Periode --}}
    <div class="kpi-grid--4 mb-4">
        <div class="kartu-kpi kartu-kpi--biru">
            <div class="kartu-kpi__atas">
                <div class="kartu-kpi__ikon-box"><i class="bi bi-calendar3"></i></div>
                <span class="kartu-kpi__tag">Total</span>
            </div>
            <div>
                <div class="kartu-kpi__label">Total Periode Tercatat</div>
                <div class="kartu-kpi__nilai">{{ $ringkasanPeriode['total'] }} <small>Periode</small></div>
            </div>
        </div>

        <div class="kartu-kpi kartu-kpi--hijau">
            <div class="kartu-kpi__atas">
                <div class="kartu-kpi__ikon-box"><i class="bi bi-unlock"></i></div>
                <span class="kartu-kpi__tag">Berjalan</span>
            </div>
            <div>
                <div class="kartu-kpi__label">Periode Terbuka (OPEN)</div>
                <div class="kartu-kpi__nilai">{{ $ringkasanPeriode['terbuka'] }} <small>Periode</small></div>
            </div>
        </div>

        <div class="kartu-kpi kartu-kpi--kuning">
            <div class="kartu-kpi__atas">
                <div class="kartu-kpi__ikon-box"><i class="bi bi-lock-fill"></i></div>
                <span class="kartu-kpi__tag">Closing</span>
            </div>
            <div>
                <div class="kartu-kpi__label">Periode Terkunci (CLOSED)</div>
                <div class="kartu-kpi__nilai">{{ $ringkasanPeriode['terkunci'] }} <small>Periode</small></div>
            </div>
        </div>

        <div class="kartu-kpi kartu-kpi--aksen">
            <div class="kartu-kpi__atas">
                <div class="kartu-kpi__ikon-box"><i class="bi bi-hourglass-split"></i></div>
                <span class="kartu-kpi__tag">Persetujuan</span>
            </div>
            <div>
                <div class="kartu-kpi__label">Arsip Menunggu Atasan</div>
                <div class="kartu-kpi__nilai">{{ $ringkasanPeriode['menunggu_atasan'] }} <small>Berkas</small></div>
            </div>
        </div>
    </div>

    {{-- Level 1 Piramid: Tabel Status Periode Bulanan --}}
    <div class="kartu">
        {{-- Tab Status Periode (Gaya konsisten dengan Monitoring BBM) --}}
        <div class="flex flex-wrap items-center justify-between gap-2 px-6 pt-3 border-b border-blue-100" style="background: linear-gradient(135deg, #eef2ff 0%, #f0f9ff 100%);">
            <div class="flex flex-wrap gap-1.5">
                <a href="{{ route('ekspor.index', array_filter(['tahun' => $tahunFilter, 'cari' => $cari])) }}"
                   class="px-4 py-2.5 text-xs font-bold rounded-t-lg border border-b-0 transition {{ $statusFilter === 'semua' ? 'bg-white text-emerald-800 border-slate-200 shadow-xs' : 'bg-blue-100/50 text-slate-600 border-blue-200/70 hover:bg-white/75' }}">
                    Semua Status <span class="ml-1 px-1.5 py-0.5 rounded-full text-[11px] bg-slate-100 text-slate-700">{{ $ringkasanPeriode['total'] }}</span>
                </a>
                <a href="{{ route('ekspor.index', array_filter(['status' => 'terbuka', 'tahun' => $tahunFilter, 'cari' => $cari])) }}"
                   class="px-4 py-2.5 text-xs font-bold rounded-t-lg border border-b-0 transition {{ $statusFilter === 'terbuka' ? 'bg-white text-emerald-800 border-slate-200 shadow-xs' : 'bg-blue-100/50 text-slate-600 border-blue-200/70 hover:bg-white/75' }}">
                    <span class="inline-block w-2 h-2 rounded-full bg-emerald-500 mr-1"></span> Berjalan (Open)
                    <span class="ml-1 px-1.5 py-0.5 rounded-full text-[11px] bg-emerald-50 text-emerald-700">{{ $ringkasanPeriode['terbuka'] }}</span>
                </a>
                <a href="{{ route('ekspor.index', array_filter(['status' => 'terkunci', 'tahun' => $tahunFilter, 'cari' => $cari])) }}"
                   class="px-4 py-2.5 text-xs font-bold rounded-t-lg border border-b-0 transition {{ $statusFilter === 'terkunci' ? 'bg-white text-emerald-800 border-slate-200 shadow-xs' : 'bg-blue-100/50 text-slate-600 border-blue-200/70 hover:bg-white/75' }}">
                    <i class="bi bi-lock-fill text-amber-600 mr-1"></i> Terkunci (Closed)
                    <span class="ml-1 px-1.5 py-0.5 rounded-full text-[11px] bg-amber-50 text-amber-700">{{ $ringkasanPeriode['terkunci'] }}</span>
                </a>
            </div>
            <span class="text-xs font-semibold text-slate-500 pb-2">Total {{ $daftarPeriode->count() }} periode ditampilkan</span>
        </div>

        {{-- Bilah Filter Ringkas --}}
        <form method="GET" action="{{ route('ekspor.index') }}" class="bilah-alat">
            @if ($statusFilter !== 'semua')
                <input type="hidden" name="status" value="{{ $statusFilter }}">
            @endif
            <div class="cari-bungkus">
                <i class="bi bi-search"></i>
                <input type="search" name="cari" value="{{ $cari }}" class="masukan" placeholder="Cari nama periode…">
            </div>

            <select name="tahun" class="masukan" data-kirim-otomatis aria-label="Filter Tahun">
                <option value="">Semua Tahun</option>
                @foreach ($daftarTahun as $t)
                    <option value="{{ $t }}" @selected($tahunFilter === $t)>Tahun {{ $t }}</option>
                @endforeach
            </select>

            <button type="submit" class="tombol tombol--utama"><i class="bi bi-funnel"></i> Terapkan</button>
            @if ($cari !== '' || $tahunFilter || $statusFilter !== 'semua')
                <a href="{{ route('ekspor.index') }}" class="tombol tombol--garis"><i class="bi bi-x-lg"></i> Reset</a>
            @endif
        </form>

        <div class="tabel-bungkus">
            <table class="tabel ekspor-tabel-periode">
                <thead>
                    <tr>
                        <th style="min-width: 175px;">Nama Periode</th>
                        <th>Rentang Tanggal &amp; Auto-Close</th>
                        <th>Status Periode</th>
                        <th>Ringkasan Operasional Unit</th>
                        <th class="aksi">Aksi</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($daftarPeriode as $p)
                        @php
                            $kunci = $p->periode_tahun . '-' . $p->periode_bulan;
                            $rel = $realisasiPerPeriode->get($kunci);
                            $ars = $arsipPerPeriode->get($kunci);
                            $mulai = $p->tanggalMulaiEfektif();
                            $tutup = $p->tanggalTutupEfektif();
                            $terkunci = $p->status === \App\Models\PenutupanPeriode::STATUS_TERKUNCI;
                            $payloadEdit = [
                                'url_update' => route('ekspor.periode.update', $p),
                                'nama_periode' => $p->labelNama(),
                                'tanggal_mulai' => $mulai->format('Y-m-d'),
                                'tanggal_tutup' => $tutup->format('Y-m-d'),
                                'auto_close' => (bool) ($p->auto_close ?? true),
                                'catatan' => $p->catatan ?? '',
                            ];
                            $payloadToggle = [
                                'url' => route('ekspor.periode.toggle', $p),
                                'nama' => $p->labelNama(),
                                'sedang_terkunci' => $terkunci,
                            ];
                        @endphp
                        <tr>
                            <td>
                                <div class="flex items-center gap-2 flex-wrap">
                                    <a href="{{ route('ekspor.periode.show', $p) }}" class="font-bold text-slate-900 hover:text-emerald-700">
                                        {{ $p->labelNama() }}
                                    </a>
                                    @if ($p->isAktifBerjalan())
                                        <span class="lencana lencana--hijau" style="font-size: 10.5px;">Aktif</span>
                                    @endif
                                </div>
                                @if ($p->catatan)
                                    <div class="text-xs text-slate-500 mt-0.5">{{ \Illuminate\Support\Str::limit($p->catatan, 55) }}</div>
                                @endif
                            </td>
                            <td style="white-space: nowrap;">
                                <div class="font-semibold text-slate-800">
                                    {{ $mulai->translatedFormat('d M Y') }} &ndash; {{ $tutup->translatedFormat('d M Y') }}
                                </div>
                                <div class="text-xs text-slate-500 mt-0.5 flex items-center gap-1.5">
                                    <span>Durasi: {{ $p->durasiHari() }} hari</span>
                                    <span>&middot;</span>
                                    @if ($p->auto_close)
                                        <span class="text-emerald-700 font-semibold" title="Otomatis menutup setelah {{ $tutup->translatedFormat('d M Y') }}">
                                            <i class="bi bi-clock-history"></i> Auto-Close
                                        </span>
                                    @else
                                        <span class="text-slate-400">Manual</span>
                                    @endif
                                </div>
                            </td>
                            <td style="white-space: nowrap;">
                                @if ($terkunci)
                                    <span class="lencana lencana--kuning">
                                        <i class="bi bi-lock-fill"></i> CLOSED (Terkunci)
                                    </span>
                                @else
                                    <span class="lencana lencana--hijau">
                                        <span class="inline-block w-2 h-2 rounded-full bg-emerald-500"></span> OPEN (Berjalan)
                                    </span>
                                @endif
                            </td>
                            <td>
                                <div class="text-xs font-semibold text-slate-800">
                                    {{ (int) ($rel->unit_aktif ?? 0) }}/{{ $jumlahUnitAktif }} unit ada realisasi
                                    &middot; <span class="text-emerald-700">{{ number_format((float) ($rel->total_ha ?? 0), 2, ',', '.') }} Ha</span>
                                </div>
                                <div class="text-xs text-slate-500 mt-0.5">
                                    {{ (int) ($ars->total_arsip ?? 0) }} arsip terbit
                                    @if ((int) ($ars->disetujui ?? 0) > 0)
                                        &middot; <span class="text-emerald-700 font-semibold">{{ (int) $ars->disetujui }} disetujui</span>
                                    @endif
                                    @if ((int) ($ars->menunggu ?? 0) > 0)
                                        &middot; <span class="text-amber-600 font-semibold">{{ (int) $ars->menunggu }} menunggu Atasan</span>
                                    @endif
                                </div>
                            </td>
                            <td class="aksi">
                                <div class="ekspor-aksi-grup">
                                    <a href="{{ route('ekspor.periode.show', $p) }}"
                                       class="tombol tombol--utama tombol--kecil ekspor-aksi-btn"
                                       title="Lihat rekap operasional seluruh unit drone pada periode ini">
                                        <i class="bi bi-eye"></i> Detail
                                    </a>

                                    <button type="button"
                                            class="tombol tombol--garis tombol--kecil ekspor-aksi-btn"
                                            style="{{ $terkunci ? 'border-color: #10b981; color: #047857; background: #ecfdf5;' : 'border-color: #f59e0b; color: #b45309; background: #fffbeb;' }}"
                                            onclick='bukaModalTogglePeriode(@json($payloadToggle))'
                                            title="{{ $terkunci ? 'Buka kembali periode agar dapat diedit' : 'Tutup / Closing periode ini' }}">
                                        <i class="bi {{ $terkunci ? 'bi-unlock' : 'bi-lock' }}"></i> {{ $terkunci ? 'Buka' : 'Tutup' }}
                                    </button>

                                    <button type="button"
                                            class="tombol tombol--garis tombol--kecil ekspor-aksi-btn"
                                            onclick='bukaModalEditPeriode(@json($payloadEdit))'
                                            title="Ubah rentang tanggal atau pengaturan auto-closing">
                                        <i class="bi bi-pencil"></i> Edit
                                    </button>

                                    @if (! $terkunci && (int) ($ars->total_arsip ?? 0) === 0)
                                        <form method="POST"
                                              action="{{ route('ekspor.periode.destroy', $p) }}"
                                              data-konfirmasi="Hapus {{ $p->labelNama() }} dari daftar monitoring?"
                                              data-konfirmasi-judul="Konfirmasi Hapus Periode">
                                            @csrf
                                            @method('DELETE')
                                            <button type="submit" class="tombol tombol--garis tombol--kecil teks-bahaya ekspor-aksi-btn" style="border-color: #fecdd3; background: #fff1f2;" title="Hapus periode">
                                                <i class="bi bi-trash"></i> Hapus
                                            </button>
                                        </form>
                                    @endif
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="5">
                                <x-kosong ikon="bi-calendar2-x" judul="Belum Ada Periode Operasional">
                                    Klik tombol <strong>"Buat Periode Baru"</strong> di kanan atas untuk menambahkan periode monitoring bulanan &amp; jadwal auto-closing.
                                </x-kosong>
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>

    {{-- Modal 1: Buat Periode Baru --}}
    <dialog id="dialog-buat-periode" class="dialog" style="width: min(540px, calc(100vw - 32px)); text-align: left;">
        <form method="POST" action="{{ route('ekspor.periode.store') }}">
            @csrf
            <div class="flex items-start justify-between gap-3 px-6 py-4 border-b border-emerald-100" style="background: linear-gradient(135deg, #ecfdf5 0%, #f0fdfa 100%);">
                <div>
                    <h2 class="text-base font-bold text-slate-900">Buat Periode Operasional Baru</h2>
                    <p class="text-xs text-slate-500 mt-0.5">Tentukan bulan acuan, rentang tanggal, serta jadwal tutup otomatis.</p>
                </div>
                <button type="button" class="tombol tombol--garis tombol--kecil" onclick="document.getElementById('dialog-buat-periode').close()" aria-label="Tutup">
                    <i class="bi bi-x-lg"></i>
                </button>
            </div>

            <div class="p-6 space-y-4">
                <div class="grid grid-cols-2 gap-3">
                    <div class="form-grup">
                        <label for="buat_bulan" class="form-label">Bulan <span class="wajib">*</span></label>
                        <select id="buat_bulan" name="periode_bulan" class="masukan" onchange="isiOtomatisRentangBuat()">
                            @for ($m = 1; $m <= 12; $m++)
                                <option value="{{ $m }}" @selected($m === now()->month)>{{ Carbon\Carbon::create(2026, $m, 1)->translatedFormat('F') }}</option>
                            @endfor
                        </select>
                    </div>
                    <div class="form-grup">
                        <label for="buat_tahun" class="form-label">Tahun <span class="wajib">*</span></label>
                        <select id="buat_tahun" name="periode_tahun" class="masukan" onchange="isiOtomatisRentangBuat()">
                            @for ($y = now()->year - 1; $y <= now()->year + 2; $y++)
                                <option value="{{ $y }}" @selected($y === now()->year)>{{ $y }}</option>
                            @endfor
                        </select>
                    </div>
                </div>

                <div class="form-grup">
                    <label for="buat_nama" class="form-label">Nama Periode</label>
                    <input type="text" id="buat_nama" name="nama_periode" class="masukan" placeholder="Contoh: Periode Desember 2026">
                </div>

                <div class="grid grid-cols-2 gap-3">
                    <div class="form-grup">
                        <label for="buat_mulai" class="form-label">Tanggal Mulai <span class="wajib">*</span></label>
                        <input type="date" id="buat_mulai" name="tanggal_mulai" class="masukan" required>
                    </div>
                    <div class="form-grup">
                        <label for="buat_tutup" class="form-label">Tanggal Tutup <span class="wajib">*</span></label>
                        <input type="date" id="buat_tutup" name="tanggal_tutup" class="masukan" required>
                    </div>
                </div>

                <label class="flex items-start gap-2.5 p-3 rounded-xl border border-emerald-200 bg-emerald-50/50 cursor-pointer">
                    <input type="hidden" name="auto_close" value="0">
                    <input type="checkbox" name="auto_close" value="1" checked class="mt-0.5">
                    <span class="text-xs text-slate-700 leading-relaxed">
                        <strong class="text-emerald-900 block">Aktifkan Auto-Closing Otomatis</strong>
                        Sistem akan otomatis mengunci periode ini menjadi <strong>CLOSED</strong> setelah tanggal tutup terlewati.
                    </span>
                </label>

                <div class="form-grup">
                    <label for="buat_catatan" class="form-label">Catatan (Opsional)</label>
                    <input type="text" id="buat_catatan" name="catatan" class="masukan" placeholder="Keterangan singkat periode ini…">
                </div>
            </div>

            <div class="flex justify-end gap-2 px-6 py-4 border-t border-slate-100 bg-slate-50">
                <button type="button" class="tombol tombol--garis tombol--kecil" onclick="document.getElementById('dialog-buat-periode').close()">Batal</button>
                <button type="submit" class="tombol tombol--utama tombol--kecil" data-cegah-ganda>
                    <i class="bi bi-check2-circle"></i> Simpan Periode
                </button>
            </div>
        </form>
    </dialog>

    {{-- Modal 2: Edit Periode --}}
    <dialog id="dialog-edit-periode" class="dialog" style="width: min(520px, calc(100vw - 32px)); text-align: left;">
        <form id="form-edit-periode" method="POST" action="">
            @csrf
            @method('PUT')
            <div class="flex items-start justify-between gap-3 px-6 py-4 border-b border-blue-100" style="background: linear-gradient(135deg, #eff6ff 0%, #f0f9ff 100%);">
                <div>
                    <h2 class="text-base font-bold text-slate-900">Edit Pengaturan Periode</h2>
                    <p class="text-xs text-slate-500 mt-0.5">Sesuaikan nama periode, rentang tanggal, dan status auto-closing.</p>
                </div>
                <button type="button" class="tombol tombol--garis tombol--kecil" onclick="document.getElementById('dialog-edit-periode').close()" aria-label="Tutup">
                    <i class="bi bi-x-lg"></i>
                </button>
            </div>

            <div class="p-6 space-y-4">
                <div class="form-grup">
                    <label for="edit_nama" class="form-label">Nama Periode <span class="wajib">*</span></label>
                    <input type="text" id="edit_nama" name="nama_periode" class="masukan" required>
                </div>

                <div class="grid grid-cols-2 gap-3">
                    <div class="form-grup">
                        <label for="edit_mulai" class="form-label">Tanggal Mulai <span class="wajib">*</span></label>
                        <input type="date" id="edit_mulai" name="tanggal_mulai" class="masukan" required>
                    </div>
                    <div class="form-grup">
                        <label for="edit_tutup" class="form-label">Tanggal Tutup <span class="wajib">*</span></label>
                        <input type="date" id="edit_tutup" name="tanggal_tutup" class="masukan" required>
                    </div>
                </div>

                <label class="flex items-start gap-2.5 p-3 rounded-xl border border-emerald-200 bg-emerald-50/50 cursor-pointer">
                    <input type="hidden" name="auto_close" value="0">
                    <input type="checkbox" id="edit_auto_close" name="auto_close" value="1" class="mt-0.5">
                    <span class="text-xs text-slate-700 leading-relaxed">
                        <strong class="text-emerald-900 block">Aktifkan Auto-Closing Otomatis</strong>
                        Tutup otomatis setelah tanggal tutup terlewati.
                    </span>
                </label>

                <div class="form-grup">
                    <label for="edit_catatan" class="form-label">Catatan (Opsional)</label>
                    <input type="text" id="edit_catatan" name="catatan" class="masukan">
                </div>
            </div>

            <div class="flex justify-end gap-2 px-6 py-4 border-t border-slate-100 bg-slate-50">
                <button type="button" class="tombol tombol--garis tombol--kecil" onclick="document.getElementById('dialog-edit-periode').close()">Batal</button>
                <button type="submit" class="tombol tombol--utama tombol--kecil" data-cegah-ganda>
                    <i class="bi bi-save"></i> Simpan Perubahan
                </button>
            </div>
        </form>
    </dialog>

    {{-- Modal 3: Konfirmasi Tutup / Buka Periode --}}
    <dialog id="dialog-toggle-periode" class="dialog" style="width: min(480px, calc(100vw - 32px)); text-align: left;">
        <form id="form-toggle-periode" method="POST" action="">
            @csrf
            <div class="flex items-start justify-between gap-3 px-6 py-4 border-b border-amber-100" style="background: linear-gradient(135deg, #fffbeb 0%, #fef3c7 100%);">
                <div>
                    <h2 id="toggle_judul" class="text-base font-bold text-slate-900">Ubah Status Periode</h2>
                    <p id="toggle_sub" class="text-xs text-slate-600 mt-0.5">-</p>
                </div>
                <button type="button" class="tombol tombol--garis tombol--kecil" onclick="document.getElementById('dialog-toggle-periode').close()" aria-label="Tutup">
                    <i class="bi bi-x-lg"></i>
                </button>
            </div>

            <div class="p-6 space-y-3">
                <p id="toggle_ket" class="text-xs text-slate-600 leading-relaxed"></p>
                <div class="form-grup" id="toggle_grup_catatan">
                    <label id="toggle_label_input" for="toggle_input" class="form-label">Catatan / Alasan</label>
                    <input type="text" id="toggle_input" name="catatan" class="masukan" placeholder="Opsional…">
                </div>
            </div>

            <div class="flex justify-end gap-2 px-6 py-4 border-t border-slate-100 bg-slate-50">
                <button type="button" class="tombol tombol--garis tombol--kecil" onclick="document.getElementById('dialog-toggle-periode').close()">Batal</button>
                <button type="submit" id="toggle_btn_submit" class="tombol tombol--utama tombol--kecil" data-cegah-ganda>Konfirmasi</button>
            </div>
        </form>
    </dialog>

    @push('gaya')
    <style>
        .ekspor-tabel-periode th,
        .ekspor-tabel-periode td {
            padding: 12px 12px !important;
        }
        .ekspor-tabel-periode th.aksi {
            text-align: right;
        }
        .ekspor-aksi-grup {
            display: inline-flex;
            flex-wrap: nowrap;
            gap: 6px;
            align-items: center;
            justify-content: flex-end;
        }
        .ekspor-aksi-grup form {
            display: inline-flex;
            margin: 0;
        }
        .ekspor-aksi-btn {
            width: 74px;
            justify-content: center;
            padding: 6px 8px !important;
            font-size: 12px !important;
            white-space: nowrap;
        }
        @media (max-width: 768px) {
            .ekspor-aksi-grup {
                display: inline-grid;
                grid-template-columns: repeat(2, 78px);
                gap: 6px;
            }
            .ekspor-aksi-btn {
                width: 78px;
                min-height: 38px;
            }
        }
    </style>
    @endpush

    @push('skrip')
    <script>
        const namaBulanId = [
            '', 'Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni',
            'Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember'
        ];

        function formatDateYmd(tahun, bulan, hari) {
            return tahun + '-' + String(bulan).padStart(2, '0') + '-' + String(hari).padStart(2, '0');
        }

        function isiOtomatisRentangBuat() {
            const bulan = parseInt(document.getElementById('buat_bulan').value, 10);
            const tahun = parseInt(document.getElementById('buat_tahun').value, 10);
            const akhirBulan = new Date(tahun, bulan, 0).getDate();
            document.getElementById('buat_nama').value = 'Periode ' + (namaBulanId[bulan] || bulan) + ' ' + tahun;
            document.getElementById('buat_mulai').value = formatDateYmd(tahun, bulan, 1);
            document.getElementById('buat_tutup').value = formatDateYmd(tahun, bulan, akhirBulan);
        }

        function bukaModalBuatPeriode() {
            isiOtomatisRentangBuat();
            document.getElementById('dialog-buat-periode').showModal();
        }

        function bukaModalEditPeriode(data) {
            document.getElementById('form-edit-periode').action = data.url_update;
            document.getElementById('edit_nama').value = data.nama_periode || '';
            document.getElementById('edit_mulai').value = data.tanggal_mulai || '';
            document.getElementById('edit_tutup').value = data.tanggal_tutup || '';
            document.getElementById('edit_auto_close').checked = Boolean(data.auto_close);
            document.getElementById('edit_catatan').value = data.catatan || '';
            document.getElementById('dialog-edit-periode').showModal();
        }

        function bukaModalTogglePeriode(data) {
            document.getElementById('form-toggle-periode').action = data.url;
            document.getElementById('toggle_sub').textContent = data.nama;
            const input = document.getElementById('toggle_input');
            const label = document.getElementById('toggle_label_input');
            const ket = document.getElementById('toggle_ket');
            const judul = document.getElementById('toggle_judul');
            const btn = document.getElementById('toggle_btn_submit');

            if (data.sedang_terkunci) {
                judul.textContent = 'Buka Kembali Periode (RE-OPEN)';
                ket.textContent = 'Membuka periode akan mengizinkan kembali pencatatan kas & kasbon unit pada periode ini.';
                label.textContent = 'Alasan Pembukaan Kembali';
                input.name = 'alasan_buka';
                input.value = '';
                input.placeholder = 'Contoh: Revisi nota operasional unit…';
                btn.innerHTML = '<i class="bi bi-unlock"></i> Buka Periode';
            } else {
                judul.textContent = 'Tutup Periode (Closing)';
                ket.textContent = 'Menutup periode akan mengunci pencatatan kas & kasbon baru serta membuka penerbitan Laporan Keuangan Bulanan Resmi.';
                label.textContent = 'Catatan Penutupan (Opsional)';
                input.name = 'catatan';
                input.value = '';
                input.placeholder = 'Contoh: Closing operasional akhir bulan…';
                btn.innerHTML = '<i class="bi bi-lock-fill"></i> Tutup Periode';
            }
            document.getElementById('dialog-toggle-periode').showModal();
        }

        ['dialog-buat-periode', 'dialog-edit-periode', 'dialog-toggle-periode'].forEach(function (id) {
            const dlg = document.getElementById(id);
            if (dlg) {
                dlg.addEventListener('click', function (e) {
                    if (e.target === dlg) dlg.close();
                });
            }
        });
    </script>
    @endpush
@endsection
