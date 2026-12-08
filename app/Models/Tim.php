<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Tim drone (tabel `tim`). Satu tim bertanggung jawab atas satu drone dan satu saldo BBM. */
class Tim extends Model
{
    public const STATUS_AKTIF = 'aktif';
    public const STATUS_TIDAK_AKTIF = 'tidak_aktif';

    public const SKEMA_HELPER_PER_HEKTAR = 'per_hektar';
    public const SKEMA_HELPER_HARIAN = 'harian';

    public const BASIS_PREMI_REALISASI = 'realisasi';
    public const BASIS_PREMI_SPK = 'spk';

    public const SPLIT_STANDAR = 'standar';
    public const SPLIT_CUSTOM = 'custom';

    protected $table = 'tim';

    protected $fillable = [
        'nama_tim',
        'drone_id',
        'distrik_id',
        'kepala_tim_id',
        'tanggal_mulai',
        'tanggal_selesai',
        'status_tim',
        'persentase_investor',
        'persen_pph_adm',
        'basis_premi_kru',
        'premi_pilot_per_ha',
        'premi_pilot_spraying_per_ha',
        'premi_pilot_spreading_per_ha',
        'premi_helper_per_ha',
        'premi_helper_spraying_per_ha',
        'premi_helper_spreading_per_ha',
        'skema_upah_helper',
        'tarif_helper_per_hari',
        'tarif_helper_spreading_per_hari',
        'gaji_pokok_pilot',
        'gaji_pokok_helper',
        'gaji_helper_individu',
        'uang_makan_pilot',
        'uang_makan_helper_per_hari',
        'helper_dapat_uang_makan',
        'gaji_pokok_copilot',
        'uang_makan_copilot',
        'premi_copilot_per_ha',
        'biaya_enterteint_per_ha',
        'honor_adm_tim',
        'biaya_mapping_per_ha',
        'bonus_pilot_target_ha',
        'bonus_pilot_nominal',
        'tarif_bonus_bos_per_ha',
        'nama_pengurus_ketek',
        'gaji_pengurus_ketek',
        'hari_kerja_pilot_prorata',
        'hari_kerja_copilot_prorata',
        'hutang_modal_awal',
        'skema_profit_split',
        'persen_split_owner',
        'persen_split_pengelola',
        'persen_split_kas_unit',
    ];

    protected function casts(): array
    {
        return [
            'tanggal_mulai' => 'date',
            'tanggal_selesai' => 'date',
            'persentase_investor' => 'decimal:2',
            'persen_pph_adm' => 'decimal:2',
            'premi_pilot_per_ha' => 'decimal:2',
            'premi_pilot_spraying_per_ha' => 'decimal:2',
            'premi_pilot_spreading_per_ha' => 'decimal:2',
            'premi_helper_per_ha' => 'decimal:2',
            'premi_helper_spraying_per_ha' => 'decimal:2',
            'premi_helper_spreading_per_ha' => 'decimal:2',
            'tarif_helper_per_hari' => 'decimal:2',
            'tarif_helper_spreading_per_hari' => 'decimal:2',
            'gaji_pokok_pilot' => 'decimal:2',
            'gaji_pokok_helper' => 'decimal:2',
            'gaji_helper_individu' => 'array',
            'uang_makan_pilot' => 'decimal:2',
            'uang_makan_helper_per_hari' => 'decimal:2',
            'helper_dapat_uang_makan' => 'boolean',
            'gaji_pokok_copilot' => 'decimal:2',
            'uang_makan_copilot' => 'decimal:2',
            'premi_copilot_per_ha' => 'decimal:2',
            'biaya_enterteint_per_ha' => 'decimal:2',
            'honor_adm_tim' => 'decimal:2',
            'biaya_mapping_per_ha' => 'decimal:2',
            'bonus_pilot_target_ha' => 'decimal:2',
            'bonus_pilot_nominal' => 'decimal:2',
            'tarif_bonus_bos_per_ha' => 'decimal:2',
            'gaji_pengurus_ketek' => 'decimal:2',
            'hari_kerja_pilot_prorata' => 'integer',
            'hari_kerja_copilot_prorata' => 'integer',
            'hutang_modal_awal' => 'decimal:2',
            'persen_split_owner' => 'decimal:2',
            'persen_split_pengelola' => 'decimal:2',
            'persen_split_kas_unit' => 'decimal:2',
        ];
    }

