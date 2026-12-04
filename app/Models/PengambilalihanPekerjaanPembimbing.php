<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use RuntimeException;

class PengambilalihanPekerjaanPembimbing extends Model
{
    public $timestamps = false;

    protected $table = 'pengambilalihan_pekerjaan_pembimbing';

    protected $fillable = [
        'jenis_record',
        'id_record',
        'id_unit_kerja',
        'id_pembimbing_asal',
        'id_pembimbing_tujuan',
        'diambil_oleh',
        'diambil_pada',
    ];

    protected function casts(): array
    {
        return [
            'diambil_pada' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (): void {
            throw new RuntimeException('Riwayat pengambilalihan pekerjaan tidak dapat diubah.');
        });

        static::deleting(function (): void {
            throw new RuntimeException('Riwayat pengambilalihan pekerjaan tidak dapat dihapus.');
        });
    }
}
