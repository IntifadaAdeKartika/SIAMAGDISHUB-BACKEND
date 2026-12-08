<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\PenugasanPembimbingService;
use App\Services\PerpindahanUnitService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Log;
use Throwable;

class ScheduledChangesController extends Controller
{
    public function __invoke(
        PerpindahanUnitService $perpindahanService,
        PenugasanPembimbingService $penugasanService
    ): JsonResponse {
        $perpindahanReport = [
            'applied' => 0,
            'failed' => 0,
        ];

        $penugasanReport = [
            'applied' => 0,
            'failed' => 0,
        ];

        $errors = [];

        try {
            $perpindahanReport = $perpindahanService->applyDueWithReport();
        } catch (Throwable $exception) {
            Log::error(
                'Gagal menjalankan proses jadwal perpindahan unit peserta.',
                ['exception' => $exception]
            );

            $errors[] = 'perpindahan_unit';
        }

        try {
            $penugasanReport = $penugasanService->applyDueWithReport();
        } catch (Throwable $exception) {
            Log::error(
                'Gagal menjalankan proses jadwal penugasan pembimbing.',
                ['exception' => $exception]
            );

            $errors[] = 'penugasan_pembimbing';
        }

        if ($perpindahanReport['failed'] > 0) {
            $errors[] = 'sebagian_perpindahan_unit_gagal';
        }

        if ($penugasanReport['failed'] > 0) {
            $errors[] = 'sebagian_penugasan_pembimbing_gagal';
        }

        $data = [
            'perpindahan_unit' => $perpindahanReport,
            'penugasan_pembimbing' => $penugasanReport,

            'perpindahan_unit_diterapkan' => $perpindahanReport['applied'],
            'penugasan_pembimbing_diterapkan' => $penugasanReport['applied'],

            'proses_gagal' => array_values(array_unique($errors)),
        ];

        if ($errors !== []) {
            return response()->json([
                'success' => false,
                'message' => 'Sebagian proses perubahan terjadwal gagal dijalankan. Periksa log aplikasi.',
                'data' => $data,
            ], 500);
        }

        return response()->json([
            'success' => true,
            'message' => 'Seluruh proses perubahan terjadwal berhasil dijalankan.',
            'data' => $data,
        ]);
    }
}
