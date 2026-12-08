<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tim', function (Blueprint $table) {
            $table->json('gaji_helper_individu')->nullable()->after('gaji_pokok_helper');
        });
    }

    public function down(): void
    {
        Schema::table('tim', function (Blueprint $table) {
            $table->dropColumn('gaji_helper_individu');
        });
    }
};
