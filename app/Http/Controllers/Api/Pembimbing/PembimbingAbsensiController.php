<?php

namespace App\Http\Controllers\Api\Pembimbing;

use App\Http\Controllers\Controller;
use App\Http\Requests\Pembimbing\MintaRevisiAbsensiRequest;
use App\Http\Resources\AbsensiDetailResource;
use App\Http\Resources\AbsensiListResource;
use App\Models\Absensi;
use App\Models\Notifikasi;
use App\Models\Pembimbing;
use App\Services\AbsensiRevisionService;
use App\Services\ActivityLogger;
use App\Services\PembimbingUnitAccessService;
use App\Support\AbsensiDateRange;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PembimbingAbsensiController extends Controller
{
    public function __construct(
        protected AbsensiRevisionService $revisionService,
        protected PembimbingUnitAccessService $unitAccess
    ) {}

    public function index(Request $request): JsonResponse
    {
        $pembimbing = $this->pembimbingAktif($request);

        if (! $pembimbing) {
            return $this->profilTidakDitemukan();
        }

        $validated = $request->validate([
            'tanggal_mulai' => ['nullable', 'date_format:Y-m-d'],
            'tanggal_selesai' => ['nullable', 'date_format:Y-m-d'],
            'id_peserta_magang' => ['nullable', 'integer'],
            'status_verifikasi' => ['nullable', 'in:pending,approved,rejected'],
            'status_revisi' => ['nullable', 'in:menunggu_revisi,menunggu_verifikasi,disetujui,ditolak'],
            'search' => ['nullable', 'string', 'max:100'],
            'per_page' => ['nullable', 'integer', 'min:1'],
        ]);

        $query = Absensi::query()
            ->with([
                'pesertaMagang.pengguna',
                'pesertaMagang.unitKerja.pembimbing.pengguna',
                'pesertaMagang.unitKerja.pembimbingByUnit.pengguna',
                'unitKerja.pembimbing.pengguna',
                'unitKerja.pembimbingByUnit.pengguna',
                'verifikator.pengguna',
            ]);

        $this->unitAccess->scope($query, $pembimbing);

        if (! empty($validated['tanggal_mulai'])) {
            [$start] = AbsensiDateRange::forDate($validated['tanggal_mulai']);
            $query->where('tanggal_jam', '>=', $start);
        }

        if (! empty($validated['tanggal_selesai'])) {
            [, $end] = AbsensiDateRange::forDate($validated['tanggal_selesai']);
            $query->where('tanggal_jam', '<', $end);
        }

        if (! empty($validated['id_peserta_magang'])) {
            $query->where('id_peserta_magang', $validated['id_peserta_magang']);
        }

        if (! empty($validated['status_verifikasi'])) {
            $query->where('status_verifikasi', $validated['status_verifikasi']);
        }

        if (! empty($validated['search'])) {
            $query->whereHas('pesertaMagang.pengguna', function ($q) use ($validated): void {
                $q->where('nama_lengkap', 'like', '%'.$validated['search'].'%');
            });
        }

        match ($validated['status_revisi'] ?? null) {
            'menunggu_revisi' => $query->where('status_verifikasi', 'pending')->where('revisi_diminta', true),
            'menunggu_verifikasi' => $query->where('status_verifikasi', 'pending')
                ->where('revisi_diminta', false)
                ->whereNotNull('revisi_dikirim_pada'),
            'disetujui' => $query->where('status_verifikasi', 'approved'),
            'ditolak' => $query->where('status_verifikasi', 'rejected'),
            default => null,
        };

        $perPage = min(25, max(1, (int) ($validated['per_page'] ?? 20)));
        $absensi = $query->orderByDesc('tanggal_jam')->paginate($perPage)->withQueryString();

        return response()->json([
            'success' => true,
            'message' => 'Daftar absensi peserta bimbingan.',
            'data' => AbsensiListResource::collection($absensi)->response()->getData(true),
        ]);
    }

    public function show(Request $request, Absensi $absensi): JsonResponse
    {
        $pembimbing = $this->pembimbingAktif($request);

        if (! $pembimbing) {
            return $this->profilTidakDitemukan();
        }

        if (! $this->dalamScope($absensi, $pembimbing)) {
            return $this->tidakDitemukan();
        }

        return $this->detailResponse($absensi);
    }

    public function riwayat(Request $request, Absensi $absensi): JsonResponse
    {
        $pembimbing = $this->pembimbingAktif($request);

        if (! $pembimbing) {
            return $this->profilTidakDitemukan();
        }

        if (! $this->dalamScope($absensi, $pembimbing)) {
            return $this->tidakDitemukan();
        }

        return $this->detailResponse($absensi);
    }

    public function mintaRevisi(MintaRevisiAbsensiRequest $request, Absensi $absensi): JsonResponse
    {
        $pembimbing = $this->pembimbingAktif($request);

        if (! $pembimbing) {
            return $this->profilTidakDitemukan();
        }

        if (! $this->dapatDiproses($absensi, $pembimbing)) {
            return $this->tidakDitemukan();
        }

        $validated = $request->validated();
        $catatan = trim((string) ($validated['catatan'] ?? ''))
            ?: trim((string) ($validated['catatan_pembimbing'] ?? ''));

        if ($catatan === '') {
            throw ValidationException::withMessages([
                'catatan' => ['Catatan revisi wajib diisi.'],
            ]);
        }

        return DB::transaction(function () use ($request, $absensi, $pembimbing, $validated, $catatan): JsonResponse {
            $absensi = Absensi::query()->whereKey($absensi->getKey())->lockForUpdate()->firstOrFail();

            if (! $this->dapatDiproses($absensi, $pembimbing)) {
                return $this->tidakDitemukan();
            }

            $target = $this->revisionService->mintaRevisi(
                $absensi,
                (string) $validated['bagian'],
                $catatan,
                $pembimbing,
                $request->user()->nama_lengkap
            );

            $labelBagian = $this->revisionService->labelBagian((string) $validated['bagian']);
            $this->notifyPesertaRevisi($absensi, $labelBagian, $catatan);

            ActivityLogger::log(
                'MINTA_REVISI_ABSENSI',
                "Pembimbing {$request->user()->nama_lengkap} meminta revisi {$labelBagian} absensi ID {$absensi->id}: {$catatan}"
            );

            return response()->json([
                'success' => true,
                'message' => "Permintaan revisi {$labelBagian} berhasil dikirim kepada peserta.",
                'data' => [
                    'bagian' => $validated['bagian'],
                    'absensi' => AbsensiListResource::collection($target),
                    'riwayat_revisi' => $this->revisionService->serialisasiRiwayat(
                        $this->revisionService->riwayatGabungan($absensi->fresh())
                    ),
                ],
            ]);
        });
    }

    private function detailResponse(Absensi $absensi): JsonResponse
    {
        $absensi = $absensi->fresh([
            'pesertaMagang.pengguna',
            'pesertaMagang.unitKerja.pembimbing.pengguna',
            'pesertaMagang.unitKerja.pembimbingByUnit.pengguna',
            'unitKerja.pembimbing.pengguna',
            'unitKerja.pembimbingByUnit.pengguna',
            'verifikator.pengguna',
        ]);

        $pasangan = $this->revisionService->pasangan($absensi);

        return response()->json([
            'success' => true,
            'message' => 'Detail absensi peserta bimbingan.',
            'data' => [
                'absensi' => new AbsensiDetailResource($absensi),
                'pasangan' => [
                    'check_in' => $pasangan[AbsensiRevisionService::BAGIAN_CHECK_IN]
                        ? new AbsensiDetailResource($pasangan[AbsensiRevisionService::BAGIAN_CHECK_IN])
                        : null,
                    'check_out' => $pasangan[AbsensiRevisionService::BAGIAN_CHECK_OUT]
                        ? new AbsensiDetailResource($pasangan[AbsensiRevisionService::BAGIAN_CHECK_OUT])
                        : null,
                ],
                'bagian_revisi_aktif' => $this->revisionService->bagianAktif($absensi),
                'riwayat_revisi' => $this->revisionService->serialisasiRiwayat(
                    $this->revisionService->riwayatGabungan($absensi)
                ),
            ],
        ]);
    }

    private function notifyPesertaRevisi(Absensi $absensi, string $labelBagian, string $catatan): void
    {
        $peserta = $absensi->loadMissing('pesertaMagang')->pesertaMagang;

        if (! $peserta) {
            return;
        }

        $tanggal = $absensi->tanggal_jam?->format('d/m/Y') ?? '-';

        Notifikasi::create([
            'id_pengguna' => $peserta->id_pengguna,
            'judul' => 'Presensi Perlu Direvisi',
            'pesan' => "Pembimbing meminta revisi {$labelBagian} presensi Anda tanggal {$tanggal}. Catatan: {$catatan}. Silakan perbaiki melalui menu absensi.",
            'tipe' => 'warning',
            'link' => '/peserta/absensi.html?revisi='.$absensi->id,
            'id_absensi' => $absensi->id,
        ]);
    }

    private function pembimbingAktif(Request $request): ?Pembimbing
    {
        return $request->user()?->pembimbing;
    }

    private function dalamScope(Absensi $absensi, Pembimbing $pembimbing): bool
    {
        return $this->unitAccess->allowsRecord($absensi, $pembimbing);
    }

    private function dapatDiproses(Absensi $absensi, Pembimbing $pembimbing): bool
    {
        return $this->unitAccess->allowsRecordProcessing($absensi, $pembimbing);
    }

    private function profilTidakDitemukan(): JsonResponse
    {
        return response()->json([
            'success' => false,
            'message' => 'Profil pembimbing atau unit kerja tidak ditemukan.',
        ], 404);
    }

    private function tidakDitemukan(): JsonResponse
    {
        return response()->json([
            'success' => false,
            'message' => 'Absensi tidak ditemukan di unit kerja Anda.',
        ], 404);
    }
}
