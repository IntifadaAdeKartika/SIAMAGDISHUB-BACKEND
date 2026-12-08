<?php

namespace Tests\Feature\Api\Admin;

use App\Models\Absensi;
use App\Models\Logbook;
use App\Models\PengajuanIzin;
use App\Models\Pengguna;
use App\Models\PesertaMagang;
use App\Models\RiwayatUnitPeserta;
use App\Models\UnitKerja;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class PesertaMagangDeletionProtectionTest extends TestCase
{
    use RefreshDatabase;

    public function test_peserta_dengan_riwayat_tidak_dapat_dihapus_dan_riwayat_tetap_utuh(): void
    {
        $admin = $this->createPengguna('admin');
        $unitAsal = $this->createUnit();
        $unitTujuan = $this->createUnit();
        $penggunaPeserta = $this->createPengguna('peserta_magang');
        $peserta = $this->createPeserta($unitTujuan, $penggunaPeserta);
        $riwayat = $this->createRiwayat($peserta, $unitAsal, $unitTujuan);

        $this->actingAs($admin, 'sanctum')
            ->deleteJson('/backend-api/admin/peserta-magang/'.$peserta->id)
            ->assertStatus(422)
            ->assertJsonPath('success', false)
            ->assertJsonPath('message', 'Peserta magang tidak dapat dihapus karena masih memiliki riwayat perpindahan unit.');

        $this->assertDatabaseHas('peserta_magang', ['id' => $peserta->id]);
        $this->assertDatabaseHas('pengguna', ['id' => $penggunaPeserta->id]);
        $this->assertDatabaseHas('riwayat_unit_peserta', [
            'id' => $riwayat->id,
            'id_peserta_magang' => $peserta->id,
            'id_unit_kerja_asal' => $unitAsal->id,
            'id_unit_kerja_tujuan' => $unitTujuan->id,
            'nama_unit_tujuan' => $unitTujuan->nama_unit,
            'alasan' => 'Perpindahan uji',
            'dibatalkan_pada' => null,
        ]);
    }

    public function test_fk_riwayat_menolak_penghapusan_langsung_peserta(): void
    {
        $unitAsal = $this->createUnit();
        $unitTujuan = $this->createUnit();
        $peserta = $this->createPeserta($unitTujuan);
        $riwayat = $this->createRiwayat($peserta, $unitAsal, $unitTujuan);

        try {
            DB::transaction(function () use ($peserta): void {
                DB::table('peserta_magang')->where('id', $peserta->id)->delete();
            });
            $this->fail('Foreign key harus menolak penghapusan peserta yang memiliki riwayat.');
        } catch (QueryException $exception) {
            $this->assertStringContainsString('FOREIGN KEY', strtoupper($exception->getMessage()));
        }

        $this->assertDatabaseHas('peserta_magang', ['id' => $peserta->id]);
        $this->assertDatabaseHas('riwayat_unit_peserta', ['id' => $riwayat->id]);
    }

    public function test_peserta_tanpa_riwayat_mengikuti_penghapusan_yang_sudah_ada(): void
    {
        $admin = $this->createPengguna('admin');
        $unit = $this->createUnit();
        $penggunaPeserta = $this->createPengguna('peserta_magang');
        $peserta = $this->createPeserta($unit, $penggunaPeserta);

        $absensi = Absensi::create([
            'id_peserta_magang' => $peserta->id,
            'id_unit_kerja' => $unit->id,
            'tanggal_jam' => '2026-01-02 08:00:00',
            'foto_selfie' => 'absensi/selfie.jpg',
            'latitude' => -7.8,
            'longitude' => 111.4,
            'status' => 'masuk',
        ]);
        $logbook = Logbook::create([
            'id_peserta_magang' => $peserta->id,
            'id_absensi' => $absensi->id,
            'id_unit_kerja' => $unit->id,
            'tanggal' => '2026-01-02',
            'jam_mulai' => '08:00:00',
            'jam_selesai' => '09:00:00',
            'kegiatan' => 'Kegiatan uji',
            'status_verifikasi' => 'pending',
        ]);
        $izin = PengajuanIzin::create([
            'id_peserta_magang' => $peserta->id,
            'id_unit_kerja' => $unit->id,
            'jenis' => 'izin',
            'tanggal_mulai' => '2026-01-03',
            'tanggal_selesai' => '2026-01-04',
            'keterangan' => 'Keperluan keluarga',
            'status' => 'pending',
        ]);

        $this->actingAs($admin, 'sanctum')
            ->deleteJson('/backend-api/admin/peserta-magang/'.$peserta->id)
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('message', 'Data peserta magang berhasil dihapus.');

        $this->assertDatabaseMissing('peserta_magang', ['id' => $peserta->id]);
        $this->assertDatabaseMissing('pengguna', ['id' => $penggunaPeserta->id]);
        $this->assertDatabaseMissing('absensi', ['id' => $absensi->id]);
        $this->assertDatabaseMissing('logbook', ['id' => $logbook->id]);
        $this->assertDatabaseMissing('pengajuan_izin', ['id' => $izin->id]);
        $this->assertDatabaseHas('log_aktivitas', [
            'aksi' => 'DELETE_PESERTA',
            'deskripsi' => "Admin menghapus peserta magang: {$peserta->id}",
        ]);
    }

    private function createPengguna(string $role): Pengguna
    {
        return Pengguna::create([
            'username' => 'pengguna-'.Str::lower(Str::random(8)),
            'nama_lengkap' => 'Pengguna '.Str::random(8),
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

    private function createPeserta(UnitKerja $unit, ?Pengguna $pengguna = null): PesertaMagang
    {
        $pengguna ??= $this->createPengguna('peserta_magang');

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

    private function createRiwayat(PesertaMagang $peserta, UnitKerja $asal, UnitKerja $tujuan): RiwayatUnitPeserta
    {
        return RiwayatUnitPeserta::create([
            'id_peserta_magang' => $peserta->id,
            'id_unit_kerja_asal' => $asal->id,
            'id_unit_kerja_tujuan' => $tujuan->id,
            'nama_unit_asal' => $asal->nama_unit,
            'nama_unit_tujuan' => $tujuan->nama_unit,
            'tanggal_efektif' => '2026-02-01',
            'alasan' => 'Perpindahan uji',
        ]);
    }
}
