<?php

namespace Tests\Feature\Api\Admin;

use App\Models\Pengguna;
use App\Models\PesertaMagang;
use App\Models\UnitKerja;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PesertaMagangStatusTest extends TestCase
{
    use RefreshDatabase;

    private Pengguna $admin;

    private UnitKerja $unit;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = Pengguna::create([
            'username' => 'admin-status-test',
            'nama_lengkap' => 'Admin Status Test',
            'password' => 'password',
            'role' => 'admin',
            'status' => 'aktif',
        ]);
        $this->unit = UnitKerja::create([
            'kode_unit' => 'UNIT-STATUS-TEST',
            'nama_unit' => 'Unit Status Test',
            'tipe' => 'unit',
            'status' => 'aktif',
        ]);
    }

    public function test_store_and_update_accept_only_database_status_values(): void
    {
        foreach (['belum mulai', 'aktif', 'tidak aktif'] as $index => $status) {
            $payload = $this->participantPayload('peserta-status-'.$index, $status);
            $response = $this->actingAs($this->admin, 'sanctum')
                ->postJson('/backend-api/admin/peserta-magang', $payload)
                ->assertCreated()
                ->assertJsonPath('data.status_peserta', $status);

            $participantId = $response->json('data.id');
            $this->putJson('/backend-api/admin/peserta-magang/'.$participantId, [
                'status_peserta' => $status,
            ])->assertOk()
                ->assertJsonPath('data.status_peserta', $status);
        }
    }

    public function test_store_rejects_status_values_outside_the_database_constraint(): void
    {
        foreach (['selesai', 'keluar', 'pending', 'menunggu'] as $index => $status) {
            $this->actingAs($this->admin, 'sanctum')
                ->postJson('/backend-api/admin/peserta-magang', $this->participantPayload('peserta-invalid-'.$index, $status))
                ->assertUnprocessable()
                ->assertJsonValidationErrors('status_peserta');
        }

        $this->assertDatabaseCount('pengguna', 1);
        $this->assertDatabaseCount('peserta_magang', 0);
    }

    public function test_update_rejects_status_values_outside_the_database_constraint(): void
    {
        $participant = PesertaMagang::create([
            'id_pengguna' => Pengguna::create([
                'username' => 'peserta-status-update',
                'nama_lengkap' => 'Peserta Status Update',
                'password' => 'password',
                'role' => 'peserta_magang',
                'status' => 'aktif',
            ])->id,
            'id_unit_kerja' => $this->unit->id,
            'jenis_peserta' => 'siswa',
            'prodi_jurusan' => 'Teknik Kendaraan',
            'asal_sekolah_kampus' => 'SMK Status',
            'kelas_semester' => 'XI',
            'status_peserta' => 'aktif',
            'tanggal_mulai' => '2026-01-01',
            'tanggal_selesai' => '2026-12-31',
            'status_dokumen' => 'pending',
        ]);

        foreach (['selesai', 'keluar', 'pending', 'menunggu'] as $status) {
            $this->actingAs($this->admin, 'sanctum')
                ->putJson('/backend-api/admin/peserta-magang/'.$participant->id, [
                    'status_peserta' => $status,
                ])
                ->assertUnprocessable()
                ->assertJsonValidationErrors('status_peserta');
        }

        $this->assertSame('aktif', $participant->fresh()->status_peserta);
    }

    private function participantPayload(string $username, string $status): array
    {
        return [
            'username' => $username,
            'password' => 'password123',
            'nama_lengkap' => $username,
            'id_unit_kerja' => $this->unit->id,
            'jenis_peserta' => 'siswa',
            'prodi_jurusan' => 'Teknik Kendaraan',
            'asal_sekolah_kampus' => 'SMK Status',
            'kelas_semester' => 'XI',
            'status_peserta' => $status,
            'tanggal_mulai' => '2026-01-01',
            'tanggal_selesai' => '2026-12-31',
        ];
    }
}
