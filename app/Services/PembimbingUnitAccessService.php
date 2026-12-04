<?php

namespace App\Services;

use App\Models\Pembimbing;
use App\Models\PengambilalihanPekerjaanPembimbing;
use App\Models\RiwayatPenugasanPembimbing;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

class PembimbingUnitAccessService
{
    public function __construct(
        protected PenugasanPembimbingService $penugasanService
    ) {}

    public function unitId(Pembimbing $pembimbing): ?int
    {
        $this->applyDueAssignmentsFor($pembimbing);

        if (! $this->pembimbingAktif($pembimbing)) {
            return null;
        }

        $assignment = $this->activeAssignmentForPembimbing($pembimbing);

        if ($assignment !== null) {
            return (int) $assignment->id_unit_kerja;
        }

        return $this->legacyUnitId($pembimbing);
    }

    public function allowsUnit(Pembimbing $pembimbing, ?int $unitId): bool
    {
        return $unitId !== null && $this->unitId($pembimbing) === $unitId;
    }

    public function allowsRecord(Model $record, Pembimbing $pembimbing): bool
    {
        $unitId = $record->getAttribute('id_unit_kerja');

        if ($unitId === null || ! $this->pembimbingEnabled($pembimbing)) {
            return false;
        }

        if ($this->unitId($pembimbing) === (int) $unitId) {
            return true;
        }

        $recordDate = $this->recordDate($record);

        if ($recordDate === null) {
            return false;
        }

        return $this->assignmentAtDate((int) $unitId, $recordDate)?->id_pembimbing === $pembimbing->getKey();
    }

    public function allowsRecordProcessing(Model $record, Pembimbing $pembimbing): bool
    {
        $unitId = $record->getAttribute('id_unit_kerja');
        $recordDate = $this->recordDate($record);

        if (
            $unitId === null
            || $recordDate === null
            || ! $this->pembimbingEnabled($pembimbing)
        ) {
            return false;
        }

        $assignmentAtCreation = $this->assignmentAtDate((int) $unitId, $recordDate);
        $activeAssignment = $this->activeAssignmentForUnit((int) $unitId);
        $takeover = PengambilalihanPekerjaanPembimbing::query()
            ->where('jenis_record', $this->recordType($record))
            ->where('id_record', $record->getKey())
            ->first();

        if (
            $assignmentAtCreation !== null
            && (int) $assignmentAtCreation->id_pembimbing === (int) $pembimbing->id
        ) {
            return $takeover === null;
        }

        if (
            $assignmentAtCreation === null
            && $activeAssignment === null
            && $this->legacyUnitId($pembimbing) === (int) $unitId
        ) {
            return $takeover === null;
        }

        if ($activeAssignment === null || (int) $activeAssignment->id_pembimbing !== (int) $pembimbing->id) {
            return false;
        }

        return $takeover !== null
            && (int) $takeover->id_unit_kerja === (int) $unitId
            && (int) $takeover->id_pembimbing_tujuan === (int) $pembimbing->id;
    }

    public function canTakeOver(Model $record, Pembimbing $pembimbing): bool
    {
        $unitId = $record->getAttribute('id_unit_kerja');

        if (
            $unitId === null
            || ! $this->pembimbingAktif($pembimbing)
            || ! $this->isPendingRecord($record)
            || ! $this->isCurrentSupervisorForUnit($pembimbing, (int) $unitId)
        ) {
            return false;
        }

        if (PengambilalihanPekerjaanPembimbing::query()
            ->where('jenis_record', $this->recordType($record))
            ->where('id_record', $record->getKey())
            ->exists()) {
            return false;
        }

        $recordDate = $this->recordDate($record);
        $originalAssignment = $recordDate === null ? null : $this->assignmentAtDate((int) $unitId, $recordDate);

        return $originalAssignment === null
            || (int) $originalAssignment->id_pembimbing !== (int) $pembimbing->id;
    }

    public function originalSupervisorId(Model $record): ?int
    {
        $unitId = $record->getAttribute('id_unit_kerja');
        $recordDate = $this->recordDate($record);

        if ($unitId === null || $recordDate === null) {
            return null;
        }

        $assignment = $this->assignmentAtDate((int) $unitId, $recordDate);

        return $assignment ? (int) $assignment->id_pembimbing : null;
    }

    public function scope(Builder $query, Pembimbing $pembimbing, string $column = 'id_unit_kerja'): Builder
    {
        $this->applyDueAssignmentsFor($pembimbing);

        if (! $this->pembimbingEnabled($pembimbing)) {
            return $query->whereRaw('1 = 0');
        }

        $assignments = RiwayatPenugasanPembimbing::query()
            ->where('id_pembimbing', $pembimbing->id)
            ->whereIn('status', ['active', 'completed'])
            ->whereDate('tanggal_mulai_tugas', '<=', $this->today())
            ->get();

        if ($assignments->isEmpty()) {
            $unitId = $this->legacyUnitId($pembimbing);

            return $unitId === null
                ? $query->whereRaw('1 = 0')
                : $query->whereNotNull($column)->where($column, $unitId);
        }

        $table = $query->getModel()->getTable();

        return $query->where(function (Builder $scope) use ($assignments, $column, $table): void {
            foreach ($assignments as $assignment) {
                if ($this->assignmentIsCurrent($assignment)) {
                    $scope->orWhere($column, $assignment->id_unit_kerja);

                    continue;
                }

                $scope->orWhere(function (Builder $historical) use ($assignment, $column, $table): void {
                    $historical
                        ->where($column, $assignment->id_unit_kerja)
                        ->whereBetween(
                            $table.'.created_at',
                            $this->utcBounds(
                                $assignment->tanggal_mulai_tugas->toDateString(),
                                $assignment->tanggal_selesai_tugas?->toDateString(),
                            ),
                        );
                });
            }
        });
    }

