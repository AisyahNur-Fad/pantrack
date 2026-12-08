@extends('layouts.app')

@section('judul', $pengeluaran ? 'Edit Pengeluaran Unit' : 'Catat Pengeluaran Unit')

@section('konten')
    <x-halaman-kepala
        :judul="$pengeluaran ? 'Edit Pengeluaran Operasional Unit' : 'Catat Pengeluaran Operasional Unit'"
        deskripsi="Form pencatatan biaya operasional, pembelian suku cadang/sparepart, ransum konsumsi, sewa mobil, dan bon unit drone."
        ikon="bi-receipt">
        <a href="{{ route('keuangan.index', ['tim_id' => $timId, 'bulan' => $bulan, 'tahun' => $tahun]) }}" class="tombol tombol--garis">
            <i class="bi bi-arrow-left"></i> Kembali ke Rekap Keuangan
        </a>
    </x-halaman-kepala>

    <div class="kartu">
        <div class="kartu__badan">
            <form method="POST"
                  action="{{ $pengeluaran ? route('keuangan.pengeluaran.update', $pengeluaran) : route('keuangan.pengeluaran.store') }}"
                  enctype="multipart/form-data"
                  class="alur-vertikal">
                @csrf
                @if ($pengeluaran)
                    @method('PUT')
                @endif

                <div class="grid-form">
                    <x-field label="Unit Tim Drone" for="tim_id" :wajib="true">
                        <select id="tim_id" name="tim_id" class="masukan @error('tim_id') masukan--error @enderror" required>
                            @foreach ($daftarTim as $t)
                                <option value="{{ $t->id }}" @selected(old('tim_id', $pengeluaran?->tim_id ?? $timId) == $t->id)>
                                    {{ $t->nama_tim }} &bull; Unit: {{ $t->drone?->nomor_drone ?? '-' }}{{ !empty($t->drone?->nama_drone) ? ' · '.$t->drone->nama_drone : '' }} ({{ $t->drone?->tipe_drone ?? '' }})
                                </option>
                            @endforeach
                        </select>
                    </x-field>

                    <x-field label="Periode Bulan & Tahun" for="periode_bulan" :wajib="true">
                        <div class="baris-tombol" style="gap: 0.5rem; display: flex;">
                            <select id="periode_bulan" name="periode_bulan" class="masukan @error('periode_bulan') masukan--error @enderror" required style="flex: 2;">
                                @for ($m = 1; $m <= 12; $m++)
                                    <option value="{{ $m }}" @selected((int) old('periode_bulan', $pengeluaran?->periode_bulan ?? $bulan) === $m)>
                                        {{ Carbon\Carbon::create(2026, $m, 1)->translatedFormat('F') }}
                                    </option>
                                @endfor
                            </select>
                            <select id="periode_tahun" name="periode_tahun" class="masukan @error('periode_tahun') masukan--error @enderror" required style="flex: 1;">
                                @for ($y = now()->year - 2; $y <= now()->year + 2; $y++)
                                    <option value="{{ $y }}" @selected((int) old('periode_tahun', $pengeluaran?->periode_tahun ?? $tahun) === $y)>
                                        {{ $y }}
                                    </option>
                                @endfor
                            </select>
                        </div>
                    </x-field>

                    <x-field label="Tanggal Transaksi / Pengeluaran" for="tanggal_transaksi" :wajib="true">
                        <input type="date" id="tanggal_transaksi" name="tanggal_transaksi"
                               value="{{ old('tanggal_transaksi', $pengeluaran?->tanggal_transaksi?->toDateString() ?? now()->toDateString()) }}"
                               class="masukan @error('tanggal_transaksi') masukan--error @enderror" required>
                    </x-field>

                    <x-field label="Kategori Pengeluaran" for="kategori_biaya" :wajib="true" bantuan="Pilih kategori biaya. Perhatian: Pembelian Solar BBM yang telah dicatat di menu 'Monitoring BBM' otomatis masuk ke laporan closing dan tidak perlu dicatat ulang di sini.">
                        <select id="kategori_biaya" name="kategori_biaya" class="masukan @error('kategori_biaya') masukan--error @enderror" required>
                            @foreach ($kategoriBiaya as $key => $label)
                                <option value="{{ $key }}" @selected(old('kategori_biaya', $pengeluaran?->kategori_biaya) === $key)>
                                    {{ $label }}
                                </option>
                            @endforeach
                        </select>
                    </x-field>

                    <x-field label="Nominal Biaya (Rp)" for="nominal" :wajib="true">
                        <input type="number" id="nominal" name="nominal" min="1" step="any"
                               value="{{ old('nominal', $pengeluaran?->nominal) }}"
                               placeholder="Contoh: 1500000"
                               class="masukan @error('nominal') masukan--error @enderror" required>
                    </x-field>

                    <x-field label="Nomor Bukti / No. PI (Proforma Invoice / Bon)" for="nomor_bukti_pi" bantuan="Nomor referensi nota/bon dari toko atau proforma invoice (contoh: PIHAN180826001).">
                        <input type="text" id="nomor_bukti_pi" name="nomor_bukti_pi"
                               value="{{ old('nomor_bukti_pi', $pengeluaran?->nomor_bukti_pi) }}"
                               placeholder="Contoh: PIHAN180826001 / BKM-08"
                               class="masukan @error('nomor_bukti_pi') masukan--error @enderror">
                    </x-field>

                    <x-field label="Nama Warung / Kantin / Vendor (Opsional)" for="nama_vendor" bantuan="Isi nama warung makan (mis. Bik Hera, Kantin DLH) atau nama vendor/toko.">
                        <input type="text" id="nama_vendor" name="nama_vendor"
                               value="{{ old('nama_vendor', $pengeluaran?->nama_vendor) }}"
                               placeholder="Contoh: Kantin Bik Hera / Toko Tani Jaya"
                               class="masukan @error('nama_vendor') masukan--error @enderror">
                    </x-field>

                    <x-field label="Bank &amp; No. Rekening Vendor (Opsional)" for="bank_vendor" bantuan="Direktori rekening tujuan transfer ke warung/vendor.">
                        <div style="display: grid; grid-template-columns: 1fr 1.4fr; gap: 0.5rem;">
                            <input type="text" id="bank_vendor" name="bank_vendor"
                                   value="{{ old('bank_vendor', $pengeluaran?->bank_vendor) }}"
                                   placeholder="Bank (BRI/BCA)"
                                   class="masukan @error('bank_vendor') masukan--error @enderror">
                            <input type="text" id="no_rekening_vendor" name="no_rekening_vendor"
                                   value="{{ old('no_rekening_vendor', $pengeluaran?->no_rekening_vendor) }}"
                                   placeholder="Nomor Rekening"
                                   class="masukan @error('no_rekening_vendor') masukan--error @enderror">
                        </div>
                    </x-field>

                    <x-field label="Atas Nama Rekening Vendor (Opsional)" for="atas_nama_vendor">
                        <input type="text" id="atas_nama_vendor" name="atas_nama_vendor"
                               value="{{ old('atas_nama_vendor', $pengeluaran?->atas_nama_vendor) }}"
                               placeholder="Nama pemilik rekening warung/vendor"
                               class="masukan @error('atas_nama_vendor') masukan--error @enderror">
                    </x-field>

                    <div id="panel-pembebanan-kantin" class="lebar-penuh" style="display: none; padding: 1rem; border-radius: 8px; background: #f0fdf4; border: 1px solid #bbf7d0;">
                        <h4 style="margin: 0 0 0.75rem 0; font-size: 0.95rem; color: #166534;">
                            <i class="bi bi-cup-hot-fill"></i> Pengaturan Pembebanan Bon Kantin / Ransum ke Kru
                        </h4>
                        <div class="grid-form">
                            <x-field label="Metode Pembebanan Kantin" for="mode_pembebanan_kantin" bantuan="Patungan membagi rata ke peserta terpilih; Perorangan membebankan 100% ke 1 kru.">
                                <select id="mode_pembebanan_kantin" name="mode_pembebanan_kantin" class="masukan">
                                    @foreach (\App\Models\PengeluaranOperasionalUnit::modePembebananKantin() as $kMode => $lMode)
                                        <option value="{{ $kMode }}" @selected(old('mode_pembebanan_kantin', $pengeluaran?->mode_pembebanan_kantin ?? \App\Models\PengeluaranOperasionalUnit::MODE_KANTIN_PATUNGAN) === $kMode)>
                                            {{ $lMode }}
                                        </option>
                                    @endforeach
                                </select>
                            </x-field>

                            <x-field label="Pilih Kru Peserta Makan / Bon" for="target_personil_kantin_tambahan" bantuan="Biarkan kosong semua jika ingin dibagi otomatis ke seluruh kru aktif tim pada bulan ini.">
                                <div id="wadah-kru-kantin" style="display: flex; flex-wrap: wrap; gap: 0.65rem; margin-bottom: 0.5rem;"></div>
                                <input type="text" id="target_personil_kantin_tambahan" name="target_personil_kantin_tambahan"
                                       value="{{ old('target_personil_kantin_tambahan') }}"
                                       placeholder="Nama tambahan jika belum ada di daftar (pisahkan dengan koma)"
                                       class="masukan">
                            </x-field>
                        </div>
                    </div>

                    <x-field label="Keterangan / Rincian Belanja" for="keterangan" :wajib="true" class="lebar-penuh" bantuan="Tuliskan keterangan detail barang/jasa yang dibeli atau dibayarkan.">
                        <textarea id="keterangan" name="keterangan" rows="3"
                                  class="masukan @error('keterangan') masukan--error @enderror"
                                  placeholder="Contoh: Belanja solar, pelumas, konsumsi ransum lapangan, atau pengantaran drone"
                                  required>{{ old('keterangan', $pengeluaran?->keterangan) }}</textarea>
                    </x-field>

                    <x-field label="Lampiran Struk / Nota (Opsional)" for="lampiran_nota" bantuan="Unggah foto kuitansi atau file nota (JPG, PNG, PDF maks 5MB). Gambar nota hanya tampil di website untuk verifikasi admin.">
                        <input type="file" id="lampiran_nota" name="lampiran_nota"
                               accept=".jpg,.jpeg,.png,.pdf"
                               class="masukan @error('lampiran_nota') masukan--error @enderror">
                        @php
                            $notaSavedPath = $pengeluaran?->lampiran_nota;
                            $notaSavedIsImg = $notaSavedPath && preg_match('/\.(jpg|jpeg|png|webp)$/i', $notaSavedPath);
                        @endphp
                        <div id="wadah-pratinjau-nota" class="mt-2" style="{{ $notaSavedPath ? '' : 'display: none;' }}">
                            <img id="img-pratinjau-nota"
                                 src="{{ $notaSavedIsImg ? asset('storage/' . $notaSavedPath) : '' }}"
                                 alt="Pratinjau Nota"
                                 style="{{ $notaSavedIsImg ? 'max-height: 180px; border-radius: 8px; border: 1px solid #cbd5e1; margin-bottom: 0.4rem; display: block;' : 'display: none;' }}">
                            @if ($notaSavedPath)
                                <a href="{{ asset('storage/' . $notaSavedPath) }}" target="_blank" class="tautan-aksi">
                                    <i class="bi bi-file-earmark-check"></i> Buka Nota Tersimpan Sebelumnya
                                </a>
                            @endif
                        </div>
                    </x-field>
                </div>

                <div class="baris-tombol mt-4">
                    <button type="submit" class="tombol tombol--utama">
                        <i class="bi bi-check2-circle"></i> {{ $pengeluaran ? 'Simpan Perubahan' : 'Catat Pengeluaran' }}
                    </button>
                    <a href="{{ route('keuangan.index', ['tim_id' => $timId, 'bulan' => $bulan, 'tahun' => $tahun]) }}" class="tombol tombol--garis">
                        Batal
                    </a>
                </div>
            </form>
        </div>
    </div>

    <script>
        document.addEventListener('DOMContentLoaded', function () {
            const kategoriEl = document.getElementById('kategori_biaya');
            const timEl = document.getElementById('tim_id');
            const panelKantin = document.getElementById('panel-pembebanan-kantin');
            const wadahKru = document.getElementById('wadah-kru-kantin');
            const kruPerTim = @json($kruPerTim ?? []);
            const targetTerpilih = @json(old('target_personil_kantin', $pengeluaran?->target_personil_kantin ?? []));

            function renderKruKantin() {
                if (!wadahKru || !timEl) return;
                const daftar = kruPerTim[timEl.value] || [];
                wadahKru.innerHTML = '';
                if (daftar.length === 0) {
                    wadahKru.innerHTML = '<span class="teks-pudar teks-kecil">Belum ada anggota terdaftar di master tim; isi nama di kolom bawah atau biarkan kosong untuk dibagi rata seluruh kru laporan.</span>';
                    return;
                }
                daftar.forEach((item) => {
                    const label = document.createElement('label');
                    label.className = 'kotak-centang';
                    label.style.cssText = 'display:inline-flex;align-items:center;gap:6px;background:#fff;padding:4px 10px;border:1px solid #d1d5db;border-radius:6px;font-size:13px;';
                    const cb = document.createElement('input');
                    cb.type = 'checkbox';
                    cb.name = 'target_personil_kantin[]';
                    cb.value = item.nama;
                    cb.checked = Array.isArray(targetTerpilih) && targetTerpilih.some(t => t.toLowerCase() === item.nama.toLowerCase());
                    const span = document.createElement('span');
                    span.textContent = item.label;
                    label.appendChild(cb);
                    label.appendChild(span);
                    wadahKru.appendChild(label);
                });
            }

            function togglePanelKantin() {
                if (!panelKantin || !kategoriEl) return;
                panelKantin.style.display = kategoriEl.value === 'ransum_kantin' ? '' : 'none';
            }

            if (kategoriEl) {
                kategoriEl.addEventListener('change', togglePanelKantin);
                togglePanelKantin();
            }
            if (timEl) {
                timEl.addEventListener('change', renderKruKantin);
                renderKruKantin();
            }

            const inputNota = document.getElementById('lampiran_nota');
            const wadahNota = document.getElementById('wadah-pratinjau-nota');
            const imgNota = document.getElementById('img-pratinjau-nota');
            if (inputNota && wadahNota && imgNota) {
                inputNota.addEventListener('change', function () {
                    const file = this.files && this.files[0];
                    if (!file || !file.type.startsWith('image/')) {
                        imgNota.style.display = 'none';
                        return;
                    }
                    const reader = new FileReader();
                    reader.onload = function (ev) {
                        imgNota.src = ev.target.result;
                        imgNota.style.cssText = 'max-height: 180px; border-radius: 8px; border: 1px solid #cbd5e1; margin-bottom: 0.4rem; display: block;';
                        wadahNota.style.display = 'block';
                    };
                    reader.readAsDataURL(file);
                });
            }
        });
    </script>
@endsection
