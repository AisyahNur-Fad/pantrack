<?php

namespace Database\Seeders;

use App\Models\AnggotaTim;
use App\Models\Distrik;
use App\Models\Drone;
use App\Models\JenisBbm;
use App\Models\JenisPekerjaan;
use App\Models\Pengguna;
use App\Models\Petak;
use App\Models\Pt;
use App\Models\TarifPekerjaan;
use App\Models\Tim;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

/**
 * Langkah 1: Master Data Lengkap untuk Periode Agustus 2026.
 * - 13 unit Drone operasional Agustus 2026 (termasuk Drone baru 607 OKYK) + Drone 704 (tim terpisah).
 * - Seluruh master Petak unik dari 13 file utama Agustus 2026.
 * - Jenis Pekerjaan lengkap (PPS, PPS POST, HPT, HPT+CW1, HPT2+CW2, PS1, PS1 MC, Spreading, Mapping) + Tarif.
 * - Akun Pilot & Tim Operasional resmi dengan parameter PPH/ADM, Investor, Premi, Gaji Pokok, Makan, Bonus, & Hutang Awal.
 */
class Agustus2026MasterSeeder extends Seeder
{
    public function run(): void
    {
        $dataset = require __DIR__ . '/data/agustus_2026_real_data.php';

        $admin = Pengguna::where('nama_pengguna', 'admin')->first();
        $kepala = Pengguna::where('nama_pengguna', 'kepala')->first();
        $pekerjaPeranId = Pengguna::where('nama_pengguna', 'pekerja')->value('peran_id') ?? 2;

        // 1. Jenis BBM standar
        JenisBbm::firstOrCreate(
            ['nama_bbm' => 'Pertamax'],
            ['satuan' => 'liter', 'aktif' => true]
        );

        // 2. Jenis Pekerjaan & Tarif Resmi (selaras dengan katalog PANTRACK + kode Excel)
        $jenisSpecs = [
            ['kode' => 'SPRAYING', 'nama' => 'Penyemprotan', 'tipe' => JenisPekerjaan::TIPE_UTAMA, 'ket' => 'Penyemprotan herbisida/pestisida drone', 'tarif' => 175000.00],
            ['kode' => 'SPREADING', 'nama' => 'Penebaran', 'tipe' => JenisPekerjaan::TIPE_UTAMA, 'ket' => 'Penebaran pupuk/benih butir drone', 'tarif' => 340000.00],
            ['kode' => 'SPY-PPS', 'nama' => 'Spraying - PPS', 'tipe' => JenisPekerjaan::TIPE_UTAMA, 'ket' => 'Penyemprotan Pre-Planting Spraying (PPS)', 'tarif' => 239500.00],
            ['kode' => 'SPY-PPS-POST', 'nama' => 'Spraying - PPS Post', 'tipe' => JenisPekerjaan::TIPE_UTAMA, 'ket' => 'Penyemprotan PPS Post-Emergence', 'tarif' => 239500.00],
            ['kode' => 'SPY-HPT', 'nama' => 'Spraying - HPT', 'tipe' => JenisPekerjaan::TIPE_UTAMA, 'ket' => 'Penyemprotan hama & penyakit tanaman (HPT)', 'tarif' => 239500.00],
            ['kode' => 'SPY-HPT-CW1', 'nama' => 'Spraying - HPT + CW 1', 'tipe' => JenisPekerjaan::TIPE_UTAMA, 'ket' => 'Penyemprotan HPT + Chemical Weeding tahap 1', 'tarif' => 239500.00],
            ['kode' => 'SPY-HPT2-CW2', 'nama' => 'Spraying - HPT 2 + CW 2', 'tipe' => JenisPekerjaan::TIPE_UTAMA, 'ket' => 'Penyemprotan HPT 2 + Chemical Weeding tahap 2', 'tarif' => 239500.00],
            ['kode' => 'SPD-PS1', 'nama' => 'Spreading - PS1 (Standar)', 'tipe' => JenisPekerjaan::TIPE_UTAMA, 'ket' => 'Penebaran pupuk solid 1 lahan mineral/standar', 'tarif' => 300000.00],
            ['kode' => 'SPD-PS1-MC', 'nama' => 'Spreading - PS1 Marine Clay', 'tipe' => JenisPekerjaan::TIPE_UTAMA, 'ket' => 'Penebaran pupuk solid 1 lahan tanah liat laut / basah', 'tarif' => 340000.00],
            ['kode' => 'SRV-MAPPING', 'nama' => 'Jasa Mapping Petak Drone', 'tipe' => JenisPekerjaan::TIPE_ADDON, 'ket' => 'Layanan pemetaan koordinat petak & pembuatan misi jalur terbang drone', 'tarif' => 30000.00],
        ];

        foreach ($jenisSpecs as $js) {
            $jp = JenisPekerjaan::updateOrCreate(
                ['kode_pekerjaan' => $js['kode']],
                [
                    'nama_pekerjaan' => $js['nama'],
                    'tipe' => $js['tipe'],
                    'keterangan' => $js['ket'],
                    'aktif' => true,
                ]
            );
            TarifPekerjaan::updateOrCreate(
                ['jenis_pekerjaan_id' => $jp->id, 'berlaku_mulai' => '2026-01-01'],
                [
                    'nilai_tarif' => $js['tarif'],
                    'keterangan' => "Tarif resmi {$js['nama']}",
                    'dibuat_oleh' => $admin?->id,
                ]
            );
        }

        // 3. Pastikan Distrik target tersedia
        $ptSba = Pt::where('kode_pt', 'SBA')->first();
        $ptBmh = Pt::where('kode_pt', 'BMH')->first();
        $distrikDefs = [
            'DST' => ['nama' => 'DST - DISTRIK SIMPANG TIGA', 'pt_id' => $ptBmh?->id],
            'DLH' => ['nama' => 'DLH - DISTRIK LEBONG HITAM', 'pt_id' => $ptSba?->id],
            'DSR' => ['nama' => 'DSR - DISTRIK SUNGAI RIDING', 'pt_id' => $ptSba?->id],
            'DTP' => ['nama' => 'DTP - DISTRIK TELUK PULAI', 'pt_id' => $ptSba?->id],
            'DSK' => ['nama' => 'DSK - DISTRIK SUNGAI KETUPAK', 'pt_id' => $ptBmh?->id],
            'DSB' => ['nama' => 'DSB - DISTRIK SUNGAI BYUKU', 'pt_id' => $ptSba?->id],
            'DTJ' => ['nama' => 'DTJ - DISTRIK TANJUNG JATI', 'pt_id' => $ptSba?->id],
        ];

        $distrikMap = [];
        foreach ($distrikDefs as $kode => $def) {
            $d = Distrik::where('kode_distrik', $kode)->first()
                ?? Distrik::create([
                    'kode_distrik' => $kode,
                    'nama_distrik' => $def['nama'],
                    'pt_id' => $def['pt_id'],
                    'keterangan' => $def['nama'],
                    'aktif' => true,
                ]);
            $distrikMap[$kode] = $d;
        }

        // 4. Master Petak lengkap dari 13 file utama Agustus 2026
        foreach ($dataset['petak_master'] as $distrikKode => $petaks) {
            $distrikObj = $distrikMap[$distrikKode] ?? reset($distrikMap);
            foreach ($petaks as $kodePetak => $luasHa) {
                Petak::firstOrCreate(
                    ['distrik_id' => $distrikObj->id, 'kode_petak' => $kodePetak],
                    [
                        'nama_petak' => "Petak {$kodePetak} {$distrikKode}",
                        'jenis_lahan' => 'Akasia',
                        'luas_petak_ha' => $luasHa,
                        'status_petak' => 'aktif',
                    ]
                );
            }
        }

        // 5. Sinkronisasi 13 Drone Operasional Agustus 2026 + Drone 704 Terpisah
        $allTeamConfigs = $dataset['units'];
        $allTeamConfigs['704'] = [
            'drone' => $dataset['separated_704']['drone'],
            'distrik_default' => $dataset['separated_704']['distrik_default'],
            'tim' => $dataset['separated_704']['tim'],
        ];

        $canonicalDrones = [
            '601' => ['nama' => 'PAB DL', 'tipe' => 'T70P'],
            '605' => ['nama' => 'APL-ABD', 'tipe' => 'T25P'],
            '606' => ['nama' => 'PAB-LR', 'tipe' => 'T25'],
            '607' => ['nama' => 'PAB-OKYK', 'tipe' => 'T50'],
            '608' => ['nama' => 'PAB-GK', 'tipe' => 'T25P'],
            '609' => ['nama' => 'PAB EKA', 'tipe' => 'T55'],
            '701' => ['nama' => 'PAB-YD', 'tipe' => 'T50'],
            '704' => ['nama' => 'PAB-YD', 'tipe' => 'T25P'],
            '706' => ['nama' => 'PAB-R3P', 'tipe' => 'T25P'],
            '711' => ['nama' => 'PAB-KNS', 'tipe' => 'T50'],
            '809' => ['nama' => 'PAB-AYA', 'tipe' => 'T50'],
            '905' => ['nama' => 'PAB-CMC', 'tipe' => 'T50'],
            '906' => ['nama' => 'PAB-AKA', 'tipe' => 'T25P'],
            '951' => ['nama' => 'PAB HR', 'tipe' => 'T70P'],
        ];

        foreach ($allTeamConfigs as $unitNo => $cfg) {
            $dCfg = $cfg['drone'];
            $tCfg = $cfg['tim'];
            $distrikObj = $distrikMap[$cfg['distrik_default']];
            $canon = $canonicalDrones[(string) $dCfg['nomor']] ?? ['nama' => $dCfg['nama'], 'tipe' => $dCfg['tipe']];

            $drone = Drone::updateOrCreate(
                ['nomor_drone' => (string) $dCfg['nomor']],
                [
                    'nama_drone' => $canon['nama'],
                    'nama_pemilik' => $dCfg['pemilik'],
                    'tipe_drone' => $canon['tipe'],
                    'status_operasional' => Drone::STATUS_AKTIF,
                    'catatan_perawatan' => null,
                    'ambang_batas_servis_ha' => 500.00,
                    'keterangan' => null,
                ]
            );

            // Akun Pilot resmi
            $pilotUser = Pengguna::firstOrCreate(
                ['nama_pengguna' => $tCfg['pilot_username']],
                [
                    'peran_id' => $pekerjaPeranId,
                    'nama_lengkap' => $tCfg['pilot_nama'],
                    'email' => $tCfg['pilot_username'] . '@pantrack.local',
                    'kata_sandi' => Hash::make('password'),
                    'nomor_telepon' => '081200000' . $dCfg['nomor'],
                    'aktif' => true,
                ]
            );
            if ($pilotUser->nama_lengkap !== $tCfg['pilot_nama']) {
                $pilotUser->update(['nama_lengkap' => $tCfg['pilot_nama'], 'aktif' => true]);
            }

            // Pastikan setiap drone hanya memiliki satu tim utama yang aktif
            $timPayload = [
                'nama_tim' => $tCfg['nama_tim'],
                'drone_id' => $drone->id,
                'distrik_id' => $distrikObj->id,
                'kepala_tim_id' => $pilotUser->id,
                'tanggal_mulai' => '2026-07-01',
                'status_tim' => Tim::STATUS_AKTIF,
                'persentase_investor' => $tCfg['persentase_investor'],
                'persen_pph_adm' => $tCfg['persen_pph_adm'],
                'basis_premi_kru' => $tCfg['basis_premi_kru'],
                'premi_pilot_per_ha' => $tCfg['premi_pilot_per_ha'],
                'premi_pilot_spraying_per_ha' => $tCfg['premi_pilot_spraying_per_ha'],
                'premi_pilot_spreading_per_ha' => $tCfg['premi_pilot_spreading_per_ha'],
                'premi_helper_per_ha' => $tCfg['premi_helper_per_ha'],
                'premi_helper_spraying_per_ha' => $tCfg['premi_helper_spraying_per_ha'],
                'premi_helper_spreading_per_ha' => $tCfg['premi_helper_spreading_per_ha'],
                'skema_upah_helper' => $tCfg['skema_upah_helper'],
                'tarif_helper_per_hari' => $tCfg['tarif_helper_per_hari'],
                'tarif_helper_spreading_per_hari' => $tCfg['tarif_helper_spreading_per_hari'],
                'gaji_pokok_pilot' => $tCfg['gaji_pokok_pilot'],
                'gaji_pokok_helper' => $tCfg['gaji_pokok_helper'],
                'gaji_helper_individu' => $tCfg['gaji_helper_individu'] ?? null,
                'uang_makan_pilot' => $tCfg['uang_makan_pilot'],
                'uang_makan_helper_per_hari' => $tCfg['uang_makan_helper_per_hari'],
                'helper_dapat_uang_makan' => $tCfg['helper_dapat_uang_makan'],
                'gaji_pokok_copilot' => $tCfg['gaji_pokok_copilot'],
                'uang_makan_copilot' => $tCfg['uang_makan_copilot'],
                'premi_copilot_per_ha' => $tCfg['premi_copilot_per_ha'],
                'biaya_enterteint_per_ha' => $tCfg['biaya_enterteint_per_ha'],
                'honor_adm_tim' => $tCfg['honor_adm_tim'],
                'biaya_mapping_per_ha' => 30000.00,
                'bonus_pilot_target_ha' => $tCfg['bonus_pilot_target_ha'],
                'bonus_pilot_nominal' => $tCfg['bonus_pilot_nominal'],
                'tarif_bonus_bos_per_ha' => $tCfg['tarif_bonus_bos_per_ha'],
                'hari_kerja_pilot_prorata' => 30,
                'hari_kerja_copilot_prorata' => 30,
                'hutang_modal_awal' => $tCfg['hutang_modal_awal'],
                'skema_profit_split' => Tim::SPLIT_STANDAR,
                'persen_split_owner' => 100.00,
                'persen_split_pengelola' => 0.00,
                'persen_split_kas_unit' => 0.00,
            ];

            $existingTim = Tim::where('drone_id', $drone->id)->orderBy('id')->first();
            if ($existingTim) {
                $existingTim->update($timPayload);
                $tim = $existingTim;
            } else {
                $tim = Tim::create($timPayload);
            }

            // Sinkronkan AnggotaTim: HANYA Pilot & Co-Pilot (Helper disimpan pada LaporanRealisasi sesuai kebijakan BR-06)
            AnggotaTim::where('tim_id', $tim->id)->delete();

            AnggotaTim::create([
                'tim_id' => $tim->id,
                'pengguna_id' => $pilotUser->id,
                'nama_anggota' => $tCfg['pilot_nama'],
                'jabatan_tim' => AnggotaTim::PILOT,
                'tanggal_mulai' => '2026-07-01',
            ]);

            if (! empty($tCfg['copilot_nama'])) {
                AnggotaTim::create([
                    'tim_id' => $tim->id,
                    'pengguna_id' => null,
                    'nama_anggota' => $tCfg['copilot_nama'],
                    'jabatan_tim' => AnggotaTim::CO_PILOT,
                    'tanggal_mulai' => '2026-07-01',
                ]);
            }
        }
    }
}
