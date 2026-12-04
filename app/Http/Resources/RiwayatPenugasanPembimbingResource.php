<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class RiwayatPenugasanPembimbingResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'id_unit_kerja' => $this->id_unit_kerja,
            'id_pembimbing' => $this->id_pembimbing,
            'nama_unit' => $this->nama_unit,
            'nama_pembimbing' => $this->nama_pembimbing,
            'nip_pembimbing' => $this->nip_pembimbing,
            'tanggal_mulai_tugas' => $this->tanggal_mulai_tugas?->toDateString(),
            'tanggal_selesai_tugas' => $this->tanggal_selesai_tugas?->toDateString(),
            'status' => $this->status,
            'alasan' => $this->alasan,
            'nomor_dokumen' => $this->nomor_dokumen,
            'menggantikan_id' => $this->menggantikan_id,
            'diaktifkan_pada' => $this->diaktifkan_pada?->toISOString(),
            'dibatalkan_pada' => $this->dibatalkan_pada?->toISOString(),
            'dibuat_oleh' => $this->dibuat_oleh,
            'pembimbing' => $this->whenLoaded('pembimbing', fn () => $this->pembimbing
                ? new PembimbingResource($this->pembimbing->loadMissing('pengguna'))
                : null),
            'dibuat_oleh_pengguna' => $this->whenLoaded('dibuatOleh', fn () => $this->dibuatOleh
                ? new PenggunaResource($this->dibuatOleh)
                : null),
            'penugasan_digantikan' => $this->whenLoaded('penggantiDari', fn () => $this->penggantiDari
                ? [
                    'id' => $this->penggantiDari->id,
                    'nama_pembimbing' => $this->penggantiDari->nama_pembimbing,
                    'nip_pembimbing' => $this->penggantiDari->nip_pembimbing,
                ]
                : null),
        ];
    }
}
