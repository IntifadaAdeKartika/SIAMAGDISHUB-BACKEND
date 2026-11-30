<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\ResetPasswordRequest;
use App\Models\Pembimbing;
use App\Models\Pengguna;
use App\Models\PesertaMagang;
use App\Services\ActivityLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Hash;

class ResetPasswordController extends Controller
{
    /**
     * Reset password akun pengguna berdasarkan ID pengguna.
     */
    public function reset(ResetPasswordRequest $request, int $id): JsonResponse
    {
        $pengguna = Pengguna::find($id);

        if (! $pengguna) {
            return response()->json([
                'success' => false,
                'message' => 'Akun pengguna tidak ditemukan. Periksa kembali data yang dipilih.',
            ], 404);
        }

        return $this->tetapkanPasswordBaru($pengguna, $request->password);
    }

    /**
     * Reset password akun pengguna milik pembimbing yang dipilih.
     */
    public function resetPembimbing(ResetPasswordRequest $request, int $pembimbing): JsonResponse
    {
        $dataPembimbing = Pembimbing::find($pembimbing);

        if (! $dataPembimbing) {
            return response()->json([
                'success' => false,
                'message' => 'Data pembimbing tidak ditemukan.',
            ], 404);
        }

        $pengguna = $dataPembimbing->pengguna;

        if (! $pengguna || $pengguna->role !== 'pembimbing') {
            return response()->json([
                'success' => false,
                'message' => 'Akun pengguna untuk pembimbing ini tidak ditemukan atau tidak valid.',
            ], 404);
        }

        return $this->tetapkanPasswordBaru($pengguna, $request->password);
    }

    /**
     * Reset password akun pengguna milik peserta magang yang dipilih.
     */
    public function resetPesertaMagang(ResetPasswordRequest $request, int $peserta): JsonResponse
    {
        $dataPeserta = PesertaMagang::find($peserta);

        if (! $dataPeserta) {
            return response()->json([
                'success' => false,
                'message' => 'Data peserta magang tidak ditemukan.',
            ], 404);
        }

        $pengguna = $dataPeserta->pengguna;

        if (! $pengguna || $pengguna->role !== 'peserta_magang') {
            return response()->json([
                'success' => false,
                'message' => 'Akun pengguna untuk peserta magang ini tidak ditemukan atau tidak valid.',
            ], 404);
        }

        return $this->tetapkanPasswordBaru($pengguna, $request->password);
    }

    private function tetapkanPasswordBaru(Pengguna $pengguna, string $password): JsonResponse
    {
        $pengguna->update([
            'password' => Hash::make($password),
        ]);

        // Revoke semua active tokens pengguna yang direset agar harus login ulang
        $pengguna->tokens()->delete();

        ActivityLogger::log('RESET_PASSWORD', "Admin mereset password pengguna: {$pengguna->username} (ID: {$pengguna->id})");

        return response()->json([
            'success' => true,
            'message' => "Password pengguna {$pengguna->username} berhasil direset.",
        ]);
    }
}
