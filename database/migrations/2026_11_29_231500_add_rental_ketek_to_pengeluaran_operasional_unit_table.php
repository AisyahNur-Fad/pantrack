<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (Schema::hasTable('pengeluaran_operasional_unit')) {
            DB::statement("ALTER TABLE `pengeluaran_operasional_unit` MODIFY COLUMN `kategori_biaya` ENUM(
                'operasional_lapangan',
                'sparepart',
                'ransum_kantin',
                'rental_mobil',
                'rental_ketek',
                'upah_langsir',
                'bon_pribadi',
                'lain_lain'
            )");
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (Schema::hasTable('pengeluaran_operasional_unit')) {
            DB::statement("ALTER TABLE `pengeluaran_operasional_unit` MODIFY COLUMN `kategori_biaya` ENUM(
                'operasional_lapangan',
                'sparepart',
                'ransum_kantin',
                'rental_mobil',
                'upah_langsir',
                'bon_pribadi',
                'lain_lain'
            )");
        }
    }
};
