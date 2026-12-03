<?php

namespace App\Http\Controllers\Master;

use App\Models\AnggotaTim;
use App\Models\Distrik;
use App\Models\Drone;
use App\Models\Pengguna;
use App\Models\Peran;
use App\Models\Tim;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class TimController extends MasterDataController
{
    protected function modelClass(): string
    {
        return Tim::class;
    }

    protected function judul(): string
    {
        return 'Tim';
    }

    protected function prefixRute(): string
    {
        return 'master.tim';
    }

    protected function ikon(): string
    {
        return 'bi-people';
    }

    protected function deskripsi(): string
    {
        return 'Tim drone. Setiap tim memiliki satu drone dan saldo BBM sendiri.';
    }

    protected function relasi(): array
    {
        return ['drone', 'distrik', 'kepalaTim'];
    }

    protected function pencarian(): array
    {
        return ['nama_tim'];
    }

    protected function urutan(): array
    {
        return ['nama_tim' => 'asc'];
    }

    protected function filter(): array
    {
        return [
            ['name' => 'distrik_id', 'label' => 'Semua distrik', 'options' => fn () => Distrik::orderBy('nama_distrik')->pluck('nama_distrik', 'id')->all()],
            ['name' => 'status_tim', 'label' => 'Semua status', 'options' => Tim::statusTim()],
        ];
    }

    protected function kolom(): array
    {
        return [
            ['label' => 'Nama tim', 'key' => 'nama_tim'],
            ['label' => 'Drone', 'key' => 'drone.nomor_drone'],
            ['label' => 'Distrik', 'key' => 'distrik.nama_distrik'],
            ['label' => 'Pilot Penanggung Jawab', 'key' => 'kepalaTim.nama_lengkap'],
            ['label' => 'Skema Helper', 'key' => 'label_skema_upah_helper'],
            ['label' => 'Mulai', 'key' => 'tanggal_mulai', 'tipe' => 'tanggal'],
            ['label' => 'Status', 'key' => 'status_tim', 'tipe' => 'badge', 'opsi' => Tim::statusTim(), 'badge' => [Tim::STATUS_AKTIF => 'success', Tim::STATUS_TIDAK_AKTIF => 'netral']],
        ];
    }

    public function index(Request $request): View
    {
        $response = parent::index($request);
        $data = $response->getData();

        $totalTim = Tim::count();
        $totalAktif = Tim::where('status_tim', Tim::STATUS_AKTIF)->count();
        $totalTidakAktif = Tim::where('status_tim', Tim::STATUS_TIDAK_AKTIF)->count();
        $totalDroneTerhubung = Tim::where('status_tim', Tim::STATUS_AKTIF)->whereNotNull('drone_id')->distinct('drone_id')->count();
        $totalPilotBertugas = Tim::where('status_tim', Tim::STATUS_AKTIF)->whereNotNull('kepala_tim_id')->distinct('kepala_tim_id')->count();

        $data['ringkasanTim'] = [
            'total' => $totalTim,
            'aktif' => $totalAktif,
            'tidak_aktif' => $totalTidakAktif,
            'drone_terhubung' => $totalDroneTerhubung,
            'pilot_bertugas' => $totalPilotBertugas,
        ];

        return view('master.index', $data);
    }

    protected function field(): array
    {
        return [
            ['name' => 'nama_tim', 'label' => 'Nama tim', 'tipe' => 'teks', 'wajib' => true],
            [
                'name' => 'drone_id', 'label' => 'Drone', 'tipe' => 'pilih', 'wajib' => true,
                'options' => fn () => Drone::orderBy('nomor_drone')->get()->mapWithKeys(function ($d) {
                    $prefix = '';
                    if ($d->status_operasional === Drone::STATUS_PERAWATAN) {
                        $prefix = '[PERAWATAN] ';
                    } elseif ($d->status_operasional === Drone::STATUS_TIDAK_BEROPERASI) {
                        $prefix = '[NONAKTIF] ';
                    }
                    return [$d->id => $prefix.$d->nomor_drone.($d->nama_drone ? ' · '.$d->nama_drone : '').' ('.$d->tipe_drone.')'];
                })->all(),
                'bantuan' => 'Satu drone hanya boleh dikaitkan dengan satu tim aktif.',
            ],
            [
                'name' => 'distrik_id', 'label' => 'Distrik', 'tipe' => 'pilih', 'kosong' => 'Belum ditentukan',
                'options' => fn () => Distrik::orderBy('nama_distrik')->pluck('nama_distrik', 'id')->all(),
            ],
            [
                'name' => 'kepala_tim_id',
                'label' => 'Pilot Penanggung Jawab Drone',
                'tipe' => 'pilih',
                'kosong' => 'Belum ditentukan',
                'options' => function () {
                    // Hanya menarik akun aktif dengan peran Pekerja Lapangan (Pilot)
                    $daftarPilot = Pengguna::whereHas('peran', fn ($q) => $q->where('nama', Peran::PEKERJA_LAPANGAN))
                        ->where('aktif', true)
                        ->orderBy('nama_lengkap')
                        ->get();

                    $timAktifPerPilot = Tim::where('status_tim', Tim::STATUS_AKTIF)
                        ->whereNotNull('kepala_tim_id')
                        ->with('drone')
                        ->get()
                        ->keyBy('kepala_tim_id');

                    return $daftarPilot->mapWithKeys(function ($p) use ($timAktifPerPilot) {
                        $tim = $timAktifPerPilot->get($p->id);
                        $statusTugas = $tim
                            ? ' · [Bertugas: '.$tim->nama_tim.' · Drone '.($tim->drone?->nomor_drone ?? '-').']'
                            : ' · [Tersedia / Siap Tugas]';

                        return [$p->id => $p->nama_lengkap.$statusTugas];
                    })->all();
                },
                'bantuan' => 'Hanya menampilkan akun Pilot (Pekerja Lapangan). 1 Drone hanya dapat dipertanggungjawabkan oleh 1 Pilot aktif.',
            ],
            ['name' => 'tanggal_mulai', 'label' => 'Tanggal mulai', 'tipe' => 'tanggal'],
            ['name' => 'tanggal_selesai', 'label' => 'Tanggal selesai', 'tipe' => 'tanggal'],
            ['name' => 'status_tim', 'label' => 'Status tim', 'tipe' => 'pilih', 'options' => Tim::statusTim(), 'wajib' => true, 'default' => Tim::STATUS_AKTIF],
            ['name' => 'persentase_investor', 'label' => 'Bagi Hasil Investor (%)', 'tipe' => 'angka', 'default' => 15, 'step' => '0.01', 'wajib' => true, 'bantuan' => 'Persentase bagi hasil pemodal (isi 15 untuk investor 15%, 10 untuk 10%, atau 0 jika unit milik sendiri).'],
            ['name' => 'persen_pph_adm', 'label' => 'Potongan ADM & PPH (%)', 'tipe' => 'angka', 'default' => 5, 'step' => '0.01', 'wajib' => true, 'bantuan' => 'Persentase ADM/PPH dari pendapatan pokok (umumnya 5%, sebagian kontrak unit seperti 607 memakai 6%).'],
            ['name' => 'basis_premi_kru', 'label' => 'Basis Hitung Premi Kru', 'tipe' => 'pilih', 'options' => Tim::basisPremiKru(), 'default' => Tim::BASIS_PREMI_REALISASI, 'wajib' => true, 'bantuan' => 'Tagihan klien tetap memakai Luas SPK, sedangkan premi kru umumnya memakai Luas Realisasi.'],
            ['name' => 'gaji_pokok_pilot', 'label' => 'Gaji Pokok Pilot Bulanan (Rp)', 'tipe' => 'angka', 'default' => 1000000, 'bantuan' => 'Gaji tetap bulanan untuk pilot.'],
            ['name' => 'premi_pilot_per_ha', 'label' => 'Premi Pilot Umum / Default per Ha (Rp)', 'tipe' => 'angka', 'default' => 22000, 'bantuan' => 'Tarif premi pilot default bila tarif Spraying/Spreading di bawah dikosongkan.'],
            ['name' => 'premi_pilot_spraying_per_ha', 'label' => 'Premi Pilot Spraying per Ha (Rp)', 'tipe' => 'angka', 'bantuan' => 'Opsional: isi jika tarif Spraying berbeda dari Spreading (contoh: 17000).'],
            ['name' => 'premi_pilot_spreading_per_ha', 'label' => 'Premi Pilot Spreading per Ha (Rp)', 'tipe' => 'angka', 'bantuan' => 'Opsional: isi tarif Spreading pilot (contoh: 22000).'],
            ['name' => 'uang_makan_pilot', 'label' => 'Uang Makan Pilot Bulanan (Rp)', 'tipe' => 'angka', 'default' => 900000, 'bantuan' => 'Uang makan bulanan tetap untuk pilot.'],
            ['name' => 'gaji_pokok_copilot', 'label' => 'Gaji Pokok Co-Pilot Bulanan (Rp)', 'tipe' => 'angka', 'default' => 1000000, 'bantuan' => 'Gaji tetap bulanan jika tim memiliki Co-Pilot (isi 0 jika tanpa gaji pokok).'],
            ['name' => 'uang_makan_copilot', 'label' => 'Uang Makan Co-Pilot Bulanan (Rp)', 'tipe' => 'angka', 'default' => 900000, 'bantuan' => 'Uang makan bulanan tetap jika tim memiliki Co-Pilot.'],
            ['name' => 'premi_copilot_per_ha', 'label' => 'Premi Co-Pilot per Ha (Rp)', 'tipe' => 'angka', 'default' => 10000, 'bantuan' => 'Insentif premi Co-Pilot per hektar (contoh: 10000).'],
            ['name' => 'skema_upah_helper', 'label' => 'Skema Pembayaran Helper', 'tipe' => 'pilih', 'options' => Tim::skemaUpahHelper(), 'default' => Tim::SKEMA_HELPER_PER_HEKTAR, 'wajib' => true, 'bantuan' => 'Pilih apakah helper dibayar borongan per hektar atau upah harian kerja.'],
            ['name' => 'premi_helper_per_ha', 'label' => 'Tarif Helper Umum / Default per Ha (Rp)', 'tipe' => 'angka', 'default' => 10000, 'bantuan' => 'Tarif helper per hektar default bila tarif Spraying/Spreading dikosongkan.'],
            ['name' => 'premi_helper_spraying_per_ha', 'label' => 'Tarif Helper Spraying per Ha (Rp)', 'tipe' => 'angka', 'bantuan' => 'Opsional: tarif helper borongan Spraying (contoh: 8000).'],
            ['name' => 'premi_helper_spreading_per_ha', 'label' => 'Tarif Helper Spreading per Ha (Rp)', 'tipe' => 'angka', 'bantuan' => 'Opsional: tarif helper borongan Spreading (contoh: 10000 atau 13000).'],
            ['name' => 'tarif_helper_per_hari', 'label' => 'Tarif Helper Harian / Spraying per Hari (Rp)', 'tipe' => 'angka', 'default' => 100000, 'bantuan' => 'Nominal upah harian helper (aktif jika skema Harian dipilih, contoh: 100000).'],
            ['name' => 'tarif_helper_spreading_per_hari', 'label' => 'Tarif Helper Harian Spreading per Hari (Rp)', 'tipe' => 'angka', 'bantuan' => 'Opsional: isi jika upah harian saat Spreading berbeda (contoh unit 601: 130000).'],
            ['name' => 'uang_makan_helper_per_hari', 'label' => 'Uang Makan Helper per Hari (Rp)', 'tipe' => 'angka', 'default' => 50000, 'bantuan' => 'Uang makan helper per hari kerja aktif.'],
            ['name' => 'helper_dapat_uang_makan', 'label' => 'Helper Mendapat Tambahan Uang Makan Harian', 'tipe' => 'centang', 'default' => true, 'bantuan' => 'Hapus centang untuk skema helper harian/bulanan atau borongan tanpa uang makan tambahan.'],
            ['name' => 'biaya_mapping_per_ha', 'label' => 'Biaya Mapping per Ha (Rp)', 'tipe' => 'angka', 'default' => 30000, 'bantuan' => 'Tarif mapping per hektar.'],
            ['name' => 'biaya_enterteint_per_ha', 'label' => 'Biaya Enterteint per Ha (Rp)', 'tipe' => 'angka', 'default' => 10000, 'bantuan' => 'Biaya enterteint / koordinasi per hektar.'],
            ['name' => 'honor_adm_tim', 'label' => 'Honor ADM Tim Bulanan (Rp)', 'tipe' => 'angka', 'default' => 500000, 'bantuan' => 'Honor administrasi tim bulanan.'],
            ['name' => 'bonus_pilot_target_ha', 'label' => 'Target Ambang Bonus Pilot (Ha)', 'tipe' => 'angka', 'default' => 400, 'step' => '0.01', 'bantuan' => 'Batas minimum luasan bulanan untuk memicu bonus capaian (contoh: 400 Ha).'],
            ['name' => 'bonus_pilot_nominal', 'label' => 'Nominal Bonus Capaian > Target Ha (Rp)', 'tipe' => 'angka', 'default' => 0, 'bantuan' => 'Nominal bonus tambahan untuk Pilot jika capaian Ha melampaui target di atas (isi 0 jika tidak ada).'],
            ['name' => 'tarif_bonus_bos_per_ha', 'label' => 'Tarif Bonus Bos / Enterteint Tambahan per Ha (Rp)', 'tipe' => 'angka', 'default' => 0, 'bantuan' => 'Opsional: tarif khusus misalnya 5000/Ha di luar enterteint standar.'],
            ['name' => 'nama_pengurus_ketek', 'label' => 'Nama Pengurus Ketek (Opsional)', 'tipe' => 'teks', 'bantuan' => 'Isi nama jika tim memiliki Pengurus Ketek yang menerima gaji tetap bulanan.'],
            ['name' => 'gaji_pengurus_ketek', 'label' => 'Gaji Pengurus Ketek Bulanan (Rp)', 'tipe' => 'angka', 'default' => 0, 'bantuan' => 'Gaji tetap Pengurus Ketek (akan masuk ke Slip Gaji & BAP Pembayaran bila > 0).'],
            ['name' => 'hari_kerja_pilot_prorata', 'label' => 'Hari Kerja Pro-Rata Pilot (HK / 30 Hari)', 'tipe' => 'angka', 'default' => 30, 'bantuan' => 'Isi < 30 (misal 15) jika Pilot baru masuk tengah bulan agar gaji pokok & makan dihitung HK/30.'],
            ['name' => 'hari_kerja_copilot_prorata', 'label' => 'Hari Kerja Pro-Rata Co-Pilot (HK / 30 Hari)', 'tipe' => 'angka', 'default' => 30, 'bantuan' => 'Isi < 30 jika Co-Pilot bekerja parsial dalam bulan berjalan.'],
            ['name' => 'hutang_modal_awal', 'label' => 'Saldo Hutang Modal Unit Awal (Rp)', 'tipe' => 'angka', 'default' => 0, 'bantuan' => 'Sisa hutang modal unit; otomatis berkurang saat unit menghasilkan profit bersih positif.'],
            ['name' => 'skema_profit_split', 'label' => 'Skema Pembagian Profit Bersih Unit', 'tipe' => 'pilih', 'options' => Tim::skemaProfitSplit(), 'default' => Tim::SPLIT_STANDAR, 'bantuan' => 'Pilih Profit Split Persentase jika laba bersih dibagi ke Owner / Pengelola / Kas Unit (misal 50/25/25).'],
            ['name' => 'persen_split_owner', 'label' => 'Porsi Split Owner / Pemodal (%)', 'tipe' => 'angka', 'default' => 100, 'step' => '0.01'],
            ['name' => 'persen_split_pengelola', 'label' => 'Porsi Split Pengelola / Kepala (%)', 'tipe' => 'angka', 'default' => 0, 'step' => '0.01'],
            ['name' => 'persen_split_kas_unit', 'label' => 'Porsi Split Kas / Tim Unit (%)', 'tipe' => 'angka', 'default' => 0, 'step' => '0.01'],
        ];
    }

    protected function aturan(?Model $record): array
    {
        return [
            'nama_tim' => ['required', 'string', 'max:120', Rule::unique('tim', 'nama_tim')->ignore($record?->id)],
            'drone_id' => ['required', 'exists:drone,id'],
            'distrik_id' => ['nullable', 'exists:distrik,id'],
            'kepala_tim_id' => [
                'nullable',
                'exists:pengguna,id',
                function ($attribute, $value, $fail) {
                    if ($value) {
                        $pilot = Pengguna::with('peran')->find($value);
                        if (! $pilot || $pilot->peran?->nama !== Peran::PEKERJA_LAPANGAN) {
                            $fail('Penanggung jawab tim harus merupakan pengguna dengan peran Pilot / Pekerja Lapangan.');
                        }
                    }
                },
            ],
            'tanggal_mulai' => ['nullable', 'date'],
            'tanggal_selesai' => ['nullable', 'date', 'after_or_equal:tanggal_mulai'],
            'status_tim' => ['required', Rule::in(array_keys(Tim::statusTim()))],
            'persentase_investor' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'persen_pph_adm' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'basis_premi_kru' => ['nullable', Rule::in([Tim::BASIS_PREMI_REALISASI, Tim::BASIS_PREMI_SPK])],
            'gaji_pokok_pilot' => ['nullable', 'numeric', 'min:0'],
            'premi_pilot_per_ha' => ['nullable', 'numeric', 'min:0'],
            'premi_pilot_spraying_per_ha' => ['nullable', 'numeric', 'min:0'],
            'premi_pilot_spreading_per_ha' => ['nullable', 'numeric', 'min:0'],
            'uang_makan_pilot' => ['nullable', 'numeric', 'min:0'],
            'gaji_pokok_copilot' => ['nullable', 'numeric', 'min:0'],
            'uang_makan_copilot' => ['nullable', 'numeric', 'min:0'],
            'premi_copilot_per_ha' => ['nullable', 'numeric', 'min:0'],
            'skema_upah_helper' => ['nullable', Rule::in([Tim::SKEMA_HELPER_PER_HEKTAR, Tim::SKEMA_HELPER_HARIAN])],
            'premi_helper_per_ha' => ['nullable', 'numeric', 'min:0'],
            'premi_helper_spraying_per_ha' => ['nullable', 'numeric', 'min:0'],
            'premi_helper_spreading_per_ha' => ['nullable', 'numeric', 'min:0'],
            'tarif_helper_per_hari' => ['nullable', 'numeric', 'min:0'],
            'tarif_helper_spreading_per_hari' => ['nullable', 'numeric', 'min:0'],
            'gaji_pokok_helper' => ['nullable', 'numeric', 'min:0'],
            'uang_makan_helper_per_hari' => ['nullable', 'numeric', 'min:0'],
            'helper_dapat_uang_makan' => ['nullable', 'boolean'],
            'biaya_mapping_per_ha' => ['nullable', 'numeric', 'min:0'],
            'biaya_enterteint_per_ha' => ['nullable', 'numeric', 'min:0'],
            'honor_adm_tim' => ['nullable', 'numeric', 'min:0'],
            'bonus_pilot_target_ha' => ['nullable', 'numeric', 'min:0'],
            'bonus_pilot_nominal' => ['nullable', 'numeric', 'min:0'],
            'tarif_bonus_bos_per_ha' => ['nullable', 'numeric', 'min:0'],
            'nama_pengurus_ketek' => ['nullable', 'string', 'max:120'],
            'gaji_pengurus_ketek' => ['nullable', 'numeric', 'min:0'],
            'hari_kerja_pilot_prorata' => ['nullable', 'integer', 'min:1', 'max:31'],
            'hari_kerja_copilot_prorata' => ['nullable', 'integer', 'min:1', 'max:31'],
            'hutang_modal_awal' => ['nullable', 'numeric', 'min:0'],
            'skema_profit_split' => ['nullable', Rule::in([Tim::SPLIT_STANDAR, Tim::SPLIT_CUSTOM])],
            'persen_split_owner' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'persen_split_pengelola' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'persen_split_kas_unit' => ['nullable', 'numeric', 'min:0', 'max:100'],
        ];
    }

    /** Normalisasi data tim sebelum disimpan. */
    protected function olahData(array $data, ?Model $record): array
    {
        foreach ([
            'gaji_pokok_helper',
            'gaji_pokok_copilot',
            'uang_makan_copilot',
            'premi_copilot_per_ha',
            'bonus_pilot_nominal',
            'tarif_bonus_bos_per_ha',
            'gaji_pengurus_ketek',
            'hutang_modal_awal',
        ] as $kolomNominal) {
            if (! isset($data[$kolomNominal]) || $data[$kolomNominal] === '') {
                $data[$kolomNominal] = 0.00;
            }
        }

        if (! isset($data['bonus_pilot_target_ha']) || $data['bonus_pilot_target_ha'] === null || $data['bonus_pilot_target_ha'] === '') {
            $data['bonus_pilot_target_ha'] = 400.00;
        }
        if (empty($data['hari_kerja_pilot_prorata'])) {
            $data['hari_kerja_pilot_prorata'] = 30;
        }
        if (empty($data['hari_kerja_copilot_prorata'])) {
            $data['hari_kerja_copilot_prorata'] = 30;
        }
        if (empty($data['skema_profit_split'])) {
            $data['skema_profit_split'] = Tim::SPLIT_STANDAR;
        }
        if ($data['skema_profit_split'] === Tim::SPLIT_STANDAR) {
            $data['persen_split_owner'] = $data['persen_split_owner'] ?? 100.00;
            $data['persen_split_pengelola'] = $data['persen_split_pengelola'] ?? 0.00;
            $data['persen_split_kas_unit'] = $data['persen_split_kas_unit'] ?? 0.00;
        } else {
            $data['persen_split_owner'] = (float) ($data['persen_split_owner'] ?? 50.00);
            $data['persen_split_pengelola'] = (float) ($data['persen_split_pengelola'] ?? 25.00);
            $data['persen_split_kas_unit'] = (float) ($data['persen_split_kas_unit'] ?? 25.00);
        }

        if (! isset($data['persentase_investor']) || $data['persentase_investor'] === null || $data['persentase_investor'] === '') {
            $data['persentase_investor'] = 15.00;
        }

        if (! isset($data['persen_pph_adm']) || $data['persen_pph_adm'] === null || $data['persen_pph_adm'] === '') {
            $data['persen_pph_adm'] = 5.00;
        }

        if (empty($data['basis_premi_kru'])) {
            $data['basis_premi_kru'] = Tim::BASIS_PREMI_REALISASI;
        }

        if ($record === null && ! array_key_exists('helper_dapat_uang_makan', $data)) {
            $data['helper_dapat_uang_makan'] = true;
        } elseif (array_key_exists('helper_dapat_uang_makan', $data)) {
            $data['helper_dapat_uang_makan'] = (bool) $data['helper_dapat_uang_makan'];
        }

        return $data;
    }

    /** Menjaga 1 drone dan 1 pilot hanya terhubung ke satu tim aktif, serta tidak menugaskan drone dalam perawatan. */
    protected function validasiTambahan(array $data, ?Model $record): void
    {
        if (($data['skema_profit_split'] ?? Tim::SPLIT_STANDAR) === Tim::SPLIT_CUSTOM) {
            $totalSplit = round(
                (float) ($data['persen_split_owner'] ?? 0)
                + (float) ($data['persen_split_pengelola'] ?? 0)
                + (float) ($data['persen_split_kas_unit'] ?? 0),
                2
            );
            if (abs($totalSplit - 100.0) > 0.01) {
                throw ValidationException::withMessages([
                    'persen_split_owner' => "Total persentase Profit Split (Owner + Pengelola + Kas Unit) wajib berjumlah 100% (saat ini {$totalSplit}%).",
                ]);
            }
        }

        if ($data['status_tim'] !== Tim::STATUS_AKTIF) {
            return;
        }

        $drone = Drone::find($data['drone_id']);
        if ($drone && $drone->status_operasional === Drone::STATUS_PERAWATAN) {
            throw ValidationException::withMessages([
                'drone_id' => 'Drone '.$drone->nomor_drone.' sedang dalam status PERAWATAN'.($drone->catatan_perawatan ? ' ('.$drone->catatan_perawatan.')' : '').'. Selesaikan perawatan atau ubah status drone menjadi Aktif terlebih dahulu.',
            ]);
        }
        if ($drone && $drone->status_operasional === Drone::STATUS_TIDAK_BEROPERASI) {
            throw ValidationException::withMessages([
                'drone_id' => 'Drone '.$drone->nomor_drone.' berstatus TIDAK BEROPERASI. Silakan pilih unit drone lain yang aktif.',
            ]);
        }

        $bentrok = Tim::where('drone_id', $data['drone_id'])
            ->where('status_tim', Tim::STATUS_AKTIF)
            ->when($record, fn ($q) => $q->where('id', '!=', $record->id))
            ->first();

        if ($bentrok) {
            throw ValidationException::withMessages([
                'drone_id' => 'Drone ini sedang digunakan tim aktif "'.$bentrok->nama_tim.'". Nonaktifkan tim tersebut terlebih dahulu.',
            ]);
        }

        if (! empty($data['kepala_tim_id']) && (! $record || (int) $record->kepala_tim_id !== (int) $data['kepala_tim_id'])) {
            $pilotBentrok = Tim::where('kepala_tim_id', $data['kepala_tim_id'])
                ->where('status_tim', Tim::STATUS_AKTIF)
                ->when($record, fn ($q) => $q->where('id', '!=', $record->id))
                ->with('drone')
                ->first();

            if ($pilotBentrok) {
                $droneNomor = $pilotBentrok->drone?->nomor_drone ?? '-';
                throw ValidationException::withMessages([
                    'kepala_tim_id' => "Pilot ini sudah aktif bertanggung jawab pada unit Drone {$droneNomor} di tim '{$pilotBentrok->nama_tim}'. Satu pilot hanya dapat bertanggung jawab atas satu unit drone aktif.",
                ]);
            }
        }
    }

    /** Sinkronisasi pilot penanggung jawab tim ke tabel anggota_tim. */
    protected function setelahSimpan(Model $record, array $data, bool $isBaru): void
    {
        /** @var Tim $record */
        if (! empty($record->kepala_tim_id)) {
            $pilot = Pengguna::find($record->kepala_tim_id);
            if ($pilot) {
                AnggotaTim::updateOrCreate(
                    [
                        'tim_id' => $record->id,
                        'jabatan_tim' => AnggotaTim::PILOT,
                    ],
                    [
                        'pengguna_id' => $pilot->id,
                        'nama_anggota' => $pilot->nama_lengkap,
                        'tanggal_mulai' => $record->tanggal_mulai ?? now()->toDateString(),
                    ]
                );
            }
        } else {
            AnggotaTim::where('tim_id', $record->id)
                ->where('jabatan_tim', AnggotaTim::PILOT)
                ->delete();
        }
    }
}
