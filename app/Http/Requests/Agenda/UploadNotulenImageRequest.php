<?php

namespace App\Http\Requests\Agenda;

use App\Models\Agenda;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

class UploadNotulenImageRequest extends FormRequest
{
    public function authorize(): bool
    {
        $agenda = $this->route('agenda');

        return $agenda instanceof Agenda && Gate::allows('manageMinutes', $agenda);
    }

    /**
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return [
            'image' => [
                'required',
                'file',
                'image',
                'mimes:jpg,jpeg,png,webp',
                'mimetypes:image/jpeg,image/png,image/webp',
                'max:2048',
                'dimensions:max_width=4000,max_height=4000',
            ],
            'alt' => ['nullable', 'string', 'max:200'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'image.required' => 'Pilih berkas gambar terlebih dahulu untuk disisipkan.',
            'image.file' => 'Berkas gambar tidak valid.',
            'image.image' => 'Berkas yang diunggah harus berupa gambar (JPEG, PNG, atau WebP).',
            'image.mimes' => 'Format gambar harus berupa JPG, JPEG, PNG, atau WebP.',
            'image.mimetypes' => 'Tipe berkas gambar harus JPEG, PNG, atau WebP.',
            'image.max' => 'Ukuran gambar maksimal 2 MB.',
            'image.dimensions' => 'Resolusi gambar terlalu besar (maksimal 4000 × 4000 piksel).',
            'alt.max' => 'Teks alternatif gambar maksimal 200 karakter.',
        ];
    }
}
