<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\PenugasanPembimbingService;
use App\Services\PerpindahanUnitService;
use Illuminate\Http\JsonResponse;

class ScheduledChangesController extends Controller
{
    public function __invoke(
        PerpindahanUnitService $perpindahanService,
        PenugasanPembimbingService $penugasanService
    ): JsonResponse {
        $perpindahanCount = $perpindahanService->applyDue();
        $penugasanCount = $penugasanService->applyDue();

        return response()->json([
            'success' => true,
            'data' => [
                'perpindahan_unit_diterapkan' => $perpindahanCount,
                'penugasan_pembimbing_diterapkan' => $penugasanCount,
            ],
        ]);
    }
}
