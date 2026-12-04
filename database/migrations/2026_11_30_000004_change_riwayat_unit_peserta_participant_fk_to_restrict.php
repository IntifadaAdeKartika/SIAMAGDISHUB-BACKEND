<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $foreignKeys = collect(Schema::getForeignKeys('riwayat_unit_peserta'))
            ->filter(fn (array $foreignKey): bool => $foreignKey['columns'] === ['id_peserta_magang']);

        foreach ($foreignKeys as $foreignKey) {
            if (strtolower((string) $foreignKey['on_delete']) !== 'restrict') {
                Schema::table('riwayat_unit_peserta', function (Blueprint $table): void {
                    $table->dropForeign(['id_peserta_magang']);
                });
            }
        }

        $hasRestrict = collect(Schema::getForeignKeys('riwayat_unit_peserta'))
            ->contains(fn (array $foreignKey): bool => $foreignKey['columns'] === ['id_peserta_magang']
                && strtolower((string) $foreignKey['on_delete']) === 'restrict');

        if (! $hasRestrict) {
            Schema::table('riwayat_unit_peserta', function (Blueprint $table): void {
                $table->foreign('id_peserta_magang')
                    ->references('id')
                    ->on('peserta_magang')
                    ->restrictOnDelete();
            });
        }
    }

    public function down(): void
    {
        // Riwayat unit tidak boleh kehilangan proteksi arsip saat rollback.
    }
};
