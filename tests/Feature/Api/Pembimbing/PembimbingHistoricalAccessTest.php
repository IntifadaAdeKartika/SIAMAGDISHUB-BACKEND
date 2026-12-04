<?php

namespace Tests\Feature\Api\Pembimbing;

use App\Models\Absensi;
use App\Models\Logbook;
use App\Models\Pembimbing;
use App\Models\PengajuanIzin;
use App\Models\Pengguna;
use App\Models\PesertaMagang;
use App\Models\UnitKerja;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class PembimbingHistoricalAccessTest extends TestCase
{
    use RefreshDatabase;

    public function test_supervisors_can_only_access_records_owned_by_their_snapshot_unit_after_transfer(): void
    {
        Storage::fake('public');
        config(['siamag.storage_disk' => 'public']);
        $this->travelTo('2026-11-16 12:00:00');

        [$unitAsal, , $userPembimbingAsal] = $this->createUnitWithPembimbing('unit-historis-asal');
        [$unitTujuan, , $userPembimbingTujuan] = $this->createUnitWithPembimbing('unit-historis-tujuan');
        $peserta = $this->createPeserta($unitAsal, 'peserta-historis');
        $absensiAsal = $this->createAbsensi($peserta, $unitAsal, '2026-11-16 12:00:00');
        $logbookAsal = $this->createLogbook($peserta, $unitAsal);
        $izinAsal = $this->createIzin($peserta, $unitAsal);
        $absensiTanpaSnapshot = $this->createAbsensi($peserta, null, '2026-11-16 12:01:00');
        $logbookTanpaSnapshot = $this->createLogbook($peserta, null);
        $izinTanpaSnapshot = $this->createIzin($peserta, null);
        $admin = $this->createUser('admin-historical', 'admin');

        $this->actingAs($admin, 'sanctum')
            ->postJson("/backend-api/admin/peserta-magang/{$peserta->id}/pindah-unit", [
                'id_unit_kerja_tujuan' => $unitTujuan->id,
                'tanggal_efektif' => '2026-11-16',
                'alasan' => 'Perpindahan untuk menguji akses historis.',
            ])
            ->assertCreated();

        $absensiTujuan = $this->createAbsensi($peserta->fresh(), $unitTujuan, '2026-11-16 12:02:00');
        $logbookTujuan = $this->createLogbook($peserta->fresh(), $unitTujuan);
        $izinTujuan = $this->createIzin($peserta->fresh(), $unitTujuan);

        $absensiPembimbingAsal = $this->actingAs($userPembimbingAsal, 'sanctum')
            ->getJson('/backend-api/pembimbing/absensi')
            ->assertOk()
            ->assertJsonCount(1, 'data.data');
        $this->assertSame([$absensiAsal->id], collect($absensiPembimbingAsal->json('data.data'))->pluck('id')->all());

        $logbookPembimbingAsal = $this->getJson('/backend-api/pembimbing/logbook')
            ->assertOk()
            ->assertJsonCount(1, 'data.data');
        $this->assertSame([$logbookAsal->id], collect($logbookPembimbingAsal->json('data.data'))->pluck('id')->all());

        $izinPembimbingAsal = $this->getJson('/backend-api/pembimbing/pengajuan-izin')
            ->assertOk()
            ->assertJsonCount(1, 'data.data');
        $this->assertSame([$izinAsal->id], collect($izinPembimbingAsal->json('data.data'))->pluck('id')->all());

        $this->putJson("/backend-api/koreksi-logbook/{$logbookAsal->id}", [
            'status_verifikasi' => 'approved',
        ])->assertOk();
        $this->postJson("/backend-api/approve-izin/{$izinAsal->id}", [
            'status' => 'approved',
        ])->assertOk();
        $this->post('/backend-api/verifikasi-absensi/'.$absensiAsal->id, [
            'paraf_digital' => $this->signatureImage(),
            'status_verifikasi' => 'approved',
        ], ['Accept' => 'application/json'])->assertOk();

        $this->putJson("/backend-api/koreksi-logbook/{$logbookTujuan->id}", [
            'status_verifikasi' => 'approved',
        ])->assertNotFound();
        $this->postJson("/backend-api/approve-izin/{$izinTujuan->id}", [
            'status' => 'approved',
        ])->assertNotFound();
        $this->post('/backend-api/verifikasi-absensi/'.$absensiTujuan->id, [
            'paraf_digital' => $this->signatureImage(),
            'status_verifikasi' => 'approved',
        ], ['Accept' => 'application/json'])->assertNotFound();
        $this->putJson("/backend-api/koreksi-logbook/{$logbookTanpaSnapshot->id}", [
            'status_verifikasi' => 'approved',
        ])->assertNotFound();
        $this->postJson("/backend-api/approve-izin/{$izinTanpaSnapshot->id}", [
            'status' => 'approved',
        ])->assertNotFound();
        $this->post('/backend-api/verifikasi-absensi/'.$absensiTanpaSnapshot->id, [
            'paraf_digital' => $this->signatureImage(),
            'status_verifikasi' => 'approved',
        ], ['Accept' => 'application/json'])->assertNotFound();

        $absensiPembimbingTujuan = $this->actingAs($userPembimbingTujuan, 'sanctum')
            ->getJson('/backend-api/pembimbing/absensi')
            ->assertOk()
            ->assertJsonCount(1, 'data.data');
        $this->assertSame([$absensiTujuan->id], collect($absensiPembimbingTujuan->json('data.data'))->pluck('id')->all());

        $logbookPembimbingTujuan = $this->getJson('/backend-api/pembimbing/logbook')
            ->assertOk()
            ->assertJsonCount(1, 'data.data');
        $this->assertSame([$logbookTujuan->id], collect($logbookPembimbingTujuan->json('data.data'))->pluck('id')->all());

        $izinPembimbingTujuan = $this->getJson('/backend-api/pembimbing/pengajuan-izin')
            ->assertOk()
            ->assertJsonCount(1, 'data.data');
        $this->assertSame([$izinTujuan->id], collect($izinPembimbingTujuan->json('data.data'))->pluck('id')->all());

        $this->putJson("/backend-api/koreksi-logbook/{$logbookTujuan->id}", [
            'status_verifikasi' => 'approved',
        ])->assertOk();
        $this->postJson("/backend-api/approve-izin/{$izinTujuan->id}", [
            'status' => 'approved',
        ])->assertOk();
        $this->post('/backend-api/verifikasi-absensi/'.$absensiTujuan->id, [
            'paraf_digital' => $this->signatureImage(),
            'status_verifikasi' => 'approved',
        ], ['Accept' => 'application/json'])->assertOk();

        $this->assertSame('approved', $logbookAsal->fresh()->status_verifikasi);
        $this->assertSame('approved', $izinAsal->fresh()->status);
        $this->assertSame('approved', $absensiAsal->fresh()->status_verifikasi);
        $this->assertSame('approved', $logbookTujuan->fresh()->status_verifikasi);
        $this->assertSame('approved', $izinTujuan->fresh()->status);
        $this->assertSame('approved', $absensiTujuan->fresh()->status_verifikasi);
        $this->assertSame($unitTujuan->id, $peserta->fresh()->id_unit_kerja);
        $this->assertDatabaseCount('riwayat_unit_peserta', 1);
    }

    public function test_active_supervisor_rosters_reconcile_due_moves_without_rewriting_historical_snapshots(): void
    {
        $this->travelTo('2026-11-16 12:00:00');
        [$unitAsal, , $userPembimbingAsal] = $this->createUnitWithPembimbing('unit-roster-asal');
        [$unitTujuan, , $userPembimbingTujuan] = $this->createUnitWithPembimbing('unit-roster-tujuan');
        $peserta = $this->createPeserta($unitAsal, 'peserta-roster-transfer');
        $absensiHistoris = $this->createAbsensi($peserta, $unitAsal, '2026-11-16 08:00:00');
        $logbookHistoris = $this->createLogbook($peserta, $unitAsal);
        $izinHistoris = $this->createIzin($peserta, $unitAsal);
        $admin = $this->createUser('admin-roster-transfer', 'admin');

        $this->actingAs($admin, 'sanctum')
            ->postJson("/backend-api/admin/peserta-magang/{$peserta->id}/pindah-unit", [
                'id_unit_kerja_tujuan' => $unitTujuan->id,
                'tanggal_efektif' => '2026-11-17',
                'alasan' => 'Perpindahan terjadwal.',
            ])
            ->assertCreated()
            ->assertJsonPath('riwayat.status', 'scheduled');

        $this->travelTo('2026-11-16 17:01:00');
        $this->actingAs($userPembimbingAsal, 'sanctum')
            ->getJson('/backend-api/monitoring')
            ->assertOk()
            ->assertJsonCount(0, 'data.data');

        $this->actingAs($userPembimbingTujuan, 'sanctum')
            ->getJson('/backend-api/pembimbing/peserta-bimbingan')
            ->assertOk()
            ->assertJsonCount(1, 'data.data')
            ->assertJsonPath('data.data.0.id', $peserta->id);

        $this->assertSame($unitTujuan->id, $peserta->fresh()->id_unit_kerja);
        $this->assertDatabaseHas('absensi', [
            'id' => $absensiHistoris->id,
            'id_unit_kerja' => $unitAsal->id,
        ]);
        $this->assertDatabaseHas('logbook', [
            'id' => $logbookHistoris->id,
            'id_unit_kerja' => $unitAsal->id,
        ]);
        $this->assertDatabaseHas('pengajuan_izin', [
            'id' => $izinHistoris->id,
            'id_unit_kerja' => $unitAsal->id,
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

    private function createAbsensi(PesertaMagang $peserta, ?UnitKerja $unitKerja, string $tanggalJam): Absensi
    {
        return Absensi::create([
            'id_peserta_magang' => $peserta->id,
            'id_unit_kerja' => $unitKerja?->id,
            'tanggal_jam' => $tanggalJam,
            'foto_selfie' => 'absensi/selfie.jpg',
            'latitude' => -7.867828,
            'longitude' => 111.462034,
            'status' => 'masuk',
            'status_verifikasi' => 'pending',
        ]);
    }

    private function createLogbook(PesertaMagang $peserta, ?UnitKerja $unitKerja): Logbook
    {
        return Logbook::create([
            'id_peserta_magang' => $peserta->id,
            'id_unit_kerja' => $unitKerja?->id,
            'tanggal' => now()->toDateString(),
            'jam_mulai' => '08:00:00',
            'jam_selesai' => '09:00:00',
            'kegiatan' => 'Kegiatan uji akses historis.',
            'status_verifikasi' => 'pending',
        ]);
    }

    private function createIzin(PesertaMagang $peserta, ?UnitKerja $unitKerja): PengajuanIzin
    {
        return PengajuanIzin::create([
            'id_peserta_magang' => $peserta->id,
            'id_unit_kerja' => $unitKerja?->id,
            'jenis' => 'izin',
            'tanggal_mulai' => now()->toDateString(),
            'tanggal_selesai' => now()->toDateString(),
            'keterangan' => 'Pengajuan uji akses historis.',
            'status' => 'pending',
        ]);
    }

    private function signatureImage(): UploadedFile
    {
        return UploadedFile::fake()->createWithContent(
            'paraf.png',
            base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+/l2cAAAAASUVORK5CYII='),
        );
    }
}
