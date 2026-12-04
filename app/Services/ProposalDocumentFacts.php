<?php

namespace App\Services;

use App\Models\Kategori;
use Illuminate\Support\Str;

/**
 * Fakta proposal yang dibaca langsung dari teks dokumen.
 *
 * Class ini dipakai dua kali:
 *  1. sebagai cadangan parser lokal bila Gemini tidak tersedia;
 *  2. sebagai pembanding hasil Gemini, supaya nilai yang jelas-jelas salah
 *     (mis. anggaran 3.000 dari angka acak atau tanggal acara keempat) tidak
 *     dipakai saat nilai yang memang tertulis di dokumen bisa dibuktikan.
 *
 * Semua nilai berasal dari teks. Bila tidak ada, field sengaja dikosongkan.
 */
class ProposalDocumentFacts
{
    private const STOP_HEADINGS = [
        'pengantar', 'latar belakang', 'latar belakang & tujuan', 'tujuan',
        'rangkaian acara', 'timeline', 'timeline acara', 'rencana anggaran biaya',
        'anggaran biaya', 'rab', 'paket sponsorship', 'panitia', 'lampiran',
    ];

    private const SKIP_BENEFIT_LINES = [
        'paket sponsorship', 'paket sponsor', 'paket reguler', 'kompensasi',
        'kontribusi', 'benefit', 'bentuk kerjasama', 'bentuk kerja sama',
        'paket co-branding', 'paket produk', 'prinsip kerja sama',
        'prinsip kerjasama', 'kriteria kerja sama', 'kriteria kerjasama',
        'sponsor benefit', ' benefit sponsor',
    ];

    private const PLACE_MARKERS = [
        'its', 'kampus', 'stadion', 'taman', 'graha', 'mall', 'surabaya',
        'aula', 'hall', 'gedung', 'lapangan', 'lokasi', 'tempat', 'venue',
    ];

    private const INLINE_LABEL_STOP = [
        'anggaran', 'budget', 'kategori', 'category', 'tanggal', 'periode',
        'waktu', 'lokasi', 'tempat', 'venue', 'target', 'peserta', 'dana',
        'benefit', 'tema', 'tujuan', 'deskripsi', 'kontak', 'penyelenggara',
    ];

    public function __construct(private readonly PdfProposalExtractor $extractor) {}

    /**
     * @return array<string, mixed>
     */
    public function fromText(string $text): array
    {
        $text = $this->normalize($text);
        $lines = $this->lines($text);

        $facts = [];
        $theme = $this->theme($text);

        $title = $this->title($text, $lines, $theme);
        if ($title !== null) {
            $facts['title'] = $title;
        }

        if ($theme !== null) {
            $facts['theme'] = $theme;
        }

        $timelinePeriod = $this->timelinePeriod($text);
        $start = $timelinePeriod[0] ?? null;
        $end = $timelinePeriod[1] ?? null;
        $periodFromTimeline = $start !== null && $end !== null;

        if ($start === null || $end === null) {
            [$fallbackStart, $fallbackEnd] = $this->fallbackPeriod($text);
            $start ??= $fallbackStart;
            $end ??= $fallbackEnd;
        }

        if ($start !== null) {
            $facts['start_date'] = $start;
        }

        if ($end !== null) {
            $facts['end_date'] = $end;
        }

        if ($start !== null || $end !== null) {
            $facts['period_from_timeline'] = $periodFromTimeline;
        }

        [$budgetMin, $budgetMax] = $this->budget($text);
        if ($budgetMin !== null) {
            $facts['budget_min'] = $budgetMin;
        }

        if ($budgetMax !== null) {
            $facts['budget_max'] = $budgetMax;
        }

        $benefits = $this->benefits($text);
        if ($benefits !== null) {
            $facts['benefits'] = $benefits;
        }

        $description = $this->description($text);
        if ($description !== null) {
            $facts['description'] = $description;
        }

        $audience = $this->audience($text);
        if ($audience !== null) {
            $facts['target_audience'] = $audience;
        }

        $needType = $this->needType($text);
        if ($needType !== null) {
            $facts['need_type'] = $needType;
        }

        $events = $this->events($text);
        if ($events !== []) {
            $facts['events'] = $events;
        }

        $category = $this->category($text, $events);
        if ($category !== null) {
            $facts['category'] = $category;
        }

        return $facts;
    }

