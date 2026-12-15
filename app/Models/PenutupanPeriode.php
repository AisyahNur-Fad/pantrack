<?php

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Schema;

/**
 * Model Penutupan / Closing Periode Pembukuan Keuangan Unit Drone.
 *
 * Mengatur siklus tutup buku bulanan (master periode global tim_id = null maupun per tim):
 *  - Periode berstatus 'terkunci': kasbon lama tetap terhitung dalam pembukuan,
 *    namun penambahan kasbon dan pengeluaran baru dilarang.
 *  - Mendukung tanggal mulai/tutup kustom dan penutupan otomatis (auto-closing) setelah tanggal_tutup terlewati.
 *  - Dapat dibuka kembali ('terbuka') oleh Admin/Atasan jika memerlukan revisi.
 */
class PenutupanPeriode extends Model
{
    protected $table = 'penutupan_periode';

    public const STATUS_TERKUNCI = 'terkunci';
    public const STATUS_TERBUKA = 'terbuka';

    private static bool $sudahCekAutoClose = false;

    protected $fillable = [
        'tim_id',
        'periode_bulan',
        'periode_tahun',
        'nama_periode',
        'tanggal_mulai',
        'tanggal_tutup',
        'auto_close',
        'ditutup_otomatis',
        'status',
        'ditutup_oleh',
        'waktu_tutup',
        'dibuka_oleh',
        'waktu_buka',
        'alasan_buka',
        'catatan',
        'hutang_modal_awal',
        'bayar_hutang_modal',
        'hutang_modal_akhir',
        'catatan_rollover',
    ];

    protected function casts(): array
    {
        return [
            'tanggal_mulai' => 'date',
            'tanggal_tutup' => 'date',
            'auto_close' => 'boolean',
            'ditutup_otomatis' => 'boolean',
            'waktu_tutup' => 'datetime',
            'waktu_buka' => 'datetime',
            'periode_bulan' => 'integer',
            'periode_tahun' => 'integer',
            'hutang_modal_awal' => 'decimal:2',
            'bayar_hutang_modal' => 'decimal:2',
            'hutang_modal_akhir' => 'decimal:2',
        ];
    }

    public function scopeMasterPeriode(Builder $query): Builder
    {
        return $query->whereNull('tim_id');
    }

    public function tim(): BelongsTo
    {
        return $this->belongsTo(Tim::class, 'tim_id');
    }

    public function penutup(): BelongsTo
    {
        return $this->belongsTo(Pengguna::class, 'ditutup_oleh');
    }

    public function pembuka(): BelongsTo
    {
        return $this->belongsTo(Pengguna::class, 'dibuka_oleh');
    }

    public function labelNama(): string
    {
        if (! empty($this->nama_periode)) {
            return $this->nama_periode;
        }

        $namaBulan = Carbon::create($this->periode_tahun, $this->periode_bulan, 1)->translatedFormat('F Y');

        return 'Periode ' . $namaBulan;
    }

    public function tanggalMulaiEfektif(): Carbon
    {
        if ($this->tanggal_mulai instanceof Carbon) {
            return $this->tanggal_mulai->copy();
        }

        return Carbon::create($this->periode_tahun, $this->periode_bulan, 1)->startOfDay();
    }

    public function tanggalTutupEfektif(): Carbon
    {
        if ($this->tanggal_tutup instanceof Carbon) {
            return $this->tanggal_tutup->copy();
        }

        return Carbon::create($this->periode_tahun, $this->periode_bulan, 1)->endOfMonth()->startOfDay();
    }

    public function durasiHari(): int
    {
        return max(1, (int) $this->tanggalMulaiEfektif()->diffInDays($this->tanggalTutupEfektif()) + 1);
    }

    public function isAktifBerjalan(): bool
    {
        $hariIni = Carbon::today();

        return $this->status === self::STATUS_TERBUKA
            && $hariIni->between($this->tanggalMulaiEfektif(), $this->tanggalTutupEfektif());
    }

    /**
     * Menutup otomatis periode master (tim_id = null) yang masih terbuka,
     * mengaktifkan auto_close, dan telah melewati tanggal_tutup.
     */
    public static function tutupOtomatisYangJatuhTempo(bool $paksaCek = false): int
    {
        if (self::$sudahCekAutoClose && ! $paksaCek) {
            return 0;
        }
        self::$sudahCekAutoClose = true;

        try {
            if (! Schema::hasColumn('penutupan_periode', 'auto_close') || ! Schema::hasColumn('penutupan_periode', 'tanggal_tutup')) {
                return 0;
            }
        } catch (\Throwable) {
            return 0;
        }

        $hariIni = Carbon::today()->toDateString();

        $kandidat = static::query()
            ->whereNull('tim_id')
            ->where('status', self::STATUS_TERBUKA)
            ->where('auto_close', true)
            ->whereNotNull('tanggal_tutup')
            ->whereDate('tanggal_tutup', '<', $hariIni)
            ->get();

        $jumlah = 0;
        $sekarang = Carbon::now();

        foreach ($kandidat as $periode) {
            $periode->update([
                'status' => self::STATUS_TERKUNCI,
                'waktu_tutup' => $sekarang,
                'ditutup_otomatis' => true,
                'catatan' => $periode->catatan ?: 'Ditutup otomatis oleh sistem pada akhir masa periode.',
            ]);
            $jumlah++;
        }

        return $jumlah;
    }

    /**
     * Memeriksa apakah suatu periode tertentu berstatus terkunci.
     */
    public static function apakahTerkunci(int $bulan, int $tahun, ?int $timId = null): bool
    {
        static::tutupOtomatisYangJatuhTempo();

        return static::query()
            ->where('periode_bulan', $bulan)
            ->where('periode_tahun', $tahun)
            ->where('status', self::STATUS_TERKUNCI)
            ->when($timId, function ($q) use ($timId) {
                $q->where(function ($sub) use ($timId) {
                    $sub->where('tim_id', $timId)->orWhereNull('tim_id');
                });
            })
            ->exists();
    }
}
