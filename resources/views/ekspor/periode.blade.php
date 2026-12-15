@extends('layouts.app')

@section('judul', $periodeModel->labelNama() . ' — Rekap Unit Drone')

@section('konten')
    @php
        $terkunci = $periodeModel->status === \App\Models\PenutupanPeriode::STATUS_TERKUNCI;
        $mulai = $periodeModel->tanggalMulaiEfektif();
        $tutup = $periodeModel->tanggalTutupEfektif();
    @endphp

    {{-- Breadcrumb & Tombol Kembali --}}
    <div class="flex flex-wrap items-center justify-between gap-3 mb-4">
        <nav class="flex items-center gap-2 text-xs font-semibold text-slate-500" aria-label="Breadcrumb">
            <a href="{{ route('ekspor.index') }}" class="hover:text-emerald-700">Laporan Operasional</a>
            <span>/</span>
            <span class="text-slate-900 font-bold">{{ $periodeModel->labelNama() }}</span>
        </nav>

        <a href="{{ route('ekspor.index') }}" class="tombol tombol--garis tombol--kecil">
            <i class="bi bi-arrow-left"></i> Kembali ke Daftar Periode
        </a>
    </div>

    <x-halaman-kepala
        :judul="$periodeModel->labelNama()"
        :deskripsi="'Rentang ' . $mulai->translatedFormat('d M Y') . ' – ' . $tutup->translatedFormat('d M Y') . ' (' . $periodeModel->durasiHari() . ' hari) · Pantau seluruh unit drone pada periode ini.'"
        ikon="bi-cpu">
        <div class="flex flex-wrap items-center gap-2">
            @if ($terkunci)
                <span class="lencana lencana--kuning" style="padding: 8px 12px;">
                    <i class="bi bi-lock-fill"></i> CLOSED (Terkunci)
                </span>
            @else
                <span class="lencana lencana--hijau" style="padding: 8px 12px;">
                    <i class="bi bi-unlock"></i> OPEN (Berjalan)
                </span>
            @endif

            <form method="POST"
                  action="{{ route('ekspor.periode.toggle', $periodeModel) }}"
                  data-konfirmasi="{{ $terkunci ? 'Buka kembali periode ini agar kas & laporan dapat diubah?' : 'Tutup periode ini sekarang agar laporan keuangan bulanan bisa diterbitkan?' }}"
                  data-konfirmasi-judul="{{ $terkunci ? 'Buka Kembali Periode' : 'Tutup Periode (Closing)' }}">
                @csrf
                <button type="submit" class="tombol {{ $terkunci ? 'tombol--garis' : 'tombol--utama' }} tombol--kecil">
                    <i class="bi {{ $terkunci ? 'bi-unlock' : 'bi-lock-fill' }}"></i> {{ $terkunci ? 'Buka Kembali' : 'Tutup Periode' }}
                </button>
            </form>

            @if ($agregat['draft_siap_ajukan'] > 0)
                <form method="POST" action="{{ route('ekspor.ajukan-periode') }}">
                    @csrf
                    <input type="hidden" name="bulan" value="{{ $periodeModel->periode_bulan }}">
                    <input type="hidden" name="tahun" value="{{ $periodeModel->periode_tahun }}">
                    <button type="submit" class="tombol tombol--utama tombol--kecil" data-cegah-ganda>
                        <i class="bi bi-send-check"></i> Ajukan Semua Closed ({{ $agregat['draft_siap_ajukan'] }})
                    </button>
                </form>
            @endif
        </div>
    </x-halaman-kepala>

    {{-- 4 KPI Agregat Periode --}}
    <div class="kpi-grid--4 mb-4">
        <div class="kartu-kpi kartu-kpi--hijau">
            <div class="kartu-kpi__atas">
                <div class="kartu-kpi__ikon-box"><i class="bi bi-check2-circle"></i></div>
                <span class="kartu-kpi__tag">{{ $agregat['unit_siap'] }}/{{ $totalUnitAktif }} Unit</span>
            </div>
            <div>
                <div class="kartu-kpi__label">Total Realisasi Disetujui</div>
                <div class="kartu-kpi__nilai">{{ number_format($agregat['total_ha'], 2, ',', '.') }} <small>Ha</small></div>
            </div>
        </div>

        <div class="kartu-kpi kartu-kpi--biru">
            <div class="kartu-kpi__atas">
                <div class="kartu-kpi__ikon-box"><i class="bi bi-file-earmark-check"></i></div>
                <span class="kartu-kpi__tag">Tiket SPK</span>
            </div>
            <div>
                <div class="kartu-kpi__label">Total Tiket Disetujui</div>
                <div class="kartu-kpi__nilai">{{ number_format($agregat['total_tiket'], 0, ',', '.') }} <small>Tiket</small></div>
            </div>
        </div>

        <div class="kartu-kpi kartu-kpi--kuning">
            <div class="kartu-kpi__atas">
                <div class="kartu-kpi__ikon-box"><i class="bi bi-fuel-pump"></i></div>
                <span class="kartu-kpi__tag">BBM Terverifikasi</span>
            </div>
            <div>
                <div class="kartu-kpi__label">Konsumsi BBM Armada</div>
                <div class="kartu-kpi__nilai">{{ number_format($agregat['total_bbm'], 1, ',', '.') }} <small>L</small></div>
            </div>
        </div>

        <div class="kartu-kpi kartu-kpi--aksen">
            <div class="kartu-kpi__atas">
                <div class="kartu-kpi__ikon-box"><i class="bi bi-wallet2"></i></div>
                <span class="kartu-kpi__tag">Bon Unit</span>
            </div>
            <div>
                <div class="kartu-kpi__label">Total Kas Operasional</div>
                <div class="kartu-kpi__nilai" title="Rp {{ number_format($agregat['total_kas'], 0, ',', '.') }}"><small class="admin-kpi-kartu__prefix">Rp</small>{{ number_format($agregat['total_kas'], 0, ',', '.') }}</div>
            </div>
        </div>
    </div>

    {{-- Level 2 Piramid: Tabel Rekap Operasional Seluruh Unit Drone --}}
    <div class="kartu">
        <div class="kartu__kepala kartu__kepala--indigo flex justify-between items-center flex-wrap gap-2">
            <div>
                <h3 class="kartu__judul"><i class="bi bi-grid-3x3-gap" style="color: #4f46e5;"></i> Rekap Operasional Per Unit Drone</h3>
                <p class="teks-pudar teks-kecil mb-0 mt-0.5">Klik <strong>Kelola / Ekspor</strong> pada salah satu unit untuk menerbitkan laporan keuangan atau cek lampiran.</p>
            </div>
            <span class="lencana lencana--netral">{{ $rekapUnit->count() }} Unit</span>
        </div>

        <form method="GET" action="{{ route('ekspor.periode.show', $periodeModel) }}" class="bilah-alat">
            <div class="cari-bungkus">
                <i class="bi bi-search"></i>
                <input type="search" name="cari" value="{{ $cari }}" class="masukan" placeholder="Cari unit drone, tim, pilot, atau distrik…">
            </div>

            <select name="status_laporan" class="masukan" data-kirim-otomatis aria-label="Status Laporan">
                <option value="semua" @selected($filterLaporan === 'semua')>Semua Status Laporan</option>
                <option value="belum_terbit" @selected($filterLaporan === 'belum_terbit')>Belum Terbit</option>
                <option value="draft" @selected($filterLaporan === 'draft')>Draft Admin</option>
                <option value="menunggu_persetujuan" @selected($filterLaporan === 'menunggu_persetujuan')>Menunggu Atasan</option>
                <option value="disetujui" @selected($filterLaporan === 'disetujui')>Disetujui Atasan</option>
                <option value="perlu_revisi" @selected($filterLaporan === 'perlu_revisi')>Perlu Revisi</option>
            </select>

            <button type="submit" class="tombol tombol--utama"><i class="bi bi-funnel"></i> Terapkan</button>
            @if ($cari !== '' || $filterLaporan !== 'semua')
                <a href="{{ route('ekspor.periode.show', $periodeModel) }}" class="tombol tombol--garis"><i class="bi bi-x-lg"></i> Reset</a>
            @endif
        </form>

        <div class="tabel-bungkus">
            <table class="tabel">
                <thead>
                    <tr>
                        <th>Unit Drone &amp; Tim</th>
                        <th>Pilot &amp; Distrik</th>
                        <th class="angka">Realisasi</th>
                        <th class="angka">BBM / Kas Ops</th>
                        <th>Closing Unit</th>
                        <th>Status Laporan</th>
                        <th class="aksi">Aksi</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($rekapUnit as $u)
                        @php
                            $arsip = $u->arsip_terbaru;
                            $st = $u->status_laporan;
                            $stKelas = match ($st) {
                                'disetujui' => 'lencana--hijau',
                                'menunggu_persetujuan' => 'lencana--kuning',
                                'perlu_revisi' => 'lencana--merah',
                                'draft' => 'lencana--biru',
                                default => 'lencana--netral',
                            };
                            $stLabel = match ($st) {
                                'disetujui' => 'Disetujui Atasan',
                                'menunggu_persetujuan' => 'Menunggu Atasan',
                                'perlu_revisi' => 'Perlu Revisi',
                                'draft' => 'Draft Admin',
                                default => 'Belum Terbit',
                            };
                        @endphp
                        <tr>
                            <td>
                                <div class="font-bold text-slate-900">
                                    Unit {{ $u->tim->drone?->nomor_drone ?? '-' }} &middot; {{ $u->tim->nama_tim }}
                                </div>
                                <div class="text-xs text-slate-500">{{ $u->tim->drone?->nama_drone ?? 'Armada Drone' }}</div>
                            </td>
                            <td>
                                <div class="text-xs font-semibold text-slate-800">{{ $u->tim->kepalaTim?->nama_lengkap ?? '-' }}</div>
                                <div class="text-xs text-slate-500">{{ $u->tim->distrik?->nama_distrik ?? '-' }}</div>
                            </td>
                            <td class="angka">
                                <div class="font-bold text-emerald-700">{{ number_format($u->total_ha, 2, ',', '.') }} Ha</div>
                                <div class="text-xs text-slate-500">{{ $u->jumlah_tiket }} tiket</div>
                            </td>
                            <td class="angka">
                                <div class="text-xs font-semibold text-slate-800">{{ number_format($u->total_bbm_liter, 1, ',', '.') }} L</div>
                                <div class="text-xs text-slate-500">Rp {{ number_format($u->total_kas_ops, 0, ',', '.') }}</div>
                            </td>
                            <td style="white-space: nowrap;">
                                <span class="lencana {{ $u->is_terkunci ? 'lencana--kuning' : 'lencana--hijau' }}">
                                    <i class="bi {{ $u->is_terkunci ? 'bi-lock-fill' : 'bi-unlock' }}"></i> {{ $u->is_terkunci ? 'CLOSED' : 'OPEN' }}
                                </span>
                            </td>
                            <td style="white-space: nowrap;">
                                <span class="lencana {{ $stKelas }}">{{ $stLabel }}</span>
                                @if ($arsip?->catatan_atasan)
                                    <div class="text-[11px] text-rose-600 mt-0.5">{{ \Illuminate\Support\Str::limit($arsip->catatan_atasan, 40) }}</div>
                                @endif
                            </td>
                            <td class="aksi">
                                <div class="inline-flex items-center gap-1.5 flex-wrap justify-end">
                                    <a href="{{ route('ekspor.periode.unit', [$periodeModel, $u->tim]) }}" class="tombol tombol--utama tombol--kecil">
                                        <i class="bi bi-folder2-open"></i> Kelola / Ekspor
                                    </a>
                                    @if ($arsip)
                                        <a href="{{ route('ekspor.unduh', $arsip) }}" class="tombol tombol--garis tombol--kecil" title="Unduh Excel (.xlsx)">
                                            <i class="bi bi-file-earmark-excel teks-sukses"></i>
                                        </a>
                                        <a href="{{ route('ekspor.unduh-pdf', $arsip) }}" class="tombol tombol--garis tombol--kecil" title="Unduh PDF (.pdf)">
                                            <i class="bi bi-file-earmark-pdf teks-bahaya"></i>
                                        </a>
                                    @endif
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="7">
                                <x-kosong ikon="bi-cpu" judul="Tidak Ada Unit Drone Ditemukan">
                                    Ubah kata kunci pencarian atau filter status laporan di atas.
                                </x-kosong>
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>
@endsection
