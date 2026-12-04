<?php

namespace App\Services;

use App\Models\Kategori;
use App\Models\ProposalEvent;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Smalot\PdfParser\Parser;
use Throwable;

/**
 * Ekstraksi isi dokumen proposal PDF menjadi nilai form.
 *
 * TUJUAN
 * ------
 * User cukup mengunggah PDF proposal; field form (judul, kategori, lokasi,
 * anggaran, tanggal, target audiens, deskripsi, benefit) diisi otomatis
 * sehingga tidak perlu mengetik ulang.
 *
 * CARA KERJA
 * ----------
 * 1. Teks PDF diambil dengan `smalot/pdfparser` (PDF berbasis teks).
 * 2. Tiap field dicari lewat pola label yang lazim dipakai proposal
 *    sponsorship Indonesia/Inggris, mis. "Judul : ...", "Anggaran : Rp...".
 * 3. Hasilnya hanya berisi field yang BENAR-BENAR ditemukan. Field yang
 *    tidak ditemukan dibiarkan kosong supaya user mengisinya sendiri —
 *    kita tidak pernah menebak data yang tidak ada di dokumen.
 *
 * KETERBATASAN (jujur, bukan bug)
 * -------------------------------
 * - PDF hasil scan (gambar) tidak punya lapisan teks, jadi tidak bisa
 *   dibaca tanpa OCR. Controller akan mengembalikan pesan yang jelas.
 * - Nama label yang tidak standar bisa terlewat; user tetap bisa
 *   mengisi manual. Ekstraksi bersifat "membantu", bukan menggantikan.
 */
class PdfProposalExtractor
{
    /** Batas panjang teks yang dipakai untuk pencarian. */
    private const MAX_TEXT = 60000;

    /** Nama bulan Indonesia + Inggris (singkatan & lengkap) → angka. */
    private const MONTHS = [
        'januari' => 1, 'january' => 1, 'jan' => 1,
        'februari' => 2, 'february' => 2, 'feb' => 2, 'pebruari' => 2,
        'maret' => 3, 'march' => 3, 'mar' => 3,
        'april' => 4, 'apr' => 4,
        'mei' => 5, 'may' => 5,
        'juni' => 6, 'june' => 6, 'jun' => 6,
        'juli' => 7, 'july' => 7, 'jul' => 7,
        'agustus' => 8, 'august' => 8, 'agu' => 8, 'agt' => 8, 'aug' => 8,
        'september' => 9, 'sep' => 9, 'sept' => 9,
        'oktober' => 10, 'october' => 10, 'okt' => 10, 'oct' => 10,
        'november' => 11, 'nov' => 11,
        'desember' => 12, 'december' => 12, 'des' => 12, 'dec' => 12,
    ];

    /** Pengali singkatan mata uang lokal. */
    private const AMOUNT_MULTIPLIERS = [
        'miliar' => 1_000_000_000,
        'milyar' => 1_000_000_000,
        'juta' => 1_000_000,
        'jt' => 1_000_000,
        // "M" di sini mengikuti konvensi fixture Indonesia: M = miliar.
        'm' => 1_000_000_000,
        'ribu' => 1_000,
        'rb' => 1_000,
    ];

    /** Tahun yang masih masuk akal untuk dokumen sponsorship. */
    private const MIN_YEAR = 2000;

    private const MAX_YEAR = 2100;

