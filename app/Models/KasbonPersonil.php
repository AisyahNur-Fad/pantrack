<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Catatan penarikan kasbon cash personil tim (tabel `kasbon_personil`).
 * Khusus dikelola oleh Admin untuk memotong slip gaji kru secara otomatis.
 */
class KasbonPersonil extends Model
{
    public const PILOT = 'pilot';
    public const CO_PILOT = 'co_pilot';
    public const HELPER = 'helper';
    public const PELANGSIR = 'pelangsir';
    public const PENGURUS_KETEK = 'pengurus_ketek';
    public const LAINNYA = 'lainnya';

    public const POTONGAN_KASBON_CASH = 'kasbon_cash';
    public const POTONGAN_MIN_HASIL_BULAN_LALU = 'min_hasil_bulan_lalu';

    protected $table = 'kasbon_personil';

    protected $fillable = [
        'tim_id',
        'nama_personil',
        'peran_kru',
        'jenis_potongan',
        'tanggal_kasbon',
        'periode_bulan',
        'periode_tahun',
        'jumlah_kasbon',
        'keterangan',
        'status_lunas',
        'sumber_rollover_id',
        'diinput_oleh',
    ];

    protected function casts(): array
    {
        return [
            'tanggal_kasbon' => 'date',
            'jumlah_kasbon' => 'decimal:2',
            'periode_bulan' => 'integer',
            'periode_tahun' => 'integer',
            'status_lunas' => 'boolean',
            'sumber_rollover_id' => 'integer',
        ];
    }

    public static function peranKru(): array
    {
        return [
            self::PILOT => 'Pilot Drone',
            self::CO_PILOT => 'Co-Pilot Drone',
            self::HELPER => 'Helper / Pembantu Lapangan',
            self::PELANGSIR => 'Pelangsir / Transport',
            self::PENGURUS_KETEK => 'Pengurus Ketek',
            self::LAINNYA => 'Kru Lainnya',
        ];
    }

    public static function jenisPotongan(): array
    {
        return [
            self::POTONGAN_KASBON_CASH => 'Kasbon Tunai (Cash)',
            self::POTONGAN_MIN_HASIL_BULAN_LALU => 'Potongan Min Hasil / Defisit Bulan Lalu',
        ];
    }

    public function tim(): BelongsTo
    {
        return $this->belongsTo(Tim::class, 'tim_id');
    }

    public function penginput(): BelongsTo
    {
        return $this->belongsTo(Pengguna::class, 'diinput_oleh');
    }
}
