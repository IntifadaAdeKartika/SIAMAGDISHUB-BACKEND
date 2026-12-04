<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

class PindahUnitPesertaMagangRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->isAdmin() ?? false;
    }

    public function rules(): array
    {
        return [
            'id_unit_kerja_tujuan' => [
                'required',
                'integer',
                Rule::exists('unit_kerja', 'id')->where('status', 'aktif'),
            ],
            'tanggal_efektif' => [
                'required',
                'date_format:Y-m-d',
                'after_or_equal:'.Carbon::now('Asia/Jakarta')->toDateString(),
            ],
            'alasan' => ['required', 'string', 'max:1000'],
            'nomor_dokumen' => ['nullable', 'string', 'max:255'],
        ];
    }
}
