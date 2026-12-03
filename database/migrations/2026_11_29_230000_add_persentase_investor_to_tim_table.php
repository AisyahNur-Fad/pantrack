<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('tim', function (Blueprint $table) {
            if (! Schema::hasColumn('tim', 'persentase_investor')) {
                $table->decimal('persentase_investor', 5, 2)
                    ->default(15.00)
                    ->after('status_tim')
                    ->comment('Persentase bagi hasil investor: 15.00 jika ada investor, atau 0.00 jika milik sendiri');
            }
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('tim', function (Blueprint $table) {
            if (Schema::hasColumn('tim', 'persentase_investor')) {
                $table->dropColumn('persentase_investor');
            }
        });
    }
};
