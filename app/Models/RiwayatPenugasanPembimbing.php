<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use RuntimeException;

class RiwayatPenugasanPembimbing extends Model
{
    protected $table = 'riwayat_penugasan_pembimbing';

    protected $fillable = [
        'id_unit_kerja',
        'id_pembimbing',
        'nama_unit',
        'nama_pembimbing',
        'nip_pembimbing',
        'tanggal_mulai_tugas',
        'tanggal_selesai_tugas',
        'status',
        'alasan',
        'nomor_dokumen',
        'menggantikan_id',
        'dibuat_oleh',
        'diaktifkan_pada',
        'dibatalkan_pada',
    ];

    protected function casts(): array
    {
        return [
            'tanggal_mulai_tugas' => 'date',
            'tanggal_selesai_tugas' => 'date',
            'diaktifkan_pada' => 'datetime',
            'dibatalkan_pada' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::deleting(function (): void {
            throw new RuntimeException('Riwayat penugasan pembimbing bersifat append-only.');
        });

        static::updating(function (self $riwayat): void {
            $allowed = ['status', 'tanggal_selesai_tugas', 'diaktifkan_pada', 'dibatalkan_pada'];
            $originalStatus = $riwayat->getOriginal('status');
            $validTransition = match ($originalStatus) {
                'scheduled' => in_array($riwayat->status, ['active', 'cancelled'], true),
                'active' => in_array($riwayat->status, ['active', 'completed'], true),
                default => $originalStatus === $riwayat->status,
            };

            if (array_diff(array_keys($riwayat->getDirty()), $allowed) !== [] || ! $validTransition) {
                throw new RuntimeException('Isi riwayat penugasan pembimbing tidak dapat diubah.');
            }
        });
    }

    public function unitKerja(): BelongsTo
    {
        return $this->belongsTo(UnitKerja::class, 'id_unit_kerja');
    }

    public function pembimbing(): BelongsTo
    {
        return $this->belongsTo(Pembimbing::class, 'id_pembimbing');
    }

    public function penggantiDari(): BelongsTo
    {
        return $this->belongsTo(self::class, 'menggantikan_id');
    }

    public function dibuatOleh(): BelongsTo
    {
        return $this->belongsTo(Pengguna::class, 'dibuat_oleh');
    }
}
