<?php

namespace Tests\Feature\Api\Peserta;

use App\Models\Absensi;
use App\Models\Logbook;
use App\Models\Pengguna;
use App\Models\PesertaMagang;
use App\Models\RiwayatUnitPeserta;
use App\Models\UnitKerja;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ParticipantDashboardDataTest extends TestCase
{
    use RefreshDatabase;

    public function test_new_check_in_appears_in_today_status_and_attendance_history(): void
    {
        Storage::fake('public');
        config(['siamag.storage_disk' => 'public']);
        $this->travelTo('2026-11-13 08:00:00');
        $peserta = $this->createPeserta('peserta-checkin');

        $selfie = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+/l2cAAAAASUVORK5CYII=';

        $this->actingAs($peserta->pengguna, 'sanctum')
            ->postJson('/backend-api/check-in', [
                'latitude' => -7.867828,
                'longitude' => 111.462034,
                'foto_selfie' => $selfie,
            ])
            ->assertCreated()
            ->assertJsonPath('data.status', 'masuk');

        $absensi = Absensi::firstOrFail();
        $this->assertSame($peserta->id_unit_kerja, $absensi->id_unit_kerja);

        $todayResponse = $this->getJson('/backend-api/absensi/today')
            ->assertOk()
            ->assertJsonPath('data.has_checked_in', true)
            ->assertJsonPath('data.check_in.id', $absensi->id);
        $this->getJson('/backend-api/riwayat')
            ->assertOk()
            ->assertJsonPath('data.riwayat_absensi.0.id', $absensi->id);

        $this->postJson('/backend-api/check-in', [
            'latitude' => -7.867828,
            'longitude' => 111.462034,
            'foto_selfie' => 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+/l2cAAAAASUVORK5CYII=',
        ])
            ->assertUnprocessable()
            ->assertJsonPath('success', false)
            ->assertJsonPath('message', 'Anda sudah melakukan check-in untuk hari ini.');

        $this->assertDatabaseCount('absensi', 1);
        $this->assertSame($selfie, $absensi->foto_selfie);

        $selfieUrl = $todayResponse->json('data.check_in.foto_selfie_url');
        $this->assertIsString($selfieUrl);
        $this->assertStringNotContainsString('base64', $selfieUrl);

        $urlParts = parse_url($selfieUrl);
        $mediaPath = ($urlParts['path'] ?? '').'?'.($urlParts['query'] ?? '');
        $mediaResponse = $this->get($mediaPath)
            ->assertOk()
            ->assertHeader('Content-Type', 'image/png');

        $this->assertSame(
            base64_decode(substr($selfie, strlen('data:image/png;base64,'))),
            $mediaResponse->streamedContent(),
        );
    }

    public function test_check_in_and_check_out_follow_the_jakarta_day_at_midnight_boundaries(): void
    {
        Storage::fake('public');
        config(['siamag.storage_disk' => 'public']);
        $peserta = $this->createPeserta('peserta-wib-boundaries');
        $payload = [
            'latitude' => -7.867828,
            'longitude' => 111.462034,
            'foto_selfie' => 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+/l2cAAAAASUVORK5CYII=',
        ];

        $this->travelTo('2026-11-30 16:59:00');
        $this->actingAs($peserta->pengguna, 'sanctum')
            ->postJson('/backend-api/check-in', $payload)
            ->assertCreated();
        $this->postJson('/backend-api/check-in', $payload)->assertUnprocessable();
        $this->getJson('/backend-api/absensi/today')
            ->assertOk()
            ->assertJsonPath('data.has_checked_in', true)
            ->assertJsonPath('data.has_checked_out', false);

        $this->travelTo('2026-11-30 17:00:00');
        $this->getJson('/backend-api/absensi/today')
            ->assertOk()
            ->assertJsonPath('data.has_checked_in', false);
        $this->postJson('/backend-api/check-in', $payload)->assertCreated();

        $this->travelTo('2026-11-30 17:01:00');
        $this->postJson('/backend-api/check-in', $payload)->assertUnprocessable();
        $this->postJson('/backend-api/check-out', $payload)->assertCreated();
        $this->getJson('/backend-api/absensi/today')
            ->assertOk()
            ->assertJsonPath('data.has_checked_in', true)
            ->assertJsonPath('data.has_checked_out', true);

        $this->assertDatabaseCount('absensi', 3);
    }

    public function test_check_out_keeps_the_check_in_unit_snapshot_after_participant_transfer(): void
    {
        Storage::fake('public');
        config(['siamag.storage_disk' => 'public']);
        $this->travelTo('2026-11-13 08:00:00');
        $peserta = $this->createPeserta('peserta-checkout-transfer');
        $unitAsalId = $peserta->id_unit_kerja;
        $unitTujuan = UnitKerja::create([
            'kode_unit' => 'UNIT-CHECKOUT-DESTINATION',
            'nama_unit' => 'UNIT-CHECKOUT-DESTINATION',
            'tipe' => 'unit',
            'status' => 'aktif',
        ]);
        Absensi::create([
            'id_peserta_magang' => $peserta->id,
            'id_unit_kerja' => $unitAsalId,
            'tanggal_jam' => now()->subMinutes(10),
            'foto_selfie' => 'absensi/check-in.jpg',
            'latitude' => -7.867828,
            'longitude' => 111.462034,
            'status' => 'masuk',
            'status_verifikasi' => 'pending',
        ]);
        $peserta->update(['id_unit_kerja' => $unitTujuan->id]);

        $this->actingAs($peserta->pengguna, 'sanctum')
            ->postJson('/backend-api/check-out', [
                'latitude' => -7.867828,
                'longitude' => 111.462034,
                'foto_selfie' => 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+/l2cAAAAASUVORK5CYII=',
            ])
            ->assertCreated();

        $this->assertDatabaseHas('absensi', [
            'id_peserta_magang' => $peserta->id,
            'id_unit_kerja' => $unitAsalId,
            'status' => 'keluar',
        ]);
    }

    public function test_check_in_applies_a_due_transfer_before_saving_the_unit_snapshot(): void
    {
        Storage::fake('public');
        config(['siamag.storage_disk' => 'public']);
        $this->travelTo('2026-11-16 12:00:00');
        $peserta = $this->createPeserta('peserta-late-scheduler');
        $unitAsalId = $peserta->id_unit_kerja;
        $unitTujuan = UnitKerja::create([
            'kode_unit' => 'UNIT-LATE-SCHEDULER-DESTINATION',
            'nama_unit' => 'UNIT-LATE-SCHEDULER-DESTINATION',
            'tipe' => 'unit',
            'status' => 'aktif',
        ]);
        $admin = Pengguna::create([
            'username' => 'admin-late-scheduler',
            'nama_lengkap' => 'Admin Late Scheduler',
            'password' => 'password',
            'role' => 'admin',
            'status' => 'aktif',
        ]);

        $this->actingAs($admin, 'sanctum')
            ->postJson("/backend-api/admin/peserta-magang/{$peserta->id}/pindah-unit", [
                'id_unit_kerja_tujuan' => $unitTujuan->id,
                'tanggal_efektif' => '2026-11-17',
                'alasan' => 'Jadwal perpindahan.',
            ])
            ->assertCreated()
            ->assertJsonPath('riwayat.status', 'scheduled');

        $this->assertSame($unitAsalId, $peserta->fresh()->id_unit_kerja);
        $this->travelTo('2026-11-16 17:00:00');

        $this->actingAs($peserta->pengguna, 'sanctum')
            ->postJson('/backend-api/check-in', [
                'latitude' => -7.867828,
                'longitude' => 111.462034,
                'foto_selfie' => 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+/l2cAAAAASUVORK5CYII=',
            ])
            ->assertCreated();

        $absensi = Absensi::firstOrFail();
        $this->assertSame($unitTujuan->id, $peserta->fresh()->id_unit_kerja);
        $this->assertSame($unitTujuan->id, $absensi->id_unit_kerja);
        $this->assertSame(
            'applied',
            RiwayatUnitPeserta::query()->where('id_peserta_magang', $peserta->id)->value('status'),
        );
    }

    public function test_participant_profile_read_applies_a_due_transfer_before_returning_current_unit(): void
    {
        $this->travelTo('2026-11-16 12:00:00');
        $peserta = $this->createPeserta('peserta-profile-due-transfer');
        $unitTujuan = UnitKerja::create([
            'kode_unit' => 'UNIT-PROFILE-DUE-TARGET',
            'nama_unit' => 'UNIT-PROFILE-DUE-TARGET',
            'tipe' => 'unit',
            'status' => 'aktif',
        ]);
        $admin = Pengguna::create([
            'username' => 'admin-profile-due-transfer',
            'nama_lengkap' => 'Admin Profile Due Transfer',
            'password' => 'password',
            'role' => 'admin',
            'status' => 'aktif',
        ]);

        $this->actingAs($admin, 'sanctum')
            ->postJson("/backend-api/admin/peserta-magang/{$peserta->id}/pindah-unit", [
                'id_unit_kerja_tujuan' => $unitTujuan->id,
                'tanggal_efektif' => '2026-11-17',
                'alasan' => 'Perpindahan terjadwal.',
            ])
            ->assertCreated();

        $this->travelTo('2026-11-16 17:00:00');
        $this->actingAs($peserta->pengguna, 'sanctum')
            ->getJson('/backend-api/me')
            ->assertOk()
            ->assertJsonPath('data.peserta_magang.id_unit_kerja', $unitTujuan->id);

        $this->assertSame($unitTujuan->id, $peserta->fresh()->id_unit_kerja);
    }

    public function test_logbook_store_applies_a_due_transfer_before_saving_its_unit_snapshot(): void
    {
        $this->travelTo('2026-11-16 12:00:00');
        $peserta = $this->createPeserta('peserta-logbook-due-transfer');
        $unitAsalId = $peserta->id_unit_kerja;
        $logbookHistoris = Logbook::create([
            'id_peserta_magang' => $peserta->id,
            'id_unit_kerja' => $unitAsalId,
            'tanggal' => '2026-11-16',
            'jam_mulai' => '08:00:00',
            'jam_selesai' => '09:00:00',
            'kegiatan' => 'Catatan sebelum perpindahan.',
        ]);
        $unitTujuan = UnitKerja::create([
            'kode_unit' => 'UNIT-LOGBOOK-DUE-DESTINATION',
            'nama_unit' => 'UNIT-LOGBOOK-DUE-DESTINATION',
            'tipe' => 'unit',
            'status' => 'aktif',
        ]);
        $admin = Pengguna::create([
            'username' => 'admin-logbook-due-transfer',
            'nama_lengkap' => 'Admin Logbook Due Transfer',
            'password' => 'password',
            'role' => 'admin',
            'status' => 'aktif',
        ]);

        $this->actingAs($admin, 'sanctum')
            ->postJson("/backend-api/admin/peserta-magang/{$peserta->id}/pindah-unit", [
                'id_unit_kerja_tujuan' => $unitTujuan->id,
                'tanggal_efektif' => '2026-11-17',
                'alasan' => 'Perpindahan terjadwal.',
            ])
            ->assertCreated();

        $this->travelTo('2026-11-17 08:00:00');
        $absensi = Absensi::create([
            'id_peserta_magang' => $peserta->id,
            'id_unit_kerja' => $unitTujuan->id,
            'tanggal_jam' => now(),
            'foto_selfie' => 'absensi/selfie.jpg',
            'latitude' => -7.867828,
            'longitude' => 111.462034,
            'status' => 'masuk',
            'status_verifikasi' => 'approved',
            'diverifikasi_pada' => now(),
        ]);

        $this->actingAs($peserta->pengguna, 'sanctum')
            ->postJson('/backend-api/logbook', [
                'id_absensi' => $absensi->id,
                'tanggal' => '2026-11-17',
                'jam_mulai' => '08:00',
                'jam_selesai' => '09:00',
                'kegiatan' => 'Catatan setelah perpindahan.',
            ])
            ->assertCreated()
            ->assertJsonPath('data.id_unit_kerja', $unitTujuan->id);

        $this->assertSame($unitTujuan->id, $peserta->fresh()->id_unit_kerja);
        $this->assertDatabaseHas('logbook', [
            'id' => $logbookHistoris->id,
            'id_unit_kerja' => $unitAsalId,
        ]);
        $this->assertDatabaseHas('riwayat_unit_peserta', [
            'id_peserta_magang' => $peserta->id,
            'status' => 'applied',
        ]);
    }

    public function test_new_and_updated_logbook_appears_in_participant_logbook_list(): void
    {
        $this->travelTo('2026-11-13 08:00:00');
        $peserta = $this->createPeserta('peserta-logbook');
        $absensi = Absensi::create([
            'id_peserta_magang' => $peserta->id,
            'id_unit_kerja' => $peserta->id_unit_kerja,
            'tanggal_jam' => now(),
            'foto_selfie' => 'absensi/selfie.jpg',
            'latitude' => -7.867828,
            'longitude' => 111.462034,
            'status' => 'masuk',
            'status_verifikasi' => 'approved',
            'diverifikasi_pada' => now(),
        ]);

        $this->actingAs($peserta->pengguna, 'sanctum')
            ->postJson('/backend-api/logbook', [
                'id_absensi' => $absensi->id,
                'tanggal' => '2026-11-13',
                'jam_mulai' => '08:00',
                'jam_selesai' => '09:00',
                'kegiatan' => 'Mengerjakan laporan operasional',
            ])
            ->assertCreated()
            ->assertJsonPath('data.kegiatan', 'Mengerjakan laporan operasional')
            ->assertJsonPath('data.is_draft', false);

        $logbook = Logbook::firstOrFail();
        $this->assertSame($peserta->id_unit_kerja, $logbook->id_unit_kerja);

        $this->putJson("/backend-api/logbook/{$logbook->id}", [
            'kegiatan' => 'Memperbarui laporan operasional',
        ])->assertOk()
            ->assertJsonPath('data.kegiatan', 'Memperbarui laporan operasional');

        $this->getJson('/backend-api/logbook')
            ->assertOk()
            ->assertJsonFragment([
                'id' => $logbook->id,
                'kegiatan' => 'Memperbarui laporan operasional',
            ]);
    }

    public function test_rejected_attendance_history_includes_the_rejection_reason(): void
    {
        $peserta = $this->createPeserta('peserta-rejected');
        $absensi = Absensi::create([
            'id_peserta_magang' => $peserta->id,
            'id_unit_kerja' => $peserta->id_unit_kerja,
            'tanggal_jam' => '2026-11-12 08:00:00',
            'foto_selfie' => 'absensi/selfie.jpg',
            'latitude' => -7.867828,
            'longitude' => 111.462034,
            'status' => 'masuk',
            'status_verifikasi' => 'rejected',
            'alasan_penolakan' => 'Foto selfie kurang jelas.',
        ]);

        $this->actingAs($peserta->pengguna, 'sanctum')
            ->getJson('/backend-api/riwayat')
            ->assertOk()
            ->assertJsonPath('data.riwayat_absensi.0.id', $absensi->id)
            ->assertJsonPath('data.riwayat_absensi.0.alasan_penolakan', 'Foto selfie kurang jelas.');
    }

    private function createPeserta(string $username): PesertaMagang
    {
        $unitKerja = UnitKerja::create([
            'kode_unit' => strtoupper($username),
            'nama_unit' => strtoupper($username),
            'tipe' => 'unit',
            'status' => 'aktif',
        ]);
        $pengguna = Pengguna::create([
            'username' => $username,
            'nama_lengkap' => $username,
            'password' => 'password',
            'role' => 'peserta_magang',
            'status' => 'aktif',
        ]);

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