    /**
     * Baca PDF dan kembalikan nilai form yang berhasil dikenali.
     *
     * @return array{fields: array<string, mixed>, filled: array<int, string>, textLength: int}
     *
     * @throws Throwable kalau file bukan PDF yang bisa dibaca
     */
    public function extract(string $absolutePath): array
    {
        $text = $this->readText($absolutePath);

        if (mb_strlen(trim($text)) < 20) {
            throw new \RuntimeException('EMPTY_TEXT');
        }

        $text = mb_substr($text, 0, self::MAX_TEXT);

        $fields = [];

        $title = $this->firstLabelValue($text, ['judul proposal', 'judul', 'title', 'nama kegiatan', 'nama event']);

        if ($title !== null) {
            $fields['title'] = $title;
        }

        $kategori = $this->matchKategori($text);

        if ($kategori !== null) {
            $fields['idKategori'] = $kategori->idKategori;
            $fields['kategoriName'] = $kategori->name;
        }

        $location = $this->firstLabelValue($text, ['lokasi', 'tempat', 'venue', 'location']);

        if ($location !== null) {
            $fields['location'] = $location;
        }

        $needType = $this->detectNeedType($text);

        if ($needType !== null) {
            $fields['needType'] = $needType;
        }

        $audience = $this->firstLabelValue($text, ['target audiens', 'target audience', 'target peserta', 'audiens']);

        if ($audience !== null) {
            $fields['target_audience'] = $audience;
        }

        $description = $this->section($text, ['deskripsi proposal', 'deskripsi', 'description', 'ringkasan', 'tentang acara']);

        if ($description !== null) {
            $fields['desctiption'] = $description;
        }

        $benefits = $this->benefits($text);

        if ($benefits !== null) {
            $fields['benefits'] = $benefits;
        }

        [$budgetMin, $budgetMax] = $this->budget($text);

        if ($budgetMin !== null) {
            $fields['budgetMin'] = $budgetMin;
        }

        if ($budgetMax !== null) {
            $fields['budgetMax'] = $budgetMax;
        }

        [$start, $end] = $this->period($text);

        if ($start !== null) {
            $fields['start_date'] = $start;
        }

        if ($end !== null) {
            $fields['end_date'] = $end;
        }

        // Rangkaian acara bersifat OPSIONAL. Hanya bagian yang benar-benar
        // tertulis di dokumen yang dikembalikan sebagai usulan.
        $events = $this->events($text);

        if ($events !== []) {
            $fields['events'] = $events;
        }

        // Fakta deterministik mengoreksi tebakan regex lama, terutama judul,
        // tema, rentang tanggal, total RAB, benefit, dan rangkaian acara.
        $fields = $this->applyDocumentFacts(
            $fields,
            (new ProposalDocumentFacts($this))->fromText($text),
        );

        return [
            'fields' => $fields,
            'filled' => $this->labelsFor(array_keys($fields)),
            'textLength' => mb_strlen($text),
        ];
    }

    /**
     * Timpa field tertentu dengan fakta dokumen yang sudah terverifikasi.
     *
     * @param  array<string, mixed>  $fields
     * @param  array<string, mixed>  $facts
     * @return array<string, mixed>
     */
    private function applyDocumentFacts(array $fields, array $facts): array
    {
        $map = [
            'title' => 'title',
            'theme' => 'tema',
            'description' => 'desctiption',
            'target_audience' => 'target_audience',
            'need_type' => 'needType',
            'benefits' => 'benefits',
            'budget_min' => 'budgetMin',
            'budget_max' => 'budgetMax',
            'start_date' => 'start_date',
            'end_date' => 'end_date',
            'events' => 'events',
        ];

        foreach ($map as $factKey => $formKey) {
            if (array_key_exists($factKey, $facts)) {
                $fields[$formKey] = $facts[$factKey];
            }
        }

        if (isset($facts['category'])) {
            $kategori = $this->matchKategori($facts['category']);

            if ($kategori !== null) {
                $fields['idKategori'] = $kategori->idKategori;
                $fields['kategoriName'] = $kategori->name;
            }
        } elseif (($facts['events'] ?? []) !== []) {
            // Rangkaian terbaca tetapi tidak ada kategori dominan: jangan
            // paksa kategori lama yang mungkin hanya dari satu kata.
            unset($fields['idKategori'], $fields['kategoriName']);
        }

        if (isset($fields['events']) && is_array($fields['events'])) {
            foreach ($fields['events'] as &$event) {
                if (is_array($event)) {
                    unset($event['sponsor_benefits']);
                }
            }
            unset($event);
        }

        return $fields;
    }

