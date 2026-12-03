<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Catatan pengeluaran operasional kas dan bon unit drone (tabel `pengeluaran_operasional_unit`).
 * Khusus dikelola oleh Admin untuk pertanggungjawaban unit operasional.
 */
class PengeluaranOperasionalUnit extends Model
{
    public const OPERASIONAL_LAPANGAN = 'operasional_lapangan';
    public const SPAREPART = 'sparepart';
    public const RANSUM_KANTIN = 'ransum_kantin';
    public const RENTAL_MOBIL = 'rental_mobil';
    public const RENTAL_KETEK = 'rental_ketek';
    public const UPAH_LANGSIR = 'upah_langsir';
    public const BON_PRIBADI = 'bon_pribadi';
    public const LAIN_LAIN = 'lain_lain';
    public const ANGSURAN_MOBIL = 'angsuran_mobil';
    public const ASET = 'aset';
    public const MAINTENANCE = 'maintenance';
    public const UJROH = 'ujroh';

    public const MODE_KANTIN_PATUNGAN = 'patungan';
    public const MODE_KANTIN_PERORANGAN = 'perorangan';

    protected $table = 'pengeluaran_operasional_unit';

    protected $fillable = [
        'tim_id',
        'periode_bulan',
        'periode_tahun',
        'tanggal_transaksi',
        'kategori_biaya',
        'keterangan',
        'nominal',
        'nomor_bukti_pi',
        'nama_vendor',
        'bank_vendor',
        'no_rekening_vendor',
        'atas_nama_vendor',
        'mode_pembebanan_kantin',
        'target_personil_kantin',
        'lampiran_nota',
        'diinput_oleh',
    ];

    protected function casts(): array
    {
        return [
            'tanggal_transaksi' => 'date',
            'nominal' => 'decimal:2',
            'periode_bulan' => 'integer',
            'periode_tahun' => 'integer',
            'target_personil_kantin' => 'array',
        ];
    }

    public static function kategoriBiaya(): array
    {
        return [
            self::OPERASIONAL_LAPANGAN => 'Operasional Lapangan (Solar, Belanja Logistik, Antar Drone)',
            self::SPAREPART => 'Sparepart & Suku Cadang Drone (Nomor PI)',
            self::RANSUM_KANTIN => 'Bon Ransum Katering & Kantin Distrik',
            self::RENTAL_MOBIL => 'Rental Mobil Operasional Tim',
            self::RENTAL_KETEK => 'Rental Ketek / Ketinting (Perahu Air)',
            self::UPAH_LANGSIR => 'Upah Langsir Pupuk/Pestisida',
            self::ANGSURAN_MOBIL => 'Angsuran Mobil Unit',
            self::ASET => 'Aset / Pengadaan Peralatan Unit',
            self::MAINTENANCE => 'Maintenance / Perawatan & Servis Unit',
            self::UJROH => 'Ujroh / Fee Koordinasi Lapangan',
            self::BON_PRIBADI => 'Bon Keperluan Pribadi Owner/Terkait',
            self::LAIN_LAIN => 'Lain-lain',
        ];
    }

    public static function modePembebananKantin(): array
    {
        return [
            self::MODE_KANTIN_PATUNGAN => 'Patungan Kru (Dibagi Rata Peserta)',
            self::MODE_KANTIN_PERORANGAN => 'Khusus Perorangan (1 Kru Tertentu)',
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
