<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('penutupan_periode', function (Blueprint $table) {
            if (! Schema::hasColumn('penutupan_periode', 'hutang_modal_awal')) {
                $table->decimal('hutang_modal_awal', 15, 2)->nullable()->after('catatan');
            }
            if (! Schema::hasColumn('penutupan_periode', 'bayar_hutang_modal')) {
                $table->decimal('bayar_hutang_modal', 15, 2)->nullable()->after('hutang_modal_awal');
            }
            if (! Schema::hasColumn('penutupan_periode', 'hutang_modal_akhir')) {
                $table->decimal('hutang_modal_akhir', 15, 2)->nullable()->after('bayar_hutang_modal');
            }
            if (! Schema::hasColumn('penutupan_periode', 'catatan_rollover')) {
                $table->text('catatan_rollover')->nullable()->after('hutang_modal_akhir');
            }
        });

        Schema::table('kasbon_personil', function (Blueprint $table) {
            if (! Schema::hasColumn('kasbon_personil', 'sumber_rollover_id')) {
                $table->unsignedBigInteger('sumber_rollover_id')->nullable()->after('status_lunas');
                $table->index('sumber_rollover_id', 'idx_kasbon_sumber_rollover');
            }
        });
    }

    public function down(): void
    {
        Schema::table('kasbon_personil', function (Blueprint $table) {
            if (Schema::hasColumn('kasbon_personil', 'sumber_rollover_id')) {
                $table->dropIndex('idx_kasbon_sumber_rollover');
                $table->dropColumn('sumber_rollover_id');
            }
        });

        Schema::table('penutupan_periode', function (Blueprint $table) {
            foreach (['catatan_rollover', 'hutang_modal_akhir', 'bayar_hutang_modal', 'hutang_modal_awal'] as $col) {
                if (Schema::hasColumn('penutupan_periode', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }
};
