<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('riwayat_unit_peserta', function (Blueprint $table): void {
            $table->string('status')->default('applied');
            $table->timestamp('diterapkan_pada')->nullable();
            $table->foreignId('dibatalkan_oleh')->nullable()->constrained('pengguna')->nullOnDelete();
            $table->text('alasan_pembatalan')->nullable();
            $table->foreignId('id_pembimbing_asal')->nullable()->constrained('pembimbing')->nullOnDelete();
            $table->foreignId('id_pembimbing_tujuan')->nullable()->constrained('pembimbing')->nullOnDelete();
            $table->string('nama_pembimbing_asal')->nullable();
            $table->string('nama_pembimbing_tujuan')->nullable();
            $table->index(['status', 'tanggal_efektif'], 'riwayat_unit_peserta_status_efektif_index');
        });

        $tanggalHariIni = Carbon::now('Asia/Jakarta')->toDateString();

        DB::table('riwayat_unit_peserta')
            ->whereNotNull('dibatalkan_pada')
            ->update(['status' => 'cancelled']);

        DB::table('riwayat_unit_peserta')
            ->whereNull('dibatalkan_pada')
            ->where('tanggal_efektif', '>', $tanggalHariIni)
            ->update(['status' => 'scheduled']);

        Schema::create('riwayat_penugasan_pembimbing', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('id_unit_kerja')->constrained('unit_kerja')->restrictOnDelete();
            $table->foreignId('id_pembimbing')->constrained('pembimbing')->restrictOnDelete();
            $table->string('nama_unit');
            $table->string('nama_pembimbing');
            $table->string('nip_pembimbing');
            $table->date('tanggal_mulai_tugas');
            $table->date('tanggal_selesai_tugas')->nullable();
            $table->string('status')->default('active');
            $table->text('alasan')->nullable();
            $table->string('nomor_dokumen')->nullable();
            $table->foreignId('menggantikan_id')
                ->nullable()
                ->constrained('riwayat_penugasan_pembimbing')
                ->nullOnDelete();
            $table->foreignId('dibuat_oleh')->nullable()->constrained('pengguna')->nullOnDelete();
            $table->timestamp('diaktifkan_pada')->nullable();
            $table->timestamp('dibatalkan_pada')->nullable();
            $table->timestamps();

            $table->index(['id_unit_kerja', 'tanggal_mulai_tugas', 'tanggal_selesai_tugas'], 'riwayat_penugasan_unit_periode_index');
            $table->index(['id_pembimbing', 'tanggal_mulai_tugas', 'tanggal_selesai_tugas'], 'riwayat_penugasan_pembimbing_periode_index');
            $table->index(['status', 'tanggal_mulai_tugas'], 'riwayat_penugasan_status_mulai_index');
        });

        $penugasanPerluDitinjau = [];

        DB::table('unit_kerja')
            ->orderBy('id')
            ->get(['id', 'id_pembimbing', 'nama_unit'])
            ->each(function (object $unit) use ($tanggalHariIni, &$penugasanPerluDitinjau): void {
                $pembimbing = $unit->id_pembimbing
                    ? DB::table('pembimbing')->where('id', $unit->id_pembimbing)->first()
                    : DB::table('pembimbing')->where('id_unit_kerja', $unit->id)->orderBy('id')->first();

                if ($pembimbing === null) {
                    return;
                }

                $pengguna = DB::table('pengguna')->where('id', $pembimbing->id_pengguna)->first(['status']);
                $tanggalMulai = $pembimbing->tanggal_mulai_tugas
                    ?? ($pembimbing->created_at
                        ? Carbon::parse($pembimbing->created_at)->timezone('Asia/Jakarta')->toDateString()
                        : $tanggalHariIni);
                $tanggalSelesai = $pembimbing->tanggal_selesai_tugas;
                $statusPembimbingAktif = $pembimbing->status_pembimbing === 'aktif';
                $statusPenggunaAktif = ($pengguna?->status ?? null) === 'aktif';

                if ($tanggalSelesai !== null && $tanggalSelesai < $tanggalMulai) {
                    $penugasanPerluDitinjau[] = [
                        'id_unit_kerja' => (int) $unit->id,
                        'id_pembimbing' => (int) $pembimbing->id,
                        'alasan' => 'tanggal_selesai_sebelum_tanggal_mulai',
                    ];

                    return;
                }

                if ($tanggalMulai > $tanggalHariIni && (! $statusPembimbingAktif || ! $statusPenggunaAktif)) {
                    $penugasanPerluDitinjau[] = [
                        'id_unit_kerja' => (int) $unit->id,
                        'id_pembimbing' => (int) $pembimbing->id,
                        'alasan' => 'penugasan_mendatang_pembimbing_tidak_aktif',
                    ];

                    return;
                }

                $aktif = $statusPembimbingAktif
                    && $statusPenggunaAktif
                    && $tanggalMulai <= $tanggalHariIni
                    && ($tanggalSelesai === null || $tanggalSelesai >= $tanggalHariIni);
                $status = $tanggalMulai > $tanggalHariIni
                    ? 'scheduled'
                    : ($aktif ? 'active' : 'completed');

                DB::table('riwayat_penugasan_pembimbing')->insert([
                    'id_unit_kerja' => $unit->id,
                    'id_pembimbing' => $pembimbing->id,
                    'nama_unit' => $unit->nama_unit,
                    'nama_pembimbing' => DB::table('pengguna')->where('id', $pembimbing->id_pengguna)->value('nama_lengkap') ?? 'Pembimbing',
                    'nip_pembimbing' => $pembimbing->nip,
                    'tanggal_mulai_tugas' => $tanggalMulai,
                    'tanggal_selesai_tugas' => $tanggalSelesai,
                    'status' => $status,
                    'diaktifkan_pada' => $status === 'active' ? now() : null,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            });

        if ($penugasanPerluDitinjau !== []) {
            Log::warning('Backfill riwayat penugasan pembimbing dilewati untuk data yang tidak konsisten.', [
                'penugasan' => $penugasanPerluDitinjau,
            ]);
        }

        Schema::create('pengambilalihan_pekerjaan_pembimbing', function (Blueprint $table): void {
            $table->id();
            $table->string('jenis_record', 32);
            $table->unsignedBigInteger('id_record');
            $table->foreignId('id_unit_kerja')->constrained('unit_kerja')->restrictOnDelete();
            $table->foreignId('id_pembimbing_asal')->nullable()->constrained('pembimbing')->nullOnDelete();
            $table->foreignId('id_pembimbing_tujuan')->constrained('pembimbing')->restrictOnDelete();
            $table->foreignId('diambil_oleh')->constrained('pengguna')->restrictOnDelete();
            $table->timestamp('diambil_pada')->useCurrent();

            $table->unique(['jenis_record', 'id_record'], 'pengambilalihan_jenis_record_unique');
            $table->index(['id_unit_kerja', 'id_pembimbing_tujuan'], 'pengambilalihan_unit_tujuan_index');
        });
    }

    public function down(): void
    {
        foreach ([
            'riwayat_unit_peserta',
            'riwayat_penugasan_pembimbing',
            'pengambilalihan_pekerjaan_pembimbing',
        ] as $table) {
            if (DB::table($table)->exists()) {
                throw new RuntimeException(
                    "Cannot roll back scheduled unit and supervisor history while {$table} contains records.",
                );
            }
        }

        Schema::dropIfExists('pengambilalihan_pekerjaan_pembimbing');
        Schema::dropIfExists('riwayat_penugasan_pembimbing');

        Schema::table('riwayat_unit_peserta', function (Blueprint $table): void {
            $table->dropIndex('riwayat_unit_peserta_status_efektif_index');
            $table->dropConstrainedForeignId('dibatalkan_oleh');
            $table->dropConstrainedForeignId('id_pembimbing_asal');
            $table->dropConstrainedForeignId('id_pembimbing_tujuan');
            $table->dropColumn([
                'status',
                'diterapkan_pada',
                'alasan_pembatalan',
                'nama_pembimbing_asal',
                'nama_pembimbing_tujuan',
            ]);
        });
    }
};
