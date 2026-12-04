<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\GantiPembimbingRequest;
use App\Http\Resources\RiwayatPenugasanPembimbingResource;
use App\Models\Pembimbing;
use App\Models\RiwayatPenugasanPembimbing;
use App\Models\UnitKerja;
use App\Services\PenugasanPembimbingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PenugasanPembimbingController extends Controller
{
    public function candidates(UnitKerja $unitKerja): JsonResponse
    {
        $assignedIds = RiwayatPenugasanPembimbing::query()
            ->whereIn('status', ['active', 'scheduled'])
            ->where('id_unit_kerja', '!=', $unitKerja->id)
            ->pluck('id_pembimbing');

        $pembimbing = Pembimbing::query()
            ->with('pengguna')
            ->where('status_pembimbing', 'aktif')
            ->whereHas('pengguna', fn ($query) => $query->where('status', 'aktif'))
            ->whereNotIn('id', $assignedIds)
            ->where(function ($query) use ($unitKerja): void {
                $query->whereNull('id_unit_kerja')
                    ->orWhere('id_unit_kerja', $unitKerja->id);
            })
            ->orderBy('id')
            ->get();

        return response()->json([
            'success' => true,
            'data' => $pembimbing->map(fn (Pembimbing $row): array => [
                'id' => $row->id,
                'nama_lengkap' => $row->pengguna?->nama_lengkap,
                'nip' => $row->nip,
                'jabatan' => $row->jabatan,
            ])->values(),
        ]);
    }

    public function history(UnitKerja $unitKerja): JsonResponse
    {
        $assignments = $unitKerja->riwayatPenugasanPembimbing()
            ->with(['pembimbing.pengguna', 'dibuatOleh', 'penggantiDari'])
            ->orderByDesc('tanggal_mulai_tugas')
            ->orderByDesc('id')
            ->get();

        return response()->json([
            'success' => true,
            'data' => RiwayatPenugasanPembimbingResource::collection($assignments),
        ]);
    }

    public function replace(
        GantiPembimbingRequest $request,
        UnitKerja $unitKerja,
        PenugasanPembimbingService $service
    ): JsonResponse {
        $pembimbing = Pembimbing::query()->findOrFail($request->integer('id_pembimbing_tujuan'));
        $assignment = $service->replace($unitKerja, $pembimbing, $request->validated(), $request->user());

        return response()->json([
            'success' => true,
            'message' => $assignment->status === 'scheduled'
                ? 'Pergantian Pembimbing berhasil dijadwalkan.'
                : 'Pembimbing unit kerja berhasil diganti.',
            'data' => new RiwayatPenugasanPembimbingResource($assignment->load([
                'pembimbing.pengguna',
                'dibuatOleh',
                'penggantiDari',
            ])),
        ], 201);
    }

    public function cancel(
        Request $request,
        UnitKerja $unitKerja,
        RiwayatPenugasanPembimbing $penugasan,
        PenugasanPembimbingService $service
    ): JsonResponse {
        if ((int) $penugasan->id_unit_kerja !== (int) $unitKerja->id) {
            abort(404);
        }

        $assignment = $service->cancel($penugasan, $request->user());

        return response()->json([
            'success' => true,
            'message' => 'Jadwal pergantian Pembimbing berhasil dibatalkan.',
            'data' => new RiwayatPenugasanPembimbingResource($assignment->load([
                'pembimbing.pengguna',
                'dibuatOleh',
                'penggantiDari',
            ])),
        ]);
    }
}
