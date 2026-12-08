@extends('layouts.app')

@section('judul', 'Cek Lampiran Realisasi (Tanpa Harga)')

@section('konten')
    @php
        $barisList = $rekap['daftarBarisRealisasi'] ?? [];
        $kembaliUrl = auth()->user()?->adalahAtasan() ? route('atasan.laporan.index') : route('ekspor.index', ['tim_id' => $timTerpilih?->id, 'bulan' => $bulan, 'tahun' => $tahun]);
    @endphp

    <x-halaman-kepala
        judul="Cek Lampiran Realisasi Pekerjaan"
        deskripsi="Pantau progres pekerjaan lapangan (Tanggal, SPK, Petak, Luas SPK, Realisasi Ha, Selisih, Pilot/Helper) kapan pun — tanpa tercampur hitungan gaji &amp; keuangan bulanan."
        ikon="bi-clipboard2-check">
        <div class="d-flex gap-2 flex-wrap">
            <a href="{{ $kembaliUrl }}" class="tombol tombol--garis">
                <i class="bi bi-arrow-left"></i> Kembali
            </a>
            <a href="{{ route('lampiran.cek.unduh', ['tim_id' => $timTerpilih?->id, 'bulan' => $bulan, 'tahun' => $tahun, 'tanggal_mulai' => $tanggalMulai, 'tanggal_selesai' => $tanggalSelesai, 'format' => 'excel']) }}"
               class="tombol tombol--utama">
                <i class="bi bi-file-earmark-excel"></i> Unduh Lampiran Excel (.xlsx)
            </a>
            <a href="{{ route('lampiran.cek.unduh', ['tim_id' => $timTerpilih?->id, 'bulan' => $bulan, 'tahun' => $tahun, 'tanggal_mulai' => $tanggalMulai, 'tanggal_selesai' => $tanggalSelesai, 'format' => 'pdf']) }}"
               class="tombol tombol--garis teks-bahaya">
                <i class="bi bi-file-earmark-pdf"></i> Unduh Lampiran PDF
            </a>
        </div>
    </x-halaman-kepala>

    {{-- Filter Unit, Periode Bulan, atau Rentang Tanggal Kustom --}}
    <div class="kartu mb-4">
        <div class="kartu__badan">
            <form method="GET" action="{{ route('lampiran.cek') }}" class="grid-form align-items-end">
                <x-field label="Unit Drone" for="tim_id">
                    <select id="tim_id" name="tim_id" class="masukan" onchange="this.form.submit()">
                        @foreach ($daftarTim as $t)
                            <option value="{{ $t->id }}" @selected((string) ($timTerpilih?->id) === (string) $t->id)>
                                Unit {{ $t->drone?->nomor_drone ?? '-' }} &bull; {{ $t->nama_tim }}
                            </option>
                        @endforeach
                    </select>
                </x-field>

                <x-field label="Bulan" for="bulan">
                    <select id="bulan" name="bulan" class="masukan" onchange="this.form.submit()">
                        @for ($m = 1; $m <= 12; $m++)
                            <option value="{{ $m }}" @selected($bulan === $m)>
                                {{ Carbon\Carbon::create(2026, $m, 1)->translatedFormat('F') }}
                            </option>
                        @endfor
                    </select>
                </x-field>

                <x-field label="Tahun" for="tahun">
                    <select id="tahun" name="tahun" class="masukan" onchange="this.form.submit()">
                        @for ($y = now()->year - 1; $y <= now()->year + 1; $y++)
                            <option value="{{ $y }}" @selected($tahun === $y)>{{ $y }}</option>
                        @endfor
                    </select>
                </x-field>

                <x-field label="Tanggal Mulai (Opsional)" for="tanggal_mulai">
                    <input type="date" id="tanggal_mulai" name="tanggal_mulai" value="{{ $tanggalMulai }}" class="masukan">
                </x-field>

                <x-field label="Tanggal Selesai (Opsional)" for="tanggal_selesai">
                    <input type="date" id="tanggal_selesai" name="tanggal_selesai" value="{{ $tanggalSelesai }}" class="masukan">
                </x-field>

                <div class="form-grup flex gap-2">
                    <button type="submit" class="tombol tombol--utama">
                        <i class="bi bi-search"></i> Tampilkan
                    </button>
                    <a href="{{ route('lampiran.cek', ['tim_id' => $timTerpilih?->id, 'bulan' => $bulan, 'tahun' => $tahun]) }}" class="tombol tombol--garis">Reset Tanggal</a>
                </div>
            </form>
        </div>
    </div>

    {{-- Ringkasan Progres Lampiran (Tanpa Nominal Harga) --}}
    <div class="antrean-grid mb-4" style="grid-template-columns: repeat(auto-fit, minmax(220px, 1fr));">
        <div class="kartu-antrean kartu-antrean--biru">
            <div>
                <div class="kartu-antrean__ikon"><i class="bi bi-calendar-range"></i></div>
                <div class="kartu-antrean__label">Periode Tampilan</div>
                <div class="kartu-antrean__nilai" style="font-size: 16px;">{{ $rekap['labelPeriode'] ?? '-' }}</div>
            </div>
            <div class="kartu-antrean__tautan">Unit {{ $timTerpilih?->drone?->nomor_drone ?? '-' }} &middot; {{ $timTerpilih?->distrik?->kode_distrik ?? '-' }}</div>
        </div>

        <div class="kartu-antrean kartu-antrean--kuning">
            <div>
                <div class="kartu-antrean__ikon"><i class="bi bi-map"></i></div>
                <div class="kartu-antrean__label">Total Luas Target SPK</div>
                <div class="kartu-antrean__nilai">{{ number_format($rekap['totalLuasSpk'] ?? 0, 2, ',', '.') }} <small style="font-size: 13px;">Ha</small></div>
            </div>
            <div class="kartu-antrean__tautan">Sesuai detail SPK unik</div>
        </div>

        <div class="kartu-antrean kartu-antrean--hijau">
            <div>
                <div class="kartu-antrean__ikon"><i class="bi bi-check2-circle"></i></div>
                <div class="kartu-antrean__label">Total Realisasi Disetujui</div>
                <div class="kartu-antrean__nilai">{{ number_format($rekap['totalLuasRealisasi'] ?? 0, 2, ',', '.') }} <small style="font-size: 13px;">Ha</small></div>
            </div>
            <div class="kartu-antrean__tautan">{{ count($barisList) }} baris pekerjaan tercatat</div>
        </div>
    </div>

    {{-- Tabel Lampiran Realisasi Non-Harga --}}
    <div class="kartu">
        <div class="kartu__kepala flex justify-between items-center flex-wrap gap-2">
            <div>
                <h3 class="kartu__judul"><i class="bi bi-table teks-utama"></i> Lampiran Pekerjaan Drone {{ $timTerpilih?->drone?->nomor_drone ?? '-' }}</h3>
                <p class="teks-pudar teks-kecil mb-0">Mode pantau langsung (tanpa harga &amp; tanpa slip gaji). Laporan keuangan resmi tetap diterbitkan khusus akhir bulan.</p>
            </div>
            <span class="lencana lencana--netral">{{ count($barisList) }} Baris</span>
        </div>

        <div class="tabel-bungkus">
            <table class="tabel">
                <thead>
                    <tr>
                        <th>No</th>
                        <th>Tanggal</th>
                        <th>No. SPK</th>
                        <th class="angka">Luas SPK</th>
                        <th>Petak</th>
                        <th class="angka">Realisasi</th>
                        <th>Pekerjaan</th>
                        <th class="angka">Selisih</th>
                        <th>Pilot</th>
                        <th>Helper</th>
                        <th>Check / Status</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($barisList as $idx => $row)
                        @php
                            $d = $row['detail'];
                            $lap = $d->laporan;
                            $selisih = (float) $row['luas_realisasi'] - (float) $row['luas_spk'];
                            $namaPekerjaan = ($d->jenisPekerjaan?->nama_pekerjaan ?? '-') . ($d->perlu_mapping ? ' (+Mapping)' : '');
                        @endphp
                        <tr>
                            <td class="teks-pudar">{{ $idx + 1 }}</td>
                            <td>{{ $d->tanggal_pekerjaan ? $d->tanggal_pekerjaan->format('d/m/Y') : '-' }}</td>
                            <td>{{ $lap?->spk?->nomor_spk ?? '-' }}</td>
                            <td class="angka">{{ number_format($row['luas_spk'], 2, ',', '.') }} Ha</td>
                            <td class="teks-tebal">{{ $d->petak?->kode_petak ?? ($d->kode_petak_manual ?: '-') }}</td>
                            <td class="angka teks-tebal text-emerald-700">{{ number_format($row['luas_realisasi'], 2, ',', '.') }} Ha</td>
                            <td>{{ $namaPekerjaan }}</td>
                            <td class="angka">{{ number_format($selisih, 2, ',', '.') }} Ha</td>
                            <td>{{ $lap?->nama_pilot ?? '-' }}</td>
                            <td>{{ $lap?->nama_helper ?? '-' }}</td>
                            <td>
                                <span class="lencana {{ ! empty($row['is_pending']) ? 'lencana--kuning' : 'lencana--hijau' }}">
                                    {{ $row['check_label'] }}
                                </span>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="11">
                                <x-kosong ikon="bi-clipboard2" judul="Belum Ada Baris Lampiran Disetujui">
                                    Belum ada realisasi yang disetujui Kepala Lapangan pada filter unit/tanggal ini.
                                </x-kosong>
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>
@endsection
