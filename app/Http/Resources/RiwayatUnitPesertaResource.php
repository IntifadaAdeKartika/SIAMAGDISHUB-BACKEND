<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class RiwayatUnitPesertaResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'id_peserta_magang' => $this->id_peserta_magang,
            'id_unit_kerja_asal' => $this->id_unit_kerja_asal,
            'id_unit_kerja_tujuan' => $this->id_unit_kerja_tujuan,
            'id_pembimbing_asal' => $this->id_pembimbing_asal,
            'id_pembimbing_tujuan' => $this->id_pembimbing_tujuan,
            'nama_unit_asal' => $this->nama_unit_asal,
            'nama_unit_tujuan' => $this->nama_unit_tujuan,
            'nama_pembimbing_asal' => $this->nama_pembimbing_asal,
            'nama_pembimbing_tujuan' => $this->nama_pembimbing_tujuan,
            'tanggal_efektif' => $this->tanggal_efektif?->toDateString(),
            'alasan' => $this->alasan,
            'nomor_dokumen' => $this->nomor_dokumen,
            'status' => $this->status,
            'dicatat_pada' => $this->dicatat_pada?->toISOString(),
            'diterapkan_pada' => $this->diterapkan_pada?->toISOString(),
            'dibatalkan_pada' => $this->dibatalkan_pada?->toISOString(),
            'alasan_pembatalan' => $this->alasan_pembatalan,
            'dibuat_oleh' => $this->dibuat_oleh,
            'dibatalkan_oleh' => $this->dibatalkan_oleh,
            'pembuat' => $this->whenLoaded('pembuat', fn () => $this->pembuat ? new PenggunaResource($this->pembuat) : null),
            'pembatal' => $this->whenLoaded('pembatal', fn () => $this->pembatal ? new PenggunaResource($this->pembatal) : null),
            'unit_asal' => $this->whenLoaded('unitAsal', fn () => $this->unitAsal ? new UnitKerjaResource($this->unitAsal) : null),
            'unit_tujuan' => $this->whenLoaded('unitTujuan', fn () => $this->unitTujuan ? new UnitKerjaResource($this->unitTujuan) : null),
            'pembimbing_asal' => $this->whenLoaded('pembimbingAsal', fn () => $this->pembimbingAsal ? new PembimbingResource($this->pembimbingAsal) : null),
            'pembimbing_tujuan' => $this->whenLoaded('pembimbingTujuan', fn () => $this->pembimbingTujuan ? new PembimbingResource($this->pembimbingTujuan) : null),
        ];
    }
}
