<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Tambahkan kolom akuntansi & SPK Prioritas 2:
     * - `tim`: PPH/ADM %, basis premi (realisasi/spk), premi Spraying vs Spreading, uang makan helper aktif
     * - `spk`: jenis_spk (`resmi` vs `sementara`/buffer)
     * - `detail_realisasi`: status_penagihan (`tagih_spk`, `pending`, `selisih_luasan`)
     */
    public function up(): void
    {
        if (Schema::hasTable('tim')) {
            Schema::table('tim', function (Blueprint $table) {
                if (! Schema::hasColumn('tim', 'persen_pph_adm')) {
                    $table->decimal('persen_pph_adm', 5, 2)
                        ->default(5.00)
                        ->after('persentase_investor')
                        ->comment('Persentase potongan ADM & PPH (umumnya 5%, sebagian kontrak 6%)');
                }
                if (! Schema::hasColumn('tim', 'basis_premi_kru')) {
                    $table->enum('basis_premi_kru', ['realisasi', 'spk'])
                        ->default('realisasi')
                        ->after('persen_pph_adm')
                        ->comment('Basis hitungan premi per hektar kru: realisasi (default) atau spk');
                }
                if (! Schema::hasColumn('tim', 'premi_pilot_spraying_per_ha')) {
                    $table->decimal('premi_pilot_spraying_per_ha', 12, 2)
                        ->nullable()
                        ->after('premi_pilot_per_ha');
                }
                if (! Schema::hasColumn('tim', 'premi_pilot_spreading_per_ha')) {
                    $table->decimal('premi_pilot_spreading_per_ha', 12, 2)
                        ->nullable()
                        ->after('premi_pilot_spraying_per_ha');
                }
                if (! Schema::hasColumn('tim', 'premi_helper_spraying_per_ha')) {
                    $table->decimal('premi_helper_spraying_per_ha', 12, 2)
                        ->nullable()
                        ->after('premi_helper_per_ha');
                }
                if (! Schema::hasColumn('tim', 'premi_helper_spreading_per_ha')) {
                    $table->decimal('premi_helper_spreading_per_ha', 12, 2)
                        ->nullable()
                        ->after('premi_helper_spraying_per_ha');
                }
                if (! Schema::hasColumn('tim', 'tarif_helper_spreading_per_hari')) {
                    $table->decimal('tarif_helper_spreading_per_hari', 12, 2)
                        ->nullable()
                        ->after('tarif_helper_per_hari');
                }
                if (! Schema::hasColumn('tim', 'helper_dapat_uang_makan')) {
                    $table->boolean('helper_dapat_uang_makan')
                        ->default(true)
                        ->after('uang_makan_helper_per_hari')
                        ->comment('Matikan untuk helper harian/bulanan atau borongan tanpa uang makan tambahan');
                }
            });
        }

        if (Schema::hasTable('spk')) {
            Schema::table('spk', function (Blueprint $table) {
                if (! Schema::hasColumn('spk', 'jenis_spk')) {
                    $table->enum('jenis_spk', ['resmi', 'sementara'])
                        ->default('resmi')
                        ->after('status_spk')
                        ->comment('resmi: siap ditagih; sementara: buffer/belum SPK resmi klien');
                }
            });
        }

        if (Schema::hasTable('detail_realisasi')) {
            Schema::table('detail_realisasi', function (Blueprint $table) {
                if (! Schema::hasColumn('detail_realisasi', 'status_penagihan')) {
                    $table->enum('status_penagihan', ['tagih_spk', 'pending', 'selisih_luasan'])
                        ->default('tagih_spk')
                        ->after('status_pekerjaan')
                        ->comment('tagih_spk: normal; pending: tunda tagih (*DIPENDING*); selisih_luasan: carry-over selisih');
                }
            });
        }
    }

    /**
     * Balikkan migrasi.
     */
    public function down(): void
    {
        if (Schema::hasTable('detail_realisasi') && Schema::hasColumn('detail_realisasi', 'status_penagihan')) {
            Schema::table('detail_realisasi', fn (Blueprint $table) => $table->dropColumn('status_penagihan'));
        }

        if (Schema::hasTable('spk') && Schema::hasColumn('spk', 'jenis_spk')) {
            Schema::table('spk', fn (Blueprint $table) => $table->dropColumn('jenis_spk'));
        }

        if (Schema::hasTable('tim')) {
            Schema::table('tim', function (Blueprint $table) {
                $kolom = array_values(array_filter([
                    Schema::hasColumn('tim', 'persen_pph_adm') ? 'persen_pph_adm' : null,
                    Schema::hasColumn('tim', 'basis_premi_kru') ? 'basis_premi_kru' : null,
                    Schema::hasColumn('tim', 'premi_pilot_spraying_per_ha') ? 'premi_pilot_spraying_per_ha' : null,
                    Schema::hasColumn('tim', 'premi_pilot_spreading_per_ha') ? 'premi_pilot_spreading_per_ha' : null,
                    Schema::hasColumn('tim', 'premi_helper_spraying_per_ha') ? 'premi_helper_spraying_per_ha' : null,
                    Schema::hasColumn('tim', 'premi_helper_spreading_per_ha') ? 'premi_helper_spreading_per_ha' : null,
                    Schema::hasColumn('tim', 'tarif_helper_spreading_per_hari') ? 'tarif_helper_spreading_per_hari' : null,
                    Schema::hasColumn('tim', 'helper_dapat_uang_makan') ? 'helper_dapat_uang_makan' : null,
                ]));
                if ($kolom !== []) {
                    $table->dropColumn($kolom);
                }
            });
        }
    }
};
