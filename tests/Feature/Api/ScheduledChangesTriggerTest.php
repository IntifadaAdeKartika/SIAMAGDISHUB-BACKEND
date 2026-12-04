<?php

namespace Tests\Feature\Api;

use App\Models\Notifikasi;
use App\Models\Pembimbing;
use App\Models\Pengguna;
use App\Models\PesertaMagang;
use App\Models\RiwayatPenugasanPembimbing;
use App\Models\RiwayatUnitPeserta;
use App\Models\UnitKerja;
use App\Services\PenugasanPembimbingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ScheduledChangesTriggerTest extends TestCase
{
    use RefreshDatabase;

    public function test_trigger_requires_a_configured_strong_secret_and_matching_authorization(): void
    {
        config(['services.vercel.cron_secret' => null]);

        $this->postJson('/backend-api/internal/scheduled-changes')
            ->assertStatus(503)
            ->assertJsonPath('success', false);

        config(['services.vercel.cron_secret' => str_repeat('a', 63)]);

        $this->postJson('/backend-api/internal/scheduled-changes')
            ->assertStatus(503)
            ->assertJsonPath('success', false);

        config(['services.vercel.cron_secret' => str_repeat('g', 64)]);

        $this->postJson('/backend-api/internal/scheduled-changes')
            ->assertStatus(503)
            ->assertJsonPath('success', false);

        $secret = str_repeat('a', 64);
        config(['services.vercel.cron_secret' => $secret]);

        $this->postJson('/backend-api/internal/scheduled-changes')
            ->assertUnauthorized()
            ->assertJsonMissing(['secret' => $secret]);

        $this->withHeader('Authorization', 'Bearer '.str_repeat('b', 64))
            ->postJson('/backend-api/internal/scheduled-changes')
            ->assertUnauthorized()
            ->assertJsonMissing(['secret' => $secret]);
    }

    public function test_valid_trigger_applies_due_changes_and_can_be_repeated_safely(): void
    {
        $this->travelTo('2026-11-16 12:00:00');
        $secret = str_repeat('c', 64);
        config(['services.vercel.cron_secret' => $secret]);

        $admin = $this->createUser('admin-scheduled-trigger', 'admin');
        $sourceUnit = $this->createUnit('UNIT-TRIGGER-SOURCE');
        $destinationUnit = $this->createUnit('UNIT-TRIGGER-DESTINATION');
        $participant = $this->createParticipant($sourceUnit, 'participant-scheduled-trigger');

        $this->actingAs($admin, 'sanctum')
            ->postJson("/backend-api/admin/peserta-magang/{$participant->id}/pindah-unit", [
                'id_unit_kerja_tujuan' => $destinationUnit->id,
                'tanggal_efektif' => '2026-11-17',
                'alasan' => 'Perpindahan terjadwal.',
            ])
            ->assertCreated()
            ->assertJsonPath('riwayat.status', 'scheduled');

        $supervisorUnit = $this->createUnit('UNIT-TRIGGER-SUPERVISOR');
        $oldSupervisor = $this->createAvailableSupervisor('supervisor-trigger-old');
        $newSupervisor = $this->createAvailableSupervisor('supervisor-trigger-new');
        $assignmentService = app(PenugasanPembimbingService::class);
        $assignmentService->assignInitial($supervisorUnit, $oldSupervisor, [
            'tanggal_mulai_tugas' => '2026-11-16',
            'alasan' => 'Penugasan awal.',
        ], $admin);
        $assignmentService->replace($supervisorUnit, $newSupervisor, [
            'tanggal_efektif' => '2026-11-17',
            'alasan' => 'Pergantian terjadwal.',
        ], $admin);

        $this->assertSame($sourceUnit->id, $participant->fresh()->id_unit_kerja);
        $this->assertSame($oldSupervisor->id, $supervisorUnit->fresh()->id_pembimbing);

        $this->travelTo('2026-11-17 12:00:00');
        $this->app['auth']->forgetGuards();
        $trigger = fn () => $this->withHeader('Authorization', 'Bearer '.$secret)
            ->postJson('/backend-api/internal/scheduled-changes');

        $trigger()
            ->assertOk()
            ->assertJsonPath('data.perpindahan_unit_diterapkan', 1)
            ->assertJsonPath('data.penugasan_pembimbing_diterapkan', 1);

        $this->assertSame($destinationUnit->id, $participant->fresh()->id_unit_kerja);
        $this->assertSame($newSupervisor->id, $supervisorUnit->fresh()->id_pembimbing);
        $this->assertDatabaseHas('riwayat_unit_peserta', [
            'id_peserta_magang' => $participant->id,
            'status' => 'applied',
        ]);
        $this->assertDatabaseHas('riwayat_penugasan_pembimbing', [
            'id_unit_kerja' => $supervisorUnit->id,
            'id_pembimbing' => $newSupervisor->id,
            'status' => 'active',
        ]);

        $notificationCount = Notifikasi::count();

        $trigger()
            ->assertOk()
            ->assertJsonPath('data.perpindahan_unit_diterapkan', 0)
            ->assertJsonPath('data.penugasan_pembimbing_diterapkan', 0);

        $this->assertSame($notificationCount, Notifikasi::count());
        $this->assertSame('applied', RiwayatUnitPeserta::query()
            ->where('id_peserta_magang', $participant->id)
            ->value('status'));
        $this->assertSame('active', RiwayatPenugasanPembimbing::query()
            ->where('id_unit_kerja', $supervisorUnit->id)
            ->where('id_pembimbing', $newSupervisor->id)
            ->value('status'));
    }

    public function test_valid_trigger_leaves_future_changes_scheduled(): void
    {
        $this->travelTo('2026-11-16 12:00:00');
        $secret = str_repeat('d', 64);
        config(['services.vercel.cron_secret' => $secret]);

        $admin = $this->createUser('admin-future-trigger', 'admin');
        $sourceUnit = $this->createUnit('UNIT-FUTURE-TRIGGER-SOURCE');
        $destinationUnit = $this->createUnit('UNIT-FUTURE-TRIGGER-DESTINATION');
        $participant = $this->createParticipant($sourceUnit, 'participant-future-trigger');

        $this->actingAs($admin, 'sanctum')
            ->postJson("/backend-api/admin/peserta-magang/{$participant->id}/pindah-unit", [
                'id_unit_kerja_tujuan' => $destinationUnit->id,
                'tanggal_efektif' => '2026-11-17',
                'alasan' => 'Perpindahan terjadwal.',
            ])
            ->assertCreated()
            ->assertJsonPath('riwayat.status', 'scheduled');

        $supervisorUnit = $this->createUnit('UNIT-FUTURE-SUPERVISOR');
        $oldSupervisor = $this->createAvailableSupervisor('supervisor-future-old');
        $newSupervisor = $this->createAvailableSupervisor('supervisor-future-new');
        $assignmentService = app(PenugasanPembimbingService::class);
        $assignmentService->assignInitial($supervisorUnit, $oldSupervisor, [
            'tanggal_mulai_tugas' => '2026-11-16',
            'alasan' => 'Penugasan awal.',
        ], $admin);
        $assignmentService->replace($supervisorUnit, $newSupervisor, [
            'tanggal_efektif' => '2026-11-17',
            'alasan' => 'Pergantian terjadwal.',
        ], $admin);

        $this->withHeader('Authorization', 'Bearer '.$secret)
            ->postJson('/backend-api/internal/scheduled-changes')
            ->assertOk()
            ->assertJsonPath('data.perpindahan_unit_diterapkan', 0)
            ->assertJsonPath('data.penugasan_pembimbing_diterapkan', 0);

        $this->assertSame($sourceUnit->id, $participant->fresh()->id_unit_kerja);
        $this->assertSame('scheduled', RiwayatUnitPeserta::query()
            ->where('id_peserta_magang', $participant->id)
            ->value('status'));
        $this->assertSame($oldSupervisor->id, $supervisorUnit->fresh()->id_pembimbing);
        $this->assertSame('scheduled', RiwayatPenugasanPembimbing::query()
            ->where('id_unit_kerja', $supervisorUnit->id)
            ->where('id_pembimbing', $newSupervisor->id)
            ->value('status'));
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

    private function createUnit(string $code): UnitKerja
    {
        return UnitKerja::create([
            'kode_unit' => $code,
            'nama_unit' => $code,
            'tipe' => 'unit',
            'status' => 'aktif',
        ]);
    }

    private function createParticipant(UnitKerja $unit, string $username): PesertaMagang
    {
        $user = $this->createUser($username, 'peserta_magang');

        return PesertaMagang::create([
            'id_pengguna' => $user->id,
            'id_unit_kerja' => $unit->id,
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

    private function createAvailableSupervisor(string $username): Pembimbing
    {
        $user = $this->createUser($username, 'pembimbing');

        return Pembimbing::create([
            'id_pengguna' => $user->id,
            'id_unit_kerja' => null,
            'nip' => 'NIP-'.$username,
            'jabatan' => 'Pembimbing Lapangan',
            'status_pembimbing' => 'aktif',
        ]);
    }
}
