<?php

namespace Tests\Feature\Api\Admin;

use App\Models\Pembimbing;
use App\Models\Pengguna;
use App\Models\UnitKerja;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class ResetPasswordPembimbingTest extends TestCase
{
    use RefreshDatabase;

    public function test_reset_password_pembimbing_memakai_relasi_pengguna_yang_benar(): void
    {
        $admin = $this->createPengguna('admin', 'admin');
        $unitKerja = $this->createUnit();
        $penggunaSri = $this->createPengguna('pembimbing', 'sri.yayuk', 'Sri Yayuk, S.Ak.');
        $pembimbingSri = $this->createPembimbing($unitKerja, $penggunaSri, '198501012010011001');
        $penggunaLain = $this->createPengguna('pembimbing', 'pembimbing.lain', 'Pembimbing Lain');
        $pembimbingLain = $this->createPembimbing($unitKerja, $penggunaLain, '199001012015011002');

        // Pastikan ID pembimbing dan ID pengguna memang berbeda.
        $this->assertNotSame($pembimbingSri->id, $penggunaSri->id);

        $tokenSri = $penggunaSri->createToken('lama-sri')->plainTextToken;
        $penggunaLain->createToken('lama-lain');

        $this->actingAs($admin, 'sanctum')
            ->postJson("/backend-api/admin/pembimbing/{$pembimbingSri->id}/reset-password", [
                'password' => 'RahasiaBaru123',
            ])
            ->assertOk()
            ->assertJsonPath('success', true);

        $this->assertTrue(Hash::check('RahasiaBaru123', $penggunaSri->fresh()->password));
        $this->assertFalse(Hash::check('RahasiaBaru123', $penggunaLain->fresh()->password));
        $this->assertTrue(Hash::check('password', $penggunaLain->fresh()->password));

        // Token pembimbing yang direset dicabut, token pembimbing lain tetap.
        $this->assertSame(0, $penggunaSri->tokens()->count());
        $this->assertSame(1, $penggunaLain->tokens()->count());
        $this->assertDatabaseMissing('personal_access_tokens', ['id' => explode('|', $tokenSri)[0]]);
    }

    public function test_login_memakai_password_baru_setelah_reset_berhasil(): void
    {
        $admin = $this->createPengguna('admin', 'admin');
        $unitKerja = $this->createUnit();
        $penggunaSri = $this->createPengguna('pembimbing', 'sri.yayuk', 'Sri Yayuk, S.Ak.');
        $pembimbingSri = $this->createPembimbing($unitKerja, $penggunaSri, '198501012010011001');

        $this->actingAs($admin, 'sanctum')
            ->postJson("/backend-api/admin/pembimbing/{$pembimbingSri->id}/reset-password", [
                'password' => 'RahasiaBaru123',
            ])
            ->assertOk();

        $this->postJson('/backend-api/login', [
            'username' => 'sri.yayuk',
            'password' => 'RahasiaBaru123',
        ])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonStructure(['data' => ['token', 'token_type', 'user']]);

        $this->postJson('/backend-api/login', [
            'username' => 'sri.yayuk',
            'password' => 'password',
        ])->assertStatus(401);
    }

    public function test_non_admin_tidak_boleh_reset_password_pembimbing(): void
    {
        $unitKerja = $this->createUnit();
        $penggunaSri = $this->createPengguna('pembimbing', 'sri.yayuk', 'Sri Yayuk, S.Ak.');
        $pembimbingSri = $this->createPembimbing($unitKerja, $penggunaSri, '198501012010011001');

        $this->actingAs($penggunaSri, 'sanctum')
            ->postJson("/backend-api/admin/pembimbing/{$pembimbingSri->id}/reset-password", [
                'password' => 'RahasiaBaru123',
            ])
            ->assertForbidden();

        $this->assertTrue(Hash::check('password', $penggunaSri->fresh()->password));
    }

    public function test_pembimbing_tidak_ditemukan_mengembalikan_pesan_jelas(): void
    {
        $admin = $this->createPengguna('admin', 'admin');

        $this->actingAs($admin, 'sanctum')
            ->postJson('/backend-api/admin/pembimbing/999999/reset-password', [
                'password' => 'RahasiaBaru123',
            ])
            ->assertNotFound()
            ->assertJsonPath('success', false)
            ->assertJsonPath('message', 'Data pembimbing tidak ditemukan.');
    }

    public function test_pembimbing_tanpa_relasi_pengguna_mengembalikan_pesan_jelas(): void
    {
        if (DB::connection()->getDriverName() !== 'sqlite') {
            $this->markTestSkipped('Pembuatan relasi yatim melalui PRAGMA hanya tersedia pada SQLite.');
        }

        $admin = $this->createPengguna('admin', 'admin');
        $unitKerja = $this->createUnit();

        // Simulasikan relasi yatim (pengguna sudah tidak ada) tanpa melanggar FK sqlite.
        DB::statement('PRAGMA defer_foreign_keys = ON');
        $pembimbingTanpaAkun = Pembimbing::create([
            'id_pengguna' => 999999,
            'id_unit_kerja' => $unitKerja->id,
            'nip' => 'NIP-TANPA-AKUN',
            'jabatan' => 'Pembimbing Lapangan',
            'status_pembimbing' => 'aktif',
        ]);
        DB::statement('PRAGMA defer_foreign_keys = OFF');

        $this->actingAs($admin, 'sanctum')
            ->postJson("/backend-api/admin/pembimbing/{$pembimbingTanpaAkun->id}/reset-password", [
                'password' => 'RahasiaBaru123',
            ])
            ->assertNotFound()
            ->assertJsonPath('success', false)
            ->assertJsonPath('message', 'Akun pengguna untuk pembimbing ini tidak ditemukan atau tidak valid.');
    }

    public function test_relasi_pengguna_dengan_role_bukan_pembimbing_ditolak(): void
    {
        $admin = $this->createPengguna('admin', 'admin');
        $unitKerja = $this->createUnit();
        $penggunaSalahRole = $this->createPengguna('peserta_magang', 'bukan.pembimbing', 'Bukan Pembimbing');
        $pembimbing = $this->createPembimbing($unitKerja, $penggunaSalahRole, 'NIP-ROLE-SALAH');

        $this->actingAs($admin, 'sanctum')
            ->postJson("/backend-api/admin/pembimbing/{$pembimbing->id}/reset-password", [
                'password' => 'RahasiaBaru123',
            ])
            ->assertNotFound()
            ->assertJsonPath('success', false)
            ->assertJsonPath('message', 'Akun pengguna untuk pembimbing ini tidak ditemukan atau tidak valid.');

        $this->assertTrue(Hash::check('password', $penggunaSalahRole->fresh()->password));
    }

    public function test_endpoint_lama_tetap_menerima_id_pengguna_dan_pesan_404_ramah(): void
    {
        $admin = $this->createPengguna('admin', 'admin');
        $pengguna = $this->createPengguna('pembimbing', 'pembimbing.lama', 'Pembimbing Lama');

        $this->actingAs($admin, 'sanctum')
            ->postJson("/backend-api/reset-password/{$pengguna->id}", [
                'password' => 'RahasiaBaru123',
            ])
            ->assertOk()
            ->assertJsonPath('success', true);

        $this->assertTrue(Hash::check('RahasiaBaru123', $pengguna->fresh()->password));

        $this->actingAs($admin, 'sanctum')
            ->postJson('/backend-api/reset-password/999999', [
                'password' => 'RahasiaBaru123',
            ])
            ->assertNotFound()
            ->assertJsonPath('success', false)
            ->assertJsonPath('message', 'Akun pengguna tidak ditemukan. Periksa kembali data yang dipilih.');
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
            'kode_unit' => 'UNIT-RESET',
            'nama_unit' => 'Unit Reset Password',
            'tipe' => 'unit',
            'status' => 'aktif',
        ]);
    }

    private function createPembimbing(UnitKerja $unitKerja, Pengguna $pengguna, string $nip): Pembimbing
    {
        return Pembimbing::create([
            'id_pengguna' => $pengguna->id,
            'id_unit_kerja' => $unitKerja->id,
            'nip' => $nip,
            'jabatan' => 'Pembimbing Lapangan',
            'status_pembimbing' => 'aktif',
        ]);
    }
}
