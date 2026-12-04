<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Carbon;

class GantiPembimbingRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->isAdmin() ?? false;
    }

    public function rules(): array
    {
        return [
            'id_pembimbing_tujuan' => ['required', 'integer', 'exists:pembimbing,id'],
            'tanggal_efektif' => [
                'required',
                'date_format:Y-m-d',
                'after_or_equal:'.Carbon::now('Asia/Jakarta')->toDateString(),
            ],
            'tanggal_selesai_tugas' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:tanggal_efektif'],
            'alasan' => ['required', 'string', 'max:1000'],
            'nomor_dokumen' => ['nullable', 'string', 'max:255'],
        ];
    }
}