    /**
     * Ekstraksi campaign/brief dengan parser lokal (cadangan saat Gemini mati).
     *
     * Mengembalikan field KANONIK yang dipakai PdfExtractionService, bukan
     * langsung kunci form, supaya aturan taksonomi tetap satu tempat.
     *
     * @return array<string, mixed>
     */
    public function campaign(string $text): array
    {
        $data = [];

        $title = $this->firstLabelValue($text, ['judul', 'judul campaign', 'nama campaign', 'title']);

        if ($title !== null) {
            $data['title'] = $title;
        }

        foreach ([
            'purpose' => ['tujuan', 'purpose', 'objective', 'tujuan campaign'],
            'target_audience' => ['target audiens', 'target audience', 'audiens', 'target peserta'],
            'target_location' => ['lokasi target', 'target lokasi', 'target location'],
            'regions' => ['wilayah', 'region', 'regions'],
            'support_type' => ['jenis dukungan', 'support type', 'bentuk dukungan'],
            'desired_benefits' => ['benefit yang diinginkan', 'benefit sponsor', 'benefit', 'benefits'],
            'exclusions' => ['pengecualian', 'exclusion', 'exclusions', 'tidak diterima'],
        ] as $key => $labels) {
            $value = $this->firstLabelValue($text, $labels);

            if ($value !== null) {
                $data[$key] = $value;
            }
        }

        $category = $this->firstLabelValue($text, ['kategori', 'kategori campaign', 'category']);

        if ($category !== null) {
            $data['category'] = $category;
        }

        [$min, $max] = $this->budget($text);

        if ($min !== null) {
            $data['budget_min'] = $min;
        }

        if ($max !== null) {
            $data['budget_max'] = $max;
        }

        $total = $this->parseAmounts(
            $this->firstLabelValue($text, ['total anggaran', 'total budget', 'anggaran total']) ?? '',
        );

        if ($total !== []) {
            $data['total_budget'] = $total[0];
        }

        [$start, $end] = $this->period($text);

        if ($start !== null) {
            $data['period_start'] = $start;
        }

        if ($end !== null) {
            $data['period_end'] = $end;
        }

        return $data;
    }

    /**
     * Teks per halaman (1-indexed) untuk kutipan sumber + nomor halaman.
     *
     * @return array<int, string>
     */
    public function pages(string $absolutePath): array
    {
        try {
            $pages = (new Parser)->parseFile($absolutePath)->getPages();
        } catch (Throwable) {
            return [];
        }

        $result = [];

        foreach ($pages as $index => $page) {
            $result[$index + 1] = $this->normalize($page->getText());
        }

        return $result;
    }

    /**
     * Semua jumlah uang yang dikenali dari teks Mentah, dipakai pemverifikasi
     * angka Gemini (termasuk "500 juta", "1,5 miliar", "IDR 500.000.000").
     *
     * @return array<int, int>
     */
    public function parseAmounts(string $text): array
    {
        preg_match_all($this->amountPattern(), $text, $matches);

        $amounts = [];

        foreach ($matches[1] as $index => $raw) {
            $suffix = mb_strtolower((string) ($matches[2][$index] ?? ''));
            $value = $this->parseAmount($raw, $suffix);

            if ($value !== null && $value > 0) {
                $amounts[] = $value;
            }
        }

        return array_values(array_unique($amounts));
    }

    /**
     * Tanggal yang dikenali; dipakai pemverifikasi tanggal Gemini.
     *
     * @return array<int, string>
     */
    public function parseDates(string $text): array
    {
        return $this->datesIn($text);
    }

    /**
     * Teks mentah PDF (dipakai juga oleh PdfExtractionService untuk Gemini).
     *
     * @throws Throwable kalau PDF tidak bisa dibaca
     */
    public function text(string $absolutePath): string
    {
        return $this->readText($absolutePath);
    }

    /**
     * Jumlah halaman PDF. Dipakai pembatas ekstraksi eksternal.
     */
    public function pageCount(string $absolutePath): int
    {
        try {
            return count((new Parser)->parseFile($absolutePath)->getPages());
        } catch (Throwable) {
            return 0;
        }
    }

    /**
     * Ambil teks dari PDF.
     */
    private function readText(string $absolutePath): string
    {
        $parser = new Parser;
        $document = $parser->parseFile($absolutePath);

        return $this->normalize($document->getText());
    }

