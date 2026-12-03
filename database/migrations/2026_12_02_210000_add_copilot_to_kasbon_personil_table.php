<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Tambahkan nilai `co_pilot` pada enum `peran_kru` di tabel `kasbon_personil`.
     */
    public function up(): void
    {
        if (Schema::hasTable('kasbon_personil') && DB::getDriverName() === 'mysql') {
            DB::statement("ALTER TABLE `kasbon_personil` MODIFY COLUMN `peran_kru` ENUM(
                'pilot',
                'co_pilot',
                'helper',
                'pelangsir',
                'lainnya'
            ) NOT NULL DEFAULT 'pilot'");
        }
    }

    /**
     * Balikkan migrasi.
     */
    public function down(): void
    {
        if (Schema::hasTable('kasbon_personil') && DB::getDriverName() === 'mysql') {
            DB::table('kasbon_personil')->where('peran_kru', 'co_pilot')->update(['peran_kru' => 'lainnya']);
            DB::statement("ALTER TABLE `kasbon_personil` MODIFY COLUMN `peran_kru` ENUM(
                'pilot',
                'helper',
                'pelangsir',
                'lainnya'
            ) NOT NULL DEFAULT 'pilot'");
        }
    }
};
