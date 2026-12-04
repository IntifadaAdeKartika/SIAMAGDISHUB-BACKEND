<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use RuntimeException;

class Logbook extends Model
{
    use HasFactory;

    protected $table = 'logbook';

    protected $fillable = [
        'id_peserta_magang',
        'id_absensi',
        'id_unit_kerja',
        'tanggal',
        'jam_mulai',
        'jam_selesai',
        'kegiatan',
        'foto_kegiatan',
        'status_verifikasi',
        'catatan_pembimbing',
        'paraf_pembimbing',
        'diverifikasi_oleh',
        'diverifikasi_pada',
        'is_draft',
        'revisi_diminta',
        'revisi_diminta_pada',
        'revisi_dikirim_pada',
        'riwayat_revisi',
    ];

    protected static function booted(): void
    {
        static::updating(function (self $logbook): void {
            if ($logbook->isDirty('id_unit_kerja')) {
                throw new RuntimeException('Snapshot unit kerja pada logbook tidak dapat diubah.');
            }
        });
    }

    protected function casts(): array
    {
        return [
            'tanggal' => 'date',
            'diverifikasi_pada' => 'datetime',
            'is_draft' => 'boolean',
            'revisi_diminta' => 'boolean',
            'revisi_diminta_pada' => 'datetime',
            'revisi_dikirim_pada' => 'datetime',
            'riwayat_revisi' => 'array',
        ];
    }

    public function isPending(): bool
    {
        return $this->status_verifikasi === 'pending';
    }

    public function menungguRevisi(): bool
    {
        return $this->status_verifikasi === 'pending' && $this->revisi_diminta;
    }

    public function dapatDieditPeserta(): bool
    {
        return $this->status_verifikasi === 'pending';
    }

    public function pesertaMagang(): BelongsTo
    {
        return $this->belongsTo(PesertaMagang::class, 'id_peserta_magang');
    }

    public function unitKerja(): BelongsTo
    {
        return $this->belongsTo(UnitKerja::class, 'id_unit_kerja');
    }

    public function absensi(): BelongsTo
    {
        return $this->belongsTo(Absensi::class, 'id_absensi');
    }

    public function verifikator(): BelongsTo
    {
        return $this->belongsTo(Pembimbing::class, 'diverifikasi_oleh');
    }
}
