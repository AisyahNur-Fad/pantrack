<?php

namespace App\Console\Commands;

use App\Models\PenutupanPeriode;
use Illuminate\Console\Command;

/**
 * Menutup otomatis periode operasional & pembukuan yang sudah melewati tanggal_tutup
 * apabila fitur auto_close diaktifkan.
 */
class AutoClosePeriodeCommand extends Command
{
    protected $signature = 'periode:auto-close';

    protected $description = 'Tutup otomatis periode bulanan yang melewati tanggal tutup dan mengaktifkan auto-closing';

    public function handle(): int
    {
        $jumlah = PenutupanPeriode::tutupOtomatisYangJatuhTempo(paksaCek: true);

        $this->info("Auto-closing selesai: {$jumlah} periode ditutup otomatis.");

        return self::SUCCESS;
    }
}
