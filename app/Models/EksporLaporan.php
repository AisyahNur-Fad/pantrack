<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Riwayat ekspor laporan Excel (tabel `ekspor_laporan`). */
class EksporLaporan extends Model
{
    public const STATUS_DRAFT = 'draft';
    public const STATUS_MENUNGGU = 'menunggu_persetujuan';
    public const STATUS_DISETUJUI = 'disetujui';
    public const STATUS_PERLU_REVISI = 'perlu_revisi';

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
        'status_persetujuan',
        'diajukan_oleh',
        'waktu_pengajuan',
        'disetujui_oleh',
        'waktu_persetujuan',
        'catatan_atasan',
    ];

    protected function casts(): array
    {
        return [
            'waktu_ekspor' => 'datetime',
            'waktu_pengajuan' => 'datetime',
            'waktu_persetujuan' => 'datetime',
            'tanggal_mulai' => 'date',
            'tanggal_selesai' => 'date',
            'opsi_harga' => 'boolean',
        ];
    }

    public static function daftarStatusPersetujuan(): array
    {
        return [
            self::STATUS_DRAFT => 'Draft Admin',
            self::STATUS_MENUNGGU => 'Menunggu Persetujuan Atasan',
            self::STATUS_DISETUJUI => 'Disetujui Atasan',
            self::STATUS_PERLU_REVISI => 'Perlu Revisi Admin',
        ];
    }

    public function getLabelStatusPersetujuanAttribute(): string
    {
        return self::daftarStatusPersetujuan()[$this->status_persetujuan ?? self::STATUS_DRAFT] ?? 'Draft Admin';
    }

    public function pengekspor(): BelongsTo
    {
        return $this->belongsTo(Pengguna::class, 'diekspor_oleh');
    }

    public function pengaju(): BelongsTo
    {
        return $this->belongsTo(Pengguna::class, 'diajukan_oleh');
    }

    public function penyetuju(): BelongsTo
    {
        return $this->belongsTo(Pengguna::class, 'disetujui_oleh');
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
