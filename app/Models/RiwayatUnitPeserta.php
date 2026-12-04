<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use RuntimeException;

class RiwayatUnitPeserta extends Model
{
    public $timestamps = false;

    protected $table = 'riwayat_unit_peserta';

    protected $fillable = [
        'id_peserta_magang',
        'id_unit_kerja_asal',
        'id_unit_kerja_tujuan',
        'id_pembimbing_asal',
        'id_pembimbing_tujuan',
        'nama_unit_asal',
        'nama_unit_tujuan',
        'nama_pembimbing_asal',
        'nama_pembimbing_tujuan',
        'tanggal_efektif',
        'alasan',
        'nomor_dokumen',
        'dibuat_oleh',
        'dibatalkan_pada',
        'dibatalkan_oleh',
        'alasan_pembatalan',
        'status',
        'diterapkan_pada',
    ];

    protected function casts(): array
    {
        return [
            'tanggal_efektif' => 'date',
            'dicatat_pada' => 'datetime',
            'dibatalkan_pada' => 'datetime',
            'diterapkan_pada' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::deleting(function (): void {
            throw new RuntimeException('Riwayat unit peserta bersifat append-only dan tidak boleh dihapus.');
        });

        static::updating(function (self $riwayat): void {
            $kolomDiubah = array_keys($riwayat->getDirty());
            $statusAwal = $riwayat->getOriginal('status') ?? 'applied';
            $statusBaru = $riwayat->status;
            $kolomTransisi = ['status', 'diterapkan_pada', 'dibatalkan_pada', 'dibatalkan_oleh', 'alasan_pembatalan'];
            $transisiValid = ($statusAwal === 'scheduled' && in_array($statusBaru, ['applied', 'cancelled'], true))
                || ($statusAwal === $statusBaru);

            if (
                array_diff($kolomDiubah, $kolomTransisi) !== []
                || ! $transisiValid
                || ($riwayat->isDirty('dibatalkan_pada') && $riwayat->getOriginal('dibatalkan_pada') !== null)
            ) {
                throw new RuntimeException('Isi riwayat unit peserta tidak boleh diubah; gunakan pembatalan tercatat.');
            }
        });
    }

    public function pesertaMagang(): BelongsTo
    {
        return $this->belongsTo(PesertaMagang::class, 'id_peserta_magang');
    }

    public function unitAsal(): BelongsTo
    {
        return $this->belongsTo(UnitKerja::class, 'id_unit_kerja_asal');
    }

    public function unitTujuan(): BelongsTo
    {
        return $this->belongsTo(UnitKerja::class, 'id_unit_kerja_tujuan');
    }

    public function pembimbingAsal(): BelongsTo
    {
        return $this->belongsTo(Pembimbing::class, 'id_pembimbing_asal');
    }

    public function pembimbingTujuan(): BelongsTo
    {
        return $this->belongsTo(Pembimbing::class, 'id_pembimbing_tujuan');
    }

    public function pembuat(): BelongsTo
    {
        return $this->belongsTo(Pengguna::class, 'dibuat_oleh');
    }

    public function pembatal(): BelongsTo
    {
        return $this->belongsTo(Pengguna::class, 'dibatalkan_oleh');
    }
}
