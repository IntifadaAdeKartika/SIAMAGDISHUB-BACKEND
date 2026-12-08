<?php

namespace Tests\Feature;

use App\Models\Absensi;
use App\Models\Logbook;
use App\Models\PengajuanIzin;
use App\Models\Pengguna;
use App\Models\PesertaMagang;
use App\Models\RiwayatUnitPeserta;
use App\Models\UnitKerja;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

class PerpindahanUnitSchemaTest extends TestCase
{
    use RefreshDatabase;

    public function test_kolom_snapshot_dan_index_tersedia(): void
    {
        $this->assertTrue(Schema::hasColumn('logbook', 'id_unit_kerja'));
        $this->assertTrue(Schema::hasColumn('pengajuan_izin', 'id_unit_kerja'));
        $this->assertTrue(Schema::hasIndex('logbook', 'logbook_id_unit_kerja_index'));
        $this->assertTrue(Schema::hasIndex('pengajuan_izin', 'pengajuan_izin_id_unit_kerja_index'));
    }

    public function test_tabel_dan_index_riwayat_tersedia(): void
    {
        $this->assertTrue(Schema::hasTable('riwayat_unit_peserta'));
        $this->assertTrue(Schema::hasIndex(
            'riwayat_unit_peserta',
            'riwayat_unit_peserta_tanggal_efektif_unique',
        ));
        $this->assertTrue(Schema::hasIndex('riwayat_unit_peserta', 'riwayat_unit_peserta_unit_asal_index'));
        $this->assertTrue(Schema::hasIndex('riwayat_unit_peserta', 'riwayat_unit_peserta_unit_tujuan_index'));
    }

    public function test_migration_koreksi_fk_riwayat_restrict_dan_idempoten(): void
    {
        $migration = require database_path('migrations/2026_11_30_000004_change_riwayat_unit_peserta_participant_fk_to_restrict.php');

        $migration->up();
        $migration->up();

        $foreignKey = collect(Schema::getForeignKeys('riwayat_unit_peserta'))
            ->first(fn (array $foreignKey): bool => $foreignKey['columns'] === ['id_peserta_magang']);

        $this->assertNotNull($foreignKey);
        $this->assertSame('restrict', strtolower((string) $foreignKey['on_delete']));

        $unit = $this->createUnit();
        $peserta = $this->createPeserta($unit);
        $riwayat = $this->createRiwayat($peserta, null, $unit);

        $migration->down();

        $this->assertDatabaseHas('riwayat_unit_peserta', ['id' => $riwayat->id]);
    }

    public function test_backfill_mengisi_unit_terverifikasi_dan_idempoten(): void
    {
        $unit = $this->createUnit();
        $peserta = $this->createPeserta($unit);
        $absensi = $this->createAbsensi($peserta, $unit);
        $logbook = $this->createLogbook($peserta, $absensi);
        $izin = $this->createIzin($peserta);

        $this->jalankanBackfill();
        $this->jalankanBackfill();

        $this->assertSame($unit->id, $logbook->fresh()->id_unit_kerja);
        $this->assertSame($unit->id, $izin->fresh()->id_unit_kerja);

        $riwayat = DB::table('riwayat_unit_peserta')->where('id_peserta_magang', $peserta->id)->get();
        $this->assertCount(1, $riwayat);
        $this->assertNull($riwayat->first()->id_unit_kerja_asal);
        $this->assertSame($unit->id, (int) $riwayat->first()->id_unit_kerja_tujuan);
        $this->assertSame($unit->nama_unit, $riwayat->first()->nama_unit_tujuan);
        $this->assertStringStartsWith('2026-01-01', $riwayat->first()->tanggal_efektif);
        $this->assertNull($riwayat->first()->dibuat_oleh);
    }

    public function test_backfill_tidak_menimpa_snapshot_yang_sudah_terisi(): void
    {
        $unit = $this->createUnit();
        $unitLama = $this->createUnit();
        $peserta = $this->createPeserta($unit);
        $absensi = $this->createAbsensi($peserta, $unit);
        $logbook = $this->createLogbook($peserta, $absensi, $unitLama);
        $izin = $this->createIzin($peserta, $unitLama);

        $this->jalankanBackfill();

        $this->assertSame($unitLama->id, $logbook->fresh()->id_unit_kerja);
        $this->assertSame($unitLama->id, $izin->fresh()->id_unit_kerja);
    }

