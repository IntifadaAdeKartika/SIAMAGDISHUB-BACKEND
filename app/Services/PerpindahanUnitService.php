<?php

namespace App\Services;

use App\Models\Notifikasi;
use App\Models\Pembimbing;
use App\Models\Pengguna;
use App\Models\PesertaMagang;
use App\Models\RiwayatUnitPeserta;
use App\Models\UnitKerja;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Throwable;

class PerpindahanUnitService
{
    public function __construct(
        protected PenugasanPembimbingService $penugasanService
    ) {}

    public function pindah(PesertaMagang $peserta, array $data, Pengguna $admin): RiwayatUnitPeserta
    {
        try {
            return DB::transaction(function () use ($peserta, $data, $admin): RiwayatUnitPeserta {
                $peserta = PesertaMagang::query()
                    ->with('pengguna')
                    ->whereKey($peserta->getKey())
                    ->lockForUpdate()
                    ->firstOrFail();
                $this->applyDueForParticipant($peserta);
                $peserta->refresh();

                $tanggalEfektif = $data['tanggal_efektif'];
                $idUnitAsal = $peserta->id_unit_kerja;
                $idUnitTujuan = (int) $data['id_unit_kerja_tujuan'];
                $today = $this->today();

                if ($tanggalEfektif < $today) {
                    throw ValidationException::withMessages([
                        'tanggal_efektif' => 'Tanggal efektif tidak boleh berada di masa lalu.',
                    ]);
                }

                if ($idUnitAsal === null) {
                    throw ValidationException::withMessages([
                        'id_unit_kerja_asal' => 'Peserta magang belum memiliki unit kerja asal.',
                    ]);
                }

                if ((int) $idUnitAsal === $idUnitTujuan) {
                    throw ValidationException::withMessages([
                        'id_unit_kerja_tujuan' => 'Unit kerja tujuan harus berbeda dari unit kerja asal.',
                    ]);
                }

                if ($peserta->status_peserta === 'tidak aktif'
                    || ($peserta->tanggal_mulai !== null && $tanggalEfektif < $peserta->tanggal_mulai->toDateString())
                    || ($peserta->tanggal_selesai !== null && $tanggalEfektif > $peserta->tanggal_selesai->toDateString())) {
                    throw ValidationException::withMessages([
                        'tanggal_efektif' => 'Tanggal efektif harus berada dalam periode magang peserta yang masih berlaku.',
                    ]);
                }

                if ($peserta->riwayatUnit()->where('tanggal_efektif', $tanggalEfektif)->lockForUpdate()->exists()) {
                    throw ValidationException::withMessages([
                        'tanggal_efektif' => 'Peserta magang sudah memiliki riwayat perpindahan pada tanggal ini.',
                    ]);
                }

                if ($peserta->riwayatUnit()->where('status', 'scheduled')->lockForUpdate()->exists()) {
                    throw ValidationException::withMessages([
                        'tanggal_efektif' => 'Peserta magang sudah memiliki perpindahan unit yang dijadwalkan.',
                    ]);
                }

                $units = UnitKerja::query()
                    ->whereKey([$idUnitAsal, $idUnitTujuan])
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get()
                    ->keyBy('id');

                $unitAsal = $units->get($idUnitAsal);
                $unitTujuan = $units->get($idUnitTujuan);

                if ($unitAsal === null) {
                    throw ValidationException::withMessages([
                        'id_unit_kerja_asal' => 'Unit kerja asal tidak ditemukan.',
                    ]);
                }

                if ($unitTujuan === null || $unitTujuan->status !== 'aktif') {
                    throw ValidationException::withMessages([
                        'id_unit_kerja_tujuan' => 'Unit kerja tujuan harus aktif.',
                    ]);
                }

                $pembimbingAsal = $this->pembimbingPadaTanggal($unitAsal, $tanggalEfektif);
                $pembimbingTujuan = $this->pembimbingPadaTanggal($unitTujuan, $tanggalEfektif);
                $langsungDiterapkan = $tanggalEfektif === $today;

                $riwayat = RiwayatUnitPeserta::create([
                    'id_peserta_magang' => $peserta->id,
                    'id_unit_kerja_asal' => $unitAsal->id,
                    'id_unit_kerja_tujuan' => $unitTujuan->id,
                    'id_pembimbing_asal' => $pembimbingAsal?->id,
                    'id_pembimbing_tujuan' => $pembimbingTujuan?->id,
                    'nama_unit_asal' => $unitAsal->nama_unit,
                    'nama_unit_tujuan' => $unitTujuan->nama_unit,
                    'nama_pembimbing_asal' => $pembimbingAsal?->pengguna?->nama_lengkap,
                    'nama_pembimbing_tujuan' => $pembimbingTujuan?->pengguna?->nama_lengkap,
                    'tanggal_efektif' => $tanggalEfektif,
                    'alasan' => $data['alasan'],
                    'nomor_dokumen' => $data['nomor_dokumen'] ?? null,
                    'dibuat_oleh' => $admin->id,
                    'status' => $langsungDiterapkan ? 'applied' : 'scheduled',
                    'diterapkan_pada' => $langsungDiterapkan ? now() : null,
                ]);

                if ($langsungDiterapkan) {
                    $peserta->update(['id_unit_kerja' => $unitTujuan->id]);
                }

                ActivityLogger::log(
                    $langsungDiterapkan ? 'PERPINDAHAN_UNIT_PESERTA' : 'JADWAL_PERPINDAHAN_UNIT_PESERTA',
                    "Admin menjadwalkan perpindahan peserta {$peserta->id} dari {$unitAsal->nama_unit} ke {$unitTujuan->nama_unit} pada {$tanggalEfektif}.",
                    $admin->id,
                );

                $this->notify($peserta, $riwayat, $pembimbingAsal, $pembimbingTujuan, $langsungDiterapkan);

                return $riwayat;
            }, attempts: 3);
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages([
                'tanggal_efektif' => 'Peserta magang sudah memiliki riwayat perpindahan pada tanggal ini.',
            ]);
        }
    }

