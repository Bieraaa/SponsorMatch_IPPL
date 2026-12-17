<?php

namespace App\Http\Requests\Company;

use App\Models\Campaign;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Validasi pembuatan campaign perusahaan.
 *
 * Field Bagian 4.2 bersifat aditif: `idKategori`/`budgetMin`/`budgetMax`/
 * `periodStart`/`periodEnd` dipertahankan, field baru ditambahkan di
 * sebelahnya. Campaign boleh disimpan sebagai draft dengan isi minimal;
 * status `active` mensyaratkan minimal satu tujuan dan satu kategori.
 */
class StoreCampaignRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->isCompany() ?? false;
    }

    protected function prepareForValidation(): void
    {
        $merge = [];

        foreach (['budgetMin', 'budgetMax', 'total_budget', 'estimatedParticipant'] as $field) {
            $raw = $this->input($field);

            if (is_string($raw) && preg_replace('/\D/', '', $raw) !== '') {
                $merge[$field] = (int) preg_replace('/\D/', '', $raw);
            }
        }

        foreach (['objectives', 'event_categories', 'regions'] as $field) {
            $raw = $this->input($field);

            if (is_string($raw)) {
                $merge[$field] = array_values(array_filter(
                    array_map('trim', explode(',', $raw)),
                ));
            } elseif (! $this->has($field) && $this->boolean($field.'_present')) {
                $merge[$field] = [];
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
        return $this->campaignRules(required: true);
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'title.required' => 'Nama campaign wajib diisi.',
            'description.required' => 'Deskripsi campaign wajib diisi.',
            'idKategori.required' => 'Kategori event wajib dipilih.',
            'budgetMin.required' => 'Anggaran minimum wajib diisi.',
            'budgetMax.required' => 'Anggaran maksimum wajib diisi.',
            'budgetMax.gte' => 'Anggaran maksimum tidak boleh lebih kecil dari minimum.',
            'periodEnd.after_or_equal' => 'Tanggal berakhir tidak boleh sebelum tanggal mulai.',
            'objectives.required' => 'Campaign aktif wajib memiliki minimal satu tujuan.',
            'objectives.min' => 'Campaign aktif wajib memiliki minimal satu tujuan.',
            'event_categories.required' => 'Campaign aktif wajib memiliki minimal satu kategori event.',
            'event_categories.min' => 'Campaign aktif wajib memiliki minimal satu kategori event.',
        ];
    }

    /**
     * Aturan yang dipakai bersama oleh create & update.
     *
     * @return array<string, mixed>
     */
    protected function campaignRules(bool $required): array
    {
        $banner = config('sponsormatch.campaign_banner');
        $presence = $required ? 'required' : 'sometimes';
        $isActive = $this->input('status') === Campaign::STATUS_ACTIVE;
        $activeOnly = $isActive ? ['required', 'array', 'min:1'] : ['nullable', 'array'];
        $taxonomyKeys = array_keys((array) config('recommendation.taxonomy', []));

        return [
            'title' => [$presence, 'string', 'max:150'],
            'description' => [$presence, 'string', 'max:3000'],
            'idKategori' => [$presence, 'integer', 'exists:kategori,idKategori'],
            'purpose' => ['nullable', 'string', 'max:1000'],
            'objectives' => [...$activeOnly, 'max:6'],
            'objectives.*' => ['string', Rule::in(array_keys(Campaign::OBJECTIVES))],
            'target_audience' => ['nullable', 'string', 'max:500'],
            'event_categories' => [...$activeOnly, 'max:'.count($taxonomyKeys)],
            'event_categories.*' => ['string', Rule::in($taxonomyKeys)],
            'budgetMin' => [$presence, 'integer', 'min:0'],
            'budgetMax' => [$presence, 'integer', 'min:0', 'gte:budgetMin'],
            'total_budget' => ['nullable', 'integer', 'min:0'],
            'supportType' => ['nullable', 'string', 'max:150'],
            'benefits' => ['nullable', 'string', 'max:2000'],
            'desired_benefits' => ['nullable', 'string', 'max:2000'],
            'exclusions' => ['nullable', 'string', 'max:1000'],
            'regions' => ['nullable', 'array', 'max:10'],
            'regions.*' => ['string', 'max:80'],
            'estimatedParticipant' => ['nullable', 'integer', 'min:0'],
            'periodStart' => [$presence, 'date'],
            'periodEnd' => [$presence, 'date', 'after_or_equal:periodStart'],
            'status' => ['nullable', Rule::in(Campaign::STATUSES)],
            'banner' => [
                'nullable',
                'image',
                'mimes:'.implode(',', $banner['extensions']),
                'max:'.$banner['max_kb'],
            ],
            'brief_document' => [
                'nullable',
                'file',
                'mimes:pdf',
                'max:'.(int) config('sponsormatch.pdf.max_kb', 30720),
            ],
        ];
    }
}
