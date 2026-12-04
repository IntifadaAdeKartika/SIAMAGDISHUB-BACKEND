<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

return new class extends Migration
{
    public function up(): void
    {
        $peserta = DB::table('peserta_magang')
            ->get(['id', 'id_unit_kerja', 'tanggal_mulai']);
        $absensiPerPeserta = DB::table('absensi')
            ->select('id_peserta_magang')
            ->selectRaw('COUNT(*) AS jumlah_absensi')
            ->selectRaw('COUNT(id_unit_kerja) AS absensi_dengan_unit')
            ->selectRaw('COUNT(DISTINCT id_unit_kerja) AS jumlah_unit')
            ->selectRaw('MIN(id_unit_kerja) AS unit_id')
            ->groupBy('id_peserta_magang')
            ->get()
            ->keyBy('id_peserta_magang');
        $namaUnit = DB::table('unit_kerja')->pluck('nama_unit', 'id');
        $pesertaDiubahAdmin = [];
        $logTidakTerbaca = [];
        $logUntukPesertaTidakDitemukan = [];
        $idPeserta = array_fill_keys(
            $peserta->pluck('id')->map(fn ($id): int => (int) $id)->all(),
            true,
        );

        foreach (DB::table('log_aktivitas')
            ->where('aksi', 'UPDATE_PESERTA')
            ->get(['id', 'deskripsi']) as $log) {
            if (! is_string($log->deskripsi) || ! preg_match('/peserta magang:\s*(\d+)(?:\D|$)/i', $log->deskripsi, $cocok)) {
                $logTidakTerbaca[] = (int) $log->id;

                continue;
            }

            $pesertaId = (int) $cocok[1];

            if (! isset($idPeserta[$pesertaId])) {
                $logUntukPesertaTidakDitemukan[] = (int) $log->id;

                continue;
            }

            $pesertaDiubahAdmin[$pesertaId] = true;
        }

        $ringkasan = [
            'peserta_diperiksa' => $peserta->count(),
            'peserta_berhasil_di_backfill' => 0,
            'peserta_dilewati' => 0,
            'peserta_sudah_memiliki_data' => 0,
            'peserta_dengan_banyak_unit_absensi' => 0,
            'peserta_tanpa_absensi' => 0,
            'peserta_dengan_log_update_admin' => 0,
            'peserta_dengan_data_tidak_konsisten' => 0,
            'log_update_peserta_tidak_dapat_diparse' => count($logTidakTerbaca),
            'peserta_dilewati_karena_log_tidak_dapat_dipetakan' => 0,
        ];
        $perluPemeriksaanManual = [
            'tanpa_absensi' => [],
            'banyak_unit_absensi' => [],
            'log_update_admin' => [],
            'data_tidak_konsisten' => [],
        ];
        $pesertaTerverifikasi = [];

        foreach ($peserta as $barisPeserta) {
            $pesertaId = (int) $barisPeserta->id;
            $absensi = $absensiPerPeserta->get($pesertaId);

            if (! $absensi) {
                $ringkasan['peserta_dilewati']++;
                $ringkasan['peserta_tanpa_absensi']++;
                $perluPemeriksaanManual['tanpa_absensi'][] = $pesertaId;

                continue;
            }

            if ((int) $absensi->jumlah_unit > 1) {
                $ringkasan['peserta_dilewati']++;
                $ringkasan['peserta_dengan_banyak_unit_absensi']++;
                $perluPemeriksaanManual['banyak_unit_absensi'][] = $pesertaId;

                continue;
            }

            if (
                (int) $absensi->jumlah_absensi !== (int) $absensi->absensi_dengan_unit
                || (int) $absensi->jumlah_unit !== 1
                || $barisPeserta->id_unit_kerja === null
                || (int) $barisPeserta->id_unit_kerja !== (int) $absensi->unit_id
                || $barisPeserta->tanggal_mulai === null
                || ! isset($namaUnit[(int) $absensi->unit_id])
            ) {
                $ringkasan['peserta_dilewati']++;
                $ringkasan['peserta_dengan_data_tidak_konsisten']++;
                $perluPemeriksaanManual['data_tidak_konsisten'][] = $pesertaId;

                continue;
            }

            if (isset($pesertaDiubahAdmin[$pesertaId])) {
                $ringkasan['peserta_dilewati']++;
                $ringkasan['peserta_dengan_log_update_admin']++;
                $perluPemeriksaanManual['log_update_admin'][] = $pesertaId;

                continue;
            }

            $pesertaTerverifikasi[$pesertaId] = [
                'unit_id' => (int) $absensi->unit_id,
                'nama_unit' => $namaUnit[(int) $absensi->unit_id],
                'tanggal_mulai' => $barisPeserta->tanggal_mulai,
            ];
        }

        if ($logTidakTerbaca !== []) {
            $perluPemeriksaanManual['log_update_tidak_dapat_dipetakan'] = array_keys($pesertaTerverifikasi);
            $ringkasan['peserta_dilewati'] += count($pesertaTerverifikasi);
            $ringkasan['peserta_dilewati_karena_log_tidak_dapat_dipetakan'] = count($pesertaTerverifikasi);
            $pesertaTerverifikasi = [];
        }

        foreach ($pesertaTerverifikasi as $pesertaId => $data) {
            $berhasilDiubah = DB::transaction(function () use ($pesertaId, $data): bool {
                $logbookUpdated = DB::table('logbook')
                    ->where('id_peserta_magang', $pesertaId)
                    ->whereNull('id_unit_kerja')
                    ->update(['id_unit_kerja' => $data['unit_id']]);
                $izinUpdated = DB::table('pengajuan_izin')
                    ->where('id_peserta_magang', $pesertaId)
                    ->whereNull('id_unit_kerja')
                    ->update(['id_unit_kerja' => $data['unit_id']]);

                $riwayatExists = DB::table('riwayat_unit_peserta')
                    ->where('id_peserta_magang', $pesertaId)
                    ->exists();
                $riwayatInserted = 0;

                if (! $riwayatExists) {
                    $riwayatInserted = DB::table('riwayat_unit_peserta')->insertOrIgnore([
                        'id_peserta_magang' => $pesertaId,
                        'id_unit_kerja_asal' => null,
                        'id_unit_kerja_tujuan' => $data['unit_id'],
                        'nama_unit_asal' => null,
                        'nama_unit_tujuan' => $data['nama_unit'],
                        'tanggal_efektif' => $data['tanggal_mulai'],
                        'alasan' => 'Pencatatan awal (impor migrasi)',
                        'nomor_dokumen' => null,
                        'dibuat_oleh' => null,
                        'dicatat_pada' => now(),
                        'dibatalkan_pada' => null,
                    ]);
                }

                return $logbookUpdated + $izinUpdated + $riwayatInserted > 0;
            });

            if ($berhasilDiubah) {
                $ringkasan['peserta_berhasil_di_backfill']++;

                continue;
            }

            $ringkasan['peserta_sudah_memiliki_data']++;
        }

        Log::info('Backfill snapshot unit selesai.', $ringkasan);

        if (
            $logTidakTerbaca !== []
            || $logUntukPesertaTidakDitemukan !== []
            || array_filter($perluPemeriksaanManual) !== []
        ) {
            Log::warning('Backfill snapshot unit memerlukan pemeriksaan manual.', [
                'peserta_perlu_diperiksa' => array_filter($perluPemeriksaanManual),
                'id_log_update_peserta_tidak_dapat_diparse' => $logTidakTerbaca,
                'id_log_update_peserta_tanpa_peserta' => $logUntukPesertaTidakDitemukan,
            ]);
        }
    }

    public function down(): void
    {
        // Backfill historis tidak boleh dibatalkan dengan menghapus data.
    }
};
