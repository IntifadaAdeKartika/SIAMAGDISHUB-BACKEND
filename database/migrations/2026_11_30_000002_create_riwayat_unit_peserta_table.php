<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('riwayat_unit_peserta', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('id_peserta_magang')
                ->constrained('peserta_magang')
                ->cascadeOnDelete();
            $table->foreignId('id_unit_kerja_asal')
                ->nullable()
                ->constrained('unit_kerja')
                ->restrictOnDelete();
            $table->foreignId('id_unit_kerja_tujuan')
                ->constrained('unit_kerja')
                ->restrictOnDelete();
            $table->string('nama_unit_asal')->nullable();
            $table->string('nama_unit_tujuan');
            $table->date('tanggal_efektif');
            $table->text('alasan');
            $table->string('nomor_dokumen')->nullable();
            $table->foreignId('dibuat_oleh')
                ->nullable()
                ->constrained('pengguna')
                ->nullOnDelete();
            $table->timestamp('dicatat_pada')->useCurrent();
            $table->timestamp('dibatalkan_pada')->nullable();

            $table->unique(
                ['id_peserta_magang', 'tanggal_efektif'],
                'riwayat_unit_peserta_tanggal_efektif_unique',
            );
            $table->index('id_unit_kerja_asal', 'riwayat_unit_peserta_unit_asal_index');
            $table->index('id_unit_kerja_tujuan', 'riwayat_unit_peserta_unit_tujuan_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('riwayat_unit_peserta');
    }
};
