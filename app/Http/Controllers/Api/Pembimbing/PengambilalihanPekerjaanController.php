<?php

namespace App\Http\Controllers\Api\Pembimbing;

use App\Http\Controllers\Controller;
use App\Http\Resources\AbsensiListResource;
use App\Http\Resources\LogbookResource;
use App\Http\Resources\PengajuanIzinResource;
use App\Models\Absensi;
use App\Models\Logbook;
use App\Models\PengajuanIzin;
use App\Services\PembimbingUnitAccessService;
use App\Services\PengambilalihanPekerjaanService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PengambilalihanPekerjaanController extends Controller
{
    public function __construct(
        protected PembimbingUnitAccessService $unitAccess,
        protected PengambilalihanPekerjaanService $takeoverService
    ) {}

    public function index(Request $request): JsonResponse
    {
        $pembimbing = $request->user()->pembimbing;

        if ($pembimbing === null || $this->unitAccess->unitId($pembimbing) === null) {
            return response()->json([
                'success' => false,
                'message' => 'Profil atau penugasan aktif Pembimbing tidak ditemukan.',
            ], 404);
        }

        $unitId = $this->unitAccess->unitId($pembimbing);
        $absensi = Absensi::query()
            ->with(['pesertaMagang.pengguna', 'unitKerja'])
            ->where('id_unit_kerja', $unitId)
            ->where('status_verifikasi', 'pending')
            ->latest('created_at')
            ->limit(100)
            ->get()
            ->filter(fn (Absensi $record): bool => $this->unitAccess->canTakeOver($record, $pembimbing))
            ->take(25)
            ->map(fn (Absensi $record): array => (new AbsensiListResource($record))->resolve($request))
            ->values();

        $logbook = Logbook::query()
            ->with(['pesertaMagang.pengguna', 'unitKerja'])
            ->where('id_unit_kerja', $unitId)
            ->where('status_verifikasi', 'pending')
            ->where('is_draft', false)
            ->latest('created_at')
            ->limit(100)
            ->get()
            ->filter(fn (Logbook $record): bool => $this->unitAccess->canTakeOver($record, $pembimbing))
            ->take(25)
            ->map(fn (Logbook $record): array => (new LogbookResource($record))->resolve($request))
            ->values();

        $pengajuanIzin = PengajuanIzin::query()
            ->with(['pesertaMagang.pengguna', 'unitKerja'])
            ->where('id_unit_kerja', $unitId)
            ->where('status', 'pending')
            ->latest('created_at')
            ->limit(100)
            ->get()
            ->filter(fn (PengajuanIzin $record): bool => $this->unitAccess->canTakeOver($record, $pembimbing))
            ->take(25)
            ->map(fn (PengajuanIzin $record): array => (new PengajuanIzinResource($record))->resolve($request))
            ->values();

        return response()->json([
            'success' => true,
            'data' => [
                'absensi' => $absensi,
                'logbook' => $logbook,
                'pengajuan_izin' => $pengajuanIzin,
                'total' => $absensi->count() + $logbook->count() + $pengajuanIzin->count(),
            ],
        ]);
    }

    public function store(Request $request, string $jenis, int $record, PengambilalihanPekerjaanService $service): JsonResponse
    {
        $pembimbing = $request->user()->pembimbing;

        if ($pembimbing === null) {
            return response()->json([
                'success' => false,
                'message' => 'Profil Pembimbing tidak ditemukan.',
            ], 404);
        }

        $takeover = $service->takeOver($jenis, $record, $pembimbing, $request->user());

        return response()->json([
            'success' => true,
            'message' => 'Pekerjaan pending berhasil diambil alih.',
            'data' => [
                'id' => $takeover->id,
                'jenis_record' => $takeover->jenis_record,
                'id_record' => $takeover->id_record,
                'id_unit_kerja' => $takeover->id_unit_kerja,
                'id_pembimbing_asal' => $takeover->id_pembimbing_asal,
                'id_pembimbing_tujuan' => $takeover->id_pembimbing_tujuan,
                'diambil_pada' => $takeover->diambil_pada?->toISOString(),
            ],
        ], 201);
    }
}
