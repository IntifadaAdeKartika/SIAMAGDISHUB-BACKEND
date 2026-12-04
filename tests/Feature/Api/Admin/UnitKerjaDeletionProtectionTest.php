<?php

namespace Tests\Feature\Api\Admin;

use App\Models\Logbook;
use App\Models\Pengguna;
use App\Models\PesertaMagang;
use App\Models\RiwayatUnitPeserta;
use App\Models\UnitKerja;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class UnitKerjaDeletionProtectionTest extends TestCase
{
    use RefreshDatabase;

    public function test_unit_dengan_logbook_tidak_dapat_dihapus(): void
    {
        $admin = $this->createPengguna('admin');
        $unit = $this->createUnit();
        $peserta = $this->createPeserta($unit);

        Logbook::create([
            'id_peserta_magang' => $peserta->id,
            'id_unit_kerja' => $unit->id,
            'tanggal' => '2026-01-02',
            'jam_mulai' => '08:00:00',
            'jam_selesai' => '09:00:00',
            'kegiatan' => 'Kegiatan uji',
            'status_verifikasi' => 'pending',
        ]);

        $this->actingAs($admin, 'sanctum')
            ->deleteJson('/backend-api/admin/unit-kerja/'.$unit->id)
            ->assertStatus(422)
            ->assertJsonPath('data.referensi.logbook', 1)
            ->assertJsonPath('message', 'Unit kerja tidak dapat dihapus karena masih memiliki data terkait. Nonaktifkan unit kerja dengan mengubah status menjadi nonaktif.');

        $this->assertDatabaseHas('unit_kerja', ['id' => $unit->id]);
    }

    public function test_unit_dengan_riwayat_perpindahan_tidak_dapat_dihapus(): void
    {
        $admin = $this->createPengguna('admin');
        $unitAsal = $this->createUnit();
        $unitTujuan = $this->createUnit();
        $peserta = $this->createPeserta($unitTujuan);

        RiwayatUnitPeserta::create([
            'id_peserta_magang' => $peserta->id,
            'id_unit_kerja_asal' => $unitAsal->id,
            'id_unit_kerja_tujuan' => $unitTujuan->id,
            'nama_unit_asal' => $unitAsal->nama_unit,
            'nama_unit_tujuan' => $unitTujuan->nama_unit,
            'tanggal_efektif' => '2026-02-01',
            'alasan' => 'Perpindahan uji',
        ]);

        $this->actingAs($admin, 'sanctum')
            ->deleteJson('/backend-api/admin/unit-kerja/'.$unitAsal->id)
            ->assertStatus(422)
            ->assertJsonPath('data.referensi.riwayat perpindahan', 1);

        $this->assertDatabaseHas('unit_kerja', ['id' => $unitAsal->id]);
    }

    public function test_unit_tanpa_relasi_masih_dapat_dihapus(): void
    {
        $admin = $this->createPengguna('admin');
        $unit = $this->createUnit();

        $this->actingAs($admin, 'sanctum')
            ->deleteJson('/backend-api/admin/unit-kerja/'.$unit->id)
            ->assertOk()
            ->assertJsonPath('message', 'Unit kerja berhasil dihapus.');

        $this->assertDatabaseMissing('unit_kerja', ['id' => $unit->id]);
    }

    private function createPengguna(string $role): Pengguna
    {
        return Pengguna::create([
            'username' => 'admin-'.Str::lower(Str::random(8)),
            'nama_lengkap' => 'Admin '.Str::random(8),
            'password' => 'password',
            'role' => $role,
            'status' => 'aktif',
        ]);
    }

    private function createUnit(): UnitKerja
    {
        return UnitKerja::create([
            'kode_unit' => 'UNIT-'.Str::upper(Str::random(8)),
            'nama_unit' => 'Unit '.Str::random(8),
            'tipe' => 'unit',
            'status' => 'aktif',
        ]);
    }

    private function createPeserta(UnitKerja $unit): PesertaMagang
    {
        $pengguna = Pengguna::create([
            'username' => 'peserta-'.Str::lower(Str::random(8)),
            'nama_lengkap' => 'Peserta '.Str::random(8),
            'password' => 'password',
            'role' => 'peserta_magang',
            'status' => 'aktif',
        ]);

        return PesertaMagang::create([
            'id_pengguna' => $pengguna->id,
            'id_unit_kerja' => $unit->id,
            'jenis_peserta' => 'mahasiswa',
            'prodi_jurusan' => 'Teknik',
            'asal_sekolah_kampus' => 'Universitas Uji',
            'kelas_semester' => 'Semester 1',
            'status_peserta' => 'aktif',
            'tanggal_mulai' => '2026-01-01',
            'tanggal_selesai' => '2026-12-31',
        ]);
    }
}
