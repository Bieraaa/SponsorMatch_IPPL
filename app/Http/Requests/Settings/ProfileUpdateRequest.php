<?php

namespace App\Http\Requests\Settings;

use App\Concerns\ProfileValidationRules;
use App\Enums\VerificationStatus;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\UploadedFile;

class ProfileUpdateRequest extends FormRequest
{
    use ProfileValidationRules;

    /**
     * Get the validation rules that apply to the request.
     *
     * Hanya field yang memang boleh diubah pemilik akun yang divalidasi.
     * `email`, `role`, `status_subscription`, `isActive`, dan field sensitif
     * lain SENGAJA tidak ada di sini sehingga tidak akan pernah masuk ke
     * `$request->validated()` — walaupun klien mengirimkannya.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $config = config('sponsormatch.profile_photo');

        return [
            // Nama penanggung jawab adalah IDENTITAS. Setelah pengajuan
            // diverifikasi (atau sedang menunggu), nilainya tidak boleh
            // diubah langsung dari form.
            'name' => [
                ...$this->nameRules(),
                function (string $attribute, mixed $value, Closure $fail): void {
                    if (! $this->identityIsLocked()) {
                        return;
                    }

                    if (trim((string) $value) !== trim((string) $this->user()?->name)) {
                        $fail('Nama penanggung jawab terkunci karena akun sudah/sedang diverifikasi. Hubungi admin untuk perubahan.');
                    }
                },
            ],
            // Nama Event Organizer (identitas EO). Terkunci saat verified/pending.
            'eo_name' => [
                'nullable',
                'string',
                'max:100',
                function (string $attribute, mixed $value, Closure $fail): void {
                    if (! $this->identityIsLocked()) {
                        return;
                    }

                    $current = $this->user()?->eoProfile?->eo_name;

                    if (trim((string) $value) !== trim((string) ($current ?? ''))) {
                        $fail('Nama Event Organizer terkunci karena akun sudah/sedang diverifikasi. Hubungi admin untuk perubahan.');
                    }
                },
            ],
            'eo_type' => ['nullable', 'string', 'in:individu,organisasi,badan_usaha', $this->lockedEoFieldRule('eo_type')],
            'business_form' => ['nullable', 'string', 'in:pt,cv,ud,koperasi,yayasan,other,PT,CV,UD,Koperasi,Yayasan,Other', $this->lockedEoFieldRule('business_form')],
            'is_authorized_representative' => ['nullable', 'boolean', $this->lockedEoFieldRule('is_authorized_representative')],
            'nomor_telepon' => ['nullable', ...$this->phoneRules()],
            'avatar' => [
                'nullable',
                'image',
                'mimes:'.implode(',', $config['extensions']),
                'mimetypes:'.implode(',', $config['mimetypes']),
                'max:'.$config['max_kb'],
                // Pemeriksaan isi file yang sesungguhnya. `image`/`mimes`
                // memakai MIME yang dilaporkan file (bisa dipalsukan lewat
                // ekstensi), sedangkan getimagesize() membaca header binary
                // asli. Dengan ini file PHP/teks yang diganti namanya menjadi
                // .jpg tetap ditolak.
                function (string $attribute, mixed $value, Closure $fail): void {
                    if (! $value instanceof UploadedFile || ! $value->isValid()) {
                        $fail('Foto gagal diunggah. Silakan pilih file lain.');

                        return;
                    }

                    $info = @getimagesize($value->getRealPath());
                    $allowedTypes = [IMAGETYPE_JPEG, IMAGETYPE_PNG];

                    if ($info === false || ! in_array($info[2], $allowedTypes, true)) {
                        $fail('File yang dipilih bukan gambar JPG atau PNG yang valid.');
                    }
                },
            ],
        ];
    }

    private function lockedEoFieldRule(string $field): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($field): void {
            if (! $this->identityIsLocked()) {
                return;
            }

            $current = $this->user()?->eoProfile?->{$field};
            $currentNorm = is_bool($current) ? ($current ? '1' : '0') : trim((string) ($current ?? ''));
            $incomingNorm = is_bool($value) ? ($value ? '1' : '0') : trim((string) ($value ?? ''));

            if ($currentNorm !== $incomingNorm) {
                $fail("Field {$field} terkunci karena akun sudah/sedang diverifikasi. Hubungi admin untuk perubahan.");
            }
        };
    }

    /**
     * Identitas dikunci saat `verified` dan `pending`. Status `unsubmitted`,
     * `revision`, dan `rejected` masih boleh mengubah identitas.
     */
    private function identityIsLocked(): bool
    {
        $status = $this->user()?->verification_status;

        return in_array($status, [VerificationStatus::Verified, VerificationStatus::Pending], true);
    }

    /**
     * Pesan validasi yang mudah dipahami pengguna.
     *
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'name.required' => 'Nama lengkap wajib diisi.',
            'name.max' => 'Nama lengkap maksimal 255 karakter.',
            'nomor_telepon.max' => 'Nomor telepon maksimal 30 karakter.',
            'nomor_telepon.regex' => 'Format nomor telepon tidak valid. Contoh: +62 812-3456-7890.',
            'avatar.image' => 'File yang dipilih bukan gambar yang valid.',
            'avatar.mimes' => 'Format foto harus JPG, JPEG, atau PNG.',
            'avatar.mimetypes' => 'Format foto harus JPG, JPEG, atau PNG.',
            'avatar.max' => 'Ukuran foto maksimal :max KB.',
            'avatar.uploaded' => 'Foto gagal diunggah. Pastikan ukuran file tidak melebihi batas server.',
        ];
    }
}
