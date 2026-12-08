<?php

namespace Tests\Feature\Api\Admin;

use App\Models\Pembimbing;
use App\Models\Pengguna;
use App\Models\PesertaMagang;
use App\Models\UnitKerja;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class ResetPasswordPesertaMagangTest extends TestCase
{
    use RefreshDatabase;

    public function test_reset_peserta_tidak_mengubah_akun_admin_pembimbing_atau_peserta_lain(): void
    {
        $unitKerja = $this->createUnit();

        $penggunaPembimbing = $this->createPengguna('pembimbing', 'pembimbing', 'Pembimbing Lapangan');
        $this->createPembimbing($unitKerja, $penggunaPembimbing);

        $penggunaPeserta = $this->createPengguna('peserta_magang', 'peserta.target', 'Peserta Target');
        $penggunaPesertaLain = $this->createPengguna('peserta_magang', 'peserta.lain', 'Peserta Lain');
        $pesertaLain = $this->createPeserta($unitKerja, $penggunaPesertaLain);

        // Buat ID peserta bertabrakan dengan ID pengguna admin secara deterministik
        // untuk membuktikan endpoint memakai relasi, bukan mencocokkan angka ID.
        $collidingId = max(
            (int) DB::table('pengguna')->max('id'),
            (int) DB::table('peserta_magang')->max('id'),
        ) + 1;

        $admin = Pengguna::forceCreate([
            'id' => $collidingId,
            'username' => 'admin',
            'nama_lengkap' => 'Administrator',
            'password' => 'password',
            'role' => 'admin',
            'status' => 'aktif',
        ]);
        $pesertaTarget = PesertaMagang::forceCreate([
            'id' => $collidingId,
            'id_pengguna' => $penggunaPeserta->id,
            'id_unit_kerja' => $unitKerja->id,
            'jenis_peserta' => 'siswa',
            'prodi_jurusan' => 'Teknik Kendaraan',
            'asal_sekolah_kampus' => 'SMK Contoh '.$penggunaPeserta->username,
            'kelas_semester' => 'XII',
            'status_peserta' => 'aktif',
            'tanggal_mulai' => '2026-01-01',
            'tanggal_selesai' => '2026-12-31',
            'status_dokumen' => 'pending',
        ]);

        $this->assertSame($admin->id, $pesertaTarget->id);
        $this->assertNotSame($pesertaTarget->id, $penggunaPeserta->id);

        $penggunaPeserta->createToken('lama-peserta');
        $penggunaPesertaLain->createToken('lama-peserta-lain');
        $admin->createToken('lama-admin');
        $penggunaPembimbing->createToken('lama-pembimbing');

        $this->actingAs($admin, 'sanctum')
            ->postJson("/backend-api/admin/peserta-magang/{$pesertaTarget->id}/reset-password", [
                'password' => 'RahasiaBaru123',
            ])
            ->assertOk()
            ->assertJsonPath('success', true);

        $this->assertTrue(Hash::check('RahasiaBaru123', $penggunaPeserta->fresh()->password));
        $this->assertFalse(Hash::check('RahasiaBaru123', $admin->fresh()->password));
        $this->assertFalse(Hash::check('RahasiaBaru123', $penggunaPembimbing->fresh()->password));
        $this->assertFalse(Hash::check('RahasiaBaru123', $penggunaPesertaLain->fresh()->password));

        $this->assertTrue(Hash::check('password', $admin->fresh()->password));
        $this->assertTrue(Hash::check('password', $penggunaPembimbing->fresh()->password));
        $this->assertTrue(Hash::check('password', $penggunaPesertaLain->fresh()->password));

        // Token hanya dicabut untuk akun peserta yang dipilih.
        $this->assertSame(0, $penggunaPeserta->tokens()->count());
        $this->assertSame(1, $penggunaPesertaLain->tokens()->count());
        $this->assertSame(1, $admin->tokens()->count());
        $this->assertSame(1, $penggunaPembimbing->tokens()->count());

        $this->assertTrue($pesertaLain->exists);
    }

    public function test_login_peserta_memakai_password_baru_setelah_reset(): void
    {
        $admin = $this->createPengguna('admin', 'admin', 'Administrator');
        $unitKerja = $this->createUnit();
        $penggunaPeserta = $this->createPengguna('peserta_magang', 'peserta.target', 'Peserta Target');
        $peserta = $this->createPeserta($unitKerja, $penggunaPeserta);

        $this->actingAs($admin, 'sanctum')
            ->postJson("/backend-api/admin/peserta-magang/{$peserta->id}/reset-password", [
                'password' => 'RahasiaBaru123',
            ])
            ->assertOk();

        $this->postJson('/backend-api/login', [
            'username' => 'peserta.target',
            'password' => 'RahasiaBaru123',
        ])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonStructure(['data' => ['token', 'token_type', 'user']]);

        $this->postJson('/backend-api/login', [
            'username' => 'peserta.target',
            'password' => 'password',
        ])->assertStatus(401);
    }

    public function test_non_admin_tidak_boleh_reset_password_peserta(): void
    {
        $unitKerja = $this->createUnit();
        $penggunaPeserta = $this->createPengguna('peserta_magang', 'peserta.target', 'Peserta Target');
        $peserta = $this->createPeserta($unitKerja, $penggunaPeserta);

        $this->actingAs($penggunaPeserta, 'sanctum')
            ->postJson("/backend-api/admin/peserta-magang/{$peserta->id}/reset-password", [
                'password' => 'RahasiaBaru123',
            ])
            ->assertForbidden();

        $this->assertTrue(Hash::check('password', $penggunaPeserta->fresh()->password));
    }

    public function test_peserta_tidak_ditemukan_mengembalikan_pesan_jelas(): void
    {
        $admin = $this->createPengguna('admin', 'admin', 'Administrator');

        $this->actingAs($admin, 'sanctum')
            ->postJson('/backend-api/admin/peserta-magang/999999/reset-password', [
                'password' => 'RahasiaBaru123',
            ])
            ->assertNotFound()
            ->assertJsonPath('success', false)
            ->assertJsonPath('message', 'Data peserta magang tidak ditemukan.');
    }

    public function test_peserta_tanpa_relasi_pengguna_mengembalikan_pesan_jelas(): void
    {
        if (DB::connection()->getDriverName() !== 'sqlite') {
            $this->markTestSkipped('Pembuatan relasi yatim melalui PRAGMA hanya tersedia pada SQLite.');
        }

        $admin = $this->createPengguna('admin', 'admin', 'Administrator');
        $unitKerja = $this->createUnit();

        // Simulasikan relasi yatim (pengguna sudah tidak ada) tanpa melanggar FK sqlite.
        DB::statement('PRAGMA defer_foreign_keys = ON');
        $pesertaTanpaAkun = $this->createPesertaDenganIdPengguna($unitKerja, 999999, 'peserta.yatim');
        DB::statement('PRAGMA defer_foreign_keys = OFF');

        $this->actingAs($admin, 'sanctum')
            ->postJson("/backend-api/admin/peserta-magang/{$pesertaTanpaAkun->id}/reset-password", [
                'password' => 'RahasiaBaru123',
            ])
            ->assertNotFound()
            ->assertJsonPath('success', false)
            ->assertJsonPath('message', 'Akun pengguna untuk peserta magang ini tidak ditemukan atau tidak valid.');
    }

    public function test_relasi_pengguna_dengan_role_bukan_peserta_ditolak(): void
    {
        $admin = $this->createPengguna('admin', 'admin', 'Administrator');
        $unitKerja = $this->createUnit();
        $penggunaSalahRole = $this->createPengguna('pembimbing', 'bukan.peserta', 'Bukan Peserta');
        $peserta = $this->createPeserta($unitKerja, $penggunaSalahRole);

        $this->actingAs($admin, 'sanctum')
            ->postJson("/backend-api/admin/peserta-magang/{$peserta->id}/reset-password", [
                'password' => 'RahasiaBaru123',
            ])
            ->assertNotFound()
            ->assertJsonPath('success', false)
            ->assertJsonPath('message', 'Akun pengguna untuk peserta magang ini tidak ditemukan atau tidak valid.');

        $this->assertTrue(Hash::check('password', $penggunaSalahRole->fresh()->password));
    }

    private function createPengguna(string $role, string $username, ?string $nama = null): Pengguna
    {
        return Pengguna::create([
            'username' => $username,
            'nama_lengkap' => $nama ?? $username,
            'password' => 'password',
            'role' => $role,
            'status' => 'aktif',
        ]);
    }

    private function createUnit(): UnitKerja
    {
        return UnitKerja::create([
            'kode_unit' => 'UNIT-RESET-PESERTA',
            'nama_unit' => 'Unit Reset Peserta',
            'tipe' => 'unit',
            'status' => 'aktif',
        ]);
    }

    private function createPembimbing(UnitKerja $unitKerja, Pengguna $pengguna): Pembimbing
    {
        return Pembimbing::create([
            'id_pengguna' => $pengguna->id,
            'id_unit_kerja' => $unitKerja->id,
            'nip' => 'NIP-RESET-PESERTA',
            'jabatan' => 'Pembimbing Lapangan',
            'status_pembimbing' => 'aktif',
        ]);
    }

    private function createPeserta(UnitKerja $unitKerja, Pengguna $pengguna): PesertaMagang
    {
        return $this->createPesertaDenganIdPengguna($unitKerja, $pengguna->id, $pengguna->username);
    }

    private function createPesertaDenganIdPengguna(UnitKerja $unitKerja, int $idPengguna, string $username): PesertaMagang
    {
        return PesertaMagang::create([
            'id_pengguna' => $idPengguna,
            'id_unit_kerja' => $unitKerja->id,
            'jenis_peserta' => 'siswa',
            'prodi_jurusan' => 'Teknik Kendaraan',
            'asal_sekolah_kampus' => 'SMK Contoh '.$username,
            'kelas_semester' => 'XII',
            'status_peserta' => 'aktif',
            'tanggal_mulai' => '2026-01-01',
            'tanggal_selesai' => '2026-12-31',
            'status_dokumen' => 'pending',
        ]);
    }
}
