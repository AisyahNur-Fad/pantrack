<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('penutupan_periode', function (Blueprint $table) {
            if (! Schema::hasColumn('penutupan_periode', 'nama_periode')) {
                $table->string('nama_periode', 120)->nullable()->after('periode_tahun');
            }
            if (! Schema::hasColumn('penutupan_periode', 'tanggal_mulai')) {
                $table->date('tanggal_mulai')->nullable()->after('nama_periode');
            }
            if (! Schema::hasColumn('penutupan_periode', 'tanggal_tutup')) {
                $table->date('tanggal_tutup')->nullable()->after('tanggal_mulai');
            }
            if (! Schema::hasColumn('penutupan_periode', 'auto_close')) {
                $table->boolean('auto_close')->default(true)->after('tanggal_tutup');
            }
            if (! Schema::hasColumn('penutupan_periode', 'ditutup_otomatis')) {
                $table->boolean('ditutup_otomatis')->default(false)->after('auto_close');
            }
        });
    }

    public function down(): void
    {
        Schema::table('penutupan_periode', function (Blueprint $table) {
            foreach (['ditutup_otomatis', 'auto_close', 'tanggal_tutup', 'tanggal_mulai', 'nama_periode'] as $kolom) {
                if (Schema::hasColumn('penutupan_periode', $kolom)) {
                    $table->dropColumn($kolom);
                }
            }
        });
    }
};
