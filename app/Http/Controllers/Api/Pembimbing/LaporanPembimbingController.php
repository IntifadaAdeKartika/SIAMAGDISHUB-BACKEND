<?php

namespace App\Http\Controllers\Api\Pembimbing;

use App\Http\Controllers\Controller;
use App\Http\Resources\AbsensiListResource;
use App\Http\Resources\LogbookResource;
use App\Models\Absensi;
use App\Models\Logbook;
use App\Models\Pembimbing;
use App\Services\PembimbingUnitAccessService;
use App\Support\AbsensiDateRange;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Validation\ValidationException;

class LaporanPembimbingController extends Controller
{
    public function __construct(
        protected PembimbingUnitAccessService $unitAccess
    ) {}

    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'jenis_laporan' => ['required', 'in:presensi,kehadiran,logbook'],
            'peserta_id' => ['nullable', 'integer'],
            'tanggal_mulai' => ['nullable', 'date_format:Y-m-d'],
            'tanggal_selesai' => ['nullable', 'date_format:Y-m-d'],
            'per_page' => ['nullable', 'integer', 'min:1'],
        ]);

        if (
            isset($filters['tanggal_mulai'], $filters['tanggal_selesai'])
            && $filters['tanggal_selesai'] < $filters['tanggal_mulai']
        ) {
            throw ValidationException::withMessages([
                'tanggal_selesai' => 'Tanggal selesai harus sama atau setelah tanggal mulai.',
            ]);
        }

        $pembimbing = $request->user()->pembimbing;

        if (! $pembimbing || $this->unitAccess->unitId($pembimbing) === null) {
            return response()->json([
                'success' => false,
                'message' => 'Profil atau unit kerja pembimbing tidak ditemukan.',
            ], 404);
        }

        return match ($filters['jenis_laporan']) {
            'presensi', 'kehadiran' => $this->attendanceReport($request, $pembimbing, $filters),
            'logbook' => $this->logbookReport($request, $pembimbing, $filters),
        };
    }

    /**
     * @param  array{peserta_id?: int|string, tanggal_mulai?: string, tanggal_selesai?: string, per_page?: int|string}  $filters
     */
    private function attendanceReport(Request $request, Pembimbing $pembimbing, array $filters): JsonResponse
    {
        $query = Absensi::with([
            'pesertaMagang.pengguna',
            'pesertaMagang.unitKerja.pembimbing.pengguna',
            'pesertaMagang.unitKerja.pembimbingByUnit.pengguna',
            'unitKerja.pembimbing.pengguna',
            'unitKerja.pembimbingByUnit.pengguna',
            'verifikator.pengguna',
        ]);

        $this->applyRecordScope($query, $pembimbing, $filters);
        $this->applyDateFilters($query, 'tanggal_jam', $filters);

        $perPage = min(25, max(1, (int) ($filters['per_page'] ?? 20)));
        $records = $query
            ->latest('tanggal_jam')
            ->paginate($perPage);

        return $this->reportResponse(
            'presensi',
            AbsensiListResource::collection($records->getCollection())->resolve($request),
            $records,
        );
    }

    /**
     * @param  array{peserta_id?: int|string, tanggal_mulai?: string, tanggal_selesai?: string, per_page?: int|string}  $filters
     */
    private function logbookReport(Request $request, Pembimbing $pembimbing, array $filters): JsonResponse
    {
        $query = Logbook::with([
            'pesertaMagang.pengguna',
            'pesertaMagang.unitKerja.pembimbing.pengguna',
            'pesertaMagang.unitKerja.pembimbingByUnit.pengguna',
            'unitKerja.pembimbing.pengguna',
            'unitKerja.pembimbingByUnit.pengguna',
            'verifikator.pengguna',
        ]);

        $this->applyRecordScope($query, $pembimbing, $filters);
        $this->applyDateFilters($query, 'tanggal', $filters);

        $records = $query
            ->latest('tanggal')
            ->latest('id')
            ->paginate($filters['per_page'] ?? 20);

        return $this->reportResponse(
            'logbook',
            LogbookResource::collection($records->getCollection())->resolve($request),
            $records,
        );
    }

    /**
     * @param  array{peserta_id?: int|string, tanggal_mulai?: string, tanggal_selesai?: string, per_page?: int|string}  $filters
     */
    private function applyRecordScope(Builder $query, Pembimbing $pembimbing, array $filters): void
    {
        $this->unitAccess->scope($query, $pembimbing);

        if (isset($filters['peserta_id'])) {
            $query->where('id_peserta_magang', $filters['peserta_id']);
        }
    }

    /**
     * @param  array{peserta_id?: int|string, tanggal_mulai?: string, tanggal_selesai?: string, per_page?: int|string}  $filters
     */
    private function applyDateFilters(Builder $query, string $column, array $filters): void
    {
        if (isset($filters['tanggal_mulai'])) {
            if ($column === 'tanggal_jam') {
                [$start] = AbsensiDateRange::forDate($filters['tanggal_mulai']);
                $query->where($column, '>=', $start);
            } else {
                $query->whereDate($column, '>=', $filters['tanggal_mulai']);
            }
        }

        if (isset($filters['tanggal_selesai'])) {
            if ($column === 'tanggal_jam') {
                [, $end] = AbsensiDateRange::forDate($filters['tanggal_selesai']);
                $query->where($column, '<', $end);
            } else {
                $query->whereDate($column, '<=', $filters['tanggal_selesai']);
            }
        }
    }

    private function reportResponse(
        string $jenisLaporan,
        array $data,
        LengthAwarePaginator $records,
    ): JsonResponse {
        return response()->json([
            'success' => true,
            'jenis_laporan' => $jenisLaporan,
            'data' => $data,
            'pagination' => [
                'current_page' => $records->currentPage(),
                'last_page' => $records->lastPage(),
                'per_page' => $records->perPage(),
                'total' => $records->total(),
            ],
        ]);
    }
}