    /**
     * Perbaiki tanda kutip/strip yang sering rusak saat PDF dibaca.
     */
    private function normalize(string $text): string
    {
        $text = str_replace(
            ['ΓÇ£', 'ΓÇ¥', 'ΓÇô', 'ΓÇö', 'ΓÇì', 'ΓÇù', 'â€œ', 'â€\x9d', 'â€“', 'â€”'],
            ['“', '”', '–', '–', '’', '’', '“', '”', '–', '—'],
            $text,
        );
        $text = str_replace(["\r\n", "\r", "\u{00A0}"], "\n", $text);
        $text = preg_replace('/[ \t]+/u', ' ', $text) ?? $text;

        return preg_replace('/\n{3,}/u', "\n\n", $text) ?? $text;
    }

    /**
     * @return array<int, string>
     */
    private function lines(string $text): array
    {
        return array_values(array_filter(
            array_map('trim', preg_split('/\n/u', $text) ?: []),
            fn (string $line): bool => $line !== '',
        ));
    }

    /**
     * @param  array<int, string>  $lines
     */
    private function title(string $text, array $lines, ?string $theme): ?string
    {
        $labeled = $this->labelValue($text, ['judul proposal', 'judul', 'title', 'nama kegiatan', 'nama event']);
        if ($labeled !== null) {
            return $labeled;
        }

        $cover = array_slice($lines, 0, 12);
        $volume = null;

        foreach ($cover as $line) {
            if (preg_match('/\bvol\.?\s*(\d+)\b/iu', $line, $match) === 1) {
                $volume = (int) $match[1];
                break;
            }
        }

        if ($volume !== null && preg_match('/\b([A-Z]{3,})\s+Vol\.?\s*'.$volume.'\b/iu', $text, $match) === 1) {
            return 'Proposal Sponsorship '.Str::upper($match[1]).' Vol. '.$volume;
        }

        if ($this->containsAny(mb_strtolower(implode("\n", $cover)), ['proposal', 'sponsorship'])) {
            $parts = [];

            foreach ($cover as $line) {
                $clean = trim($line, " \t\n\r\0\x0B\"'“”*-");
                if ($clean === '') {
                    continue;
                }

                if ($this->isStopHeading($clean) || $this->looksLikeDateLine($clean)) {
                    break;
                }

                $lower = mb_strtolower($clean);
                if ($theme !== null
                    && $this->similar($this->searchKey($lower), $this->searchKey($theme)) >= 0.75) {
                    continue;
                }

                foreach (config('sponsormatch.proposal_events.title_acronyms', []) as $full => $short) {
                    if (Str::contains($clean, (string) $full)) {
                        $prefix = $this->cleanValue(Str::before($clean, (string) $full));

                        if ($prefix !== '') {
                            $parts[] = $this->formatTitlePart($prefix);
                        }

                        continue 2;
                    }
                }

                if (preg_match('/^(?:20\d{2}\s+)?(?:institut|universitas|program studi|fakultas)/iu', $clean) === 1) {
                    continue;
                }

                if (in_array($lower, ['proposal', 'sponsorship', 'proposal sponsorship'], true)) {
                    $parts['prefix'] = true;

                    continue;
                }

                if (mb_strlen($clean) <= 80) {
                    $parts[] = $this->formatTitlePart($clean);
                }
            }

            $parts = array_values(array_filter($parts, fn ($part) => is_string($part)));

            if ($parts !== []) {
                $title = 'Proposal Sponsorship '.implode(' ', $parts);

                foreach (config('sponsormatch.proposal_events.title_acronyms', []) as $full => $short) {
                    if (Str::contains($text, (string) $full) && ! Str::contains($title, (string) $short)) {
                        $title .= ' '.$short;
                    }
                }

                return $this->cleanValue($title);
            }
        }

        return null;
    }

    private function theme(string $text): ?string
    {
        $patterns = [
            '/mengusung\s+(?:tema\s+)?[“"]?([^”"\n]{3,140})[”"]?/iu',
            '/\btema\s*(?:acara|utama|yang diusung)?\s*(?:adalah|:)?\s*[“"]?([^”"\n]{3,140})[”"]?/iu',
            '/[“"]([A-Z][A-Z\s:,.\-]{12,140})[”"]/u',
        ];

        foreach ($patterns as $pattern) {
            if (preg_match_all($pattern, $text, $matches) < 1) {
                continue;
            }

            foreach ($matches[1] as $candidate) {
                $value = $this->cleanValue((string) $candidate);
                $lower = mb_strtolower($value);

                if ($value === '' || in_array($lower, ['ini', 'yang diusung', 'utama', 'acara'], true)) {
                    continue;
                }

                if (preg_match('/\b(?:meneguhkan|menjadi|mendorong|mengusung|kegiatan|dengan)\b/iu', $value) === 1) {
                    continue;
                }

                return mb_substr($this->formatTheme($value), 0, 255);
            }
        }

        return null;
    }

