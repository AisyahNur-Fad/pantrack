<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Tambah kolom pemilik unit di `drone`, pengaturan upah Co-Pilot di `tim`,
     * serta konteks unit/tim/distrik di `ekspor_laporan`.
     */
    public function up(): void
    {
        if (Schema::hasTable('drone')) {
            Schema::table('drone', function (Blueprint $table) {
                if (! Schema::hasColumn('drone', 'nama_pemilik')) {
                    $table->string('nama_pemilik', 150)
                        ->nullable()
                        ->after('nama_drone')
                        ->comment('Nama owner/pemilik unit drone untuk pengesahan Cover & BAP');
                }
            });
        }

        if (Schema::hasTable('tim')) {
            Schema::table('tim', function (Blueprint $table) {
                if (! Schema::hasColumn('tim', 'gaji_pokok_copilot')) {
                    $table->decimal('gaji_pokok_copilot', 12, 2)
                        ->nullable()
                        ->default(1000000.00)
                        ->after('uang_makan_pilot');
                }
                if (! Schema::hasColumn('tim', 'uang_makan_copilot')) {
                    $table->decimal('uang_makan_copilot', 12, 2)
                        ->nullable()
                        ->default(900000.00)
                        ->after('gaji_pokok_copilot');
                }
                if (! Schema::hasColumn('tim', 'premi_copilot_per_ha')) {
                    $table->decimal('premi_copilot_per_ha', 12, 2)
                        ->nullable()
                        ->default(10000.00)
                        ->after('uang_makan_copilot');
                }
            });
        }

        if (Schema::hasTable('ekspor_laporan')) {
            Schema::table('ekspor_laporan', function (Blueprint $table) {
                if (! Schema::hasColumn('ekspor_laporan', 'tim_id')) {
                    $table->foreignId('tim_id')
                        ->nullable()
                        ->after('lokasi_berkas')
                        ->constrained('tim')
                        ->nullOnDelete();
                }
                if (! Schema::hasColumn('ekspor_laporan', 'drone_id')) {
                    $table->foreignId('drone_id')
                        ->nullable()
                        ->after('tim_id')
                        ->constrained('drone')
                        ->nullOnDelete();
                }
                if (! Schema::hasColumn('ekspor_laporan', 'distrik_id')) {
                    $table->foreignId('distrik_id')
                        ->nullable()
                        ->after('drone_id')
                        ->constrained('distrik')
                        ->nullOnDelete();
                }
            });
        }
    }

    /**
     * Balikkan migrasi.
     */
    public function down(): void
    {
        if (Schema::hasTable('ekspor_laporan')) {
            Schema::table('ekspor_laporan', function (Blueprint $table) {
                if (Schema::hasColumn('ekspor_laporan', 'distrik_id')) {
                    $table->dropConstrainedForeignId('distrik_id');
                }
                if (Schema::hasColumn('ekspor_laporan', 'drone_id')) {
                    $table->dropConstrainedForeignId('drone_id');
                }
                if (Schema::hasColumn('ekspor_laporan', 'tim_id')) {
                    $table->dropConstrainedForeignId('tim_id');
                }
            });
        }

        if (Schema::hasTable('tim')) {
            Schema::table('tim', function (Blueprint $table) {
                $kolomHapus = array_values(array_filter([
                    Schema::hasColumn('tim', 'gaji_pokok_copilot') ? 'gaji_pokok_copilot' : null,
                    Schema::hasColumn('tim', 'uang_makan_copilot') ? 'uang_makan_copilot' : null,
                    Schema::hasColumn('tim', 'premi_copilot_per_ha') ? 'premi_copilot_per_ha' : null,
                ]));
                if ($kolomHapus !== []) {
                    $table->dropColumn($kolomHapus);
                }
            });
        }

        if (Schema::hasTable('drone')) {
            Schema::table('drone', function (Blueprint $table) {
                if (Schema::hasColumn('drone', 'nama_pemilik')) {
                    $table->dropColumn('nama_pemilik');
                }
            });
        }
    }
};
