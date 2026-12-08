<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ekspor_laporan', function (Blueprint $table) {
            $table->string('status_persetujuan', 30)->default('draft')->index()->after('distrik_id');
            $table->foreignId('diajukan_oleh')->nullable()->after('status_persetujuan')->constrained('pengguna')->nullOnDelete();
            $table->timestamp('waktu_pengajuan')->nullable()->after('diajukan_oleh');
            $table->foreignId('disetujui_oleh')->nullable()->after('waktu_pengajuan')->constrained('pengguna')->nullOnDelete();
            $table->timestamp('waktu_persetujuan')->nullable()->after('disetujui_oleh');
            $table->text('catatan_atasan')->nullable()->after('waktu_persetujuan');
        });
    }

    public function down(): void
    {
        Schema::table('ekspor_laporan', function (Blueprint $table) {
            $table->dropForeign(['diajukan_oleh']);
            $table->dropForeign(['disetujui_oleh']);
            $table->dropColumn([
                'status_persetujuan',
                'diajukan_oleh',
                'waktu_pengajuan',
                'disetujui_oleh',
                'waktu_persetujuan',
                'catatan_atasan',
            ]);
        });
    }
};
