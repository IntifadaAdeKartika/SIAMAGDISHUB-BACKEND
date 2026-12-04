<?php

namespace App\Http\Controllers\Api\Pembimbing;

use App\Http\Controllers\Controller;
use App\Http\Resources\PengajuanIzinResource;
use App\Models\PengajuanIzin;
use App\Services\PembimbingUnitAccessService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PembimbingPengajuanIzinController extends Controller
{
    public function __construct(
        protected PembimbingUnitAccessService $unitAccess
    ) {}

    public function index(Request $request): JsonResponse
    {
        $pembimbing = $request->user()->pembimbing;

        if (! $pembimbing) {
            return response()->json([
                'success' => false,
                'message' => 'Profil atau unit kerja pembimbing tidak ditemukan.',
            ], 404);
        }

        $unitId = $this->unitAccess->unitId($pembimbing);

        if ($unitId === null) {
            return response()->json([
                'success' => false,
                'message' => 'Profil atau unit kerja pembimbing tidak ditemukan.',
            ], 404);
        }

        $pengajuanIzin = PengajuanIzin::with([
            'pesertaMagang.pengguna',
            'pesertaMagang.unitKerja.pembimbing.pengguna',
            'pesertaMagang.unitKerja.pembimbingByUnit.pengguna',
            'unitKerja.pembimbing.pengguna',
            'unitKerja.pembimbingByUnit.pengguna',
            'verifikator.pengguna',
        ])
            ->whereNotNull('id_unit_kerja')
            ->where('id_unit_kerja', $unitId)
            ->latest()
            ->paginate(15);

        return response()->json([
            'success' => true,
            'my_unit_kerja_id' => $unitId,
            'data' => PengajuanIzinResource::collection($pengajuanIzin)->response()->getData(true),
        ]);
    }
}
