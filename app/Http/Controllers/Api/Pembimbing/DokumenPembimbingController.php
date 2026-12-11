<?php

namespace App\Http\Controllers\Api\Pembimbing;

use App\Http\Controllers\Controller;
use App\Http\Requests\Pembimbing\UploadSuratBalasanRequest;
use App\Models\PesertaMagang;
use App\Services\ActivityLogger;
use App\Services\FileUploadService;
use App\Services\PembimbingUnitAccessService;
use App\Services\PerpindahanUnitService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\StreamedResponse;

class DokumenPembimbingController extends Controller
{
    public function __construct(
        protected FileUploadService $fileService,
        protected PembimbingUnitAccessService $unitAccess,
        protected PerpindahanUnitService $perpindahanService
    ) {}

    /**
     * Melihat dan mengunduh surat permohonan peserta magang (Read-Only / Arsip).
     */
    public function downloadSuratPermohonan(Request $request, int $id_peserta_magang): StreamedResponse
    {
        $peserta = $this->findPesertaBimbingan($request, $id_peserta_magang);

        if (! $peserta->file_surat_permohonan) {
            abort(404, 'Surat permohonan belum diunggah oleh peserta.');
        }

        $ext = pathinfo($peserta->file_surat_permohonan, PATHINFO_EXTENSION);
        $cleanName = str_replace(' ', '_', $peserta->pengguna->nama_lengkap ?? 'peserta');

        return $this->fileService->downloadResponse(
            $peserta->file_surat_permohonan,
            "Surat_Permohonan_{$cleanName}.{$ext}"
        );
    }

    /**
     * Mengunggah atau mengganti surat balasan dari Dishub.
     * Status dokumen otomatis menjadi lengkap.
     * File lama baru dihapus setelah file baru dan perubahan database berhasil.
     */
    public function uploadSuratBalasan(
        UploadSuratBalasanRequest $request,
        int $id_peserta_magang
    ): JsonResponse {
        $peserta = $this->findPesertaBimbingan($request, $id_peserta_magang);

        $fileLama = $peserta->file_surat_balasan;
        $isReplacement = filled($fileLama);

        // Simpan file baru terlebih dahulu agar file lama tetap aman.
        $pathBaru = $this->fileService->upload(
            $request->file('file_surat_balasan'),
            'dokumen/surat_balasan'
        );

        try {
            DB::transaction(function () use (
                $peserta,
                $pathBaru,
                $isReplacement
            ): void {
                $peserta->forceFill([
                    'file_surat_balasan' => $pathBaru,
                    'status_dokumen' => 'lengkap',
                ])->saveOrFail();

                ActivityLogger::log(
                    $isReplacement ? 'GANTI_SURAT_BALASAN' : 'UPLOAD_SURAT_BALASAN',
                    $isReplacement
                        ? "Pembimbing mengganti surat balasan peserta ID {$peserta->id}."
                        : "Pembimbing mengunggah surat balasan peserta ID {$peserta->id}."
                );
            });
        } catch (\Throwable $exception) {
            // Jika database atau pencatatan aktivitas gagal,
            // bersihkan file baru dan pertahankan file lama.
            $this->fileService->delete($pathBaru);

            throw $exception;
        }

        // File lama dihapus hanya setelah transaksi berhasil.
        if ($isReplacement && $fileLama !== $pathBaru) {
            $this->fileService->delete($fileLama);
        }

        $peserta->refresh();

        return response()->json([
            'success' => true,
            'message' => $isReplacement
                ? 'Surat balasan berhasil diganti.'
                : 'Surat balasan berhasil diunggah.',
            'data' => [
                'id_peserta_magang' => $peserta->id,
                'file_surat_balasan_url' => $this->fileService->url($pathBaru),
                'status_dokumen' => $peserta->status_dokumen,
            ],
        ]);
    }

    /**
     * Melihat dan mengunduh surat balasan milik peserta magang.
     */
    public function downloadSuratBalasan(Request $request, int $id_peserta_magang): StreamedResponse
    {
        $peserta = $this->findPesertaBimbingan($request, $id_peserta_magang);

        if (! $peserta->file_surat_balasan) {
            abort(404, 'Surat balasan belum diunggah untuk peserta ini.');
        }

        $ext = pathinfo($peserta->file_surat_balasan, PATHINFO_EXTENSION);
        $cleanName = str_replace(' ', '_', $peserta->pengguna->nama_lengkap ?? 'peserta');

        return $this->fileService->downloadResponse(
            $peserta->file_surat_balasan,
            "Surat_Balasan_{$cleanName}.{$ext}"
        );
    }

    private function findPesertaBimbingan(Request $request, int $idPesertaMagang): PesertaMagang
    {
        $pembimbing = $request->user()->pembimbing;
        $unitId = $pembimbing ? $this->unitAccess->unitId($pembimbing) : null;

        if ($unitId === null) {
            abort(404, 'Profil atau unit kerja pembimbing tidak ditemukan.');
        }

        $peserta = PesertaMagang::query()->findOrFail($idPesertaMagang);
        $this->perpindahanService->applyDueForParticipant($peserta);

        return PesertaMagang::with('pengguna')
            ->where('id_unit_kerja', $unitId)
            ->findOrFail($idPesertaMagang);
    }
}