    /**
     * Rapikan spasi ganda & banyak baris kosong supaya regex label tidak
     * "pecah" karena layout PDF yang berantakan.
     */
    private function normalize(string $text): string
    {
        $text = str_replace(["\r\n", "\r", "\u{00A0}"], "\n", $text);
        $text = preg_replace('/[ \t]+/u', ' ', $text) ?? $text;

        return preg_replace('/\n{3,}/u', "\n\n", $text) ?? $text;
    }

    /**
     * Cari nilai satu baris berlabel, mis. "Judul : Festival Musik 2026".
     *
     * @param  array<int, string>  $labels
     */
    private function firstLabelValue(string $text, array $labels): ?string
    {
        $pattern = '/(?:^|\n)\s*(?:'.implode('|', array_map(
            fn (string $label) => preg_quote($label, '/'),
            $labels,
        )).')\s*[:\-–]\s*([^\n]{2,160})/iu';

        if (! preg_match($pattern, $text, $matches)) {
            return null;
        }

        $value = $this->clean($matches[1]);

        return $value === '' ? null : $value;
    }

    /**
     * Ambil satu paragraf/daftar setelah label (dipakai untuk deskripsi).
     *
     * @param  array<int, string>  $labels
     */
    private function section(string $text, array $labels, int $maxLength = 700): ?string
    {
        $pattern = '/(?:^|\n)\s*(?:'.implode('|', array_map(
            fn (string $label) => preg_quote($label, '/'),
            $labels,
        )).')\s*[:\-–]\s*([\s\S]*?)(?=\n\s*\n|\n\s*[A-Za-z][A-Za-z ]{2,30}\s*[:\-–]|$)/iu';

        if (! preg_match($pattern, $text, $matches)) {
            return null;
        }

        $value = $this->clean($matches[1]);

        return $value === '' ? null : mb_substr($value, 0, $maxLength);
    }

    /**
     * Daftar benefit/hak sponsor.
     */
    private function benefits(string $text): ?string
    {
        $raw = $this->section($text, ['benefit sponsor', 'benefit', 'benefits', 'hak sponsor', 'paket sponsor', 'fasilitas sponsor'], 1200);

        if ($raw === null) {
            return null;
        }

        $items = preg_split('/\n|[•·;]/u', $raw) ?: [];

        $items = collect($items)
            ->map(fn (string $item) => $this->clean(preg_replace('/^\s*(?:[-*–]|\d+[.)])\s*/u', '', $item) ?? ''))
            ->filter(fn (string $item) => $item !== '')
            ->values();

        return $items->isEmpty() ? null : $items->implode(', ');
    }

    /**
     * Rentang anggaran (minimal & maksimal).
     *
     * @return array{0: int|null, 1: int|null}
     */
    private function budget(string $text): array
    {
        // 1. Baris berlabel: "Anggaran : Rp50.000.000 - Rp150.000.000".
        $line = $this->firstLabelValue($text, ['anggaran', 'budget', 'dana', 'nilai sponsorship', 'kebutuhan dana']);

        if ($line !== null) {
            $numbers = collect($this->parseAmounts($line))
                ->filter(fn (int $number) => $number >= 1000)
                ->values();

            if ($numbers->isNotEmpty()) {
                $min = (int) $numbers->first();
                $max = (int) ($numbers->get(1) ?? $min);

                return [$min, max($min, $max)];
            }
        }

        // 2. Tanpa label: hanya pertimbangkan baris yang memang berbicara
        //    tentang uang supaya tanggal tidak salah dibaca sebagai anggaran.
        $moneyLines = collect(preg_split('/\n/u', $text) ?: [])
            ->filter(fn (string $row) => preg_match(
                '/(?:rp\.?|idr|anggaran|budget|dana|juta|jt|miliar|m\b)/iu',
                $row,
            ) === 1)
            ->implode("\n");

        $numbers = collect($this->parseAmounts($moneyLines))
            ->filter(fn (int $number) => $number >= 1000)
            ->values();

        if ($numbers->isNotEmpty()) {
            $min = (int) $numbers->first();
            $max = (int) ($numbers->get(1) ?? $min);

            return [$min, max($min, $max)];
        }

        return [null, null];
    }