    /**
     * @return array{0: string|null, 1: string|null}
     */
    private function timelinePeriod(string $text): array
    {
        $section = $this->sectionAfterHeading($text, ['timeline', 'timeline acara', 'jadwal acara']);

        if ($section === null) {
            return [null, null];
        }

        $dates = $this->extractor->parseDates($section);
        if ($dates === []) {
            return [null, null];
        }

        sort($dates);

        return [$dates[0], $dates[count($dates) - 1]];
    }

    /**
     * @return array{0: string|null, 1: string|null}
     */
    private function fallbackPeriod(string $text): array
    {
        $labeled = $this->labelValue($text, [
            'periode', 'tanggal pelaksanaan', 'tanggal kegiatan',
            'waktu pelaksanaan', 'tanggal', 'period',
        ]);
        $dates = $this->extractor->parseDates($labeled ?? $text);

        if ($dates === []) {
            return [null, null];
        }

        return [$dates[0], $dates[count($dates) - 1] ?? $dates[0]];
    }

    /**
     * @return array{0: int|null, 1: int|null}
     */
    private function budget(string $text): array
    {
        $total = $this->rabTotal($text);
        if ($total !== null) {
            return [$total, $total];
        }

        $packages = $this->packageAmounts($text);
        if ($packages !== []) {
            return [min($packages), max($packages)];
        }

        $labeled = $this->labelValue($text, [
            'anggaran', 'budget', 'dana', 'nilai sponsorship', 'kebutuhan dana',
        ]);

        if ($labeled !== null) {
            $amounts = $this->amounts($labeled);
            if ($amounts !== []) {
                return [$amounts[0], $amounts[count($amounts) - 1]];
            }
        }

        return [null, null];
    }

    private function rabTotal(string $text): ?int
    {
        $patterns = [
            '/(?:total|jumlah)\s*(?:biaya|anggaran)?\s*[:\-]?\s*(?:rp\.?\s*)?(\d{1,3}(?:[.,]\d{3})+)/iu',
            '/(?:rp\.?\s*)?(\d{1,3}(?:[.,]\d{3})+)\s*(?:total|jumlah)\s*(?:biaya|anggaran)?/iu',
        ];

        foreach ($patterns as $pattern) {
            if (preg_match_all($pattern, $text, $matches) < 1) {
                continue;
            }

            foreach ($matches[1] as $candidate) {
                $amounts = $this->amounts((string) $candidate);
                if ($amounts !== [] && $amounts[0] >= 1000) {
                    return $amounts[0];
                }
            }
        }

        return null;
    }

    /**
     * @return array<int, int>
     */
    private function packageAmounts(string $text): array
    {
        $section = $this->sectionAfterHeading($text, [
            'paket sponsorship', 'paket sponsor', 'sponsorship package',
            'paket kerjasama', 'paket kerja sama',
        ]);

        if ($section === null) {
            return [];
        }

        $amounts = [];
        $multiplier = preg_match('/\bjuta\s*rp\b|\brp\s*juta\b/iu', $section) === 1
            ? 1_000_000
            : 1;

        foreach ($this->lines($section) as $line) {
            $found = $this->amounts($line);

            foreach ($found as $amount) {
                $value = $multiplier === 1 || $amount >= 1000 ? $amount * $multiplier : $amount;
                if ($value >= 1000) {
                    $amounts[] = $value;
                }
            }
        }

        return array_values(array_unique($amounts));
    }

    /**
     * @return array<int, int>
     */
    private function amounts(string $text): array
    {
        return array_values(array_filter(
            $this->extractor->parseAmounts($text),
            fn (int $amount): bool => $amount >= 1000,
        ));
    }

