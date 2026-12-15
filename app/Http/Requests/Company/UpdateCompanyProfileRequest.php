<?php

namespace App\Http\Requests\Company;

use App\Enums\VerificationStatus;
use Closure;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Validasi formulir "Profil Perusahaan".
 *
 * Hanya akun perusahaan yang boleh mengubah profilnya sendiri. Profil
 * inilah sumber utama rekomendasi AI, sehingga minimal nama dan bidang
 * industri wajib diisi.
 */
class UpdateCompanyProfileRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->isCompany() ?? false;
    }

    protected function prepareForValidation(): void
    {
        $merge = [];
        foreach (['sponsorship_min', 'sponsorship_max'] as $field) {
            $raw = $this->input($field);
            if (is_string($raw) && preg_replace('/\D/', '', $raw) !== '') {
                $merge[$field] = (int) preg_replace('/\D/', '', $raw);
            }
        }

        if ($merge !== []) {
            $this->merge($merge);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $logo = config('sponsormatch.company_logo');

        $locked = $this->identityIsLocked();

        return [
            // Nama badan usaha adalah IDENTITAS. Terkunci saat verified/pending.
            'company_name' => [
                'required', 'string', 'max:100',
                function (string $attribute, mixed $value, Closure $fail): void {
                    if (! $this->identityIsLocked()) {
                        return;
                    }

                    $current = $this->user()?->companyProfile?->companyName;

                    if (trim((string) $value) !== trim((string) $current)) {
                        $fail('Nama perusahaan terkunci karena akun sudah/sedang diverifikasi. Hubungi admin untuk perubahan.');
                    }
                },
            ],
            'nib' => ['nullable', 'string', 'max:50', $this->lockedIdentityRule('nib', fn () => $this->user()?->companyProfile?->nib)],
            'npwp' => ['nullable', 'string', 'max:50', $this->lockedIdentityRule('npwp', fn () => $this->user()?->companyProfile?->npwp)],
            'nik' => ['nullable', 'string', 'max:50', $this->lockedIdentityRule('nik', fn () => $this->user()?->identityNumbers()->where('type', 'nik')->first()?->number_encrypted)],
            'business_form' => ['nullable', 'string', 'in:pt,cv,ud,koperasi,yayasan,other', $this->lockedIdentityRule('business_form', fn () => $this->user()?->companyProfile?->business_form)],
            'is_authorized_representative' => ['nullable', 'boolean', $this->lockedIdentityRule('is_authorized_representative', fn () => $this->user()?->companyProfile?->is_authorized_representative)],
            'industry' => ['required', 'string', 'max:100'],
            'description' => ['nullable', 'string', 'max:3000'],
            'website' => ['nullable', 'url', 'max:255'],
            'sponsorship_min' => ['nullable', 'integer', 'min:0'],
            'sponsorship_max' => filled($this->input('sponsorship_min'))
                ? ['nullable', 'integer', 'min:0', 'gte:sponsorship_min']
                : ['nullable', 'integer', 'min:0'],
            'event_types' => ['nullable', 'string', 'max:500'],
            'target_audience' => ['nullable', 'string', 'max:500'],
            'categories' => ['nullable', 'array'],
            'categories.*' => ['integer', 'exists:kategori,idKategori'],
            'logo' => [
                'nullable',
                'image',
                'mimes:'.implode(',', $logo['extensions']),
                'max:'.$logo['max_kb'],
            ],
        ];
    }

    private function lockedIdentityRule(string $field, Closure $currentValue): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($field, $currentValue): void {
            if (! $this->identityIsLocked()) {
                return;
            }

            $current = $currentValue();
            $incoming = $value;
            $currentNorm = is_bool($current) ? ($current ? '1' : '0') : trim((string) ($current ?? ''));
            $incomingNorm = is_bool($incoming) ? ($incoming ? '1' : '0') : trim((string) ($incoming ?? ''));

            if ($currentNorm !== $incomingNorm) {
                $fail("Field {$field} terkunci karena akun sudah/sedang diverifikasi. Hubungi admin untuk perubahan.");
            }
        };
    }

    private function identityIsLocked(): bool
    {
        $status = $this->user()?->verification_status;

        return in_array($status, [VerificationStatus::Verified, VerificationStatus::Pending], true);
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'company_name.required' => 'Nama perusahaan wajib diisi.',
            'industry.required' => 'Bidang industri wajib diisi.',
            'sponsorship_max.gte' => 'Dana maksimum tidak boleh lebih kecil dari dana minimum.',
            'logo.max' => 'Ukuran logo terlalu besar.',
        ];
    }
}
