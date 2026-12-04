<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use RuntimeException;

class PengajuanIzin extends Model
{
    use HasFactory;

    protected $table = 'pengajuan_izin';

    protected $fillable = [
        'id_peserta_magang',
        'id_unit_kerja',
        'jenis',
        'tanggal_mulai',
        'tanggal_selesai',
        'keterangan',
        'file_surat',
        'status',
        'diverifikasi_oleh',
        'diverifikasi_pada',
        'catatan_pembimbing',
    ];

    protected static function booted(): void
    {
        static::updating(function (self $pengajuan): void {
            if ($pengajuan->isDirty('id_unit_kerja')) {
                throw new RuntimeException('Snapshot unit kerja pada pengajuan izin tidak dapat diubah.');
            }
        });
    }

    protected function casts(): array
    {
        return [
            'tanggal_mulai' => 'date',
            'tanggal_selesai' => 'date',
            'diverifikasi_pada' => 'datetime',
        ];
    }

    public function pesertaMagang(): BelongsTo
    {
        return $this->belongsTo(PesertaMagang::class, 'id_peserta_magang');
    }

    public function unitKerja(): BelongsTo
    {
        return $this->belongsTo(UnitKerja::class, 'id_unit_kerja');
    }

    public function verifikator(): BelongsTo
    {
        return $this->belongsTo(Pembimbing::class, 'diverifikasi_oleh');
    }
}