    private function benefits(string $text): ?string
    {
        $section = $this->sectionAfterHeading($text, [
            'paket sponsorship', 'paket sponsor', 'sponsorship package',
            'benefit sponsor', 'sponsor benefit', 'bentuk kerjasama',
            'bentuk kerja sama', 'paket kerjasama', 'paket kerja sama',
        ]);

        if ($section === null) {
            return null;
        }

        $items = [];

        foreach ($this->lines($section) as $line) {
            $value = $this->cleanValue($line);
            $lower = mb_strtolower($value);

            if ($value === '' || mb_strlen($value) > 70) {
                continue;
            }

            if ($this->containsAny($lower, ['panitia', 'lampiran', 'tanda tangan'])) {
                continue;
            }

            foreach (self::SKIP_BENEFIT_LINES as $skip) {
                if ($lower === $skip || str_starts_with($lower, $skip.' ')) {
                    continue 2;
                }
            }

            if (preg_match('/(?:xxl|xl|\bx\b|\bl\b|\bm\b|\bs\b|\bxs\b|\d+x\b|\d+\s*pax\b)/iu', $lower) === 1) {
                $value = preg_replace('/(?:xxl|xl|\bx\b|\bl\b|\bm\b|\bs\b|\bxs\b|\d+x\b|\d+\s*pax\b)[\s\-–,.]*/iu', '', $value) ?? $value;
                $value = $this->cleanValue($value);
            }

            $letters = preg_replace('/\PL/u', '', $value) ?? '';
            if (mb_strlen($letters) < 3 || mb_strlen($value) < 4) {
                continue;
            }

            if (preg_match('/\b(?:rp|idr|kontribusi|minimal| Persen)\b/iu', $value) === 1) {
                continue;
            }

            if (! in_array($value, $items, true)) {
                $items[] = $value;
            }
        }

        return $items === [] ? null : implode(', ', array_slice($items, 0, 24));
    }

    private function description(string $text): ?string
    {
        foreach (['pengantar', 'latar belakang', 'latar belakang & tujuan', 'deskripsi', 'ringkasan'] as $heading) {
            $section = $this->sectionAfterHeading($text, [$heading]);
            if ($section !== null && mb_strlen($section) >= 40) {
                return $this->cleanValue(mb_substr($section, 0, 2000));
            }
        }

        return null;
    }

    private function audience(string $text): ?string
    {
        $labeled = $this->labelValue($text, [
            'target audiens', 'target audience', 'target peserta', 'audiens',
        ]);

        if ($labeled !== null) {
            return $labeled;
        }

        foreach ($this->lines($text) as $line) {
            if (preg_match('/^Target\s*:\s*(.+)$/iu', $line, $match) === 1) {
                return $this->cleanValue($match[1]);
            }
        }

        return null;
    }