    /**
     * Pola angka mata uang: "500.000.000", "1,5", "500 juta", "1.5 M", ...
     */
    private function amountPattern(): string
    {
        return '/(?:rp\.?\s*|idr\.?\s*)?(\d{1,3}(?:[.,]\d{3})+|\d+(?:[.,]\d{1,2})?)'
            .'\s*(miliar|milyar|juta|jt|m|ribu|rb)?\b/iu';
    }

    /**
     * Konversi satu temuan angka menjadi rupiah bulat.
     */
    private function parseAmount(string $raw, string $suffix): ?int
    {
        $suffix = mb_strtolower(trim($suffix));

        if ($suffix !== '' && ! isset(self::AMOUNT_MULTIPLIERS[$suffix])) {
            return null;
        }

        // "1,5" dan "1.5" sebelum pengali = desimal; "500.000.000" tidak.
        $normalized = $suffix !== ''
            ? str_replace(',', '.', $raw)
            : preg_replace('/\D/', '', $raw);

        if (! is_string($normalized) || $normalized === '') {
            return null;
        }

        if ($suffix !== '' && ! preg_match('/^\d+(?:\.\d{1,2})?$/', $normalized)) {
            return null;
        }

        if ($suffix !== '') {
            return (int) round(((float) $normalized) * self::AMOUNT_MULTIPLIERS[$suffix]);
        }

        return (int) $normalized;
    }

    /**
     * Tanggal mulai & selesai.
     *
     * @return array{0: string|null, 1: string|null}
     */
    private function period(string $text): array
    {
        // Prioritas: baris berlabel "Periode/Tanggal Pelaksanaan".
        $line = $this->firstLabelValue($text, ['periode', 'tanggal pelaksanaan', 'tanggal kegiatan', 'waktu pelaksanaan', 'tanggal', 'period']);

        $dates = $this->datesIn($line ?? '');
        $fromLabel = $dates !== [];

        if (! $fromLabel) {
            $dates = $this->datesIn($text);
        }

        if ($dates === []) {
            return [null, null];
        }

        $start = $dates[0];

        // Kalau hanya ada satu tanggal, anggap acara sehari (mulai = selesai).
        $end = $dates[1] ?? ($fromLabel ? $start : null);

        return [$start, $end];
    }

    /**
     * Ekstrak rangkaian acara dari bagian "Rangkaian Acara" / "Event Series".
     *
     * Setiap baris boleh memakai format:
     *   "1. Opening | Jenis: opening | Jadwal: 12 Maret 2027 | Lokasi: Aula |
     *    Peserta: 500 | Dana: Rp 80.000.000 | Benefit Sponsor: Logo"
     *
     * Hanya field yang benar-benar tertulis yang dikembalikan.
     *
     * @return array<int, array<string, mixed>>
     */
    public function events(string $text): array
    {
        $section = $this->eventSection($text);

        if ($section === null) {
            return [];
        }

        $events = [];

        foreach ($this->eventRows($section) as $index => $row) {
            // RAB (venue, konsumsi, honor, dst.) bukan rangkaian acara.
            if ($this->looksLikeBudgetLine($row)) {
                continue;
            }

            $parts = preg_split('/\s*[|;]\s*/u', $row) ?: [];
            $title = $this->clean((string) array_shift($parts));

            if ($title === '') {
                continue;
            }

            $event = ['title' => $title, 'sort_order' => $index];

            foreach ($parts as $part) {
                if (! preg_match('/^\s*([^:]{2,40})\s*[:\-–]\s*(.+)$/u', (string) $part, $pair)) {
                    continue;
                }

                $label = Str::lower(Str::ascii(trim($pair[1])));
                $value = $this->clean($pair[2]);

                if (str_contains($label, 'jenis') || str_contains($label, 'type')) {
                    $type = $this->eventType($value);

                    if ($type !== null) {
                        $event['type'] = $type;
                    }

                    continue;
                }

                if (str_contains($label, 'jadwal') || str_contains($label, 'tanggal') || str_contains($label, 'schedule') || str_contains($label, 'date')) {
                    $dates = $this->datesIn($value);

                    if ($dates !== []) {
                        $event['starts_at'] = $dates[0];
                        $event['ends_at'] = $dates[1] ?? null;
                    }

                    continue;
                }

                if (str_contains($label, 'lokasi') || str_contains($label, 'location') || str_contains($label, 'tempat')) {
                    if ($value !== '') {
                        $event['location'] = mb_substr($value, 0, 150);
                    }

                    continue;
                }

                if (str_contains($label, 'peserta') || str_contains($label, 'participant') || str_contains($label, 'audiens')) {
                    $digits = preg_replace('/\D/', '', $value) ?? '';

                    if ($digits !== '') {
                        $event['expected_participants'] = (int) $digits;
                    }

                    continue;
                }

                if (str_contains($label, 'dana') || str_contains($label, 'anggaran') || str_contains($label, 'budget')) {
                    $amounts = $this->parseAmounts($value);

                    if ($amounts !== []) {
                        $event['budget_needed'] = $amounts[0];
                    }

                    continue;
                }

                if (str_contains($label, 'benefit') || str_contains($label, ' hak ') || str_contains($label, 'fasilitas')) {
                    if ($value !== '') {
                        $event['sponsor_benefits'] = mb_substr($value, 0, 500);
                    }
                }
            }

            $events[] = $event;
        }

        return array_slice($events, 0, max(1, (int) config('sponsormatch.proposal_events.max', 20)));
    }