    public function test_backfill_tidak_mengisi_data_yang_tidak_dapat_diverifikasi(): void
    {
        $unitA = $this->createUnit();
        $unitB = $this->createUnit();

        $pesertaVariasi = $this->createPeserta($unitA);
        $this->createAbsensi($pesertaVariasi, $unitA, '2026-01-02 08:00:00');
        $this->createAbsensi($pesertaVariasi, $unitB, '2026-01-03 08:00:00');
        $logbookVariasi = $this->createLogbook($pesertaVariasi);
        $izinVariasi = $this->createIzin($pesertaVariasi);

        $pesertaTanpaAbsensi = $this->createPeserta($unitA);
        $logbookTanpaAbsensi = $this->createLogbook($pesertaTanpaAbsensi);
        $izinTanpaAbsensi = $this->createIzin($pesertaTanpaAbsensi);

        $pesertaUnitBerbeda = $this->createPeserta($unitB);
        $this->createAbsensi($pesertaUnitBerbeda, $unitA);
        $logbookUnitBerbeda = $this->createLogbook($pesertaUnitBerbeda);
        $izinUnitBerbeda = $this->createIzin($pesertaUnitBerbeda);

        $pesertaDiubahAdmin = $this->createPeserta($unitA);
        $this->createAbsensi($pesertaDiubahAdmin, $unitA);
        $logbookDiubahAdmin = $this->createLogbook($pesertaDiubahAdmin);
        $izinDiubahAdmin = $this->createIzin($pesertaDiubahAdmin);
        DB::table('log_aktivitas')->insert([
            'aksi' => 'UPDATE_PESERTA',
            'deskripsi' => "Admin memperbarui peserta magang: {$pesertaDiubahAdmin->id}",
        ]);

        $this->jalankanBackfill();

        foreach ([
            $logbookVariasi,
            $izinVariasi,
            $logbookTanpaAbsensi,
            $izinTanpaAbsensi,
            $logbookUnitBerbeda,
            $izinUnitBerbeda,
            $logbookDiubahAdmin,
            $izinDiubahAdmin,
        ] as $record) {
            $this->assertNull($record->fresh()->id_unit_kerja, get_class($record)." ID {$record->id}");
        }

        $this->assertSame(0, DB::table('riwayat_unit_peserta')->count());
    }

    public function test_backfill_tetap_memproses_peserta_valid_dan_melaporkan_yang_dilewati(): void
    {
        $unitA = $this->createUnit();
        $unitB = $this->createUnit();

        $pesertaValid = $this->createPeserta($unitA);
        $absensiValid = $this->createAbsensi($pesertaValid, $unitA);
        $logbookValid = $this->createLogbook($pesertaValid, $absensiValid);
        $izinValid = $this->createIzin($pesertaValid);

        $pesertaDilewati = $this->createPeserta($unitA);
        $this->createAbsensi($pesertaDilewati, $unitA);
        $this->createAbsensi($pesertaDilewati, $unitB, '2026-01-03 08:00:00');
        $logbookDilewati = $this->createLogbook($pesertaDilewati);
        $izinDilewati = $this->createIzin($pesertaDilewati);

        Log::spy();
        $this->jalankanBackfill();

        $this->assertSame($unitA->id, $logbookValid->fresh()->id_unit_kerja);
        $this->assertSame($unitA->id, $izinValid->fresh()->id_unit_kerja);
        $this->assertNull($logbookDilewati->fresh()->id_unit_kerja);
        $this->assertNull($izinDilewati->fresh()->id_unit_kerja);
        $this->assertSame(1, DB::table('riwayat_unit_peserta')->where('id_peserta_magang', $pesertaValid->id)->count());
        $this->assertSame(0, DB::table('riwayat_unit_peserta')->where('id_peserta_magang', $pesertaDilewati->id)->count());

        Log::shouldHaveReceived('info')->once()->withArgs(
            fn (string $message, array $context): bool => $message === 'Backfill snapshot unit selesai.'
                && $context['peserta_diperiksa'] === 2
                && $context['peserta_berhasil_di_backfill'] === 1
                && $context['peserta_dilewati'] === 1
                && $context['peserta_dengan_banyak_unit_absensi'] === 1,
        );
    }