    private function needType(string $text): ?string
    {
        $lower = mb_strtolower($text);
        $dana = $this->containsAny($lower, ['dana', 'fund', 'anggaran', 'budget', 'kontribusi']);
        $produk = $this->containsAny($lower, ['produk', 'product', 'barang', 'goods']);
        $jasa = $this->containsAny($lower, ['jasa', 'service']);

        return match (true) {
            $dana && $produk => 'Dana & produk',
            $dana && $jasa => 'Dana & jasa',
            $dana => 'Dana',
            $produk => 'Produk',
            $jasa => 'Jasa',
            default => null,
        };
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function events(string $text): array
    {
        $events = $this->narrativeEvents($text);

        if ($events === []) {
            $events = $this->labeledEvents($text);
        }

        return array_slice($events, 0, max(1, (int) config('sponsormatch.proposal_events.max', 20)));
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function narrativeEvents(string $text): array
    {
        $lines = $this->lines($text);
        $timeline = $this->headingIndex($lines, ['timeline', 'timeline acara']);
        $rangkaian = $this->headingIndex($lines, ['rangkaian acara']);

        if ($timeline === null && $rangkaian === null) {
            return [];
        }

        $start = $rangkaian ?? $timeline;
        $end = count($lines);
        $budgetHeading = $this->headingIndex($lines, [
            'rencana anggaran biaya', 'anggaran biaya', 'rab',
        ]);

        if ($budgetHeading !== null && $budgetHeading > $start) {
            $end = $budgetHeading;
        }

        $region = array_slice($lines, $start, $end - $start, true);

        // Nama acara paling andal diambil dari blok timeline (nama diikuti
        // tanggal), lalu kemunculan terakhirnya di bagian narasi dipakai
        // sebagai jendela deskripsi.
        $names = [];

        if ($timeline !== null) {
            $timelineEnd = count($lines);

            foreach ([$rangkaian, $budgetHeading] as $marker) {
                if ($marker !== null && $marker > $timeline) {
                    $timelineEnd = min($timelineEnd, $marker);
                }
            }

            $timelineRegion = array_slice(
                $lines,
                $timeline + 1,
                max(0, $timelineEnd - $timeline - 1),
                true,
            );
            $names = $this->eventNamesFromTimeline($timelineRegion);
        }

        if ($names === []) {
            return [];
        }

        $occurrences = [];

        foreach (array_values($names) as $timelineOrder => $name) {
            $index = $this->findEventLine($region, $name);
            if ($index !== null) {
                $occurrences[] = [
                    'name' => $name,
                    'index' => $index,
                    'timeline_order' => $timelineOrder,
                ];
            }
        }

        if ($occurrences === []) {
            return [];
        }

        // Urutan utama mengikuti kemunculan pertama di dokumen (susunan
        // paling awal ke paling akhir). Timeline dipakai hanya sebagai
        // cadangan bila posisi narasi tidak ditemukan.
        usort($occurrences, function (array $a, array $b): int {
            $indexA = $a['index'] ?? PHP_INT_MAX;
            $indexB = $b['index'] ?? PHP_INT_MAX;

            if ($indexA !== $indexB) {
                return $indexA <=> $indexB;
            }

            return ($a['timeline_order'] ?? 0) <=> ($b['timeline_order'] ?? 0);
        });

        $byNarrative = $occurrences;
        usort($byNarrative, fn (array $a, array $b): int => $a['index'] <=> $b['index']);
        $nextNarrativeIndex = [];
        foreach ($byNarrative as $i => $item) {
            $nextNarrativeIndex[$item['index']] = $byNarrative[$i + 1]['index'] ?? (array_key_last($region) + 1);
        }

        $rabLines = $this->rabLines($text);
        $events = [];

        foreach (array_values($occurrences) as $position => $occurrence) {
            $from = $occurrence['index'];
            $to = $nextNarrativeIndex[$from] ?? (array_key_last($region) + 1);
            if ($to <= $from) {
                $to = $from + 8;
            }

            $window = [];
            for ($i = $from; $i < $to; $i++) {
                if (isset($region[$i])) {
                    $window[] = $region[$i];
                }
            }

            $events[] = $this->eventFromWindow(
                (string) $occurrence['name'],
                $window,
                $rabLines,
                $position,
            );
        }

        return $events;
    }

    /**
     * @param  array<int, string>  $region
     * @return array<int, string>
     */
    private function eventNamesFromTimeline(array $region): array
    {
        $names = [];

        foreach ($region as $index => $line) {
            if (! $this->looksLikeDateLine($line)) {
                continue;
            }

            $name = $this->previousEventName($region, (int) $index);

            if ($name === null || mb_strlen($name) < 4 || mb_strlen($name) > 120) {
                continue;
            }

            if ($this->isStopHeading($name) || $this->extractor->isCostCategory($name)) {
                continue;
            }

            if (! in_array($name, $names, true)) {
                $names[] = $name;
            }
        }

        return $names;
    }

    /**
     * @param  array<int, string>  $region
     */
    private function previousEventName(array $region, int $position): ?string
    {
        for ($i = $position - 1; $i >= 0; $i--) {
            $candidate = trim((string) $region[$i]);
            if ($candidate === '' || $this->looksLikeDateLine($candidate)) {
                continue;
            }

            if (preg_match('/^(?:Target|Lokasi|Tempat|Venue|Location|Biaya)\s*:/iu', $candidate) === 1) {
                continue;
            }

            if ($this->isLikelyPlaceOnly($candidate)) {
                continue;
            }

            if (preg_match('/^(.+?)\s*[“"][^”"]+[”"]\s*$/u', $candidate, $match) === 1) {
                return $this->cleanValue($match[1]);
            }

            if (mb_strlen($candidate) >= 4 && mb_strlen($candidate) <= 120
                && ! $this->isStopHeading($candidate)
                && ! $this->extractor->isCostCategory($candidate)) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * @param  array<int, string>  $region
     */
    private function findEventLine(array $region, string $name): ?int
    {
        $needle = $this->searchKey($name);
        $best = null;
        $bestScore = 0.0;

        foreach ($region as $index => $line) {
            $score = $this->similar($this->searchKey($line), $needle);

            // Pilih kemunculan pertama yang cocok agar susunan acara
            // mengikuti urutan baca dokumen dari atas ke bawah.
            if ($score >= 0.62) {
                return (int) $index;
            }
        }

        return $best;
    }

    /**
     * @param  array<int, string>  $window
     * @param  array<int, string>  $rabLines
     * @return array<string, mixed>
     */
    private function eventFromWindow(string $name, array $window, array $rabLines, int $order): array
    {
        $event = ['title' => $name, 'sort_order' => $order];
        $description = [];
        $location = null;
        $target = null;
        $budget = null;
        $dates = [];
        $participants = null;

        foreach ($window as $index => $line) {
            $value = $this->cleanValue($line);
            if ($value === '') {
                continue;
            }

            if ($this->similar($this->searchKey($value), $this->searchKey($name)) >= 0.62) {
                continue;
            }

            $split = $this->splitInlineLabel($value, 'Target');
            if ($split !== null) {
                $target = $split[0];
                $value = $split[1];
            }

            if ($value === '') {
                continue;
            }

            $split = $this->splitInlineLabel($value, '(?:Lokasi|Tempat|Venue|Location)');
            if ($split !== null) {
                $location = $split[0];
                $value = $split[1];
            }

            if ($value === '') {
                continue;
            }

            if (preg_match('/\bBiaya\b/iu', $value) === 1) {
                $amounts = $this->amounts($value);
                if ($amounts !== []) {
                    $budget = $amounts[0];
                }

                $value = $this->cleanValue((string) (preg_split('/\bBiaya\b/iu', $value, 2)[0] ?? ''));

                if ($value === '') {
                    continue;
                }
            }

            $lineDates = $this->extractor->parseDates($value);
            if ($lineDates !== [] && $this->looksLikeDateLine($value)) {
                $dates = array_merge($dates, $lineDates);

                continue;
            }

            if ($this->isPlaceLine($value) && $location === null && $description !== []) {
                $location = $value;

                continue;
            }

            if (preg_match('/\(?(?:sekitar|约)?\s*(\d{2,6})\s*(?:orang|peserta|tim)/iu', $value, $match) === 1) {
                $participants = (int) $match[1];
            }

            if (mb_strlen($value) >= 20 && ! $this->isStopHeading($value)) {
                $description[] = $value;
            }
        }

        $textDescription = $this->cleanValue(implode(' ', $description));
        if ($textDescription !== '') {
            $event['description'] = mb_substr($textDescription, 0, 500);
        }

        if ($target !== null) {
            $event['target'] = mb_substr($target, 0, 500);
        } elseif ($textDescription !== '') {
            $inferred = $this->inferTarget($textDescription);
            if ($inferred !== null) {
                $event['target'] = $inferred;
            }
        }

        if ($location !== null) {
            $event['location'] = mb_substr($location, 0, 150);
        }

        if ($dates !== []) {
            $event['starts_at'] = $dates[0];
            $event['ends_at'] = $dates[count($dates) - 1];
        }

        if ($budget === null) {
            $budget = $this->rabAmountFor($name, $rabLines);
        }

        if ($budget !== null) {
            $event['budget_needed'] = $budget;
        }

        if ($participants !== null) {
            $event['expected_participants'] = $participants;
        }

        return $event;
    }

    /**
     * Pisahkan label yang menempel di akhir baris deskripsi, mis.
     * "Deskripsi acara. Target : Mahasiswa dan dosen."
     *
     * @return array{0: string, 1: string}|null
     */
    private function splitInlineLabel(string $line, string $labelPattern): ?array
    {
        $pattern = '/\b'.$labelPattern.'\s*:\s*(.+)$/iu';

        if (preg_match($pattern, $line, $match) !== 1) {
            return null;
        }

        $value = $this->cleanValue($match[1]);
        $rest = $this->cleanValue((string) (preg_split($pattern, $line, 2)[0] ?? ''));

        if ($value === '') {
            return null;
        }

        return [$value, $rest];
    }

    private function inferTarget(string $description): ?string
    {
        $patterns = [
            '/dihadiri oleh\s+([^.]{4,140})/iu',
            '/melibatkan\s+([^.]{4,140})/iu',
            '/ditujukan (?:terutama )?kepada\s+([^.]{4,140})/iu',
            '/terbuka untuk\s+([^.]{4,140})/iu',
        ];

        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $description, $match) === 1) {
                return $this->cleanValue($match[1]);
            }
        }

        return null;
    }

    /**
     * @return array<int, string>
     */
    private function rabLines(string $text): array
    {
        $section = $this->sectionAfterHeading($text, [
            'rencana anggaran biaya', 'anggaran biaya', 'rab',
        ]);

        if ($section === null) {
            return [];
        }

        return array_values(array_filter(
            array_map('trim', preg_split('/\n/u', $section) ?: []),
            fn (string $line): bool => $line !== '',
        ));
    }

    /**
     * @param  array<int, string>  $rabLines
     */
    private function rabAmountFor(string $name, array $rabLines): ?int
    {
        $needle = $this->searchKey($name);
        $best = null;
        $bestScore = 0.0;

        foreach ($rabLines as $line) {
            $amounts = $this->amounts($line);
            if ($amounts === []) {
                continue;
            }

            $withoutAmount = preg_replace('/[\d.,]+/u', ' ', $line) ?? $line;
            $score = $this->similar($this->searchKey($withoutAmount), $needle);

            if ($score > $bestScore) {
                $bestScore = $score;
                $best = $amounts[0];
            }
        }

        return $bestScore >= 0.45 ? $best : null;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function labeledEvents(string $text): array
    {
        $raw = $this->extractor->events($text);
        $events = [];

        foreach ($raw as $index => $event) {
            unset($event['sponsor_benefits']);
            $event['sort_order'] = $index;
            $events[] = $event;
        }

        return $events;
    }

    /**
     * @param  array<int, array<string, mixed>>  $events
     */
    private function category(string $text, array $events): ?string
    {
        $labeled = $this->labelValue($text, ['kategori event', 'kategori', 'category']);
        $categories = Kategori::query()->orderBy('name')->get();

        if ($labeled !== null) {
            foreach ($categories as $kategori) {
                if (mb_strtolower($labeled) === mb_strtolower($kategori->name)) {
                    return $kategori->name;
                }
            }

            foreach ($categories as $kategori) {
                if (Str::contains(mb_strtolower($labeled), mb_strtolower($kategori->name))) {
                    return $kategori->name;
                }
            }
        }

        $eventText = mb_strtolower(implode(' ', array_map(
            fn (array $event): string => (string) ($event['title'] ?? '').' '.(string) ($event['description'] ?? ''),
            $events,
        )));

        if (trim($eventText) === '') {
            return null;
        }

        $scores = [];

        foreach (config('sponsormatch.proposal_events.category_keywords', []) as $name => $keywords) {
            $score = 0;

            foreach ((array) $keywords as $keyword) {
                $keyword = trim(mb_strtolower((string) $keyword));
                if ($keyword === '') {
                    continue;
                }

                $score += substr_count($eventText, $keyword);
            }

            if ($score > 0) {
                $scores[(string) $name] = $score;
            }
        }

        if ($scores === []) {
            return null;
        }

        arsort($scores);
        $top = (int) reset($scores);
        $leaders = array_keys($scores, $top, true);

        // Hasil seri atau sebaran yang terlalu rata sengaja tidak dipaksa:
        // pengguna memilih kategori sendiri. Ini mencegah satu kata di
        // pengantar (mis. "teknologi") menentukan seluruh proposal.
        if (count($leaders) !== 1 || $top <= 2 || count($scores) >= 3) {
            return null;
        }

        $winner = (string) $leaders[0];

        return $categories->first(
            fn (Kategori $kategori): bool => mb_strtolower($kategori->name) === mb_strtolower($winner),
        )?->name;
    }

    /**
     * @param  array<int, string>  $lines
     * @param  array<int, string>  $headings
     */
    private function headingIndex(array $lines, array $headings): ?int
    {
        foreach ($lines as $index => $line) {
            if ($this->isHeading($line, $headings)) {
                return (int) $index;
            }
        }

        return null;
    }

    /**
     * @param  array<int, string>  $headings
     */
    private function isHeading(string $line, array $headings): bool
    {
        $lower = trim(mb_strtolower($line), " \t\n\r\0\x0B:-");

        foreach ($headings as $heading) {
            if ($lower === mb_strtolower((string) $heading)) {
                return true;
            }
        }

        return false;
    }

    private function isStopHeading(string $line): bool
    {
        $lower = trim(mb_strtolower($line), " \t\n\r\0\x0B:-");

        foreach (self::STOP_HEADINGS as $heading) {
            if ($lower === $heading || str_starts_with($lower, $heading.' ')) {
                return true;
            }
        }

        return false;
    }

    private function looksLikeDateLine(string $line): bool
    {
        if ($this->extractor->parseDates($line) !== []) {
            return true;
        }

        return preg_match('/\b(?:jan|feb|mar|apr|mei|may|jun|jul|agu|aug|sep|sept|okt|oct|nov|des|dec)\b.*\b20\d{2}\b/iu', $line) === 1;
    }

    private function isPlaceLine(string $line): bool
    {
        if (mb_strlen($line) > 100 || $this->looksLikeDateLine($line)) {
            return false;
        }

        if (preg_match('/\b(?:biaya|rp|idr|target)\b/iu', $line) === 1) {
            return false;
        }

        return $this->containsAny(mb_strtolower($line), self::PLACE_MARKERS);
    }

    /**
     * Baris nama tempat berdiri sendiri (mis. "Stadion ITS"), bukan nama acara
     * yang kebetulan memuat singkatan kampus.
     */
    private function isLikelyPlaceOnly(string $line): bool
    {
        if (mb_strlen($line) > 100 || $this->looksLikeDateLine($line)) {
            return false;
        }

        if (preg_match('/^(?:stadion|lapangan|aula|gedung|graha|hall|venue|lokasi|tempat|kampus|taman|mall)\b/iu', $line) === 1) {
            return true;
        }

        return preg_match('/\b(?:surabaya|kampus its|stadion its)\b/iu', $line) === 1;
    }

    /**
     * @param  array<int, string>  $labels
     */
    private function labelValue(string $text, array $labels): ?string
    {
        $label = implode('|', array_map(
            fn (string $value): string => preg_quote($value, '/'),
            $labels,
        ));

        $pattern = '/(?:^|\n)\s*(?:'.$label.')\s*[:\-–]\s*([^\n]{2,200})/iu';

        if (preg_match($pattern, $text, $match) !== 1) {
            return null;
        }

        $value = $this->cleanValue($match[1]);
        $stop = implode('|', array_map(
            fn (string $label): string => preg_quote($label, '/'),
            self::INLINE_LABEL_STOP,
        ));

        return $this->cleanValue(
            preg_replace('/\s+(?:'.$stop.')\s*[:\-–].*$/iu', '', $value) ?? $value,
        );
    }

    /**
     * Ambil isi setelah heading sampai heading penting berikutnya.
     *
     * @param  array<int, string>  $headings
     */
    private function sectionAfterHeading(string $text, array $headings): ?string
    {
        $lines = preg_split('/\n/u', $text) ?: [];
        $start = null;

        foreach ($lines as $index => $line) {
            if ($this->isHeading((string) $line, $headings)) {
                $start = $index + 1;
                break;
            }
        }

        if ($start === null) {
            return null;
        }

        $tail = array_slice($lines, $start);
        $collected = [];

        foreach ($tail as $line) {
            if ($collected !== [] && $this->isStopHeading((string) $line)) {
                break;
            }

            $collected[] = (string) $line;

            if (mb_strlen(implode("\n", $collected)) >= 6000) {
                break;
            }
        }

        $section = $this->cleanBlock(implode("\n", $collected));

        return $section === '' ? null : $section;
    }

    private function cleanBlock(string $value): string
    {
        $value = preg_replace('/[ \t]+/u', ' ', $value) ?? $value;
        $value = preg_replace('/\n{3,}/u', "\n\n", $value) ?? $value;

        return trim($value, " \t\n\r\0\x0B\"'“”*-–:,");
    }

    private function cleanValue(string $value): string
    {
        $value = preg_replace('/\s+/u', ' ', $value) ?? $value;

        return trim($value, " \t\n\r\0\x0B\"'“”*-–:,");
    }

    private function titleCase(string $value): string
    {
        $lower = mb_strtolower($value);

        return mb_convert_case($lower, MB_CASE_TITLE, 'UTF-8');
    }

    private function formatTitlePart(string $value): string
    {
        $formatted = $this->titleCase($this->cleanValue($value));

        return preg_replace('/\bKe\b/u', 'ke', $formatted) ?? $formatted;
    }

    private function formatTheme(string $value): string
    {
        $value = $this->cleanValue($value);
        $value = rtrim($value, " \t\n\r\0\x0B.,;:-");
        $formatted = $this->titleCase($value);
        $words = preg_split('/\s+/u', $formatted) ?: [];
        $small = ['of', 'the', 'and', 'for', 'to', 'in', 'on', 'at', 'by', 'ke', 'di', 'dan'];

        foreach ($words as $index => $word) {
            if ($index > 0 && in_array(mb_strtolower($word), $small, true)) {
                $words[$index] = mb_strtolower($word);
            }
        }

        return implode(' ', $words);
    }

    private function searchKey(string $value): string
    {
        $value = Str::lower(Str::ascii($value));
        $value = preg_replace('/[^a-z0-9 ]+/u', ' ', $value) ?? $value;

        return trim((string) preg_replace('/\s+/u', ' ', $value));
    }

    private function similar(string $a, string $b): float
    {
        if ($a === '' || $b === '') {
            return 0.0;
        }

        if ($a === $b) {
            return 1.0;
        }

        $aTokens = array_filter(explode(' ', $a));
        $bTokens = array_filter(explode(' ', $b));

        if ($aTokens === [] || $bTokens === []) {
            return 0.0;
        }

        $intersection = count(array_intersect($aTokens, $bTokens));
        $union = count(array_unique(array_merge($aTokens, $bTokens)));

        return $intersection / $union;
    }

    /**
     * @param  array<int, string>  $needles
     */
    private function containsAny(string $haystack, array $needles): bool
    {
        foreach ($needles as $needle) {
            if (Str::contains($haystack, mb_strtolower((string) $needle))) {
                return true;
            }
        }

        return false;
    }
}
