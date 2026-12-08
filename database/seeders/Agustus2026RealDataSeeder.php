<?php

namespace Database\Seeders;

use App\Models\DetailRealisasi;
use App\Models\DetailSpk;
use App\Models\Distrik;
use App\Models\Drone;
use App\Models\JenisPekerjaan;
use App\Models\KasbonPersonil;
use App\Models\LampiranRealisasi;
use App\Models\LaporanRealisasi;
use App\Models\PengeluaranOperasionalUnit;
use App\Models\Pengguna;
use App\Models\PenutupanPeriode;
use App\Models\Petak;
use App\Models\Spk;
use App\Models\Tim;
use App\Models\TransaksiBbm;
use Carbon\Carbon;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Langkah 2: Pengisian Data Riil Agustus 2026 dari 13 File Excel Utama.
 * - Mengganti total seluruh data dummy periode Agustus 2026.
 * - Menerapkan aturan ketat SPK Resmi (tanggal_spk <= tanggal_pekerjaan, tanpa SPK Sementara).
 * - Memisahkan Drone 704 ke tim tersendiri (tanpa transaksi Agustus 2026, sesuai LAMPIRAN 704 yang kosong).
 */
class Agustus2026RealDataSeeder extends Seeder
{
    public function run(): void
    {
        $this->call(Agustus2026MasterSeeder::class);

        $dataset = require __DIR__ . '/data/agustus_2026_real_data.php';

        $admin = Pengguna::where('nama_pengguna', 'admin')->first();
        $kepala = Pengguna::where('nama_pengguna', 'kepala')->first();
        $jenisMap = JenisPekerjaan::pluck('id', 'kode_pekerjaan')->all();
        $distrikMap = Distrik::pluck('id', 'kode_distrik')->all();

        DB::transaction(function () use ($dataset, $admin, $kepala, $jenisMap, $distrikMap) {
            // 1. Hapus bersih seluruh transaksi dummy Agustus 2026 (pertahankan periode lain seperti Juli 2026)
            $augLapIds = LaporanRealisasi::where('periode_bulan', 8)
                ->where('periode_tahun', 2026)
                ->pluck('id');

            if ($augLapIds->isNotEmpty()) {
                TransaksiBbm::whereIn('laporan_realisasi_id', $augLapIds)->delete();
                LampiranRealisasi::whereIn('laporan_realisasi_id', $augLapIds)->delete();
                DetailRealisasi::whereIn('laporan_realisasi_id', $augLapIds)->delete();
                LaporanRealisasi::whereIn('id', $augLapIds)->delete();
            }

            TransaksiBbm::whereYear('tanggal_transaksi', 2026)
                ->whereMonth('tanggal_transaksi', 8)
                ->delete();

            $augSpkIds = Spk::where('periode_bulan', 8)
                ->where('periode_tahun', 2026)
                ->pluck('id');
            if ($augSpkIds->isNotEmpty()) {
                DetailSpk::whereIn('spk_id', $augSpkIds)->delete();
                Spk::whereIn('id', $augSpkIds)->delete();
            }

            PengeluaranOperasionalUnit::where('periode_bulan', 8)
                ->where('periode_tahun', 2026)
                ->delete();

            KasbonPersonil::where('periode_bulan', 8)
                ->where('periode_tahun', 2026)
                ->delete();

            PenutupanPeriode::where('periode_bulan', 8)
                ->where('periode_tahun', 2026)
                ->delete();

            // 2. Import 13 Unit Operasional Agustus 2026 secara deterministik
            foreach ($dataset['units'] as $unitNo => $uData) {
                $drone = Drone::where('nomor_drone', (string) $unitNo)->firstOrFail();
                $tim = Tim::where('drone_id', $drone->id)->where('status_tim', Tim::STATUS_AKTIF)->firstOrFail();
                $tCfg = $uData['tim'];
                $pilotUser = Pengguna::where('nama_pengguna', $tCfg['pilot_username'])->first();
                $penginputId = $pilotUser?->id ?? $admin?->id;

                // Kelompokkan work_rows per nomor_spk agar EksporExcelService memadankan DetailSpk tepat 1:1
                $groupedBySpk = [];
                foreach ($uData['work_rows'] as $row) {
                    $groupedBySpk[$row['nomor_spk']][] = $row;
                }

                $spkSeq = 0;
                foreach ($groupedBySpk as $nomorSpkRaw => $rows) {
                    $spkSeq++;
                    $firstRow = $rows[0];
                    $minDate = collect($rows)->min('tanggal_pekerjaan');
                    // SPK wajib terbit sebelum tanggal pekerjaan (Strict SPK rule)
                    $tglSpk = Carbon::parse($minDate)->subDay()->toDateString();

                    $spkDistrikId = $distrikMap[$firstRow['distrik']] ?? $tim->distrik_id;
                    $spkJenisId = $jenisMap[$firstRow['jenis_pekerjaan']] ?? $jenisMap['SPY-HPT'];
                    $spkNo = Spk::where('nomor_spk', $nomorSpkRaw)->exists()
                        ? "{$nomorSpkRaw}-U{$unitNo}"
                        : $nomorSpkRaw;

                    $spk = Spk::create([
                        'nomor_spk' => $spkNo,
                        'tanggal_spk' => $tglSpk,
                        'periode_bulan' => 8,
                        'periode_tahun' => 2026,
                        'distrik_id' => $spkDistrikId,
                        'tim_id' => $tim->id,
                        'jenis_pekerjaan_id' => $spkJenisId,
                        'diinput_oleh' => $admin?->id ?? $penginputId,
                        'disetujui_oleh' => $kepala?->id ?? $admin?->id,
                        'tanggal_persetujuan' => $tglSpk . ' 08:00:00',
                        'status_spk' => Spk::SELESAI,
                        'jenis_spk' => Spk::JENIS_RESMI,
                        'keterangan' => "SPK Resmi Unit {$unitNo} ({$firstRow['pekerjaan_raw']}) - Agustus 2026",
                    ]);

                    // Buat DetailSpk untuk setiap petak unik dalam SPK
                    $petakSpkInserted = [];
                    foreach ($rows as $row) {
                        $rowDistrikId = $distrikMap[$row['distrik']] ?? $spkDistrikId;
                        $petakObj = Petak::where('distrik_id', $rowDistrikId)
                            ->where('kode_petak', $row['petak'])
                            ->first()
                            ?? Petak::where('kode_petak', $row['petak'])->first();

                        if ($petakObj && ! isset($petakSpkInserted[$petakObj->id])) {
                            DetailSpk::create([
                                'spk_id' => $spk->id,
                                'petak_id' => $petakObj->id,
                                'luas_target_ha' => $row['luas_spk'],
                                'catatan' => $row['pekerjaan_raw'],
                            ]);
                            $petakSpkInserted[$petakObj->id] = true;
                        }
                    }

                    $maxBapDate = collect($rows)->max('bap_check') ?: '2026-08-31';
                    $subGroups = [];
                    foreach ($rows as $row) {
                        $rowCopilot = array_key_exists('copilot_nama', $row) ? $row['copilot_nama'] : $tCfg['copilot_nama'];
                        $rowHelpers = array_key_exists('helpers', $row) ? $row['helpers'] : $tCfg['helpers'];
                        $gKey = ($rowCopilot ?? '__NULL__') . '||' . ($rowHelpers ?? '__NULL__');
                        $subGroups[$gKey]['copilot'] = $rowCopilot;
                        $subGroups[$gKey]['helpers'] = $rowHelpers;
                        $subGroups[$gKey]['rows'][] = $row;
                    }

                    $subIdx = 0;
                    foreach ($subGroups as $sub) {
                        $subIdx++;
                        $subRows = $sub['rows'];
                        $subFirst = $subRows[0];
                        $suffixLap = count($subGroups) > 1 ? "-S{$subIdx}" : '';
                        $nomorLaporan = "REAL/AGT2026/{$unitNo}/" . str_pad((string) $spkSeq, 2, '0', STR_PAD_LEFT) . "-{$spk->nomor_spk}{$suffixLap}";
                        if (strlen($nomorLaporan) > 80) {
                            $nomorLaporan = substr($nomorLaporan, 0, 80);
                        }

                        $laporan = LaporanRealisasi::create([
                            'nomor_laporan' => $nomorLaporan,
                            'tim_id' => $tim->id,
                            'nama_tim_manual' => $tim->nama_tim,
                            'nama_pilot' => $tCfg['pilot_nama'],
                            'nama_copilot' => $sub['copilot'],
                            'nama_helper' => $sub['helpers'],
                            'spk_id' => $spk->id,
                            'tanggal_input' => $subFirst['tanggal_pekerjaan'],
                            'periode_bulan' => 8,
                            'periode_tahun' => 2026,
                            'distrik_id' => $spkDistrikId,
                            'diinput_oleh' => $penginputId,
                            'diperiksa_oleh' => $kepala?->id ?? $admin?->id,
                            'tanggal_pemeriksaan' => $maxBapDate . ' 17:00:00',
                            'status_laporan' => LaporanRealisasi::DISETUJUI,
                            'ada_kendala' => false,
                            'ada_bbm' => false,
                            'keterangan_tanpa_bbm' => 'Biaya BBM tercatat pada rincian operasional unit Agustus 2026.',
                            'catatan_pemeriksaan' => 'Data riil terverifikasi sesuai rekap BAP Agustus 2026.',
                        ]);

                        foreach ($subRows as $row) {
                            $rowDistrikId = $distrikMap[$row['distrik']] ?? $spkDistrikId;
                            $petakObj = Petak::where('distrik_id', $rowDistrikId)
                                ->where('kode_petak', $row['petak'])
                                ->first()
                                ?? Petak::where('kode_petak', $row['petak'])->first();
                            $rowJenisId = $jenisMap[$row['jenis_pekerjaan']] ?? $spkJenisId;

                            DetailRealisasi::create([
                                'laporan_realisasi_id' => $laporan->id,
                                'tanggal_pekerjaan' => $row['tanggal_pekerjaan'],
                                'petak_id' => $petakObj?->id,
                                'kode_petak_manual' => $row['petak'],
                                'jenis_pekerjaan_id' => $rowJenisId,
                                'luas_realisasi_ha' => $row['luas_realisasi'],
                                'perlu_mapping' => $row['perlu_mapping'],
                                'status_pekerjaan' => 'selesai',
                                'status_penagihan' => DetailRealisasi::TAGIH_SPK,
                                'keterangan_kendala' => $row['pekerjaan_raw'] . ' CLOSING',
                                'tarif_per_ha' => $row['tarif_per_ha'],
                                'tarif_mapping_per_ha' => $row['tarif_mapping_per_ha'],
                            ]);
                        }
                    }
                }

                // 3. Pengeluaran Operasional & Kantin Unit Agustus 2026
                foreach ($uData['expenses'] as $exp) {
                    PengeluaranOperasionalUnit::create([
                        'tim_id' => $tim->id,
                        'periode_bulan' => 8,
                        'periode_tahun' => 2026,
                        'tanggal_transaksi' => $exp['tanggal'],
                        'kategori_biaya' => $exp['kategori'],
                        'keterangan' => $exp['keterangan'],
                        'nominal' => $exp['nominal'],
                        'nomor_bukti_pi' => $exp['nomor_bukti_pi'],
                        'nama_vendor' => $exp['nama_vendor'],
                        'bank_vendor' => $exp['bank_vendor'],
                        'no_rekening_vendor' => $exp['no_rekening_vendor'],
                        'atas_nama_vendor' => $exp['atas_nama_vendor'],
                        'mode_pembebanan_kantin' => $exp['mode_pembebanan_kantin'],
                        'target_personil_kantin' => $exp['target_personil_kantin'],
                        'diinput_oleh' => $admin?->id ?? $penginputId,
                    ]);
                }

                // 4. Kasbon Personil & Potongan Defisit Bulan Lalu Agustus 2026
                foreach ($uData['kasbon'] as $kb) {
                    KasbonPersonil::create([
                        'tim_id' => $tim->id,
                        'nama_personil' => $kb['nama'],
                        'peran_kru' => $kb['peran'],
                        'jenis_potongan' => $kb['jenis_potongan'],
                        'tanggal_kasbon' => $kb['tanggal'],
                        'periode_bulan' => 8,
                        'periode_tahun' => 2026,
                        'jumlah_kasbon' => $kb['jumlah'],
                        'keterangan' => $kb['keterangan'],
                        'status_lunas' => false,
                        'diinput_oleh' => $admin?->id ?? $penginputId,
                    ]);
                }
            }
        });
    }
}
