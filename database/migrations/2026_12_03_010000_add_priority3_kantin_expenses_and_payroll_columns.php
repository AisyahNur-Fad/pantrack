<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('pengguna')) {
            Schema::table('pengguna', function (Blueprint $table) {
                if (! Schema::hasColumn('pengguna', 'nama_bank')) {
                    $table->string('nama_bank', 80)->nullable()->after('nomor_telepon');
                }
                if (! Schema::hasColumn('pengguna', 'no_rekening')) {
                    $table->string('no_rekening', 60)->nullable()->after('nama_bank');
                }
                if (! Schema::hasColumn('pengguna', 'atas_nama_rekening')) {
                    $table->string('atas_nama_rekening', 120)->nullable()->after('no_rekening');
                }
            });
        }

        if (Schema::hasTable('anggota_tim')) {
            Schema::table('anggota_tim', function (Blueprint $table) {
                if (! Schema::hasColumn('anggota_tim', 'nama_bank')) {
                    $table->string('nama_bank', 80)->nullable()->after('jabatan_tim');
                }
                if (! Schema::hasColumn('anggota_tim', 'no_rekening')) {
                    $table->string('no_rekening', 60)->nullable()->after('nama_bank');
                }
                if (! Schema::hasColumn('anggota_tim', 'atas_nama_rekening')) {
                    $table->string('atas_nama_rekening', 120)->nullable()->after('no_rekening');
                }
            });
        }

        if (Schema::hasTable('pengeluaran_operasional_unit')) {
            if (DB::getDriverName() === 'mysql') {
                DB::statement("ALTER TABLE `pengeluaran_operasional_unit` MODIFY COLUMN `kategori_biaya` ENUM(
                    'operasional_lapangan',
                    'sparepart',
                    'ransum_kantin',
                    'rental_mobil',
                    'rental_ketek',
                    'upah_langsir',
                    'bon_pribadi',
                    'lain_lain',
                    'angsuran_mobil',
                    'aset',
                    'maintenance',
                    'ujroh'
                ) NOT NULL");
            }

            Schema::table('pengeluaran_operasional_unit', function (Blueprint $table) {
                if (! Schema::hasColumn('pengeluaran_operasional_unit', 'nama_vendor')) {
                    $table->string('nama_vendor', 120)->nullable()->after('nomor_bukti_pi');
                }
                if (! Schema::hasColumn('pengeluaran_operasional_unit', 'bank_vendor')) {
                    $table->string('bank_vendor', 80)->nullable()->after('nama_vendor');
                }
                if (! Schema::hasColumn('pengeluaran_operasional_unit', 'no_rekening_vendor')) {
                    $table->string('no_rekening_vendor', 60)->nullable()->after('bank_vendor');
                }
                if (! Schema::hasColumn('pengeluaran_operasional_unit', 'atas_nama_vendor')) {
                    $table->string('atas_nama_vendor', 120)->nullable()->after('no_rekening_vendor');
                }
                if (! Schema::hasColumn('pengeluaran_operasional_unit', 'mode_pembebanan_kantin')) {
                    $table->string('mode_pembebanan_kantin', 30)->nullable()->after('atas_nama_vendor');
                }
                if (! Schema::hasColumn('pengeluaran_operasional_unit', 'target_personil_kantin')) {
                    $table->json('target_personil_kantin')->nullable()->after('mode_pembebanan_kantin');
                }
            });
        }

        if (Schema::hasTable('kasbon_personil')) {
            if (DB::getDriverName() === 'mysql') {
                DB::statement("ALTER TABLE `kasbon_personil` MODIFY COLUMN `peran_kru` ENUM(
                    'pilot',
                    'co_pilot',
                    'helper',
                    'pelangsir',
                    'pengurus_ketek',
                    'lainnya'
                ) NOT NULL DEFAULT 'pilot'");
            }

            Schema::table('kasbon_personil', function (Blueprint $table) {
                if (! Schema::hasColumn('kasbon_personil', 'jenis_potongan')) {
                    $table->string('jenis_potongan', 30)->default('kasbon_cash')->after('peran_kru');
                }
            });
        }

        if (Schema::hasTable('tim')) {
            Schema::table('tim', function (Blueprint $table) {
                if (! Schema::hasColumn('tim', 'bonus_pilot_target_ha')) {
                    $table->decimal('bonus_pilot_target_ha', 8, 2)->default(400.00)->after('honor_adm_tim');
                }
                if (! Schema::hasColumn('tim', 'bonus_pilot_nominal')) {
                    $table->decimal('bonus_pilot_nominal', 12, 2)->default(0.00)->after('bonus_pilot_target_ha');
                }
                if (! Schema::hasColumn('tim', 'tarif_bonus_bos_per_ha')) {
                    $table->decimal('tarif_bonus_bos_per_ha', 12, 2)->default(0.00)->after('bonus_pilot_nominal');
                }
                if (! Schema::hasColumn('tim', 'nama_pengurus_ketek')) {
                    $table->string('nama_pengurus_ketek', 120)->nullable()->after('tarif_bonus_bos_per_ha');
                }
                if (! Schema::hasColumn('tim', 'gaji_pengurus_ketek')) {
                    $table->decimal('gaji_pengurus_ketek', 12, 2)->default(0.00)->after('nama_pengurus_ketek');
                }
                if (! Schema::hasColumn('tim', 'hari_kerja_pilot_prorata')) {
                    $table->unsignedTinyInteger('hari_kerja_pilot_prorata')->default(30)->after('gaji_pengurus_ketek');
                }
                if (! Schema::hasColumn('tim', 'hari_kerja_copilot_prorata')) {
                    $table->unsignedTinyInteger('hari_kerja_copilot_prorata')->default(30)->after('hari_kerja_pilot_prorata');
                }
                if (! Schema::hasColumn('tim', 'hutang_modal_awal')) {
                    $table->decimal('hutang_modal_awal', 14, 2)->default(0.00)->after('hari_kerja_copilot_prorata');
                }
                if (! Schema::hasColumn('tim', 'skema_profit_split')) {
                    $table->string('skema_profit_split', 30)->default('standar')->after('hutang_modal_awal');
                }
                if (! Schema::hasColumn('tim', 'persen_split_owner')) {
                    $table->decimal('persen_split_owner', 5, 2)->default(100.00)->after('skema_profit_split');
                }
                if (! Schema::hasColumn('tim', 'persen_split_pengelola')) {
                    $table->decimal('persen_split_pengelola', 5, 2)->default(0.00)->after('persen_split_owner');
                }
                if (! Schema::hasColumn('tim', 'persen_split_kas_unit')) {
                    $table->decimal('persen_split_kas_unit', 5, 2)->default(0.00)->after('persen_split_pengelola');
                }
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('tim')) {
            Schema::table('tim', function (Blueprint $table) {
                foreach ([
                    'bonus_pilot_target_ha',
                    'bonus_pilot_nominal',
                    'tarif_bonus_bos_per_ha',
                    'nama_pengurus_ketek',
                    'gaji_pengurus_ketek',
                    'hari_kerja_pilot_prorata',
                    'hari_kerja_copilot_prorata',
                    'hutang_modal_awal',
                    'skema_profit_split',
                    'persen_split_owner',
                    'persen_split_pengelola',
                    'persen_split_kas_unit',
                ] as $kolom) {
                    if (Schema::hasColumn('tim', $kolom)) {
                        $table->dropColumn($kolom);
                    }
                }
            });
        }

        if (Schema::hasTable('kasbon_personil')) {
            if (Schema::hasColumn('kasbon_personil', 'jenis_potongan')) {
                Schema::table('kasbon_personil', fn (Blueprint $t) => $t->dropColumn('jenis_potongan'));
            }
            if (DB::getDriverName() === 'mysql') {
                DB::table('kasbon_personil')->where('peran_kru', 'pengurus_ketek')->update(['peran_kru' => 'lainnya']);
                DB::statement("ALTER TABLE `kasbon_personil` MODIFY COLUMN `peran_kru` ENUM(
                    'pilot',
                    'co_pilot',
                    'helper',
                    'pelangsir',
                    'lainnya'
                ) NOT NULL DEFAULT 'pilot'");
            }
        }

        if (Schema::hasTable('pengeluaran_operasional_unit')) {
            Schema::table('pengeluaran_operasional_unit', function (Blueprint $table) {
                foreach ([
                    'nama_vendor',
                    'bank_vendor',
                    'no_rekening_vendor',
                    'atas_nama_vendor',
                    'mode_pembebanan_kantin',
                    'target_personil_kantin',
                ] as $kolom) {
                    if (Schema::hasColumn('pengeluaran_operasional_unit', $kolom)) {
                        $table->dropColumn($kolom);
                    }
                }
            });
            if (DB::getDriverName() === 'mysql') {
                DB::table('pengeluaran_operasional_unit')
                    ->whereIn('kategori_biaya', ['angsuran_mobil', 'aset', 'maintenance', 'ujroh'])
                    ->update(['kategori_biaya' => 'lain_lain']);
                DB::statement("ALTER TABLE `pengeluaran_operasional_unit` MODIFY COLUMN `kategori_biaya` ENUM(
                    'operasional_lapangan',
                    'sparepart',
                    'ransum_kantin',
                    'rental_mobil',
                    'rental_ketek',
                    'upah_langsir',
                    'bon_pribadi',
                    'lain_lain'
                ) NOT NULL");
            }
        }

        if (Schema::hasTable('anggota_tim')) {
            Schema::table('anggota_tim', function (Blueprint $table) {
                foreach (['nama_bank', 'no_rekening', 'atas_nama_rekening'] as $kolom) {
                    if (Schema::hasColumn('anggota_tim', $kolom)) {
                        $table->dropColumn($kolom);
                    }
                }
            });
        }

        if (Schema::hasTable('pengguna')) {
            Schema::table('pengguna', function (Blueprint $table) {
                foreach (['nama_bank', 'no_rekening', 'atas_nama_rekening'] as $kolom) {
                    if (Schema::hasColumn('pengguna', $kolom)) {
                        $table->dropColumn($kolom);
                    }
                }
            });
        }
    }
};
