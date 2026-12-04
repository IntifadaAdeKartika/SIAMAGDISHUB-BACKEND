<?php

namespace App\Services;

use App\Models\Absensi;
use App\Models\Logbook;
use App\Models\Pembimbing;
use App\Models\PengajuanIzin;
use App\Models\PengambilalihanPekerjaanPembimbing;
use App\Models\Pengguna;
use App\Models\UnitKerja;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PengambilalihanPekerjaanService
{
    /**
     * @return class-string<Model>
     */
    public function modelClass(string $type): string
    {
        return match ($type) {
            'absensi' => Absensi::class,
            'logbook' => Logbook::class,
            'pengajuan_izin' => PengajuanIzin::class,
            default => throw ValidationException::withMessages([
                'jenis_record' => 'Jenis pekerjaan tidak didukung.',
            ]),
        };
    }

    public function takeOver(string $type, int $recordId, Pembimbing $pembimbing, Pengguna $actor): PengambilalihanPekerjaanPembimbing
    {
        $modelClass = $this->modelClass($type);

        try {
            return DB::transaction(function () use ($modelClass, $type, $recordId, $pembimbing, $actor): PengambilalihanPekerjaanPembimbing {
                /** @var Model $record */
                $record = $modelClass::query()->whereKey($recordId)->lockForUpdate()->firstOrFail();

                if ((int) $pembimbing->id_pengguna !== (int) $actor->id) {
                    throw new AuthorizationException('Pembimbing harus mengambil alih pekerjaan menggunakan akun miliknya.');
                }

                if (! $this->isPending($record)) {
                    throw ValidationException::withMessages([
                        'record' => 'Hanya pekerjaan yang masih pending dapat diambil alih.',
                    ]);
                }

                if (! app(PembimbingUnitAccessService::class)->canTakeOver($record, $pembimbing)) {
                    throw ValidationException::withMessages([
                        'record' => 'Pekerjaan ini bukan pekerjaan pending pada unit penugasan aktif Anda.',
                    ]);
                }

                $unitId = (int) $record->getAttribute('id_unit_kerja');
                UnitKerja::query()->whereKey($unitId)->lockForUpdate()->firstOrFail();

                if (! app(PembimbingUnitAccessService::class)->canTakeOver($record, $pembimbing)) {
                    throw ValidationException::withMessages([
                        'record' => 'Pekerjaan ini bukan pekerjaan pending pada unit penugasan aktif Anda.',
                    ]);
                }

                $takeover = PengambilalihanPekerjaanPembimbing::create([
                    'jenis_record' => $type,
                    'id_record' => $record->getKey(),
                    'id_unit_kerja' => $unitId,
                    'id_pembimbing_asal' => app(PembimbingUnitAccessService::class)->originalSupervisorId($record),
                    'id_pembimbing_tujuan' => $pembimbing->id,
                    'diambil_oleh' => $actor->id,
                    'diambil_pada' => now(),
                ]);

                ActivityLogger::log(
                    'AMBIL_ALIH_PEKERJAAN_PEMBIMBING',
                    "Pembimbing {$pembimbing->id} mengambil alih {$type} ID {$record->getKey()}.",
                    $actor->id,
                );

                return $takeover;
            }, attempts: 3);
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages([
                'record' => 'Pekerjaan ini sudah diambil alih oleh Pembimbing lain.',
            ]);
        }
    }

    private function isPending(Model $record): bool
    {
        if ($record instanceof Absensi) {
            return $record->status_verifikasi === 'pending';
        }

        if ($record instanceof Logbook) {
            return $record->status_verifikasi === 'pending' && ! $record->is_draft;
        }

        if ($record instanceof PengajuanIzin) {
            return $record->status === 'pending';
        }

        return false;
    }
}