    /**
     * Ambil isi bagian rangkaian acara, atau null bila tidak ada.
     */
    private function eventSection(string $text): ?string
    {
        $titles = collect(config('sponsormatch.proposal_events.section_titles', []))
            ->map(fn ($title) => preg_quote((string) $title, '/'))
            ->implode('|');
        $budgets = collect(config('sponsormatch.proposal_events.budget_titles', []))
            ->map(fn ($title) => preg_quote((string) $title, '/'))
            ->implode('|');

        if ($titles === '') {
            return null;
        }

        $stop = $budgets === ''
            ? ''
            : '\n\s*(?:'.$budgets.')\b|';

        $pattern = '/(?:^|\n)\s*(?:'.$titles.')\s*[:\-–]?\s*\n([\s\S]*?)'.
            '(?='.$stop.'\n\s*\n\s*[A-Z][A-Za-z ]{2,40}\s*[:\-–]|$)/iu';

        if (! preg_match($pattern, $text, $match)) {
            return null;
        }

        return $match[1];
    }

    /**
     * Baris kegiatan, bukan baris tabel anggaran.
     *
     * @return array<int, string>
     */
    private function eventRows(string $section): array
    {
        preg_match_all('/^\s*(?:\d+[.)]|[-•·])\s*(.+)$/mu', $section, $lines);
        $rows = $lines[1];

        if ($rows === []) {
            $rows = array_values(array_filter(
                array_map('trim', preg_split('/\n\s*\n/u', $section) ?: []),
                fn (string $row) => $row !== '',
            ));
        }

        return $rows;
    }

    /**
     * Apakah sebuah baris lebih mirip baris RAB daripada kegiatan?
     *
     * Penanda kuat: judulnya adalah kategori biaya DAN ada angka dana, tanpa
     * penanda jadwal/jenis kegiatan. Baris seperti ini sengaja dilewati dan
     * membuat field `events` ditandai ambiguous untuk ditinjau pengguna.
     */
    private function looksLikeBudgetLine(string $row): bool
    {
        $parts = preg_split('/\s*[|;]\s*/u', $row) ?: [];
        $title = $this->clean((string) array_shift($parts));

        if (! $this->isCostCategory($title)) {
            return false;
        }

        $rest = Str::lower(Str::ascii(implode(' ', $parts)));

        foreach (['jadwal', 'tanggal', 'schedule', 'date', 'jenis', 'type', 'peserta', 'participant'] as $marker) {
            if (str_contains($rest, $marker)) {
                return false;
            }
        }

        return $this->parseAmounts($rest) !== []
            || preg_match('/\b(?:rp|idr)\b|\bjuta\b|\bjt\b|\bmiliar\b/u', $rest) === 1;
    }

