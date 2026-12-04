<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\StoreUnitKerjaRequest;
use App\Http\Requests\Admin\UpdateUnitKerjaRequest;
use App\Http\Resources\UnitKerjaResource;
use App\Models\Pembimbing;
use App\Models\RiwayatPenugasanPembimbing;
use App\Models\RiwayatUnitPeserta;
use App\Models\UnitKerja;
use App\Services\ActivityLogger;
use App\Services\PenugasanPembimbingService;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class UnitKerjaController extends Controller
{
    public function listForFilter(): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => UnitKerja::query()
                ->orderBy('nama_unit')
                ->get(['id', 'nama_unit']),
        ]);
    }

    public function index(Request $request): JsonResponse
    {
        $query = UnitKerja::with(['induk', 'pembimbing.pengguna', 'pembimbingByUnit.pengguna']);

        if ($request->filled('tipe')) {
            $query->where('tipe', $request->tipe);
        }

        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }

        if ($request->filled('search')) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where('nama_unit', 'ilike', "%{$search}%")
                    ->orWhere('kode_unit', 'ilike', "%{$search}%");
            });
        }

        $units = $query
            ->latest('updated_at')
            ->orderByDesc('id')
            ->paginate($request->input('per_page', 15));

        return response()->json([
            'success' => true,
            'data' => UnitKerjaResource::collection($units)->response()->getData(true),
        ]);
    }

    public function store(StoreUnitKerjaRequest $request, PenugasanPembimbingService $penugasanService): JsonResponse
    {
        $validated = $request->validated();
        $unit = DB::transaction(function () use ($validated, $request): UnitKerja {
            $idPembimbing = $validated['id_pembimbing'] ?? null;
            unset($validated['id_pembimbing']);
            $unit = UnitKerja::create($validated);

            if ($idPembimbing !== null) {
                $penugasanService->assignInitial(
                    $unit,
                    Pembimbing::query()->findOrFail($idPembimbing),
                    [],
                    $request->user(),
                );
            }

            ActivityLogger::log('CREATE_UNIT_KERJA', "Admin membuat unit kerja: {$unit->nama_unit}");

            return $unit;
        });

        return response()->json([
            'success' => true,
            'message' => 'Unit kerja berhasil dibuat.',
            'data' => new UnitKerjaResource($unit->load(['induk', 'pembimbing.pengguna', 'pembimbingByUnit.pengguna'])),
        ], 201);
    }

    public function show(UnitKerja $unitKerja): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => new UnitKerjaResource($unitKerja->load(['induk', 'pembimbing.pengguna', 'pembimbingByUnit.pengguna', 'subUnit'])),
        ]);
    }

    public function update(UpdateUnitKerjaRequest $request, UnitKerja $unitKerja): JsonResponse
    {
        $validated = $request->validated();

        if (array_key_exists('id_pembimbing', $validated)
            && (int) $validated['id_pembimbing'] !== (int) $unitKerja->id_pembimbing) {
            throw ValidationException::withMessages([
                'id_pembimbing' => 'Perubahan Pembimbing harus menggunakan endpoint penggantian yang menyimpan riwayat penugasan.',
            ]);
        }

        if (($validated['status'] ?? $unitKerja->status) !== 'aktif') {
            $hasScheduledChange = RiwayatUnitPeserta::query()
                ->where('status', 'scheduled')
                ->where(function ($query) use ($unitKerja): void {
                    $query->where('id_unit_kerja_asal', $unitKerja->id)
                        ->orWhere('id_unit_kerja_tujuan', $unitKerja->id);
                })
                ->exists()
                || RiwayatPenugasanPembimbing::query()
                    ->where('id_unit_kerja', $unitKerja->id)
                    ->where('status', 'scheduled')
                    ->exists();

            if ($hasScheduledChange) {
                throw ValidationException::withMessages([
                    'status' => 'Unit kerja tidak dapat dinonaktifkan selama masih memiliki perubahan penempatan yang dijadwalkan.',
                ]);
            }
        }

        $unitKerja->update($validated);
        ActivityLogger::log('UPDATE_UNIT_KERJA', "Admin memperbarui unit kerja: {$unitKerja->nama_unit}");

        return response()->json([
            'success' => true,
            'message' => 'Unit kerja berhasil diperbarui.',
            'data' => new UnitKerjaResource($unitKerja->fresh(['induk', 'pembimbing.pengguna', 'pembimbingByUnit.pengguna'])),
        ]);
    }

    public function destroy(UnitKerja $unitKerja): JsonResponse
    {
        $unitId = $unitKerja->id;
        $referensi = array_filter([
            'riwayat perpindahan' => DB::table('riwayat_unit_peserta')
                ->where('id_unit_kerja_asal', $unitId)
                ->orWhere('id_unit_kerja_tujuan', $unitId)
                ->count(),
            'riwayat penugasan pembimbing' => DB::table('riwayat_penugasan_pembimbing')->where('id_unit_kerja', $unitId)->count(),
            'absensi' => DB::table('absensi')->where('id_unit_kerja', $unitId)->count(),
            'logbook' => DB::table('logbook')->where('id_unit_kerja', $unitId)->count(),
            'pengajuan izin' => DB::table('pengajuan_izin')->where('id_unit_kerja', $unitId)->count(),
            'peserta magang' => DB::table('peserta_magang')->where('id_unit_kerja', $unitId)->count(),
            'pembimbing' => DB::table('pembimbing')->where('id_unit_kerja', $unitId)->count(),
            'sub unit kerja' => DB::table('unit_kerja')->where('id_induk', $unitId)->count(),
        ], fn (int $jumlah): bool => $jumlah > 0);

        if ($referensi !== []) {
            return response()->json([
                'success' => false,
                'message' => 'Unit kerja tidak dapat dihapus karena masih memiliki data terkait. Nonaktifkan unit kerja dengan mengubah status menjadi nonaktif.',
                'data' => ['referensi' => $referensi],
            ], 422);
        }

        $nama = $unitKerja->nama_unit;

        try {
            $unitKerja->delete();
        } catch (QueryException) {
            return response()->json([
                'success' => false,
                'message' => 'Unit kerja tidak dapat dihapus karena masih dirujuk data lain. Nonaktifkan unit kerja sebagai gantinya.',
            ], 422);
        }

        ActivityLogger::log('DELETE_UNIT_KERJA', "Admin menghapus unit kerja: {$nama}");

        return response()->json([
            'success' => true,
            'message' => 'Unit kerja berhasil dihapus.',
        ]);
    }
}