    public function test_log_update_yang_tidak_dapat_dipetakan_mencegah_backfill_berisiko_dan_dilaporkan(): void
    {
        $unit = $this->createUnit();
        $peserta = $this->createPeserta($unit);
        $absensi = $this->createAbsensi($peserta, $unit);
        $logbook = $this->createLogbook($peserta, $absensi);
        $izin = $this->createIzin($peserta);
        $logTidakTerbacaId = DB::table('log_aktivitas')->insertGetId([
            'aksi' => 'UPDATE_PESERTA',
            'deskripsi' => 'Admin memperbarui data peserta tanpa ID terbaca',
        ]);

        Log::spy();
        $this->jalankanBackfill();

        $this->assertNull($logbook->fresh()->id_unit_kerja);
        $this->assertNull($izin->fresh()->id_unit_kerja);
        $this->assertDatabaseCount('riwayat_unit_peserta', 0);

        Log::shouldHaveReceived('info')->once()->withArgs(
            fn (string $message, array $context): bool => $message === 'Backfill snapshot unit selesai.'
                && $context['peserta_berhasil_di_backfill'] === 0
                && $context['peserta_dilewati_karena_log_tidak_dapat_dipetakan'] === 1
                && $context['log_update_peserta_tidak_dapat_diparse'] === 1,
        );
        Log::shouldHaveReceived('warning')->once()->withArgs(
            fn (string $message, array $context): bool => $message === 'Backfill snapshot unit memerlukan pemeriksaan manual.'
                && $context['id_log_update_peserta_tidak_dapat_diparse'] === [$logTidakTerbacaId]
                && $context['peserta_perlu_diperiksa']['log_update_tidak_dapat_dipetakan'] === [$peserta->id],
        );
    }

    public function test_backfill_memproses_data_kosong_dengan_ringkasan_nol(): void
    {
        Log::spy();

        $this->jalankanBackfill();

        Log::shouldHaveReceived('info')->once()->withArgs(
            fn (string $message, array $context): bool => $message === 'Backfill snapshot unit selesai.'
                && $context['peserta_diperiksa'] === 0
                && $context['peserta_berhasil_di_backfill'] === 0
                && $context['peserta_dilewati'] === 0,
        );
        Log::shouldNotHaveReceived('warning');
    }