    /**
     * Apakah teks benar-benar menyebut nama kategori biaya (bukan acara)?
     */
    public function isCostCategory(string $title): bool
    {
        $needle = trim(Str::lower(Str::ascii($title)), " \t\n\r\0\x0B:-–•·1234567890.)");

        if ($needle === '') {
            return false;
        }

        foreach (config('sponsormatch.proposal_events.cost_labels', []) as $label) {
            $label = Str::lower(Str::ascii((string) $label));

            if ($needle === $label || str_starts_with($needle, $label.' ')) {
                return true;
            }
        }

        return false;
    }

    /**
     * Ada baris yang mirip RAB di dalam bagian rangkaian acara?
     */
    public function eventsNeedReview(string $text): bool
    {
        $section = $this->eventSection($text);

        if ($section === null) {
            return false;
        }

        foreach ($this->eventRows($section) as $row) {
            if ($this->looksLikeBudgetLine($row)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Normalkan jenis acara bebas ke pilihan yang diterima form.
     */
    private function eventType(string $value): ?string
    {
        $needle = Str::lower(Str::ascii($value));

        $aliases = [
            'opening' => 'opening',
            'pembukaan' => 'opening',
            'kompetisi' => 'kompetisi',
            'lomba' => 'kompetisi',
            'competition' => 'kompetisi',
            'talkshow' => 'seminar/talkshow',
            'talk show' => 'seminar/talkshow',
            'seminar' => 'seminar/talkshow',
            'pameran' => 'pameran/bazar',
            'bazar' => 'pameran/bazar',
            'expo' => 'pameran/bazar',
            'hiburan' => 'hiburan',
            'konser' => 'hiburan',
            'workshop' => 'workshop',
            'penutupan' => 'penutupan',
            'closing' => 'penutupan',
        ];

        if (in_array($needle, ProposalEvent::TYPES, true)) {
            return $needle;
        }

        return $aliases[$needle] ?? null;
    }

    /**
     * Cari semua tanggal pada sebuah teks, urut sesuai posisi kemunculan.
     *
     * @return array<int, string> format Y-m-d
     */
    private function datesIn(string $text): array
    {
        $found = [];

        // Rentang: "12-14 Maret 2027", "12–14 March 2027".
        if (preg_match_all(
            '/\b(\d{1,2})\s*[-–—]\s*(\d{1,2})\s+([A-Za-z]{3,9})\.?\s+(\d{4})\b/u',
            $text,
            $matches,
            PREG_SET_ORDER | PREG_OFFSET_CAPTURE,
        )) {
            foreach ($matches as $match) {
                $month = self::MONTHS[mb_strtolower($match[3][0])] ?? null;

                if ($month === null) {
                    continue;
                }

                $year = (int) $match[4][0];

                foreach ([(int) $match[1][0], (int) $match[2][0]] as $offset => $day) {
                    $date = $this->buildDate($year, $month, $day);

                    if ($date !== null) {
                        // Offset harus berbeda supaya dua tanggal tidak saling
                        // menimpa di array yang di-index menurut posisi.
                        $found[$match[0][1] + $offset] = $date;
                    }
                }
            }
        }

        // 15 Nov 2026 / 15 November 2026 / 12 March 2027
        if (preg_match_all('/\b(\d{1,2})\s+([A-Za-z]{3,9})\.?\s+(\d{4})\b/u', $text, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
            foreach ($matches as $match) {
                $month = self::MONTHS[mb_strtolower($match[2][0])] ?? null;

                if ($month === null) {
                    continue;
                }

                $date = $this->buildDate((int) $match[3][0], $month, (int) $match[1][0]);

                if ($date !== null) {
                    $found[$match[0][1]] = $date;
                }
            }
        }

        // 2026-11-15
        if (preg_match_all('/\b(\d{4})-(\d{2})-(\d{2})\b/u', $text, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
            foreach ($matches as $match) {
                $date = $this->buildDate((int) $match[1][0], (int) $match[2][0], (int) $match[3][0]);

                if ($date !== null) {
                    $found[$match[0][1]] = $date;
                }
            }
        }

        // 15/11/2026 (hari/bulan/tahun)
        if (preg_match_all('/\b(\d{1,2})\/(\d{1,2})\/(\d{4})\b/u', $text, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
            foreach ($matches as $match) {
                $date = $this->buildDate((int) $match[3][0], (int) $match[2][0], (int) $match[1][0]);

                if ($date !== null) {
                    $found[$match[0][1]] = $date;
                }
            }
        }

        ksort($found);

        return array_values(array_unique($found));
    }

    /**
     * Validasi & format tanggal ke Y-m-d.
     */
    private function buildDate(int $year, int $month, int $day): ?string
    {
        // Tahun di luar rentang wajar dianggap bukan tanggal (mis. 2026-13-45
        // atau 1999 tertukar dari nomor telepon).
        if ($year < self::MIN_YEAR || $year > self::MAX_YEAR) {
            return null;
        }

        if (! checkdate($month, $day, $year)) {
            return null;
        }

        return CarbonImmutable::create($year, $month, $day)->toDateString();
    }

    /**
     * Cocokkan teks PDF dengan daftar kategori di database.
     */
    private function matchKategori(string $text): ?Kategori
    {
        // 1. Baris berlabel "Kategori : Musik & Konser".
        $label = $this->firstLabelValue($text, ['kategori event', 'kategori', 'category']);

        if ($label !== null) {
            $exact = Kategori::query()
                ->whereRaw('lower(name) = ?', [mb_strtolower($label)])
                ->first();

            if ($exact !== null) {
                return $exact;
            }

            $partial = Kategori::all()->first(
                fn (Kategori $item) => Str::contains(mb_strtolower($label), mb_strtolower($item->name)),
            );

            if ($partial !== null) {
                return $partial;
            }
        }

        // 2. Nama kategori muncul di badan dokumen.
        $lower = mb_strtolower($text);

        return Kategori::all()->first(
            fn (Kategori $item) => Str::contains($lower, mb_strtolower($item->name)),
        );
    }

    /**
     * Tentukan jenis kebutuhan dari kata kunci.
     */
    private function detectNeedType(string $text): ?string
    {
        $lower = mb_strtolower($text);
        $dana = Str::contains($lower, ['dana', 'fund', 'anggaran', 'budget']);
        $produk = Str::contains($lower, ['produk', 'product', 'barang', 'goods']);
        $jasa = Str::contains($lower, ['jasa', 'service']);

        return match (true) {
            $dana && $produk => 'Dana & produk',
            $dana => 'Dana',
            $produk => 'Produk',
            $jasa => 'Jasa',
            default => null,
        };
    }

    /**
     * "50.000.000" / "50,000,000" → 50000000.
     */
    private function toNumber(string $value): int
    {
        $digits = preg_replace('/\D/', '', $value) ?? '0';

        return (int) $digits;
    }

    /**
     * Rapikan nilai hasil regex.
     */
    private function clean(string $value): string
    {
        $value = preg_replace('/\s+/u', ' ', $value) ?? $value;

        return trim($value, " \t\n\r\0\x0B-–:");
    }

    /**
     * Nama field internal → label yang enak dibaca user.
     *
     * @param  array<int, string>  $keys
     * @return array<int, string>
     */
    private function labelsFor(array $keys): array
    {
        $labels = [
            'title' => 'Judul',
            'tema' => 'Tema',
            'idKategori' => 'Kategori',
            'location' => 'Lokasi',
            'needType' => 'Jenis kebutuhan',
            'desctiption' => 'Deskripsi',
            'target_audience' => 'Target audiens',
            'benefits' => 'Benefit',
            'budgetMin' => 'Anggaran',
            'budgetMax' => 'Anggaran',
            'start_date' => 'Tanggal',
            'end_date' => 'Tanggal',
        ];

        return collect($keys)
            ->map(fn (string $key) => $labels[$key] ?? null)
            ->filter()
            ->unique()
            ->values()
            ->all();
    }
}
