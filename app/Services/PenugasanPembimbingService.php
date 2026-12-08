<?php

namespace App\Services;

use App\Models\Notifikasi;
use App\Models\Pembimbing;
use App\Models\Pengguna;
use App\Models\RiwayatPenugasanPembimbing;
use App\Models\RiwayatUnitPeserta;
use App\Models\UnitKerja;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Throwable;

class PenugasanPembimbingService
{
    /**
     * @param  array{tanggal_mulai_tugas?: string|null, tanggal_selesai_tugas?: string|null, alasan?: string|null, nomor_dokumen?: string|null}  $data
     */
    public function assignInitial(UnitKerja $unit, Pembimbing $pembimbing, array $data, ?Pengguna $admin = null): RiwayatPenugasanPembimbing
    {
        return DB::transaction(function () use ($unit, $pembimbing, $data, $admin): RiwayatPenugasanPembimbing {
            $unit = UnitKerja::query()->whereKey($unit->getKey())->lockForUpdate()->firstOrFail();
            $pembimbing = Pembimbing::query()
                ->with('pengguna')
                ->whereKey($pembimbing->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if ($unit->status !== 'aktif') {
                throw ValidationException::withMessages([
                    'unit_kerja' => 'Pembimbing hanya dapat ditugaskan pada unit kerja aktif.',
                ]);
            }

            $this->assertEligible($pembimbing);

            if ($unit->id_pembimbing !== null || $this->hasUnendedAssignment($unit->id)) {
                throw ValidationException::withMessages([
                    'id_unit_kerja' => 'Unit kerja sudah memiliki Pembimbing atau penugasan yang dijadwalkan.',
                ]);
            }

            $this->assertPembimbingAvailable($pembimbing);

            $today = $this->today();
            $start = $data['tanggal_mulai_tugas'] ?? $today;
            $end = $data['tanggal_selesai_tugas'] ?? null;

            if ($start < $today || ($end !== null && $end < $start)) {
                throw ValidationException::withMessages([
                    'tanggal_mulai_tugas' => 'Periode penugasan harus dimulai hari ini atau setelahnya.',
                ]);
            }

            $isScheduled = $start > $today;

            if ($this->hasScheduledParticipantMoves($unit->id, $start)) {
                throw ValidationException::withMessages([
                    'tanggal_mulai_tugas' => 'Batalkan atau perbarui perpindahan peserta terjadwal pada unit ini sebelum mengubah penugasan Pembimbing.',
                ]);
            }

            $assignment = RiwayatPenugasanPembimbing::create([
                'id_unit_kerja' => $unit->id,
                'id_pembimbing' => $pembimbing->id,
                'nama_unit' => $unit->nama_unit,
                'nama_pembimbing' => $pembimbing->pengguna?->nama_lengkap ?? 'Pembimbing',
                'nip_pembimbing' => $pembimbing->nip,
                'tanggal_mulai_tugas' => $start,
                'tanggal_selesai_tugas' => $end,
                'status' => $isScheduled ? 'scheduled' : 'active',
                'alasan' => $data['alasan'] ?? 'Penugasan awal.',
                'nomor_dokumen' => $data['nomor_dokumen'] ?? null,
                'dibuat_oleh' => $admin?->id,
                'diaktifkan_pada' => $isScheduled ? null : now(),
            ]);

            if (! $isScheduled) {
                $this->activateAssignment($assignment, $unit, $pembimbing);
            } else {
                $this->notifyInitialAssignment($assignment, true);
            }

            return $assignment;
        });
    }

    /**
     * @param  array{tanggal_efektif: string, tanggal_selesai_tugas?: string|null, alasan: string, nomor_dokumen?: string|null}  $data
     */
    public function replace(UnitKerja $unit, Pembimbing $pembimbingBaru, array $data, Pengguna $admin): RiwayatPenugasanPembimbing
    {
        return DB::transaction(function () use ($unit, $pembimbingBaru, $data, $admin): RiwayatPenugasanPembimbing {
            $unit = UnitKerja::query()->whereKey($unit->getKey())->lockForUpdate()->firstOrFail();
            $pembimbingBaru = Pembimbing::query()
                ->with('pengguna')
                ->whereKey($pembimbingBaru->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if ($unit->status !== 'aktif') {
                throw ValidationException::withMessages([
                    'unit_kerja' => 'Pembimbing hanya dapat diganti pada unit kerja aktif.',
                ]);
            }

            $tanggalEfektif = $data['tanggal_efektif'];
            $today = $this->today();

            if ($tanggalEfektif < $today) {
                throw ValidationException::withMessages([
                    'tanggal_efektif' => 'Tanggal efektif tidak boleh berada di masa lalu.',
                ]);
            }

            $penugasanLama = $this->ensureCurrentAssignment($unit, $admin);

            if ($penugasanLama === null || (int) $penugasanLama->id_pembimbing === (int) $pembimbingBaru->id) {
                throw ValidationException::withMessages([
                    'id_pembimbing_tujuan' => 'Pilih Pembimbing yang berbeda dari penugasan saat ini.',
                ]);
            }

            if ($tanggalEfektif <= $penugasanLama->tanggal_mulai_tugas->toDateString()) {
                throw ValidationException::withMessages([
                    'tanggal_efektif' => 'Tanggal efektif harus setelah tanggal mulai penugasan Pembimbing saat ini.',
                ]);
            }

            if ($penugasanLama->tanggal_selesai_tugas !== null
                && $tanggalEfektif > $penugasanLama->tanggal_selesai_tugas->toDateString()) {
                throw ValidationException::withMessages([
                    'tanggal_efektif' => 'Pembimbing saat ini tidak ditugaskan pada tanggal efektif tersebut.',
                ]);
            }

            if (RiwayatPenugasanPembimbing::query()
                ->where('id_unit_kerja', $unit->id)
                ->where('status', 'scheduled')
                ->exists()) {
                throw ValidationException::withMessages([
                    'tanggal_efektif' => 'Unit kerja sudah memiliki pergantian Pembimbing yang dijadwalkan.',
                ]);
            }

            if ($this->hasScheduledParticipantMoves($unit->id, $tanggalEfektif)) {
                throw ValidationException::withMessages([
                    'tanggal_efektif' => 'Batalkan atau perbarui perpindahan peserta terjadwal pada unit ini sebelum mengganti Pembimbing.',
                ]);
            }

            $this->assertEligible($pembimbingBaru);
            $this->assertPembimbingAvailable($pembimbingBaru);

            $end = $data['tanggal_selesai_tugas'] ?? null;

            if ($end !== null && $end < $tanggalEfektif) {
                throw ValidationException::withMessages([
                    'tanggal_selesai_tugas' => 'Tanggal selesai tugas tidak boleh mendahului tanggal efektif.',
                ]);
            }

            $assignment = RiwayatPenugasanPembimbing::create([
                'id_unit_kerja' => $unit->id,
                'id_pembimbing' => $pembimbingBaru->id,
                'nama_unit' => $unit->nama_unit,
                'nama_pembimbing' => $pembimbingBaru->pengguna?->nama_lengkap ?? 'Pembimbing',
                'nip_pembimbing' => $pembimbingBaru->nip,
                'tanggal_mulai_tugas' => $tanggalEfektif,
                'tanggal_selesai_tugas' => $end,
                'status' => $tanggalEfektif === $today ? 'active' : 'scheduled',
                'alasan' => $data['alasan'],
                'nomor_dokumen' => $data['nomor_dokumen'] ?? null,
                'menggantikan_id' => $penugasanLama->id,
                'dibuat_oleh' => $admin->id,
                'diaktifkan_pada' => $tanggalEfektif === $today ? now() : null,
            ]);

            if ($tanggalEfektif === $today) {
                $this->applyReplacement($assignment, $penugasanLama, $unit, $pembimbingBaru);
            }

            $isScheduled = $tanggalEfektif !== $today;
            ActivityLogger::log(
                $isScheduled ? 'JADWAL_PENGGANTIAN_PEMBIMBING' : 'GANTI_PEMBIMBING',
                'Admin '.($isScheduled ? 'menjadwalkan' : 'mengganti').' Pembimbing '
                    ."{$pembimbingBaru->pengguna?->nama_lengkap} untuk {$unit->nama_unit} mulai {$tanggalEfektif}.",
                $admin->id,
            );
            $this->notifyReplacement($assignment, $penugasanLama);

            return $assignment;
        });
    }

    public function cancel(RiwayatPenugasanPembimbing $assignment, Pengguna $admin): RiwayatPenugasanPembimbing
    {
        return DB::transaction(function () use ($assignment, $admin): RiwayatPenugasanPembimbing {
            $assignmentId = $assignment->getKey();
            $unitId = RiwayatPenugasanPembimbing::query()
                ->whereKey($assignmentId)
                ->value('id_unit_kerja');
            UnitKerja::query()->whereKey($unitId)->lockForUpdate()->firstOrFail();

            $assignment = RiwayatPenugasanPembimbing::query()
                ->whereKey($assignmentId)
                ->lockForUpdate()
                ->firstOrFail();

            if ($assignment->status !== 'scheduled' || $assignment->tanggal_mulai_tugas->toDateString() <= $this->today()) {
                throw ValidationException::withMessages([
                    'penugasan' => 'Hanya pergantian Pembimbing yang belum berlaku dan bertanggal mendatang yang dapat dibatalkan.',
                ]);
            }

            if ($this->hasScheduledParticipantMoves(
                (int) $assignment->id_unit_kerja,
                $assignment->tanggal_mulai_tugas->toDateString(),
            )) {
                throw ValidationException::withMessages([
                    'penugasan' => 'Jadwal Pembimbing tidak dapat dibatalkan karena sudah menjadi snapshot perpindahan peserta. Batalkan perpindahan terkait terlebih dahulu.',
                ]);
            }

            $assignment->update([
                'status' => 'cancelled',
                'dibatalkan_pada' => now(),
            ]);

            ActivityLogger::log(
                'BATAL_JADWAL_PENGGANTIAN_PEMBIMBING',
                "Admin membatalkan jadwal penggantian Pembimbing untuk {$assignment->nama_unit}.",
                $admin->id,
            );

            return $assignment;
        });
    }

    public function applyDue(): int
    {
        return $this->applyDueWithReport()['applied'];
    }

    /**
     * @return array{applied: int, failed: int}
     */
    public function applyDueWithReport(): array
    {
        return $this->applyScheduledAssignments();
    }

    public function applyDueForUnit(int $unitId): void
    {
        $this->applyScheduledAssignments($unitId);
    }

    public function activeAssignmentForUnit(int $unitId): ?RiwayatPenugasanPembimbing
    {
        $today = $this->today();

        return RiwayatPenugasanPembimbing::query()
            ->with(['pembimbing.pengguna'])
            ->where('id_unit_kerja', $unitId)
            ->where('status', 'active')
            ->whereDate('tanggal_mulai_tugas', '<=', $today)
            ->where(fn ($query) => $query
                ->whereNull('tanggal_selesai_tugas')
                ->orWhereDate('tanggal_selesai_tugas', '>=', $today))
            ->latest('tanggal_mulai_tugas')
            ->first();
    }

    public function assignmentForDate(
        int $unitId,
        string $date
    ): ?RiwayatPenugasanPembimbing {
        return RiwayatPenugasanPembimbing::query()
            ->with(['pembimbing.pengguna'])
            ->where('id_unit_kerja', $unitId)
            ->whereIn('status', ['active', 'completed', 'scheduled'])
            ->whereDate('tanggal_mulai_tugas', '<=', $date)
            ->where(fn ($query) => $query
                ->whereNull('tanggal_selesai_tugas')
                ->orWhereDate('tanggal_selesai_tugas', '>=', $date))
            ->latest('tanggal_mulai_tugas')
            ->first();
    }

    /**
     * @return array{applied: int, failed: int}
     */
    private function applyScheduledAssignments(?int $unitId = null): array
    {
        $query = RiwayatPenugasanPembimbing::query()
            ->where('status', 'scheduled')
            ->whereDate('tanggal_mulai_tugas', '<=', $this->today());

        if ($unitId !== null) {
            $query->where('id_unit_kerja', $unitId);
        }

        $assignmentIds = $query
            ->orderBy('tanggal_mulai_tugas')
            ->orderBy('id')
            ->pluck('id');

        $appliedCount = 0;
        $failedCount = 0;

        foreach ($assignmentIds as $assignmentId) {
            try {
                if ($this->applyScheduled((int) $assignmentId)) {
                    $appliedCount++;
                }
            } catch (Throwable $exception) {
                $failedCount++;

                Log::error(
                    'Gagal menerapkan jadwal penugasan pembimbing.',
                    [
                        'riwayat_penugasan_pembimbing_id' => (int) $assignmentId,
                        'exception' => $exception,
                    ]
                );
            }
        }

        return [
            'applied' => $appliedCount,
            'failed' => $failedCount,
        ];
    }

    private function applyScheduled(int $assignmentId): bool
    {
        return DB::transaction(function () use ($assignmentId): bool {
            $unitId = RiwayatPenugasanPembimbing::query()
                ->whereKey($assignmentId)
                ->value('id_unit_kerja');

            if ($unitId === null) {
                return false;
            }

            $unit = UnitKerja::query()
                ->whereKey($unitId)
                ->lockForUpdate()
                ->firstOrFail();

            $assignment = RiwayatPenugasanPembimbing::query()
                ->whereKey($assignmentId)
                ->lockForUpdate()
                ->firstOrFail();

            if (
                $assignment->status !== 'scheduled'
                || $assignment->tanggal_mulai_tugas->toDateString() > $this->today()
            ) {
                return false;
            }

            $pembimbingBaru = Pembimbing::query()
                ->with('pengguna')
                ->whereKey($assignment->id_pembimbing)
                ->lockForUpdate()
                ->firstOrFail();

            $penugasanLama = $assignment->penggantiDari()
                ->lockForUpdate()
                ->first();

            $this->assertEligible($pembimbingBaru);
            $this->assertPembimbingAvailable($pembimbingBaru, $unit->id);

            if ($unit->status !== 'aktif') {
                throw ValidationException::withMessages([
                    'unit_kerja' => 'Unit kerja harus tetap aktif agar penugasan dapat diterapkan.',
                ]);
            }

            if ($penugasanLama === null) {
                if (
                    $assignment->menggantikan_id !== null
                    || $unit->id_pembimbing !== null
                ) {
                    throw ValidationException::withMessages([
                        'penugasan' => 'Penugasan Pembimbing asal sudah berubah; jadwal tidak dapat diterapkan.',
                    ]);
                }

                $this->activateAssignment(
                    $assignment,
                    $unit,
                    $pembimbingBaru
                );

                $assignment->update([
                    'status' => 'active',
                    'diaktifkan_pada' => now(),
                ]);

                ActivityLogger::logSystem(
                    'PENUGASAN_PEMBIMBING_DITERAPKAN',
                    "Penugasan Pembimbing pada {$unit->nama_unit} mulai berlaku.",
                );

                $this->notifyInitialAssignment($assignment);

                return true;
            }

            if ($unit->id_pembimbing !== $penugasanLama->id_pembimbing) {
                throw ValidationException::withMessages([
                    'penugasan' => 'Penugasan Pembimbing asal sudah berubah; jadwal tidak dapat diterapkan.',
                ]);
            }

            $this->applyReplacement(
                $assignment,
                $penugasanLama,
                $unit,
                $pembimbingBaru
            );

            ActivityLogger::logSystem(
                'PENGGANTIAN_PEMBIMBING_DITERAPKAN',
                "Pergantian Pembimbing pada {$unit->nama_unit} mulai berlaku.",
            );

            $this->notifyReplacement($assignment, $penugasanLama);

            return true;
        }, attempts: 3);
    }


    private function applyReplacement(
        RiwayatPenugasanPembimbing $assignment,
        RiwayatPenugasanPembimbing $penugasanLama,
        UnitKerja $unit,
        Pembimbing $pembimbingBaru
    ): void {
        $tanggalAkhirLama = $assignment->tanggal_mulai_tugas->copy()->subDay()->toDateString();

        $penugasanLama->update([
            'tanggal_selesai_tugas' => $tanggalAkhirLama,
            'status' => 'completed',
        ]);
        $assignment->update([
            'status' => 'active',
            'diaktifkan_pada' => now(),
        ]);

        Pembimbing::query()
            ->whereKey($penugasanLama->id_pembimbing)
            ->where('id_unit_kerja', $unit->id)
            ->update(['id_unit_kerja' => null, 'tanggal_selesai_tugas' => $tanggalAkhirLama]);

        $pembimbingBaru->update([
            'id_unit_kerja' => $unit->id,
            'tanggal_mulai_tugas' => $assignment->tanggal_mulai_tugas->toDateString(),
            'tanggal_selesai_tugas' => $assignment->tanggal_selesai_tugas?->toDateString(),
        ]);
        $unit->update(['id_pembimbing' => $pembimbingBaru->id]);
    }

    private function ensureCurrentAssignment(UnitKerja $unit, Pengguna $admin): ?RiwayatPenugasanPembimbing
    {
        $assignment = $this->activeAssignmentForUnit($unit->id);

        if ($assignment !== null) {
            return $assignment;
        }

        $pembimbing = $unit->pembimbing?->loadMissing('pengguna');

        if ($pembimbing === null) {
            $pembimbing = $unit->pembimbingByUnit?->loadMissing('pengguna');
        }

        if ($pembimbing === null) {
            return null;
        }

        $start = $pembimbing->tanggal_mulai_tugas?->toDateString()
            ?? ($pembimbing->created_at?->timezone('Asia/Jakarta')->toDateString() ?? $this->today());

        return RiwayatPenugasanPembimbing::create([
            'id_unit_kerja' => $unit->id,
            'id_pembimbing' => $pembimbing->id,
            'nama_unit' => $unit->nama_unit,
            'nama_pembimbing' => $pembimbing->pengguna?->nama_lengkap ?? 'Pembimbing',
            'nip_pembimbing' => $pembimbing->nip,
            'tanggal_mulai_tugas' => $start,
            'tanggal_selesai_tugas' => $pembimbing->tanggal_selesai_tugas?->toDateString(),
            'status' => 'active',
            'alasan' => 'Riwayat awal dibuat saat penggantian Pembimbing.',
            'dibuat_oleh' => $admin->id,
            'diaktifkan_pada' => now(),
        ]);
    }

    private function activateAssignment(
        RiwayatPenugasanPembimbing $assignment,
        UnitKerja $unit,
        Pembimbing $pembimbing
    ): void {
        $unit->update(['id_pembimbing' => $pembimbing->id]);
        $pembimbing->update([
            'id_unit_kerja' => $unit->id,
            'tanggal_mulai_tugas' => $assignment->tanggal_mulai_tugas->toDateString(),
            'tanggal_selesai_tugas' => $assignment->tanggal_selesai_tugas?->toDateString(),
        ]);
    }

    private function assertEligible(Pembimbing $pembimbing): void
    {
        if ($pembimbing->status_pembimbing !== 'aktif' || $pembimbing->pengguna?->status !== 'aktif') {
            throw ValidationException::withMessages([
                'id_pembimbing_tujuan' => 'Pembimbing tujuan dan akun penggunanya harus aktif.',
            ]);
        }
    }

    private function assertPembimbingAvailable(Pembimbing $pembimbing, ?int $exceptUnitId = null): void
    {
        $query = RiwayatPenugasanPembimbing::query()
            ->where('id_pembimbing', $pembimbing->id)
            ->whereIn('status', ['active', 'scheduled']);

        if ($exceptUnitId !== null) {
            $query->where('id_unit_kerja', '!=', $exceptUnitId);
        }

        if ($query->exists()) {
            throw ValidationException::withMessages([
                'id_pembimbing_tujuan' => 'Pembimbing sudah memiliki penugasan aktif atau terjadwal pada unit lain.',
            ]);
        }

        if ($pembimbing->id_unit_kerja !== null && $pembimbing->id_unit_kerja !== $exceptUnitId) {
            throw ValidationException::withMessages([
                'id_pembimbing_tujuan' => 'Pembimbing masih tercatat pada unit kerja lain.',
            ]);
        }
    }

    private function hasUnendedAssignment(int $unitId): bool
    {
        return RiwayatPenugasanPembimbing::query()
            ->where('id_unit_kerja', $unitId)
            ->whereIn('status', ['active', 'scheduled'])
            ->exists();
    }

    private function hasScheduledParticipantMoves(int $unitId, string $effectiveDate): bool
    {
        return RiwayatUnitPeserta::query()
            ->where('status', 'scheduled')
            ->whereDate('tanggal_efektif', '>=', $effectiveDate)
            ->where(function ($query) use ($unitId): void {
                $query->where('id_unit_kerja_asal', $unitId)
                    ->orWhere('id_unit_kerja_tujuan', $unitId);
            })
            ->exists();
    }

    private function notifyReplacement(
        RiwayatPenugasanPembimbing $assignment,
        RiwayatPenugasanPembimbing $penugasanLama
    ): void {
        $penerima = collect([
            $penugasanLama->pembimbing?->id_pengguna,
            $assignment->pembimbing?->id_pengguna,
        ])->filter()->unique();

        foreach ($penerima as $idPengguna) {
            Notifikasi::create([
                'id_pengguna' => $idPengguna,
                'judul' => $assignment->status === 'scheduled'
                    ? 'Jadwal Pergantian Pembimbing'
                    : 'Pergantian Pembimbing',
                'pesan' => "{$assignment->nama_pembimbing} ditugaskan pada {$assignment->nama_unit} mulai {$assignment->tanggal_mulai_tugas->toDateString()}.",
                'tipe' => 'info',
                'link' => '/pembimbing/dashboard.html',
            ]);
        }
    }

    private function notifyInitialAssignment(RiwayatPenugasanPembimbing $assignment, bool $isScheduled = false): void
    {
        $idPengguna = $assignment->pembimbing?->id_pengguna;

        if ($idPengguna === null) {
            return;
        }

        Notifikasi::create([
            'id_pengguna' => $idPengguna,
            'judul' => $isScheduled ? 'Jadwal Penugasan Pembimbing' : 'Penugasan Pembimbing',
            'pesan' => 'Anda '.($isScheduled ? 'dijadwalkan untuk bertugas' : 'ditugaskan')
                ." pada {$assignment->nama_unit} mulai {$assignment->tanggal_mulai_tugas->toDateString()}.",
            'tipe' => 'info',
            'link' => '/pembimbing/dashboard.html',
        ]);
    }

    private function today(): string
    {
        return Carbon::now('Asia/Jakarta')->toDateString();
    }
}
