<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Riwayat ekspor laporan Excel (tabel `ekspor_laporan`). */
class EksporLaporan extends Model
{
    protected $table = 'ekspor_laporan';

    protected $fillable = [
        'nama_berkas',
        'periode_bulan',
        'periode_tahun',
        'tanggal_mulai',
        'tanggal_selesai',
        'diekspor_oleh',
        'waktu_ekspor',
        'jumlah_baris',
        'lokasi_berkas',
        'opsi_harga',
        'tim_id',
        'drone_id',
        'distrik_id',
    ];

    protected function casts(): array
    {
        return [
            'waktu_ekspor' => 'datetime',
            'tanggal_mulai' => 'date',
            'tanggal_selesai' => 'date',
            'opsi_harga' => 'boolean',
        ];
    }

    public function pengekspor(): BelongsTo
    {
        return $this->belongsTo(Pengguna::class, 'diekspor_oleh');
    }

    public function tim(): BelongsTo
    {
        return $this->belongsTo(Tim::class, 'tim_id');
    }

    public function drone(): BelongsTo
    {
        return $this->belongsTo(Drone::class, 'drone_id');
    }

    public function distrik(): BelongsTo
    {
        return $this->belongsTo(Distrik::class, 'distrik_id');
    }
}
