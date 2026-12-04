<?php

namespace Tests\Feature\Api\Admin;

use App\Models\Notifikasi;
use App\Models\Pembimbing;
use App\Models\Pengguna;
use App\Models\PesertaMagang;
use App\Models\RiwayatUnitPeserta;
use App\Models\UnitKerja;
use App\Services\PerpindahanUnitService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use RuntimeException;
use Tests\TestCase;

class PerpindahanUnitTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_can_move_a_participant_and_records_the_unit_history(): void
    {
        $this->travelTo('2026-11-16 12:00:00');
        $admin = $this->createUser('admin-move', 'admin');
        [$unitAsal, , $userPembimbingAsal] = $this->createUnitWithPembimbing('unit-asal');
        [$unitTujuan, , $userPembimbingTujuan] = $this->createUnitWithPembimbing('unit-tujuan');
        $peserta = $this->createPeserta($unitAsal, 'peserta-pindah');

        $this->actingAs($admin, 'sanctum')
            ->postJson("/backend-api/admin/peserta-magang/{$peserta->id}/pindah-unit", [
                'id_unit_kerja_tujuan' => $unitTujuan->id,
                'tanggal_efektif' => '2026-11-16',
                'alasan' => 'Penyesuaian kebutuhan operasional.',
                'nomor_dokumen' => 'SK-2026-11',
            ])
            ->assertCreated()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.id_unit_kerja', $unitTujuan->id)
            ->assertJsonPath('riwayat.id_unit_kerja_asal', $unitAsal->id)
            ->assertJsonPath('riwayat.id_unit_kerja_tujuan', $unitTujuan->id)
            ->assertJsonPath('riwayat.tanggal_efektif', '2026-11-16')
            ->assertJsonPath('riwayat.alasan', 'Penyesuaian kebutuhan operasional.');

        $riwayat = RiwayatUnitPeserta::firstOrFail();
        $this->assertSame($unitTujuan->id, $peserta->fresh()->id_unit_kerja);
        $this->assertDatabaseHas('riwayat_unit_peserta', [
            'id' => $riwayat->id,
            'id_peserta_magang' => $peserta->id,
            'id_unit_kerja_asal' => $unitAsal->id,
            'id_unit_kerja_tujuan' => $unitTujuan->id,
            'nama_unit_asal' => $unitAsal->nama_unit,
            'nama_unit_tujuan' => $unitTujuan->nama_unit,
            'tanggal_efektif' => '2026-11-16 00:00:00',
            'dibuat_oleh' => $admin->id,
        ]);
        $this->assertDatabaseHas('notifikasi', [
            'id_pengguna' => $peserta->id_pengguna,
            'judul' => 'Perpindahan Unit Peserta',
        ]);
        $this->assertDatabaseHas('notifikasi', [
            'id_pengguna' => $userPembimbingAsal->id,
            'judul' => 'Perpindahan Unit Peserta',
        ]);
        $this->assertDatabaseHas('notifikasi', [
            'id_pengguna' => $userPembimbingTujuan->id,
            'judul' => 'Perpindahan Unit Peserta',
        ]);

        $this->getJson("/backend-api/admin/peserta-magang/{$peserta->id}/riwayat-unit")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $riwayat->id)
            ->assertJsonPath('data.0.nama_unit_asal', $unitAsal->nama_unit)
            ->assertJsonPath('data.0.nama_unit_tujuan', $unitTujuan->nama_unit);
    }

    public function test_non_admin_roles_are_forbidden_from_moving_a_participant(): void
    {
        $this->travelTo('2026-11-16 12:00:00');
        [$unitAsal] = $this->createUnitWithPembimbing('unit-non-admin-asal');
        [$unitTujuan] = $this->createUnitWithPembimbing('unit-non-admin-tujuan');
        $peserta = $this->createPeserta($unitAsal, 'peserta-non-admin');
        $payload = [
            'id_unit_kerja_tujuan' => $unitTujuan->id,
            'tanggal_efektif' => '2026-11-16',
            'alasan' => 'Perpindahan unit.',
        ];
        $pesertaActor = $peserta->pengguna;
        $pembimbingActor = $unitTujuan->pembimbing->pengguna;

        $this->postJson("/backend-api/admin/peserta-magang/{$peserta->id}/pindah-unit", $payload)
            ->assertUnauthorized();

        $this->actingAs($pesertaActor, 'sanctum')
            ->postJson("/backend-api/admin/peserta-magang/{$peserta->id}/pindah-unit", $payload)
            ->assertForbidden();

        $this->actingAs($pembimbingActor, 'sanctum')
            ->postJson("/backend-api/admin/peserta-magang/{$peserta->id}/pindah-unit", $payload)
            ->assertForbidden();

        $this->assertDatabaseCount('riwayat_unit_peserta', 0);
        $this->assertSame($unitAsal->id, $peserta->fresh()->id_unit_kerja);
    }

    public function test_move_rejects_an_inactive_or_current_destination_unit(): void
    {
        $this->travelTo('2026-11-16 12:00:00');
        $admin = $this->createUser('admin-invalid-unit', 'admin');
        [$unitAsal] = $this->createUnitWithPembimbing('unit-current');
        $inactiveUnit = UnitKerja::create([
            'kode_unit' => 'UNIT-INACTIVE',
            'nama_unit' => 'UNIT-INACTIVE',
            'tipe' => 'unit',
            'status' => 'nonaktif',
        ]);
        $peserta = $this->createPeserta($unitAsal, 'peserta-invalid-unit');

        $payload = [
            'tanggal_efektif' => '2026-11-16',
            'alasan' => 'Perpindahan unit.',
        ];

        $this->actingAs($admin, 'sanctum')
            ->postJson("/backend-api/admin/peserta-magang/{$peserta->id}/pindah-unit", $payload + [
                'id_unit_kerja_tujuan' => $inactiveUnit->id,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('id_unit_kerja_tujuan');

        $this->postJson("/backend-api/admin/peserta-magang/{$peserta->id}/pindah-unit", $payload + [
            'id_unit_kerja_tujuan' => $unitAsal->id,
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('id_unit_kerja_tujuan');

        $this->assertDatabaseCount('riwayat_unit_peserta', 0);
        $this->assertSame($unitAsal->id, $peserta->fresh()->id_unit_kerja);
    }

    public function test_move_rejects_past_dates_and_schedules_future_dates(): void
    {
        $this->travelTo('2026-11-16 12:00:00');
        $admin = $this->createUser('admin-invalid-date', 'admin');
        [$unitAsal] = $this->createUnitWithPembimbing('unit-date-asal');
        [$unitTujuan] = $this->createUnitWithPembimbing('unit-date-tujuan');
        $peserta = $this->createPeserta($unitAsal, 'peserta-invalid-date');

        $this->actingAs($admin, 'sanctum')
            ->postJson("/backend-api/admin/peserta-magang/{$peserta->id}/pindah-unit", [
                'id_unit_kerja_tujuan' => $unitTujuan->id,
                'tanggal_efektif' => '2026-11-15',
                'alasan' => 'Perpindahan unit.',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('tanggal_efektif');

        $this->actingAs($admin, 'sanctum')
            ->postJson("/backend-api/admin/peserta-magang/{$peserta->id}/pindah-unit", [
                'id_unit_kerja_tujuan' => $unitTujuan->id,
                'tanggal_efektif' => '2026-11-17',
                'alasan' => 'Perpindahan terjadwal.',
            ])
            ->assertCreated()
            ->assertJsonPath('riwayat.status', 'scheduled');

        $this->assertSame($unitAsal->id, $peserta->fresh()->id_unit_kerja);
        $this->assertDatabaseHas('riwayat_unit_peserta', [
            'id_peserta_magang' => $peserta->id,
            'status' => 'scheduled',
            'tanggal_efektif' => '2026-11-17 00:00:00',
        ]);

        $this->travelTo('2026-11-17 12:00:00');
        $this->artisan('siamag:apply-scheduled-changes')->assertExitCode(0);

        $this->assertSame($unitTujuan->id, $peserta->fresh()->id_unit_kerja);
        $this->assertDatabaseHas('riwayat_unit_peserta', [
            'id_peserta_magang' => $peserta->id,
            'status' => 'applied',
        ]);

        $notificationCount = Notifikasi::count();
        $appliedAt = RiwayatUnitPeserta::query()
            ->where('id_peserta_magang', $peserta->id)
            ->value('diterapkan_pada');

        $this->artisan('siamag:apply-scheduled-changes')->assertExitCode(0);

        $this->assertSame($notificationCount, Notifikasi::count());
        $this->assertSame(
            $appliedAt->toISOString(),
            RiwayatUnitPeserta::query()
                ->where('id_peserta_magang', $peserta->id)
                ->value('diterapkan_pada')
                ->toISOString(),
        );
        $this->assertDatabaseCount('riwayat_unit_peserta', 1);
    }

    public function test_admin_participant_list_applies_due_moves_before_filtering_by_unit(): void
    {
        $this->travelTo('2026-11-16 12:00:00');
        $admin = $this->createUser('admin-due-list', 'admin');
        [$unitAsal] = $this->createUnitWithPembimbing('unit-due-list-asal');
        [$unitTujuan] = $this->createUnitWithPembimbing('unit-due-list-tujuan');
        $peserta = $this->createPeserta($unitAsal, 'peserta-due-list');

        $this->actingAs($admin, 'sanctum')
            ->postJson("/backend-api/admin/peserta-magang/{$peserta->id}/pindah-unit", [
                'id_unit_kerja_tujuan' => $unitTujuan->id,
                'tanggal_efektif' => '2026-11-17',
                'alasan' => 'Perpindahan terjadwal.',
            ])
            ->assertCreated()
            ->assertJsonPath('riwayat.status', 'scheduled');

        $this->travelTo('2026-11-16 17:01:00');
        $this->getJson("/backend-api/admin/peserta-magang?id_unit_kerja={$unitTujuan->id}")
            ->assertOk()
            ->assertJsonCount(1, 'data.data')
            ->assertJsonPath('data.data.0.id', $peserta->id)
            ->assertJsonPath('data.data.0.id_unit_kerja', $unitTujuan->id);

        $this->assertDatabaseHas('riwayat_unit_peserta', [
            'id_peserta_magang' => $peserta->id,
            'status' => 'applied',
        ]);
    }

    public function test_admin_participant_detail_applies_a_due_move_before_returning_current_unit(): void
    {
        $this->travelTo('2026-11-16 12:00:00');
        $admin = $this->createUser('admin-due-detail', 'admin');
        [$unitAsal] = $this->createUnitWithPembimbing('unit-due-detail-asal');
        [$unitTujuan] = $this->createUnitWithPembimbing('unit-due-detail-tujuan');
        $peserta = $this->createPeserta($unitAsal, 'peserta-due-detail');

        $this->actingAs($admin, 'sanctum')
            ->postJson("/backend-api/admin/peserta-magang/{$peserta->id}/pindah-unit", [
                'id_unit_kerja_tujuan' => $unitTujuan->id,
                'tanggal_efektif' => '2026-11-17',
                'alasan' => 'Perpindahan terjadwal.',
            ])
            ->assertCreated();

        $this->travelTo('2026-11-16 17:01:00');
        $this->getJson("/backend-api/admin/peserta-magang/{$peserta->id}")
            ->assertOk()
            ->assertJsonPath('data.id_unit_kerja', $unitTujuan->id);

        $this->assertSame($unitTujuan->id, $peserta->fresh()->id_unit_kerja);
        $this->assertDatabaseHas('riwayat_unit_peserta', [
            'id_peserta_magang' => $peserta->id,
            'status' => 'applied',
        ]);
    }

    public function test_new_transfer_uses_the_current_unit_after_applying_an_overdue_transfer(): void
    {
        $this->travelTo('2026-11-16 12:00:00');
        $admin = $this->createUser('admin-sequential-moves', 'admin');
        [$unitAsal] = $this->createUnitWithPembimbing('unit-sequential-asal');
        [$unitTengah] = $this->createUnitWithPembimbing('unit-sequential-middle');
        [$unitTujuan] = $this->createUnitWithPembimbing('unit-sequential-target');
        $peserta = $this->createPeserta($unitAsal, 'peserta-sequential-moves');

        $this->actingAs($admin, 'sanctum')
            ->postJson("/backend-api/admin/peserta-magang/{$peserta->id}/pindah-unit", [
                'id_unit_kerja_tujuan' => $unitTengah->id,
                'tanggal_efektif' => '2026-11-17',
                'alasan' => 'Perpindahan pertama.',
            ])
            ->assertCreated();

        $this->travelTo('2026-11-16 17:01:00');
        $this->postJson("/backend-api/admin/peserta-magang/{$peserta->id}/pindah-unit", [
            'id_unit_kerja_tujuan' => $unitTujuan->id,
            'tanggal_efektif' => '2026-11-18',
            'alasan' => 'Perpindahan lanjutan.',
        ])
            ->assertCreated()
            ->assertJsonPath('data.id_unit_kerja', $unitTengah->id)
            ->assertJsonPath('riwayat.id_unit_kerja_asal', $unitTengah->id)
            ->assertJsonPath('riwayat.status', 'scheduled');

        $this->assertSame($unitTengah->id, $peserta->fresh()->id_unit_kerja);
        $this->assertDatabaseHas('riwayat_unit_peserta', [
            'id_peserta_magang' => $peserta->id,
            'id_unit_kerja_tujuan' => $unitTengah->id,
            'status' => 'applied',
        ]);
        $this->assertDatabaseHas('riwayat_unit_peserta', [
            'id_peserta_magang' => $peserta->id,
            'id_unit_kerja_asal' => $unitTengah->id,
            'id_unit_kerja_tujuan' => $unitTujuan->id,
            'status' => 'scheduled',
        ]);
    }

    public function test_unit_reconciliation_ignores_future_and_cancelled_moves_and_is_idempotent(): void
    {
        $this->travelTo('2026-11-16 16:59:00');
        $admin = $this->createUser('admin-unit-reconcile', 'admin');
        [$unitAsal] = $this->createUnitWithPembimbing('unit-reconcile-asal');
        [$unitTujuan] = $this->createUnitWithPembimbing('unit-reconcile-tujuan');
        $pesertaTerjadwal = $this->createPeserta($unitAsal, 'peserta-move-scheduled');
        $pesertaDibatalkan = $this->createPeserta($unitAsal, 'peserta-move-cancelled');

        foreach ([$pesertaTerjadwal, $pesertaDibatalkan] as $peserta) {
            $this->actingAs($admin, 'sanctum')
                ->postJson("/backend-api/admin/peserta-magang/{$peserta->id}/pindah-unit", [
                    'id_unit_kerja_tujuan' => $unitTujuan->id,
                    'tanggal_efektif' => '2026-11-17',
                    'alasan' => 'Perpindahan terjadwal.',
                ])
                ->assertCreated();
        }

        $riwayatDibatalkan = RiwayatUnitPeserta::query()
            ->where('id_peserta_magang', $pesertaDibatalkan->id)
            ->firstOrFail();
        $this->postJson(
            "/backend-api/admin/peserta-magang/{$pesertaDibatalkan->id}/riwayat-unit/{$riwayatDibatalkan->id}/cancel"
        )->assertOk();

        $perpindahanService = app(PerpindahanUnitService::class);
        $this->assertSame(0, $perpindahanService->applyDueForUnit($unitAsal->id));
        $this->assertSame($unitAsal->id, $pesertaTerjadwal->fresh()->id_unit_kerja);

        $this->travelTo('2026-11-16 17:00:00');
        $this->assertSame(1, $perpindahanService->applyDueForUnit($unitAsal->id));
        $this->assertSame(0, $perpindahanService->applyDueForUnit($unitAsal->id));

        $this->assertSame($unitTujuan->id, $pesertaTerjadwal->fresh()->id_unit_kerja);
        $this->assertSame($unitAsal->id, $pesertaDibatalkan->fresh()->id_unit_kerja);
        $this->assertDatabaseHas('riwayat_unit_peserta', [
            'id' => $riwayatDibatalkan->id,
            'status' => 'cancelled',
        ]);
        $this->assertDatabaseCount('riwayat_unit_peserta', 2);
    }

    public function test_regular_participant_edit_cannot_change_unit(): void
    {
        $admin = $this->createUser('admin-regular-edit', 'admin');
        [$unitAsal] = $this->createUnitWithPembimbing('unit-edit-asal');
        [$unitTujuan] = $this->createUnitWithPembimbing('unit-edit-tujuan');
        $peserta = $this->createPeserta($unitAsal, 'peserta-regular-edit');

        $this->actingAs($admin, 'sanctum')
            ->putJson("/backend-api/admin/peserta-magang/{$peserta->id}", [
                'id_unit_kerja' => $unitTujuan->id,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('id_unit_kerja');

        $this->assertSame($unitAsal->id, $peserta->fresh()->id_unit_kerja);
        $this->assertDatabaseCount('riwayat_unit_peserta', 0);
    }

    public function test_notification_failure_rolls_back_the_unit_change_and_history(): void
    {
        $this->travelTo('2026-11-16 12:00:00');
        $admin = $this->createUser('admin-rollback', 'admin');
        [$unitAsal] = $this->createUnitWithPembimbing('unit-rollback-asal');
        [$unitTujuan] = $this->createUnitWithPembimbing('unit-rollback-tujuan');
        $peserta = $this->createPeserta($unitAsal, 'peserta-rollback');
        $event = 'eloquent.creating: '.Notifikasi::class;

        Event::listen($event, static function (Notifikasi $notifikasi): void {
            throw new RuntimeException('Simulated notification persistence failure.');
        });

        try {
            $this->actingAs($admin, 'sanctum')
                ->postJson("/backend-api/admin/peserta-magang/{$peserta->id}/pindah-unit", [
                    'id_unit_kerja_tujuan' => $unitTujuan->id,
                    'tanggal_efektif' => '2026-11-16',
                    'alasan' => 'Perpindahan unit.',
                ])
                ->assertInternalServerError();
        } finally {
            Event::forget($event);
        }

        $this->assertSame($unitAsal->id, $peserta->fresh()->id_unit_kerja);
        $this->assertDatabaseCount('riwayat_unit_peserta', 0);
        $this->assertDatabaseCount('notifikasi', 0);
        $this->assertDatabaseMissing('log_aktivitas', [
            'aksi' => 'PERPINDAHAN_UNIT_PESERTA',
        ]);
    }

    private function createUser(string $username, string $role): Pengguna
    {
        return Pengguna::create([
            'username' => $username,
            'nama_lengkap' => $username,
            'password' => 'password',
            'role' => $role,
            'status' => 'aktif',
        ]);
    }

    /**
     * @return array{0: UnitKerja, 1: Pembimbing, 2: Pengguna}
     */
    private function createUnitWithPembimbing(string $kodeUnit): array
    {
        $unitKerja = UnitKerja::create([
            'kode_unit' => strtoupper($kodeUnit),
            'nama_unit' => strtoupper($kodeUnit),
            'tipe' => 'unit',
            'status' => 'aktif',
        ]);
        $pengguna = $this->createUser('pembimbing-'.$kodeUnit, 'pembimbing');
        $pembimbing = Pembimbing::create([
            'id_pengguna' => $pengguna->id,
            'id_unit_kerja' => $unitKerja->id,
            'nip' => 'NIP-'.$kodeUnit,
            'jabatan' => 'Pembimbing Lapangan',
            'status_pembimbing' => 'aktif',
        ]);
        $unitKerja->update(['id_pembimbing' => $pembimbing->id]);

        return [$unitKerja, $pembimbing, $pengguna];
    }

    private function createPeserta(UnitKerja $unitKerja, string $username): PesertaMagang
    {
        $pengguna = $this->createUser($username, 'peserta_magang');

        return PesertaMagang::create([
            'id_pengguna' => $pengguna->id,
            'id_unit_kerja' => $unitKerja->id,
            'jenis_peserta' => 'siswa',
            'prodi_jurusan' => 'Teknik Kendaraan',
            'asal_sekolah_kampus' => 'SMK Contoh',
            'kelas_semester' => 'XII',
            'status_peserta' => 'aktif',
            'tanggal_mulai' => '2026-01-01',
            'tanggal_selesai' => '2026-12-31',
            'status_dokumen' => 'pending',
        ]);
    }
}
