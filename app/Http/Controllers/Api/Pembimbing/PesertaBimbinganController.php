<?php

namespace App\Http\Controllers\Api\Pembimbing;

use App\Http\Controllers\Controller;
use App\Http\Resources\PesertaMagangResource;
use App\Models\PesertaMagang;
use App\Services\PembimbingUnitAccessService;
use App\Services\PerpindahanUnitService;
use App\Support\AbsensiDateRange;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PesertaBimbinganController extends Controller
{
    public function __construct(
        protected PembimbingUnitAccessService $unitAccess,
        protected PerpindahanUnitService $perpindahanService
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

        $this->perpindahanService->applyDueForUnit($unitId);

        $today = AbsensiDateRange::todayDate();
        [$dayStart, $nextDayStart] = AbsensiDateRange::forDate($today);

        $peserta = PesertaMagang::with([
            'pengguna',
            'unitKerja.pembimbing.pengguna',
            'unitKerja.pembimbingByUnit.pengguna',
            'absensiList' => function (HasMany $query) use ($dayStart, $nextDayStart, $unitId): void {
                $query->where('tanggal_jam', '>=', $dayStart)
                    ->where('tanggal_jam', '<', $nextDayStart)
                    ->whereNotNull('id_unit_kerja')
                    ->where('id_unit_kerja', $unitId)
                    ->latest('tanggal_jam');
            },
            'logbookList' => function (HasMany $query) use ($today, $unitId): void {
                $query->whereDate('tanggal', $today)
                    ->whereNotNull('id_unit_kerja')
                    ->where('id_unit_kerja', $unitId)
                    ->latest('created_at')
                    ->latest('id');
            },
        ])
            ->where('id_unit_kerja', $unitId)
            ->latest('updated_at')
            ->paginate(15);

        return response()->json([
            'success' => true,
            'my_unit_kerja_id' => $unitId,
            'data' => PesertaMagangResource::collection($peserta)->response()->getData(true),
        ]);
    }
}