    public static function skemaProfitSplit(): array
    {
        return [
            self::SPLIT_STANDAR => 'Standar (100% Profit Bersih ke Owner / Pemodal)',
            self::SPLIT_CUSTOM => 'Profit Split Persentase (mis. 50% Owner / 25% Pengelola / 25% Kas Unit)',
        ];
    }

    public static function statusTim(): array
    {
        return [
            self::STATUS_AKTIF => 'Aktif',
            self::STATUS_TIDAK_AKTIF => 'Tidak aktif',
        ];
    }

    public static function skemaUpahHelper(): array
    {
        return [
            self::SKEMA_HELPER_PER_HEKTAR => 'Per Hektar (Borongan Luasan)',
            self::SKEMA_HELPER_HARIAN => 'Harian (Hari Kerja Aktif)',
        ];
    }

    public static function basisPremiKru(): array
    {
        return [
            self::BASIS_PREMI_REALISASI => 'Luas Realisasi / Laporan (Default Lapangan)',
            self::BASIS_PREMI_SPK => 'Luas SPK (Khusus Unit Kontrak SPK)',
        ];
    }

    /** Ambil tarif premi pilot per Ha sesuai kategori pekerjaan (`spraying`, `spreading`, atau `umum`). */
    public function premiPilotUntuk(string $kategori): float
    {
        $umum = (float) ($this->premi_pilot_per_ha ?? 22000);

        return match ($kategori) {
            'spraying' => $this->premi_pilot_spraying_per_ha !== null ? (float) $this->premi_pilot_spraying_per_ha : $umum,
            'spreading' => $this->premi_pilot_spreading_per_ha !== null ? (float) $this->premi_pilot_spreading_per_ha : $umum,
            default => $umum,
        };
    }

    /** Ambil tarif premi borongan helper per Ha sesuai kategori pekerjaan (`spraying`, `spreading`, atau `umum`). */
    public function premiHelperUntuk(string $kategori): float
    {
        $umum = (float) ($this->premi_helper_per_ha ?? 10000);

        return match ($kategori) {
            'spraying' => $this->premi_helper_spraying_per_ha !== null ? (float) $this->premi_helper_spraying_per_ha : $umum,
            'spreading' => $this->premi_helper_spreading_per_ha !== null ? (float) $this->premi_helper_spreading_per_ha : $umum,
            default => $umum,
        };
    }

    /** Ambil upah harian helper per hari sesuai kategori pekerjaan (`spraying` vs `spreading`). */
    public function tarifHelperHarianUntuk(string $kategori): float
    {
        $umum = (float) ($this->tarif_helper_per_hari ?? 100000);

        return match ($kategori) {
            'spreading' => $this->tarif_helper_spreading_per_hari !== null ? (float) $this->tarif_helper_spreading_per_hari : $umum,
            default => $umum,
        };
    }

    public function getLabelSkemaUpahHelperAttribute(): string
    {
        return self::skemaUpahHelper()[$this->skema_upah_helper] ?? 'Per Hektar (Borongan Luasan)';
    }

    public function drone(): BelongsTo
    {
        return $this->belongsTo(Drone::class, 'drone_id');
    }

    public function distrik(): BelongsTo
    {
        return $this->belongsTo(Distrik::class, 'distrik_id');
    }

    public function kepalaTim(): BelongsTo
    {
        return $this->belongsTo(Pengguna::class, 'kepala_tim_id');
    }

    public function anggota(): HasMany
    {
        return $this->hasMany(AnggotaTim::class, 'tim_id');
    }

    public function transaksiBbm(): HasMany
    {
        return $this->hasMany(TransaksiBbm::class, 'tim_id');
    }

    public function laporanRealisasi(): HasMany
    {
        return $this->hasMany(LaporanRealisasi::class, 'tim_id');
    }

    public function pengeluaranOperasional(): HasMany
    {
        return $this->hasMany(PengeluaranOperasionalUnit::class, 'tim_id');
    }

    public function kasbonPersonil(): HasMany
    {
        return $this->hasMany(KasbonPersonil::class, 'tim_id');
    }
}
