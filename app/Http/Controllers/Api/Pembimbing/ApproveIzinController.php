<?php

namespace App\Http\Controllers\Api\Pembimbing;

use App\Http\Controllers\Controller;
use App\Http\Requests\Pembimbing\ApproveIzinRequest;
use App\Http\Resources\PengajuanIzinResource;
use App\Models\Notifikasi;
use App\Models\PengajuanIzin;
use App\Services\ActivityLogger;
use App\Services\PembimbingUnitAccessService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

class ApproveIzinController extends Controller
{
    public function __construct(
        protected PembimbingUnitAccessService $unitAccess
    ) {}

    /**
     * Setujui atau tolak pengajuan izin/sakit peserta magang.
     */
    public function approve(ApproveIzinRequest $request, PengajuanIzin $pengajuanIzin): JsonResponse
    {
        $pembimbing = $request->user()->pembimbing;

        if (! $pembimbing) {
            return response()->json(['success' => false, 'message' => 'Profil pembimbing tidak ditemukan.'], 404);
        }

        if (! $this->unitAccess->allowsRecordProcessing($pengajuanIzin, $pembimbing)) {
            return response()->json(['success' => false, 'message' => 'Pengajuan izin tidak ditemukan di unit kerja Anda.'], 404);
        }

        return DB::transaction(function () use ($request, $pengajuanIzin, $pembimbing): JsonResponse {
            $pengajuanIzin = PengajuanIzin::query()
                ->whereKey($pengajuanIzin->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if (! $this->unitAccess->allowsRecordProcessing($pengajuanIzin, $pembimbing)) {
                return response()->json(['success' => false, 'message' => 'Pengajuan izin tidak ditemukan di unit kerja Anda.'], 404);
            }

            if ($pengajuanIzin->status !== 'pending') {
                return response()->json([
                    'success' => false,
                    'message' => 'Pengajuan izin sudah diproses dan tidak dapat diubah.',
                ], 422);
            }

            $pengajuanIzin->update([
                'status' => $request->status,
                'catatan_pembimbing' => $request->catatan_pembimbing,
                'diverifikasi_oleh' => $pembimbing->id,
                'diverifikasi_pada' => now(),
            ]);

            ActivityLogger::log('VERIFIKASI_IZIN', "Pembimbing merespon izin ID {$pengajuanIzin->id} dengan status: {$request->status}");

            $peserta = $pengajuanIzin->loadMissing('pesertaMagang')->pesertaMagang;
            if ($peserta) {
                $isApproved = $request->status === 'approved';
                Notifikasi::create([
                    'id_pengguna' => $peserta->id_pengguna,
                    'judul' => $isApproved ? 'Pengajuan Izin Disetujui' : 'Pengajuan Izin Ditolak',
                    'pesan' => "Pengajuan {$pengajuanIzin->jenis} Anda telah ".($isApproved ? 'disetujui' : 'ditolak').'.',
                    'tipe' => $isApproved ? 'success' : 'danger',
                ]);
            }

            return response()->json([
                'success' => true,
                'message' => "Pengajuan izin berhasil di-{$request->status}.",
                'data' => new PengajuanIzinResource($pengajuanIzin->fresh([
                    'pesertaMagang.pengguna',
                    'pesertaMagang.unitKerja.pembimbing.pengguna',
                    'pesertaMagang.unitKerja.pembimbingByUnit.pengguna',
                    'unitKerja.pembimbing.pengguna',
                    'unitKerja.pembimbingByUnit.pengguna',
                    'verifikator.pengguna',
                ])),
            ]);
        });
    }
}
