<?php

namespace App\Services;

use App\Models\Campaign;
use App\Models\CompanyProfile;
use App\Models\Proposal;
use App\Models\User;

/**
 * Whitelist dan redaksi data untuk analisis rekomendasi AI.
 *
 * Kelas ini adalah satu-satunya tempat yang boleh menyusun payload ke Gemini.
 * Data pribadi dan dokumen identitas tidak pernah masuk ke payload, bahkan
 * sebelum dipotong panjangnya.
 */
class RecommendationAiField
{
    /** Batas per field sebelum payload total dirapatkan. */
    private const FIELD_LIMIT = 400;

    private const SHORT_LIMIT = 160;

    /**
     * Payload lengkap yang aman untuk dikirim ke Gemini.
     *
     * @return array<string, mixed>
     */
    public function payload(Proposal $proposal, User $company, ?Campaign $campaign): array
    {
        $payload = [
            'proposal' => $this->proposal($proposal),
            'company' => $this->company($company),
            'campaign' => $campaign instanceof Campaign ? $this->campaign($campaign) : null,
        ];

        $maxChars = max(500, (int) config('recommendation_ai.limits.max_input_chars', 6000));

        return $this->shrinkPayload($payload, $maxChars);
    }

    /**
     * @return array<string, mixed>
     */
    public function proposal(Proposal $proposal): array
    {
        return [
            'title' => $this->text($proposal->title, self::SHORT_LIMIT),
            'category' => $this->text($proposal->kategori?->name, self::SHORT_LIMIT),
            'theme' => $this->text($proposal->tema, self::SHORT_LIMIT),
            'description' => $this->text($proposal->desctiption, self::FIELD_LIMIT),
            'target_audience' => $this->text($proposal->target_audience, self::FIELD_LIMIT),
            'location' => $this->text($proposal->location, self::SHORT_LIMIT),
            'need_type' => $this->text($proposal->needType, self::SHORT_LIMIT),
            'budget_min' => $proposal->budgetMin,
            'budget_max' => $proposal->budgetMax,
            'benefits' => $this->text($proposal->benefits, self::FIELD_LIMIT),
            'starts_at' => $this->dateValue($proposal->start_date),
            'ends_at' => $this->dateValue($proposal->end_date),
            'events' => $this->events($proposal),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function company(User $company): array
    {
        $profile = $company->companyProfile;

        return [
            'name' => $this->text(
                $profile instanceof CompanyProfile ? $profile->companyName : $company->name,
                self::SHORT_LIMIT,
            ),
            'industry' => $this->text($profile?->industry, self::SHORT_LIMIT),
            'description' => $this->text($profile?->description, self::FIELD_LIMIT),
            'website' => $this->website($profile?->website),
            'categories' => $this->categories($company),
            'sponsorship_min' => $profile?->sponsorship_min,
            'sponsorship_max' => $profile?->sponsorship_max,
            'target_audience' => $this->text($profile?->target_audience, self::FIELD_LIMIT),
            'event_types' => $this->text($profile?->event_types, self::SHORT_LIMIT),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function campaign(Campaign $campaign): array
    {
        return [
            'title' => $this->text($campaign->title, self::SHORT_LIMIT),
            'description' => $this->text($campaign->description, self::FIELD_LIMIT),
            'purpose' => $this->text($campaign->purpose, self::FIELD_LIMIT),
            'objectives' => $this->stringList($campaign->objectives, 6, self::SHORT_LIMIT),
            'target_audience' => $this->text($campaign->target_audience, self::FIELD_LIMIT),
            'event_categories' => $this->stringList($campaign->event_categories, 8, self::SHORT_LIMIT),
            'regions' => $this->stringList($campaign->regions, 8, self::SHORT_LIMIT),
            'budget_min' => $campaign->budgetMin,
            'budget_max' => $campaign->budgetMax,
            'desired_benefits' => $this->text($campaign->desired_benefits, self::FIELD_LIMIT),
            'period_start' => $this->dateValue($campaign->periodStart),
            'period_end' => $this->dateValue($campaign->periodEnd),
            'estimated_participant' => $campaign->estimatedParticipant,
        ];
    }

    /**
     * Redaksi PII dan pembersihan teks.
     */
    public function text(mixed $value, int $maxChars = self::FIELD_LIMIT): ?string
    {
        if (! is_scalar($value)) {
            return null;
        }

        $text = trim((string) $value);

        if ($text === '') {
            return null;
        }

        $text = strip_tags($text);
        $text = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', ' ', $text) ?? $text;

        foreach (config('extraction.redact', []) as $pattern) {
            if (is_string($pattern) && $pattern !== '') {
                $text = preg_replace($pattern, '[DIHAPUS]', $text) ?? $text;
            }
        }

        $text = trim((string) preg_replace('/\s+/u', ' ', $text));

        if ($text === '') {
            return null;
        }

        return mb_substr($text, 0, max(1, $maxChars), 'UTF-8');
    }

    /**
     * Potong teks panjang pada batas kalimat atau batas kata dengan elipsis "…"
     * agar tidak terpotong di tengah kata. Teks yang sudah memenuhi batas tidak
     * diubah, dan operasi aman untuk karakter multibyte UTF-8.
     */
    public function truncateText(string $text, int $maxChars): string
    {
        $maxChars = max(1, $maxChars);

        if (mb_strlen($text, 'UTF-8') <= $maxChars) {
            return $text;
        }

        if ($maxChars === 1) {
            return '…';
        }

        $budget = $maxChars - 1;
        $candidate = mb_substr($text, 0, $budget, 'UTF-8');
        $nextChar = mb_substr($text, $budget, 1, 'UTF-8');

        // Jika karakter persis setelah batas adalah spasi, potongan sudah berada
        // tepat di akhir kata utuh.
        if (preg_match('/^\s$/u', $nextChar) === 1) {
            $trimmed = rtrim($candidate, " \t\n\r\0\x0B,;:-");

            return ($trimmed !== '' ? $trimmed : rtrim($candidate)).'…';
        }

        // Utamakan akhir kalimat utuh bila berada pada paruh akhir jendela teks.
        $minSentenceLen = (int) floor($budget * 0.6);
        if (preg_match('/^(.*[.!?])(?:\s+|$)/us', $candidate, $sentenceMatch) === 1) {
            $sentencePart = rtrim($sentenceMatch[1]);
            if (mb_strlen($sentencePart, 'UTF-8') >= $minSentenceLen) {
                return $sentencePart.'…';
            }
        }

        // Mundur ke batas spasi terakhir agar tidak memotong di tengah kata.
        if (preg_match('/^(.*)\s+\S*$/us', $candidate, $wordMatch) === 1) {
            $wordPart = rtrim($wordMatch[1], " \t\n\r\0\x0B,;:-");
            if ($wordPart !== '') {
                return $wordPart.'…';
            }
        }

        // Fallback aman untuk satu kata/token tanpa spasi sama sekali.
        return rtrim($candidate).'…';
    }

    /**
     * Ambil hanya host website; path/query sering memuat token atau data pribadi.
     */
    public function website(?string $website): ?string
    {
        $value = $this->text($website, self::SHORT_LIMIT);

        if ($value === null) {
            return null;
        }

        $host = parse_url($value, PHP_URL_HOST);

        if (! is_string($host) || $host === '') {
            $host = preg_replace('#^https?://#i', '', $value) ?? $value;
            $host = explode('/', $host)[0];
        }

        return $this->text(preg_replace('/^www\./i', '', $host), self::SHORT_LIMIT);
    }

    /**
     * @return array<int, string>
     */
    public function categories(User $company): array
    {
        $profile = $company->companyProfile;

        if ($profile === null) {
            return [];
        }

        return $profile->categories
            ->pluck('name')
            ->map(fn ($name) => $this->text($name, self::SHORT_LIMIT))
            ->filter(fn (?string $name) => $name !== null)
            ->unique()
            ->values()
            ->all();
    }

    /**
     * Sanitasi daftar teks dari respons AI. Item non-string dibuang.
     *
     * @return array<int, string>
     */
    public function stringList(mixed $value, int $maxItems = 3, int $maxChars = 160): array
    {
        if (is_string($value)) {
            $value = [$value];
        }

        if (! is_array($value)) {
            return [];
        }

        $items = [];

        foreach ($value as $item) {
            if (! is_string($item)) {
                continue;
            }

            $clean = $this->text($item, max($maxChars * 4, 2000));

            if ($clean === null) {
                continue;
            }

            $clean = $this->truncateText($clean, $maxChars);

            if (in_array($clean, $items, true)) {
                continue;
            }

            $items[] = $clean;

            if (count($items) >= max(0, $maxItems)) {
                break;
            }
        }

        return $items;
    }

    /**
     * Tanggal aman untuk payload; kolom tanggal lama boleh kosong.
     */
    private function dateValue(?\DateTimeInterface $date): ?string
    {
        return $date?->format('Y-m-d');
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function events(Proposal $proposal): array
    {
        if (! $proposal->relationLoaded('events')) {
            return [];
        }

        return $proposal->events
            ->take(12)
            ->map(fn ($event): array => [
                'title' => $this->text($event->title, self::SHORT_LIMIT),
                'type' => $this->text($event->type, self::SHORT_LIMIT),
                'starts_at' => $event->starts_at?->toDateString(),
                'ends_at' => $event->ends_at?->toDateString(),
                'location' => $this->text($event->location, self::SHORT_LIMIT),
                'budget_needed' => $event->budget_needed,
                'sponsor_benefits' => $this->text($event->sponsor_benefits, self::FIELD_LIMIT),
            ])
            ->values()
            ->all();
    }

    /**
     * Pastikan payload total tidak melebihi batas karakter. Pemotongan
     * dilakukan pada string terpanjang lebih dulu, bukan membuang struktur.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function shrinkPayload(array $payload, int $maxChars): array
    {
        $json = (string) json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $guard = 0;

        while (strlen($json) > $maxChars && $guard < 200) {
            $guard++;
            $changed = false;

            array_walk_recursive($payload, function (&$value) use (&$changed): void {
                if ($changed || ! is_string($value)) {
                    return;
                }

                $length = mb_strlen($value);

                if ($length <= 40) {
                    return;
                }

                $value = mb_substr($value, 0, max(40, intdiv($length, 2)));
                $changed = true;
            });

            if (! $changed) {
                break;
            }

            $json = (string) json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }

        return $payload;
    }
}