    public function test_backfill_membatalkan_semua_perubahan_peserta_jika_pencatatan_riwayat_gagal(): void
    {
        $unit = $this->createUnit();
        $peserta = $this->createPeserta($unit);
        $absensi = $this->createAbsensi($peserta, $unit);
        $logbook = $this->createLogbook($peserta, $absensi);
        $izin = $this->createIzin($peserta);

        if (DB::connection()->getDriverName() === 'pgsql') {
            $pesertaId = (int) $peserta->getKey();
            DB::statement(
                "ALTER TABLE riwayat_unit_peserta ADD CONSTRAINT reject_initial_unit_history CHECK (id_peserta_magang <> {$pesertaId})"
            );
        } else {
            DB::statement("
                CREATE TRIGGER reject_initial_unit_history
                BEFORE INSERT ON riwayat_unit_peserta
                BEGIN
                    SELECT RAISE(ABORT, 'forced history insert failure');
                END
            ");
        }

        try {
            $this->jalankanBackfill();
            $this->fail('Backfill harus gagal jika penulisan riwayat gagal.');
        } catch (QueryException $exception) {
            if (DB::connection()->getDriverName() === 'pgsql') {
                $this->assertSame('23514', (string) $exception->getCode());
            } else {
                $this->assertStringContainsString('forced history insert failure', $exception->getMessage());
            }
        }

        $this->assertNull($logbook->fresh()->id_unit_kerja);
        $this->assertNull($izin->fresh()->id_unit_kerja);
        $this->assertDatabaseCount('riwayat_unit_peserta', 0);
    }

    public function test_migration_status_peserta_mengonversi_menunggu_tanpa_mengubah_status_lain(): void
    {
        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement('
                ALTER TABLE peserta_magang
                DROP CONSTRAINT IF EXISTS peserta_magang_status_peserta_check
            ');
            DB::statement("
                ALTER TABLE peserta_magang
                ADD CONSTRAINT peserta_magang_status_peserta_check
                CHECK (status_peserta IN ('aktif', 'selesai', 'keluar', 'menunggu'))
            ");
        } else {
            Schema::table('peserta_magang', function (Blueprint $table): void {
                $table->enum('status_peserta', ['aktif', 'selesai', 'keluar', 'menunggu'])
                    ->default('aktif')
                    ->change();
            });
        }

        $unit = $this->createUnit();
        $peserta = collect(['menunggu', 'aktif', 'selesai', 'keluar'])
            ->map(fn (string $status): PesertaMagang => $this->createPeserta($unit, $status));

        $migration = require database_path('migrations/2026_11_11_021551_replace_menunggu_participant_status_with_pending.php');
        $migration->up();

        $this->assertSame(
            ['pending', 'aktif', 'selesai', 'keluar'],
            DB::table('peserta_magang')->orderBy('id')->pluck('status_peserta')->all(),
        );

        $migration->down();

        $this->assertDatabaseHas('peserta_magang', ['id' => $peserta[0]->id, 'status_peserta' => 'pending']);
        $this->createPeserta($unit, 'menunggu');
    }

    public function test_migration_status_izin_menjaga_nilai_lama_dan_menolak_rollback_lossy(): void
    {
        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement('
                ALTER TABLE pengajuan_izin
                DROP CONSTRAINT IF EXISTS pengajuan_izin_status_check
            ');
            DB::statement("
                ALTER TABLE pengajuan_izin
                ADD CONSTRAINT pengajuan_izin_status_check
                CHECK (status IN ('pending', 'approved', 'rejected'))
            ");
        } else {
            Schema::table('pengajuan_izin', function (Blueprint $table): void {
                $table->enum('status', ['pending', 'approved', 'rejected'])
                    ->default('pending')
                    ->change();
            });
        }

        $unit = $this->createUnit();
        $peserta = $this->createPeserta($unit);
        $statusLama = collect(['pending', 'approved', 'rejected'])
            ->map(fn (string $status): PengajuanIzin => $this->createIzin($peserta, null, $status));

        $migration = require database_path('migrations/2026_11_12_080020_modify_status_enum_pengajuan_izin.php');
        $migration->up();

        $this->assertSame(
            ['pending', 'approved', 'rejected'],
            DB::table('pengajuan_izin')->orderBy('id')->pluck('status')->all(),
        );

        $izinDibatalkan = $this->createIzin($peserta, null, 'cancelled');
        $rollbackDitolak = false;

        try {
            DB::transaction(function () use ($izinDibatalkan): void {
                DB::table('pengajuan_izin')
                    ->where('id', $izinDibatalkan->id)
                    ->update(['status' => 'unknown']);
            });
            $this->fail('Status izin yang tidak dikenal harus ditolak oleh constraint.');
        } catch (QueryException $exception) {
            if (DB::connection()->getDriverName() === 'pgsql') {
                $this->assertSame('23514', (string) $exception->getCode());
            } else {
                $this->assertStringContainsString('CHECK constraint failed', $exception->getMessage());
            }
        }

        $izinDibatalkan->refresh();

        try {
            $migration->down();
        } catch (RuntimeException $exception) {
            $rollbackDitolak = true;
            $this->assertStringContainsString('statuses outside', $exception->getMessage());
        }

        $this->assertTrue($rollbackDitolak);
        $this->assertDatabaseHas('pengajuan_izin', ['id' => $izinDibatalkan->id, 'status' => 'cancelled']);
        $this->assertCount(3, $statusLama);

        $izinDibatalkan->delete();
        $migration->down();

        $this->assertSame(
            ['pending', 'approved', 'rejected'],
            DB::table('pengajuan_izin')->orderBy('id')->pluck('status')->all(),
        );
    }

    public function test_postgresql_migration_izin_menyisakan_satu_constraint_status_bernama(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Pemeriksaan katalog constraint hanya dijalankan pada PostgreSQL testing.');
        }

        $constraints = DB::select("
            SELECT constraint_record.conname, pg_get_constraintdef(constraint_record.oid) AS definition
            FROM pg_constraint AS constraint_record
            JOIN pg_class AS table_record
                ON table_record.oid = constraint_record.conrelid
            JOIN pg_namespace AS schema_record
                ON schema_record.oid = table_record.relnamespace
            JOIN pg_attribute AS column_record
                ON column_record.attrelid = table_record.oid
            WHERE schema_record.nspname = current_schema()
                AND table_record.relname = 'pengajuan_izin'
                AND constraint_record.contype = 'c'
                AND column_record.attname = 'status'
                AND column_record.attisdropped = false
                AND constraint_record.conkey = ARRAY[column_record.attnum]::smallint[]
        ");

        $this->assertCount(1, $constraints);
        $this->assertSame('pengajuan_izin_status_check', $constraints[0]->conname);
        $this->assertStringContainsString('cancelled', $constraints[0]->definition);
    }

    public function test_postgresql_row_lock_blocks_a_second_connection(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Pemeriksaan row lock hanya dijalankan pada PostgreSQL testing.');
        }

        config(['database.connections.pgsql_lock_test' => config('database.connections.pgsql')]);
        DB::purge('pgsql_lock_test');

        $primaryConnection = DB::connection('pgsql');
        $secondaryConnection = DB::connection('pgsql_lock_test');
        $secondaryIdentity = $secondaryConnection->selectOne(
            'SELECT current_database() AS database_name, current_user AS role_name'
        );

        $this->assertSame('siamag_phpunit', $secondaryIdentity->database_name);
        $this->assertSame(config('database.connections.pgsql.username'), $secondaryIdentity->role_name);

        $recordId = null;
        $nestedTransactionStarted = false;

        try {
            $recordId = $secondaryConnection->table('users')->insertGetId([
                'name' => 'pgsql-locking-test',
                'email' => 'pgsql-locking-'.Str::uuid().'@example.test',
                'password' => 'synthetic-test-password',
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $primaryConnection->beginTransaction();
            $nestedTransactionStarted = true;

            $this->assertNotNull(
                $primaryConnection->table('users')->where('id', $recordId)->lockForUpdate()->first()
            );

            try {
                $secondaryConnection->select(
                    'SELECT id FROM users WHERE id = ? FOR UPDATE NOWAIT',
                    [$recordId]
                );
                $this->fail('A second connection must not acquire an already-held row lock.');
            } catch (QueryException $exception) {
                $this->assertSame('55P03', (string) $exception->getCode());
            }
        } finally {
            if ($nestedTransactionStarted) {
                $primaryConnection->rollBack();
            }

            if ($recordId !== null) {
                $secondaryConnection->table('users')->where('id', $recordId)->delete();
            }

            DB::purge('pgsql_lock_test');
        }
    }

    public function test_migration_menentukan_status_riwayat_legacy_dan_mencegah_rollback_lossy(): void
    {
        $migration = require database_path('migrations/2026_12_01_000001_add_scheduled_unit_changes_and_supervisor_history.php');
        $migration->down();

        $unitAsal = $this->createUnit();
        $unitTujuan = $this->createUnit();
        $peserta = $this->createPeserta($unitAsal);
        $tanggalKemarin = Carbon::now('Asia/Jakarta')->subDay()->toDateString();
        $tanggalBesok = Carbon::now('Asia/Jakarta')->addDay()->toDateString();
        $tanggalLusa = Carbon::now('Asia/Jakarta')->addDays(2)->toDateString();

        $riwayatDibatalkan = DB::table('riwayat_unit_peserta')->insertGetId([
            'id_peserta_magang' => $peserta->id,
            'id_unit_kerja_asal' => $unitAsal->id,
            'id_unit_kerja_tujuan' => $unitTujuan->id,
            'nama_unit_asal' => $unitAsal->nama_unit,
            'nama_unit_tujuan' => $unitTujuan->nama_unit,
            'tanggal_efektif' => $tanggalBesok,
            'alasan' => 'Dibatalkan',
            'dibatalkan_pada' => now(),
            'dicatat_pada' => now(),
        ]);
        $riwayatDiterapkan = DB::table('riwayat_unit_peserta')->insertGetId([
            'id_peserta_magang' => $peserta->id,
            'id_unit_kerja_asal' => $unitAsal->id,
            'id_unit_kerja_tujuan' => $unitTujuan->id,
            'nama_unit_asal' => $unitAsal->nama_unit,
            'nama_unit_tujuan' => $unitTujuan->nama_unit,
            'tanggal_efektif' => $tanggalKemarin,
            'alasan' => 'Sudah diterapkan',
            'dibatalkan_pada' => null,
            'dicatat_pada' => now(),
        ]);
        $riwayatTerjadwal = DB::table('riwayat_unit_peserta')->insertGetId([
            'id_peserta_magang' => $peserta->id,
            'id_unit_kerja_asal' => $unitAsal->id,
            'id_unit_kerja_tujuan' => $unitTujuan->id,
            'nama_unit_asal' => $unitAsal->nama_unit,
            'nama_unit_tujuan' => $unitTujuan->nama_unit,
            'tanggal_efektif' => $tanggalLusa,
            'alasan' => 'Belum diterapkan',
            'dibatalkan_pada' => null,
            'dicatat_pada' => now(),
        ]);

        $migration->up();

        $this->assertDatabaseHas('riwayat_unit_peserta', [
            'id' => $riwayatDibatalkan,
            'status' => 'cancelled',
            'tanggal_efektif' => $tanggalBesok,
        ]);
        $this->assertDatabaseHas('riwayat_unit_peserta', [
            'id' => $riwayatDiterapkan,
            'status' => 'applied',
            'tanggal_efektif' => $tanggalKemarin,
        ]);
        $this->assertDatabaseHas('riwayat_unit_peserta', [
            'id' => $riwayatTerjadwal,
            'status' => 'scheduled',
            'tanggal_efektif' => $tanggalLusa,
        ]);

        $rollbackDitolak = false;

        try {
            $migration->down();
        } catch (RuntimeException $exception) {
            $rollbackDitolak = true;
            $this->assertStringContainsString('contains records', $exception->getMessage());
        }

        $this->assertTrue($rollbackDitolak);
        $this->assertDatabaseHas('riwayat_unit_peserta', ['id' => $riwayatDibatalkan, 'status' => 'cancelled']);
    }

    public function test_migration_mencatat_penugasan_pembimbing_valid_dan_melewati_data_ambigu(): void
    {
        $this->travelTo(Carbon::parse('2026-12-02 09:00:00', 'Asia/Jakarta'));

        $migration = require database_path('migrations/2026_12_01_000001_add_scheduled_unit_changes_and_supervisor_history.php');
        $migration->down();

        $unitAktif = $this->createUnit();
        $pembimbingAktif = $this->createLegacyPembimbing(
            $unitAktif,
            'aktif',
            'aktif',
            '2026-12-01',
            null,
        );
        $unitTerjadwal = $this->createUnit();
        $pembimbingTerjadwal = $this->createLegacyPembimbing(
            $unitTerjadwal,
            'terjadwal',
            'aktif',
            '2026-12-03',
            '2026-12-31',
        );
        $unitTidakAktif = $this->createUnit();
        $pembimbingTidakAktif = $this->createLegacyPembimbing(
            $unitTidakAktif,
            'tidak-aktif',
            'nonaktif',
            '2026-12-01',
            null,
        );
        $unitPeriodeTidakValid = $this->createUnit();
        $pembimbingPeriodeTidakValid = $this->createLegacyPembimbing(
            $unitPeriodeTidakValid,
            'periode-tidak-valid',
            'aktif',
            '2026-12-03',
            '2026-12-02',
        );
        $unitAkunTidakAktif = $this->createUnit();
        $pembimbingAkunTidakAktif = $this->createLegacyPembimbing(
            $unitAkunTidakAktif,
            'akun-tidak-aktif',
            'aktif',
            '2026-12-03',
            null,
            'nonaktif',
        );

        Log::spy();
        $migration->up();

        $this->assertDatabaseHas('riwayat_penugasan_pembimbing', [
            'id_unit_kerja' => $unitAktif->id,
            'id_pembimbing' => $pembimbingAktif,
            'status' => 'active',
            'tanggal_mulai_tugas' => '2026-12-01',
        ]);
        $this->assertDatabaseHas('riwayat_penugasan_pembimbing', [
            'id_unit_kerja' => $unitTerjadwal->id,
            'id_pembimbing' => $pembimbingTerjadwal,
            'status' => 'scheduled',
            'tanggal_mulai_tugas' => '2026-12-03',
            'tanggal_selesai_tugas' => '2026-12-31',
            'diaktifkan_pada' => null,
            'dibatalkan_pada' => null,
        ]);
        $this->assertDatabaseHas('riwayat_penugasan_pembimbing', [
            'id_unit_kerja' => $unitTidakAktif->id,
            'id_pembimbing' => $pembimbingTidakAktif,
            'status' => 'completed',
        ]);
        $this->assertDatabaseMissing('riwayat_penugasan_pembimbing', [
            'id_pembimbing' => $pembimbingPeriodeTidakValid,
        ]);
        $this->assertDatabaseMissing('riwayat_penugasan_pembimbing', [
            'id_pembimbing' => $pembimbingAkunTidakAktif,
        ]);

        foreach ([
            [$unitAktif, $pembimbingAktif],
            [$unitTerjadwal, $pembimbingTerjadwal],
            [$unitTidakAktif, $pembimbingTidakAktif],
        ] as [$unit, $pembimbingId]) {
            $this->assertSame(
                1,
                DB::table('riwayat_penugasan_pembimbing')
                    ->where('id_unit_kerja', $unit->id)
                    ->where('id_pembimbing', $pembimbingId)
                    ->count(),
            );
        }

        Log::shouldHaveReceived('warning')->once()->withArgs(
            fn (string $message, array $context): bool => $message === 'Backfill riwayat penugasan pembimbing dilewati untuk data yang tidak konsisten.'
                && collect($context['penugasan'])->pluck('id_pembimbing')->all()
                    === [$pembimbingPeriodeTidakValid, $pembimbingAkunTidakAktif],
        );

        $foreignKeys = Schema::getForeignKeys('riwayat_penugasan_pembimbing');
        foreach ([
            ['columns' => ['id_unit_kerja'], 'on_delete' => 'restrict'],
            ['columns' => ['id_pembimbing'], 'on_delete' => 'restrict'],
            ['columns' => ['menggantikan_id'], 'on_delete' => 'set null'],
            ['columns' => ['dibuat_oleh'], 'on_delete' => 'set null'],
        ] as $expectedForeignKey) {
            $foreignKey = collect($foreignKeys)->first(
                fn (array $candidate): bool => $candidate['columns'] === $expectedForeignKey['columns'],
            );

            $this->assertNotNull($foreignKey);
            $this->assertSame($expectedForeignKey['on_delete'], strtolower((string) $foreignKey['on_delete']));
        }

        $defaultProbeId = DB::table('riwayat_penugasan_pembimbing')->insertGetId([
            'id_unit_kerja' => $unitAktif->id,
            'id_pembimbing' => $pembimbingAktif,
            'nama_unit' => $unitAktif->nama_unit,
            'nama_pembimbing' => 'Default Probe',
            'nip_pembimbing' => 'NIP-DEFAULT-PROBE',
            'tanggal_mulai_tugas' => '2026-12-02',
        ]);

        $this->assertDatabaseHas('riwayat_penugasan_pembimbing', [
            'id' => $defaultProbeId,
            'status' => 'active',
            'tanggal_selesai_tugas' => null,
            'alasan' => null,
            'nomor_dokumen' => null,
            'menggantikan_id' => null,
            'dibuat_oleh' => null,
            'diaktifkan_pada' => null,
            'dibatalkan_pada' => null,
        ]);
    }

    public function test_relasi_riwayat_unit_peserta_benar(): void
    {
        $unitAsal = $this->createUnit();
        $unitTujuan = $this->createUnit();
        $peserta = $this->createPeserta($unitTujuan);
        $riwayat = $this->createRiwayat($peserta, $unitAsal, $unitTujuan);

        $this->assertTrue($riwayat->pesertaMagang->is($peserta));
        $this->assertTrue($riwayat->unitAsal->is($unitAsal));
        $this->assertTrue($riwayat->unitTujuan->is($unitTujuan));
        $this->assertTrue($peserta->riwayatUnit->first()->is($riwayat));
    }

    public function test_riwayat_append_only_tidak_dapat_dihapus_atau_diubah(): void
    {
        $unit = $this->createUnit();
        $peserta = $this->createPeserta($unit);
        $riwayat = $this->createRiwayat($peserta, null, $unit);

        try {
            $riwayat->delete();
            $this->fail('Riwayat tidak boleh dihapus.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('append-only', $exception->getMessage());
        }

        $riwayat->refresh();

        try {
            $riwayat->update(['alasan' => 'Diubah diam-diam']);
            $this->fail('Isi riwayat tidak boleh diubah.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('tidak boleh diubah', $exception->getMessage());
        }

        $riwayat->refresh();
        $riwayat->update(['dibatalkan_pada' => now()]);

        $this->assertNotNull($riwayat->fresh()->dibatalkan_pada);
    }

    public function test_tanggal_efektif_tidak_boleh_ganda_untuk_peserta_yang_sama(): void
    {
        $unit = $this->createUnit();
        $peserta = $this->createPeserta($unit);
        $this->createRiwayat($peserta, null, $unit);

        $this->expectException(QueryException::class);

        $this->createRiwayat($peserta, null, $unit);
    }

    public function test_snapshot_logbook_tidak_dapat_diubah_setelah_terisi(): void
    {
        $unit = $this->createUnit();
        $unitBaru = $this->createUnit();
        $peserta = $this->createPeserta($unit);
        $logbook = $this->createLogbook($peserta, null, $unit);

        $this->expectException(RuntimeException::class);
        $logbook->update(['id_unit_kerja' => $unitBaru->id]);
    }

    public function test_snapshot_izin_tidak_dapat_diubah_setelah_terisi(): void
    {
        $unit = $this->createUnit();
        $unitBaru = $this->createUnit();
        $peserta = $this->createPeserta($unit);
        $izin = $this->createIzin($peserta, $unit);

        $this->expectException(RuntimeException::class);
        $izin->update(['id_unit_kerja' => $unitBaru->id]);
    }

    private function jalankanBackfill(): void
    {
        $migration = require database_path('migrations/2026_11_30_000003_backfill_unit_snapshot_and_riwayat_unit_peserta.php');
        $migration->up();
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

    private function createPeserta(UnitKerja $unit, string $status = 'aktif'): PesertaMagang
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
            'status_peserta' => $status,
            'tanggal_mulai' => '2026-01-01',
            'tanggal_selesai' => '2026-12-31',
        ]);
    }

    private function createLegacyPembimbing(
        UnitKerja $unit,
        string $suffix,
        string $status,
        string $tanggalMulai,
        ?string $tanggalSelesai,
        string $statusPengguna = 'aktif',
    ): int {
        $pengguna = Pengguna::create([
            'username' => 'pembimbing-'.Str::lower(Str::random(8)),
            'nama_lengkap' => 'Pembimbing '.$suffix,
            'password' => 'password',
            'role' => 'pembimbing',
            'status' => $statusPengguna,
        ]);
        $pembimbingId = DB::table('pembimbing')->insertGetId([
            'id_pengguna' => $pengguna->id,
            'id_unit_kerja' => $unit->id,
            'nip' => 'NIP-'.Str::upper(Str::random(8)),
            'jabatan' => 'Pembimbing',
            'status_pembimbing' => $status,
            'tanggal_mulai_tugas' => $tanggalMulai,
            'tanggal_selesai_tugas' => $tanggalSelesai,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('unit_kerja')
            ->where('id', $unit->id)
            ->update(['id_pembimbing' => $pembimbingId]);

        return $pembimbingId;
    }

    private function createAbsensi(PesertaMagang $peserta, UnitKerja $unit, string $tanggalJam = '2026-01-02 08:00:00'): Absensi
    {
        return Absensi::create([
            'id_peserta_magang' => $peserta->id,
            'id_unit_kerja' => $unit->id,
            'tanggal_jam' => $tanggalJam,
            'foto_selfie' => 'absensi/selfie.jpg',
            'latitude' => -7.8,
            'longitude' => 111.4,
            'status' => 'masuk',
        ]);
    }

    private function createLogbook(PesertaMagang $peserta, $absensi = null, ?UnitKerja $unit = null): Logbook
    {
        return Logbook::create([
            'id_peserta_magang' => $peserta->id,
            'id_absensi' => $absensi?->id,
            'id_unit_kerja' => $unit?->id,
            'tanggal' => '2026-01-02',
            'jam_mulai' => '08:00:00',
            'jam_selesai' => '09:00:00',
            'kegiatan' => 'Kegiatan uji',
            'status_verifikasi' => 'pending',
        ]);
    }

    private function createIzin(
        PesertaMagang $peserta,
        ?UnitKerja $unit = null,
        string $status = 'pending',
    ): PengajuanIzin {
        return PengajuanIzin::create([
            'id_peserta_magang' => $peserta->id,
            'id_unit_kerja' => $unit?->id,
            'jenis' => 'izin',
            'tanggal_mulai' => '2026-01-03',
            'tanggal_selesai' => '2026-01-04',
            'keterangan' => 'Keperluan keluarga',
            'status' => $status,
        ]);
    }

    private function createRiwayat(PesertaMagang $peserta, ?UnitKerja $asal, UnitKerja $tujuan): RiwayatUnitPeserta
    {
        return RiwayatUnitPeserta::create([
            'id_peserta_magang' => $peserta->id,
            'id_unit_kerja_asal' => $asal?->id,
            'id_unit_kerja_tujuan' => $tujuan->id,
            'nama_unit_asal' => $asal?->nama_unit,
            'nama_unit_tujuan' => $tujuan->nama_unit,
            'tanggal_efektif' => '2026-02-01',
            'alasan' => 'Perpindahan uji',
            'nomor_dokumen' => null,
        ]);
    }
}