    public function cancel(RiwayatUnitPeserta $riwayat, Pengguna $admin, ?string $alasan = null): RiwayatUnitPeserta
    {
        return DB::transaction(function () use ($riwayat, $admin, $alasan): RiwayatUnitPeserta {
            $riwayat = RiwayatUnitPeserta::query()
                ->whereKey($riwayat->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if ($riwayat->status !== 'scheduled' || $riwayat->tanggal_efektif->toDateString() <= $this->today()) {
                throw ValidationException::withMessages([
                    'perpindahan' => 'Hanya perpindahan yang belum berlaku dan bertanggal mendatang yang dapat dibatalkan.',
                ]);
            }

            $riwayat->update([
                'status' => 'cancelled',
                'dibatalkan_pada' => now(),
                'dibatalkan_oleh' => $admin->id,
                'alasan_pembatalan' => $alasan,
            ]);

            ActivityLogger::log(
                'BATAL_JADWAL_PERPINDAHAN_UNIT',
                "Admin membatalkan jadwal perpindahan peserta {$riwayat->id_peserta_magang}.",
                $admin->id,
            );

            return $riwayat;
        });
    }

    public function applyDue(): int
    {
        return $this->applyDueWithReport()['applied'];
    }

    /**
     * Laporan penerapan jadwal untuk proses cron.
     *
     * @return array{applied: int, failed: int}
     */
    public function applyDueWithReport(): array
    {
        return $this->applyScheduledMoves(RiwayatUnitPeserta::query());
    }

    public function applyDueForParticipant(PesertaMagang $peserta): void
    {
        $this->applyScheduledMoves(
            RiwayatUnitPeserta::query()
                ->where('id_peserta_magang', $peserta->id)
        );
    }

    public function applyDueForUnit(int $unitId): int
    {
        return $this->applyScheduledMoves(
            RiwayatUnitPeserta::query()->where(function (Builder $query) use ($unitId): void {
                $query->where('id_unit_kerja_asal', $unitId)
                    ->orWhere('id_unit_kerja_tujuan', $unitId);
            })
        )['applied'];
    }

    /**
     * @return array{applied: int, failed: int}
     */
    private function applyScheduledMoves(Builder $query): array
    {
        $dayAfterToday = Carbon::now('Asia/Jakarta')->addDay()->toDateString();

        $scheduleIds = $query
            ->where('status', 'scheduled')
            ->where('tanggal_efektif', '<', $dayAfterToday)
            ->orderBy('tanggal_efektif')
            ->orderBy('id')
            ->pluck('id');

        $appliedCount = 0;
        $failedCount = 0;

        foreach ($scheduleIds as $scheduleId) {
            try {
                if ($this->applyScheduled((int) $scheduleId)) {
                    $appliedCount++;
                }
            } catch (Throwable $exception) {
                $failedCount++;

                Log::error('Gagal menerapkan jadwal perpindahan unit peserta.', [
                    'riwayat_unit_peserta_id' => (int) $scheduleId,
                    'exception' => $exception,
                ]);
            }
        }

        return [
            'applied' => $appliedCount,
            'failed' => $failedCount,
        ];
    }

    private function applyScheduled(int $scheduleId): bool
    {
        return DB::transaction(function () use ($scheduleId): bool {
            $participantId = RiwayatUnitPeserta::query()
                ->whereKey($scheduleId)
                ->value('id_peserta_magang');

            if ($participantId === null) {
                return false;
            }

            $peserta = PesertaMagang::query()
                ->with('pengguna')
                ->whereKey($participantId)
                ->lockForUpdate()
                ->firstOrFail();

            $riwayat = RiwayatUnitPeserta::query()
                ->whereKey($scheduleId)
                ->lockForUpdate()
                ->firstOrFail();

            if (
                $riwayat->status !== 'scheduled'
                || $riwayat->tanggal_efektif->toDateString() > $this->today()
            ) {
                return false;
            }

            $unitIds = array_filter([
                $riwayat->id_unit_kerja_asal,
                $riwayat->id_unit_kerja_tujuan,
            ]);

            $units = UnitKerja::query()
                ->whereKey($unitIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            $unitAsal = $units->get($riwayat->id_unit_kerja_asal);
            $unitTujuan = $units->get($riwayat->id_unit_kerja_tujuan);

            if (
                $peserta->id_unit_kerja !== $riwayat->id_unit_kerja_asal
                || $unitAsal === null
                || $unitTujuan === null
                || $unitTujuan->status !== 'aktif'
            ) {
                throw ValidationException::withMessages([
                    'perpindahan' => 'Perubahan penempatan atau status unit membuat jadwal perpindahan tidak dapat diterapkan.',
                ]);
            }

            if (
                $peserta->status_peserta === 'tidak aktif'
                || (
                    $peserta->tanggal_mulai !== null
                    && $riwayat->tanggal_efektif->toDateString()
                        < $peserta->tanggal_mulai->toDateString()
                )
                || (
                    $peserta->tanggal_selesai !== null
                    && $riwayat->tanggal_efektif->toDateString()
                        > $peserta->tanggal_selesai->toDateString()
                )
            ) {
                throw ValidationException::withMessages([
                    'perpindahan' => 'Peserta tidak memenuhi status atau periode magang pada tanggal efektif.',
                ]);
            }

            $peserta->update([
                'id_unit_kerja' => $unitTujuan->id,
            ]);

            $riwayat->update([
                'status' => 'applied',
                'diterapkan_pada' => now(),
            ]);

            ActivityLogger::logSystem(
                'PERPINDAHAN_UNIT_PESERTA_DITERAPKAN',
                "Perpindahan peserta {$peserta->id} ke {$unitTujuan->nama_unit} mulai berlaku.",
            );

            $pembimbingAsal = $riwayat->pembimbingAsal()
                ->with('pengguna')
                ->first();

            $pembimbingTujuan = $riwayat->pembimbingTujuan()
                ->with('pengguna')
                ->first();

            $this->notify(
                $peserta,
                $riwayat,
                $pembimbingAsal,
                $pembimbingTujuan,
                true
            );

            return true;
        }, attempts: 3);
    }

    private function pembimbingPadaTanggal(UnitKerja $unit, string $date): ?Pembimbing
    {
        $assignment = $this->penugasanService->assignmentForDate($unit->id, $date);

        if ($assignment !== null) {
            return $assignment->pembimbing;
        }

        $unit->loadMissing(['pembimbing.pengguna', 'pembimbingByUnit.pengguna']);

        return $unit->pembimbingEfektif();
    }
    private function notify(
        PesertaMagang $peserta,
        RiwayatUnitPeserta $riwayat,
        ?Pembimbing $pembimbingAsal,
        ?Pembimbing $pembimbingTujuan,
        bool $sudahDiterapkan
    ): void {
        $namaPeserta = $peserta->pengguna?->nama_lengkap ?? 'Peserta';
        $statusPesan = $sudahDiterapkan ? 'telah dipindahkan' : 'akan dipindahkan';
        $pesan = "Peserta {$namaPeserta} {$statusPesan} dari {$riwayat->nama_unit_asal} ke {$riwayat->nama_unit_tujuan} pada {$riwayat->tanggal_efektif->toDateString()}.";
        $recipients = collect([
            $peserta->id_pengguna,
            $pembimbingAsal?->id_pengguna,
            $pembimbingTujuan?->id_pengguna,
        ])->filter()->unique();

        foreach ($recipients as $idPengguna) {
            Notifikasi::create([
                'id_pengguna' => $idPengguna,
                'judul' => $sudahDiterapkan ? 'Perpindahan Unit Peserta' : 'Jadwal Perpindahan Unit',
                'pesan' => $pesan,
                'tipe' => 'info',
                'link' => $idPengguna === $peserta->id_pengguna
                    ? '/peserta/riwayat.html'
                    : '/pembimbing/peserta-bimbingan.html',
            ]);
        }
    }

    private function today(): string
    {
        return Carbon::now('Asia/Jakarta')->toDateString();
    }
}
