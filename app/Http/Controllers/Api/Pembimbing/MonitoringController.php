<?php

namespace App\Http\Controllers\Api\Pembimbing;

use App\Http\Controllers\Controller;
use App\Http\Resources\AbsensiListResource;
use App\Http\Resources\PesertaMagangResource;
use App\Models\Absensi;
use App\Models\PesertaMagang;
use App\Services\PembimbingUnitAccessService;
use App\Services\PerpindahanUnitService;
use App\Support\AbsensiDateRange;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class MonitoringController extends Controller
{
    public function __construct(
        protected PembimbingUnitAccessService $unitAccess,
        protected PerpindahanUnitService $perpindahanService
    ) {}

    public function rekapAbsensi(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'tanggal_mulai' => ['nullable', 'date_format:Y-m-d'],
            'tanggal_selesai' => ['nullable', 'date_format:Y-m-d'],
            'per_page' => ['nullable', 'integer', 'min:1'],
        ]);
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

        $query = Absensi::with([
            'pesertaMagang.pengguna',
            'pesertaMagang.unitKerja.pembimbing.pengguna',
            'pesertaMagang.unitKerja.pembimbingByUnit.pengguna',
            'unitKerja.pembimbing.pengguna',
            'unitKerja.pembimbingByUnit.pengguna',
        ]);

        $this->unitAccess->scope($query, $pembimbing);

        if (isset($filters['tanggal_mulai'])) {
            [$start] = AbsensiDateRange::forDate($filters['tanggal_mulai']);
            $query->where('tanggal_jam', '>=', $start);
        }

        if (isset($filters['tanggal_selesai'])) {
            [, $end] = AbsensiDateRange::forDate($filters['tanggal_selesai']);
            $query->where('tanggal_jam', '<', $end);
        }

        $perPage = min(25, max(1, (int) ($filters['per_page'] ?? 20)));
        $absensi = $query
            ->latest('tanggal_jam')
            ->paginate($perPage)
            ->withQueryString();

        return response()->json([
            'success' => true,
            'my_unit_kerja_id' => $unitId,
            'data' => AbsensiListResource::collection($absensi)->response()->getData(true),
        ]);
    }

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
        $query = PesertaMagang::with([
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
        ])->where('id_unit_kerja', $unitId);

        if ($request->filled('status_verifikasi')) {
            $query->whereHas('absensiList', function (Builder $absensiQuery) use ($request, $dayStart, $nextDayStart, $unitId): void {
                $absensiQuery
                    ->where('tanggal_jam', '>=', $dayStart)
                    ->where('tanggal_jam', '<', $nextDayStart)
                    ->whereNotNull('id_unit_kerja')
                    ->where('id_unit_kerja', $unitId)
                    ->where('status_verifikasi', $request->input('status_verifikasi'));
            });
        }

        $peserta = $query->latest('updated_at')->paginate($request->input('per_page', 20));

        return response()->json([
            'success' => true,
            'my_unit_kerja_id' => $unitId,
            'data' => PesertaMagangResource::collection($peserta)->response()->getData(true),
        ]);
    }
}