    private function activeAssignmentForPembimbing(Pembimbing $pembimbing): ?RiwayatPenugasanPembimbing
    {
        $today = $this->today();

        return RiwayatPenugasanPembimbing::query()
            ->where('id_pembimbing', $pembimbing->id)
            ->where('status', 'active')
            ->whereDate('tanggal_mulai_tugas', '<=', $today)
            ->where(fn (Builder $query): Builder => $query
                ->whereNull('tanggal_selesai_tugas')
                ->orWhereDate('tanggal_selesai_tugas', '>=', $today))
            ->latest('tanggal_mulai_tugas')
            ->first();
    }

    private function activeAssignmentForUnit(int $unitId): ?RiwayatPenugasanPembimbing
    {
        $today = $this->today();

        return RiwayatPenugasanPembimbing::query()
            ->where('id_unit_kerja', $unitId)
            ->where('status', 'active')
            ->whereDate('tanggal_mulai_tugas', '<=', $today)
            ->where(fn (Builder $query): Builder => $query
                ->whereNull('tanggal_selesai_tugas')
                ->orWhereDate('tanggal_selesai_tugas', '>=', $today))
            ->latest('tanggal_mulai_tugas')
            ->first();
    }

    private function assignmentAtDate(int $unitId, string $date): ?RiwayatPenugasanPembimbing
    {
        return $this->penugasanService->assignmentForDate($unitId, $date);
    }

    private function isCurrentSupervisorForUnit(Pembimbing $pembimbing, int $unitId): bool
    {
        $assignment = $this->activeAssignmentForUnit($unitId);

        if ($assignment !== null) {
            return (int) $assignment->id_pembimbing === (int) $pembimbing->id;
        }

        return $this->legacyUnitId($pembimbing) === $unitId;
    }

    private function assignmentIsCurrent(RiwayatPenugasanPembimbing $assignment): bool
    {
        $today = $this->today();

        return $assignment->status === 'active'
            && $assignment->tanggal_mulai_tugas->toDateString() <= $today
            && ($assignment->tanggal_selesai_tugas === null
                || $assignment->tanggal_selesai_tugas->toDateString() >= $today);
    }

    private function legacyUnitId(Pembimbing $pembimbing): ?int
    {
        $pembimbing->loadMissing(['pengguna', 'unitKerja.pembimbing', 'unitKerja.pembimbingByUnit', 'unitKerjaUtama.pembimbing', 'unitKerjaUtama.pembimbingByUnit']);
        $units = collect([$pembimbing->unitKerja, $pembimbing->unitKerjaUtama])->filter();

        foreach ($units as $unit) {
            if ($unit->pembimbingEfektif()?->getKey() === $pembimbing->getKey()) {
                return (int) $unit->getKey();
            }
        }

        return null;
    }

    private function pembimbingAktif(Pembimbing $pembimbing): bool
    {
        if (! $this->pembimbingEnabled($pembimbing)) {
            return false;
        }

        $today = $this->today();

        return ($pembimbing->tanggal_mulai_tugas === null || $pembimbing->tanggal_mulai_tugas->toDateString() <= $today)
            && ($pembimbing->tanggal_selesai_tugas === null || $pembimbing->tanggal_selesai_tugas->toDateString() >= $today);
    }

    private function pembimbingEnabled(Pembimbing $pembimbing): bool
    {
        $pembimbing->loadMissing('pengguna');

        return $pembimbing->status_pembimbing === 'aktif'
            && $pembimbing->pengguna?->status === 'aktif';
    }

    private function isPendingRecord(Model $record): bool
    {
        return match ($record->getTable()) {
            'absensi' => $record->getAttribute('status_verifikasi') === 'pending',
            'logbook' => $record->getAttribute('status_verifikasi') === 'pending'
                && ! $record->getAttribute('is_draft'),
            'pengajuan_izin' => $record->getAttribute('status') === 'pending',
            default => false,
        };
    }

    private function recordDate(Model $record): ?string
    {
        if ($record->created_at === null) {
            return null;
        }

        return $record->created_at->copy()->timezone('Asia/Jakarta')->toDateString();
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function utcBounds(string $startDate, ?string $endDate): array
    {
        $start = Carbon::parse($startDate, 'Asia/Jakarta')->startOfDay()->utc()->toDateTimeString();
        $end = Carbon::parse($endDate ?? $this->today(), 'Asia/Jakarta')->endOfDay()->utc()->toDateTimeString();

        return [$start, $end];
    }

    private function recordType(Model $record): string
    {
        return match ($record->getTable()) {
            'absensi' => 'absensi',
            'logbook' => 'logbook',
            'pengajuan_izin' => 'pengajuan_izin',
            default => '',
        };
    }

    private function applyDueAssignmentsFor(Pembimbing $pembimbing): void
    {
        $unitIds = RiwayatPenugasanPembimbing::query()
            ->where('id_pembimbing', $pembimbing->id)
            ->whereIn('status', ['active', 'scheduled'])
            ->pluck('id_unit_kerja')
            ->unique();

        if ($unitIds->isEmpty()) {
            return;
        }

        $dueUnitIds = RiwayatPenugasanPembimbing::query()
            ->whereIn('id_unit_kerja', $unitIds)
            ->where('status', 'scheduled')
            ->whereDate('tanggal_mulai_tugas', '<=', $this->today())
            ->distinct()
            ->pluck('id_unit_kerja');

        foreach ($dueUnitIds as $unitId) {
            $this->penugasanService->applyDueForUnit((int) $unitId);
        }
    }

    private function today(): string
    {
        return Carbon::now('Asia/Jakarta')->toDateString();
    }
}
