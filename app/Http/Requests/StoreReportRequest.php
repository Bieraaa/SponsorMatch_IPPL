<?php

namespace App\Http\Requests;

use App\Enums\ReportCategory;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Validasi form laporan akun (Pekerjaan 1 — moderasi Tahap A).
 *
 * Angka batas dibaca dari `config/moderation.php` supaya tidak di-hardcode
 * di controller maupun UI.
 */
class StoreReportRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $config = config('moderation.reports', []);
        $evidence = $config['evidence'] ?? [];

        $min = (int) ($config['chronology_min'] ?? 30);
        $max = (int) ($config['chronology_max'] ?? 3000);
        $maxFiles = (int) ($config['max_evidence_files'] ?? 5);
        $maxKb = (int) ($config['max_evidence_kb'] ?? 5120);
        $extensions = implode(',', $evidence['extensions'] ?? ['pdf', 'jpg', 'jpeg', 'png']);

        return [
            'category' => ['required', Rule::enum(ReportCategory::class)],
            'chronology' => ['required', 'string', 'min:'.$min, 'max:'.$max],
            'evidences' => ['nullable', 'array', 'max:'.$maxFiles],
            'evidences.*' => ['file', 'mimes:'.$extensions, 'max:'.$maxKb],
            'confirmed' => ['accepted'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        $config = config('moderation.reports', []);
        $min = (int) ($config['chronology_min'] ?? 30);
        $max = (int) ($config['chronology_max'] ?? 3000);
        $maxFiles = (int) ($config['max_evidence_files'] ?? 5);
        $maxKb = (int) ($config['max_evidence_kb'] ?? 5120);

        return [
            'category.required' => 'Pilih kategori laporan.',
            'category.enum' => 'Kategori laporan tidak valid.',
            'chronology.required' => 'Kronologi wajib diisi.',
            'chronology.min' => "Kronologi minimal {$min} karakter.",
            'chronology.max' => "Kronologi maksimal {$max} karakter.",
            'evidences.max' => "Bukti maksimal {$maxFiles} berkas.",
            'evidences.*.file' => 'Bukti harus berupa berkas.',
            'evidences.*.mimes' => 'Bukti harus berupa PDF atau gambar (JPG/PNG).',
            'evidences.*.max' => 'Ukuran tiap bukti maksimal '.round($maxKb / 1024).' MB.',
            'confirmed.accepted' => 'Centang konfirmasi bahwa laporan ini benar sebelum mengirim.',
        ];
    }
}
