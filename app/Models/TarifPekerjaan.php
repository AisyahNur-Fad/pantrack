<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Tarif pekerjaan beserta masa berlakunya (tabel `tarif_pekerjaan`).
 * Hanya menyimpan riwayat tarif; rumus HARGA/TOTAL belum ditetapkan perusahaan sehingga tidak dihitung di sini.
 */
class TarifPekerjaan extends Model
{
    protected $table = 'tarif_pekerjaan';

    protected $fillable = [
        'jenis_pekerjaan_id',
        'nilai_tarif',
        'berlaku_mulai',
        'berlaku_sampai',
        'keterangan',
        'dibuat_oleh',
    ];

    protected function casts(): array
    {
        return [
            'nilai_tarif' => 'decimal:2',
            'berlaku_mulai' => 'date',
            'berlaku_sampai' => 'date',
        ];
    }

    public function jenisPekerjaan(): BelongsTo
    {
        return $this->belongsTo(JenisPekerjaan::class, 'jenis_pekerjaan_id');
    }

    public function pembuat(): BelongsTo
    {
        return $this->belongsTo(Pengguna::class, 'dibuat_oleh');
    }

    /**
     * Mengecek apakah tarif ini sedang aktif berlaku hari ini.
     */
    public function isAktif(): bool
    {
        $today = now()->toDateString();
        $mulai = $this->berlaku_mulai?->toDateString();
        $sampai = $this->berlaku_sampai?->toDateString();

        if (! $mulai) {
            return false;
        }

        return $mulai <= $today && ($sampai === null || $sampai >= $today);
    }

    /**
     * Mengecek apakah tarif ini pernah/sedang digunakan oleh transaksi SPK operasional.
     */
    public function digunakanDiSpk(): bool
    {
        $mulai = $this->berlaku_mulai?->toDateString();
        $sampai = $this->berlaku_sampai?->toDateString();

        if (! $mulai) {
            return false;
        }

        return Spk::where('jenis_pekerjaan_id', $this->jenis_pekerjaan_id)
            ->whereDate('tanggal_spk', '>=', $mulai)
            ->when($sampai, fn ($q) => $q->whereDate('tanggal_spk', '<=', $sampai))
            ->exists();
    }

    /** Ambil tarif aktif jenis pekerjaan pada tanggal tertentu, fallback ke tarif terbaru bila belum ada yang beririsan. */
    public static function tarifAktifUntuk(?int $jenisPekerjaanId, string $tanggal): ?float
    {
        if (! $jenisPekerjaanId) {
            return null;
        }

        $tarif = self::where('jenis_pekerjaan_id', $jenisPekerjaanId)
            ->where('berlaku_mulai', '<=', $tanggal)
            ->where(fn ($q) => $q->whereNull('berlaku_sampai')->orWhere('berlaku_sampai', '>=', $tanggal))
            ->latest('berlaku_mulai')
            ->value('nilai_tarif');

        if ($tarif === null) {
            $tarif = self::where('jenis_pekerjaan_id', $jenisPekerjaanId)
                ->latest('berlaku_mulai')
                ->value('nilai_tarif');
        }

        return $tarif !== null ? (float) $tarif : null;
    }

    /** Ambil tarif add-on Jasa Mapping pada tanggal tertentu (default Rp 30.000/Ha). */
    public static function tarifMappingAktif(string $tanggal): float
    {
        $mapping = JenisPekerjaan::where('tipe', JenisPekerjaan::TIPE_ADDON)
            ->orWhere('kode_pekerjaan', 'SRV-MAPPING')
            ->first();

        return $mapping ? (self::tarifAktifUntuk($mapping->id, $tanggal) ?? 30000.0) : 30000.0;
    }
}
