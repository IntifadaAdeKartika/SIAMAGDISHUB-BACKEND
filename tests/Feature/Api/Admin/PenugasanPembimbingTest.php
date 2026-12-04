<?php

namespace Tests\Feature\Api\Admin;

use App\Models\Logbook;
use App\Models\Pembimbing;
use App\Models\Pengguna;
use App\Models\PesertaMagang;
use App\Models\RiwayatPenugasanPembimbing;
use App\Models\UnitKerja;
use App\Services\PenugasanPembimbingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PenugasanPembimbingTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_can_schedule_and_apply_a_supervisor_replacement(): void
    {
        $this->travelTo('2026-11-15 12:00:00');
        $admin = $this->createUser('admin-penugasan', 'admin');
        [$unit, $pembimbingLama] = $this->createCurrentSupervisor('unit-penugasan');
        [$pembimbingBaru, $penggunaBaru] = $this->createAvailableSupervisor('pembimbing-tujuan');

        $this->actingAs($admin, 'sanctum')
            ->postJson("/backend-api/admin/unit-kerja/{$unit->id}/ganti-pembimbing", [
                'id_pembimbing_tujuan' => $pembimbingBaru->id,
                'tanggal_efektif' => '2026-11-16',
                'alasan' => 'Pergantian penugasan terjadwal.',
            ])
            ->assertCreated()
            ->assertJsonPath('data.status', 'scheduled')
            ->assertJsonPath('data.menggantikan_id', RiwayatPenugasanPembimbing::query()
                ->where('id_unit_kerja', $unit->id)
                ->where('id_pembimbing', $pembimbingLama->id)
                ->value('id'));

        $this->assertSame($pembimbingLama->id, $unit->fresh()->id_pembimbing);
        $this->assertNull($pembimbingBaru->fresh()->id_unit_kerja);
        $this->assertDatabaseHas('notifikasi', [
            'id_pengguna' => $penggunaBaru->id,
            'judul' => 'Jadwal Pergantian Pembimbing',
        ]);

        $this->travelTo('2026-11-16 12:00:00');
        $this->artisan('siamag:apply-scheduled-changes')->assertExitCode(0);

        $this->assertSame($pembimbingBaru->id, $unit->fresh()->id_pembimbing);
        $this->assertNull($pembimbingLama->fresh()->id_unit_kerja);
        $this->assertSame($unit->id, $pembimbingBaru->fresh()->id_unit_kerja);
        $this->assertDatabaseHas('riwayat_penugasan_pembimbing', [
            'id_unit_kerja' => $unit->id,
            'id_pembimbing' => $pembimbingLama->id,
            'status' => 'completed',
            'tanggal_selesai_tugas' => '2026-11-15 00:00:00',
        ]);
        $this->assertDatabaseHas('riwayat_penugasan_pembimbing', [
            'id_unit_kerja' => $unit->id,
            'id_pembimbing' => $pembimbingBaru->id,
            'status' => 'active',
            'tanggal_mulai_tugas' => '2026-11-16 00:00:00',
        ]);
        $this->assertDatabaseHas('notifikasi', [
            'id_pengguna' => $penggunaBaru->id,
            'judul' => 'Pergantian Pembimbing',
        ]);
    }

    public function test_scheduler_activates_a_future_initial_supervisor_assignment(): void
    {
        $this->travelTo('2026-11-15 12:00:00');
        $unit = UnitKerja::create([
            'kode_unit' => 'UNIT-AWAL',
            'nama_unit' => 'UNIT-AWAL',
            'tipe' => 'unit',
            'status' => 'aktif',
        ]);
        [$pembimbing, $pengguna] = $this->createAvailableSupervisor('pembimbing-awal');
        $assignment = app(PenugasanPembimbingService::class)->assignInitial(
            $unit,
            $pembimbing,
            ['tanggal_mulai_tugas' => '2026-11-16'],
        );

        $this->assertSame('scheduled', $assignment->status);
        $this->assertNull($unit->fresh()->id_pembimbing);
        $this->assertDatabaseHas('notifikasi', [
            'id_pengguna' => $pengguna->id,
            'judul' => 'Jadwal Penugasan Pembimbing',
        ]);

        $this->travelTo('2026-11-16 12:00:00');
        $this->artisan('siamag:apply-scheduled-changes')->assertExitCode(0);

        $this->assertSame($pembimbing->id, $unit->fresh()->id_pembimbing);
        $this->assertSame($unit->id, $pembimbing->fresh()->id_unit_kerja);
        $this->assertDatabaseHas('riwayat_penugasan_pembimbing', [
            'id' => $assignment->id,
            'status' => 'active',
        ]);
    }

    public function test_due_supervisor_replacement_is_reconciled_on_supervisor_request_if_scheduler_is_late(): void
    {
        $this->travelTo('2026-11-15 12:00:00');
        $admin = $this->createUser('admin-late-supervisor-trigger', 'admin');
        $unit = UnitKerja::create([
            'kode_unit' => 'UNIT-LATE-SUPERVISOR-TRIGGER',
            'nama_unit' => 'UNIT-LATE-SUPERVISOR-TRIGGER',
            'tipe' => 'unit',
            'status' => 'aktif',
        ]);
        [$pembimbingLama] = $this->createAvailableSupervisor('supervisor-late-trigger-old');
        [$pembimbingBaru, $penggunaBaru] = $this->createAvailableSupervisor('supervisor-late-trigger-new');
        $assignmentService = app(PenugasanPembimbingService::class);
        $assignmentService->assignInitial($unit, $pembimbingLama, [
            'tanggal_mulai_tugas' => '2026-11-15',
            'alasan' => 'Penugasan awal.',
        ], $admin);

        $this->actingAs($admin, 'sanctum')
            ->postJson("/backend-api/admin/unit-kerja/{$unit->id}/ganti-pembimbing", [
                'id_pembimbing_tujuan' => $pembimbingBaru->id,
                'tanggal_efektif' => '2026-11-16',
                'alasan' => 'Pergantian terjadwal.',
            ])
            ->assertCreated()
            ->assertJsonPath('data.status', 'scheduled');

        $this->assertSame($pembimbingLama->id, $unit->fresh()->id_pembimbing);
        $this->travelTo('2026-11-16 12:00:00');

        $this->actingAs($penggunaBaru, 'sanctum')
            ->getJson('/backend-api/pembimbing/pekerjaan-menunggu-ambil-alih')
            ->assertOk();

        $this->assertSame($pembimbingBaru->id, $unit->fresh()->id_pembimbing);
        $this->assertNull($pembimbingLama->fresh()->id_unit_kerja);
        $this->assertDatabaseHas('riwayat_penugasan_pembimbing', [
            'id_unit_kerja' => $unit->id,
            'id_pembimbing' => $pembimbingBaru->id,
            'status' => 'active',
        ]);
    }

    public function test_current_supervisor_can_formally_take_over_a_pending_historical_logbook(): void
    {
        $this->travelTo('2026-11-15 12:00:00');
        [$unit, $pembimbingLama, $penggunaLama] = $this->createCurrentSupervisor('unit-takeover');
        [$pembimbingBaru, $penggunaBaru] = $this->createAvailableSupervisor('pembimbing-takeover');
        $logbookOldOwner = $this->createPendingLogbook($unit, 'peserta-pemilik-lama');
        $logbookTakeover = $this->createPendingLogbook($unit, 'peserta-ambil-alih');
        $admin = $this->createUser('admin-takeover', 'admin');

        $this->travelTo('2026-11-16 12:00:00');
        $this->actingAs($admin, 'sanctum')
            ->postJson("/backend-api/admin/unit-kerja/{$unit->id}/ganti-pembimbing", [
                'id_pembimbing_tujuan' => $pembimbingBaru->id,
                'tanggal_efektif' => '2026-11-16',
                'alasan' => 'Pergantian Pembimbing.',
            ])
            ->assertCreated()
            ->assertJsonPath('data.status', 'active');

        $this->actingAs($penggunaLama, 'sanctum')
            ->putJson("/backend-api/koreksi-logbook/{$logbookOldOwner->id}", [
                'status_verifikasi' => 'approved',
            ])
            ->assertOk();

        $this->actingAs($penggunaBaru, 'sanctum')
            ->getJson('/backend-api/pembimbing/pekerjaan-menunggu-ambil-alih')
            ->assertOk()
            ->assertJsonPath('data.logbook.0.id', $logbookTakeover->id)
            ->assertJsonCount(1, 'data.logbook');

        $this->postJson("/backend-api/pembimbing/ambil-alih/logbook/{$logbookTakeover->id}")
            ->assertCreated()
            ->assertJsonPath('data.id_pembimbing_asal', $pembimbingLama->id)
            ->assertJsonPath('data.id_pembimbing_tujuan', $pembimbingBaru->id);

        $this->actingAs($penggunaLama, 'sanctum')
            ->putJson("/backend-api/koreksi-logbook/{$logbookTakeover->id}", [
                'status_verifikasi' => 'approved',
            ])
            ->assertNotFound();

        $this->actingAs($penggunaBaru, 'sanctum');
        $this->putJson("/backend-api/koreksi-logbook/{$logbookTakeover->id}", [
            'status_verifikasi' => 'approved',
        ])->assertOk();

        $this->assertDatabaseHas('pengambilalihan_pekerjaan_pembimbing', [
            'jenis_record' => 'logbook',
            'id_record' => $logbookTakeover->id,
            'id_unit_kerja' => $unit->id,
            'id_pembimbing_asal' => $pembimbingLama->id,
            'id_pembimbing_tujuan' => $pembimbingBaru->id,
            'diambil_oleh' => $penggunaBaru->id,
        ]);
        $this->assertSame('approved', $logbookOldOwner->fresh()->status_verifikasi);
        $this->assertSame($pembimbingLama->id, $logbookOldOwner->fresh()->diverifikasi_oleh);
        $this->assertSame('approved', $logbookTakeover->fresh()->status_verifikasi);
        $this->assertSame($pembimbingBaru->id, $logbookTakeover->fresh()->diverifikasi_oleh);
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
    private function createCurrentSupervisor(string $code): array
    {
        $unit = UnitKerja::create([
            'kode_unit' => strtoupper($code),
            'nama_unit' => strtoupper($code),
            'tipe' => 'unit',
            'status' => 'aktif',
        ]);
        $user = $this->createUser('pembimbing-lama-'.$code, 'pembimbing');
        $pembimbing = Pembimbing::create([
            'id_pengguna' => $user->id,
            'id_unit_kerja' => $unit->id,
            'nip' => 'NIP-'.$code,
            'jabatan' => 'Pembimbing Lapangan',
            'status_pembimbing' => 'aktif',
        ]);
        $unit->update(['id_pembimbing' => $pembimbing->id]);

        return [$unit, $pembimbing, $user];
    }

    private function createPendingLogbook(UnitKerja $unit, string $username): Logbook
    {
        $pesertaUser = $this->createUser($username, 'peserta_magang');
        $peserta = PesertaMagang::create([
            'id_pengguna' => $pesertaUser->id,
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

        return Logbook::create([
            'id_peserta_magang' => $peserta->id,
            'id_unit_kerja' => $unit->id,
            'tanggal' => '2026-11-15',
            'jam_mulai' => '08:00:00',
            'jam_selesai' => '09:00:00',
            'kegiatan' => 'Pekerjaan pending dari penugasan sebelumnya.',
            'status_verifikasi' => 'pending',
            'is_draft' => false,
        ]);
    }

    /**
     * @return array{0: Pembimbing, 1: Pengguna}
     */
    private function createAvailableSupervisor(string $username): array
    {
        $user = $this->createUser($username, 'pembimbing');
        $pembimbing = Pembimbing::create([
            'id_pengguna' => $user->id,
            'id_unit_kerja' => null,
            'nip' => 'NIP-'.$username,
            'jabatan' => 'Pembimbing Lapangan',
            'status_pembimbing' => 'aktif',
        ]);

        return [$pembimbing, $user];
    }
}
