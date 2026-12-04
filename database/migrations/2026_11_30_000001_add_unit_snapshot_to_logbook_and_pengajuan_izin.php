<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $this->tambahkanSnapshot('logbook');
        $this->tambahkanSnapshot('pengajuan_izin');
    }

    private function tambahkanSnapshot(string $tabel): void
    {
        if (! Schema::hasColumn($tabel, 'id_unit_kerja')) {
            Schema::table($tabel, function (Blueprint $table): void {
                $table->foreignId('id_unit_kerja')
                    ->nullable()
                    ->constrained('unit_kerja')
                    ->restrictOnDelete();
            });
        }

        $namaIndex = $tabel.'_id_unit_kerja_index';

        if (! Schema::hasIndex($tabel, $namaIndex)) {
            Schema::table($tabel, function (Blueprint $table) use ($namaIndex): void {
                $table->index('id_unit_kerja', $namaIndex);
            });
        }
    }

    public function down(): void
    {
        // Snapshot unit adalah data historis dan tidak boleh hilang saat rollback.
    }
};
