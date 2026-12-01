<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\ExtractionRateLimiter;
use App\Services\PdfExtractionService;
use App\Services\PdfProposalExtractor;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\Support\StubGeminiClient;
use Throwable;

/**
 * Evaluasi kualitas ekstraksi pada fixture SINTETIS, tanpa jaringan.
 *
 * Perintah ini TIDAK memakai Gemini sungguhan. Mode `--simulate-llm` hanya
 * menyalakan `StubGeminiClient` dengan respons yang sudah ditulis di fixture,
 * lalu tetap meminta konfirmasi eksplisit. `Http::preventStrayRequests()`
 * memastikan tidak ada request keluar. Kualitas Gemini yang sebenarnya hanya
 * bisa diukur lewat uji manual dengan proposal asli.
 */
class ExtractionEvaluateCommand extends Command
{
    protected $signature = 'extraction:evaluate
        {--simulate-llm : Simulasikan balasan Gemini dari fixture sintetis (stub, TANPA jaringan/API sungguhan)}
        {--pdf= : Path PDF pengguna; dibaca lokal, TIDAK disalin ke repo}
        {--expected= : Path JSON berisi nilai yang diharapkan untuk --pdf}';

    protected $description = 'Ukur akurasi ekstraksi pada fixture sintetis atau PDF lokal tanpa jaringan';

    public function handle(): int
    {
        Http::preventStrayRequests();

        $pdfOption = $this->option('pdf');
        $expectedOption = $this->option('expected');
        $pdfPath = is_string($pdfOption) && $pdfOption !== '' ? $pdfOption : null;
        $expectedPath = is_string($expectedOption) && $expectedOption !== '' ? $expectedOption : null;

        if ($pdfPath !== null || $expectedPath !== null) {
            if ($pdfPath === null || $expectedPath === null) {
                $this->error('Mode PDF lokal memerlukan kedua opsi: --pdf=<path> --expected=<file.json>.');

                return self::FAILURE;
            }

            return $this->evaluateUserPdf($pdfPath, $expectedPath);
        }

        if ($this->option('simulate-llm') && ! $this->confirm(
            'Mode --simulate-llm memakai RESPONS GEMINI TIRUAN dari fixture sintetis (bukan API sungguhan, tanpa jaringan). Lanjutkan?',
            false,
        )) {
            $this->warn('Dibatalkan. Tidak ada ekstraksi yang dijalankan.');

            return self::SUCCESS;
        }

        // Pengaman keras sudah dipasang di awal handle(): tidak ada HTTP request yang boleh keluar.
        $fixtures = require base_path('tests/Fixtures/baseline/extraction.php');
        $baseline = $this->readOriginal('baseline.original.json');
        $originalExtraction = $this->readOriginal('extraction.original.json');

        $stub = new StubGeminiClient;
        $stub->available = (bool) $this->option('simulate-llm');

        $limiter = new class extends ExtractionRateLimiter
        {
            public function assertAllowed(?User $user): void {}
        };

        $extractor = new PdfExtractionService(
            $stub,
            app(PdfProposalExtractor::class),
            $limiter,
        );

        $paths = [];
        $metrics = [];

        try {
            $proposalPath = $this->writePdf($fixtures['proposal']['text'], 'proposal');
            $campaignPath = $this->writePdf($fixtures['campaign']['text'], 'campaign');
            $paths[] = $proposalPath;
            $paths[] = $campaignPath;

            $stub->response = $fixtures['proposal']['gemini_response'];
            $proposal = $extractor->extractProposal(
                $proposalPath,
                null,
                $stub->available,
                false,
            );

            $stub->response = $fixtures['campaign']['gemini_response'];
            $campaign = $extractor->extractCampaign(
                $campaignPath,
                null,
                $stub->available,
                false,
            );

            $metrics = $this->measure(
                $fixtures,
                $proposal,
                $campaign,
                (bool) $this->option('simulate-llm'),
            );
        } catch (RuntimeException $exception) {
            $this->error('Evaluasi gagal: '.$exception->getMessage());

            return self::FAILURE;
        } finally {
            foreach ($paths as $path) {
                @unlink($path);
            }
        }

        $this->info('Ekstraksi dievaluasi pada fixture SINTETIS dengan StubGeminiClient — tanpa jaringan.');
        $this->line('Mode: '.($this->option('simulate-llm') ? 'stub Gemini aktif (konfirmasi eksplisit)' : 'parser lokal'));
        $this->newLine();

        $this->table(
            ['Metrik', 'Sebelum (baseline.original)', 'Sesudah'],
            $this->comparisonRows($originalExtraction, $baseline, $metrics),
        );

        $this->newLine();
        $this->line('Akurasi per field:');
        $this->table(
            ['Field', 'Benar', 'Total', 'Akurasi'],
            $this->fieldRows($metrics),
        );

        if (getenv('BASELINE_UPDATE_SNAPSHOT') === '1') {
            $path = base_path('tests/Fixtures/baseline/extraction.json');
            file_put_contents(
                $path,
                json_encode($metrics, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)."\n",
            );
            $this->warn('Snapshot extraction.json DIPERBARUI secara sadar (BASELINE_UPDATE_SNAPSHOT=1).');
        } else {
            $this->line('Snapshot tidak diubah. Set BASELINE_UPDATE_SNAPSHOT=1 untuk memperbarui secara sadar.');
        }

        $this->line('Berkas *.original.json tidak pernah ditimpa — dipakai sebagai patokan sebelum/sesudah.');
        $this->line('Catatan: kualitas Gemini sungguhan hanya bisa diukur lewat uji manual dengan proposal asli.');

        return self::SUCCESS;
    }

    /**
     * Evaluasi PDF pengguna dengan parser LOKAL saja.
     *
     * Tidak memakai PdfExtractionService/Gemini, tidak menyalin berkas ke repo,
     * dan tidak mengubah snapshot baseline. Berkas hanya dibaca dari path yang
     * diberikan pengguna.
     */
    private function evaluateUserPdf(string $pdfPath, string $expectedPath): int
    {
        if (! is_file($pdfPath)) {
            $this->error('Berkas PDF tidak ditemukan: '.$pdfPath);

            return self::FAILURE;
        }

        if (! is_file($expectedPath)) {
            $this->error('Berkas expected JSON tidak ditemukan: '.$expectedPath);

            return self::FAILURE;
        }

        $decoded = json_decode((string) file_get_contents($expectedPath), true);
        if (! is_array($decoded)) {
            $this->error('Expected JSON tidak valid: '.$expectedPath);

            return self::FAILURE;
        }

        /** @var array<string, mixed> $expected */
        $expected = $decoded;

        try {
            /** @var array{fields: array<string, mixed>, filled: array<int, string>, textLength: int} $result */
            $result = app(PdfProposalExtractor::class)->extract($pdfPath);
        } catch (Throwable $exception) {
            $this->error('Gagal membaca PDF dengan parser lokal: '.$exception->getMessage());

            return self::FAILURE;
        }

        $fields = $result['fields'];
        $expectedFields = is_array($expected['fields'] ?? null) ? $expected['fields'] : [];
        $actualEvents = is_array($fields['events'] ?? null) ? $fields['events'] : [];
        $expectedEvents = is_array($expected['events'] ?? null) ? $expected['events'] : [];
        $forbidden = is_array($expected['forbidden_titles'] ?? null) ? $expected['forbidden_titles'] : [];

        $this->info('Mode PDF LOKAL: parser lokal saja — tanpa Gemini, tanpa jaringan, berkas tidak disalin ke repo.');
        $this->line('PDF: '.basename($pdfPath).' | Expected: '.basename($expectedPath));
        $this->newLine();

        $fieldRows = [];
        $fieldCorrect = 0;
        $fieldTotal = 0;

        foreach ($expectedFields as $field => $value) {
            $actual = $fields[$field] ?? null;
            $correct = $this->sameValue($value, $actual);
            $fieldTotal++;
            if ($correct) {
                $fieldCorrect++;
            }

            $fieldRows[] = [
                (string) $field,
                $this->displayValue($value),
                $this->displayValue($actual),
                $correct ? 'benar' : 'SALAH',
            ];
        }

        $this->line('Perbandingan per field:');
        $this->table(['Field', 'Diharapkan', 'Terbaca', 'Status'], $fieldRows);

        $expectedTotal = $expected['total_budget'] ?? ($expectedFields['budgetMax'] ?? null);
        $actualTotal = $fields['budgetMax'] ?? null;
        $totalCorrect = $this->sameValue($expectedTotal, $actualTotal);

        $this->newLine();
        $this->line('Dana total:');
        $this->table(
            ['Diharapkan', 'Terbaca', 'Status'],
            [[$this->displayValue($expectedTotal), $this->displayValue($actualTotal), $totalCorrect ? 'benar' : 'SALAH']],
        );

        $seriesRows = [];
        $seriesCorrect = 0;

        foreach ($expectedEvents as $index => $expectedEvent) {
            $expectedEvent = is_array($expectedEvent) ? $expectedEvent : [];
            $actualEvent = $actualEvents[$index] ?? [];
            $actualEvent = is_array($actualEvent) ? $actualEvent : [];
            $expectedBudget = $expectedEvent['budget_needed'] ?? ($expectedEvent['budget'] ?? null);
            $actualBudget = $actualEvent['budget_needed'] ?? null;
            $correct = $this->sameValue($expectedBudget, $actualBudget);
            if ($correct) {
                $seriesCorrect++;
            }

            $seriesRows[] = [
                (string) ($expectedEvent['title'] ?? ('Rangkaian '.($index + 1))),
                $this->displayValue($expectedBudget),
                $this->displayValue($actualBudget),
                $correct ? 'benar' : 'SALAH',
            ];
        }

        $this->newLine();
        $this->line('Dana per rangkaian:');
        $this->table(
            ['Rangkaian', 'Dana diharapkan', 'Dana terbaca', 'Status'],
            $seriesRows,
        );

        $localExtractor = app(PdfProposalExtractor::class);
        $rabRows = [];

        foreach ($actualEvents as $event) {
            $event = is_array($event) ? $event : [];
            $title = (string) ($event['title'] ?? '');
            $isForbidden = in_array($title, $forbidden, true) || $localExtractor->isCostCategory($title);

            if ($isForbidden) {
                $rabRows[] = [$title, 'baris RAB terbaca sebagai rangkaian'];
            }
        }

        $this->newLine();
        $this->line('Baris RAB salah terbaca:');
        $this->table(
            ['Judul baris', 'Masalah'],
            $rabRows === [] ? [['-', 'tidak ada']] : $rabRows,
        );

        $this->newLine();
        $this->table(
            ['Ringkasan', 'Nilai'],
            [
                ['Field benar', $fieldCorrect.'/'.$fieldTotal],
                ['Dana total', $totalCorrect ? 'benar' : 'SALAH'],
                ['Dana per rangkaian benar', $seriesCorrect.'/'.count($expectedEvents)],
                ['Baris RAB salah terbaca', (string) count($rabRows)],
            ],
        );

        $this->line('Snapshot baseline tidak diubah pada mode PDF lokal.');

        return self::SUCCESS;
    }

    private function displayValue(mixed $value): string
    {
        if ($value === null) {
            return '(kosong)';
        }

        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }

        if (is_array($value)) {
            return json_encode($value, JSON_UNESCAPED_UNICODE) ?: '(array)';
        }

        return (string) $value;
    }

    /**
     * Patokan SEBELUM yang tidak boleh berubah. Snapshot yang sudah diperbarui
     * (`baseline.json`, `extraction.json`) sengaja tidak dipakai di sini.
     *
     * @return array<string, mixed>
     */
    private function readOriginal(string $name): array
    {
        $path = base_path('tests/Fixtures/baseline/'.$name);

        if (! is_file($path)) {
            return [];
        }

        $decoded = json_decode((string) file_get_contents($path), true);

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * @param  array<string, mixed>  $fixtures
     * @param  array<string, mixed>  $proposal
     * @param  array<string, mixed>  $campaign
     * @return array<string, mixed>
     */
    private function measure(array $fixtures, array $proposal, array $campaign, bool $live): array
    {
        $local = app(PdfProposalExtractor::class);

        $rupiahCorrect = 0;
        foreach ($fixtures['rupiah_variants'] ?? $this->parserFixtures()['rupiah_variants'] as $variant) {
            $amounts = $local->parseAmounts('Anggaran : '.$variant['input']);
            if (in_array($variant['expected'], $amounts, true)) {
                $rupiahCorrect++;
            }
        }
        $rupiahTotal = count($fixtures['rupiah_variants'] ?? $this->parserFixtures()['rupiah_variants']);

        $dateCorrect = 0;
        foreach ($fixtures['date_variants'] ?? $this->parserFixtures()['date_variants'] as $variant) {
            $dates = array_values($local->parseDates($variant['input']));
            if ($dates === $variant['expected']) {
                $dateCorrect++;
            }
        }
        $dateTotal = count($fixtures['date_variants'] ?? $this->parserFixtures()['date_variants']);

        $fieldStats = [];
        $fieldOverall = ['correct' => 0, 'total' => 0];

        foreach (['proposal' => $proposal, 'campaign' => $campaign] as $kind => $result) {
            foreach ($fixtures[$kind]['expected'] as $key => $expected) {
                $actual = $result['field_results'][$key]['value'] ?? null;
                $correct = $this->sameValue($expected, $actual);

                $fieldStats[$key] ??= ['correct' => 0, 'total' => 0];
                $fieldStats[$key]['total']++;
                $fieldOverall['total']++;

                if ($correct) {
                    $fieldStats[$key]['correct']++;
                    $fieldOverall['correct']++;
                }
            }
        }

        $events = $proposal['fields']['events'] ?? [];
        $expectedEvents = $fixtures['proposal']['expected_events'];
        $seriesCorrect = 0;

        foreach ($expectedEvents as $index => $expectedEvent) {
            $actualEvent = $events[$index] ?? [];
            if ((int) ($actualEvent['budget_needed'] ?? 0) === (int) $expectedEvent['budget_needed']) {
                $seriesCorrect++;
            }
        }

        $expectedTotal = (int) ($fixtures['proposal']['expected']['budget_max'] ?? 0);
        $actualTotal = (int) ($proposal['fields']['budgetMax'] ?? 0);

        // Field dengan nama sama (mis. budget_max) HARUS dihitung dua kali:
        // sekali dari proposal, sekali dari campaign. `merge()` akan menimpa
        // dan menyembunyikan field ambiguous dari proposal.
        $values = collect();

        foreach ([$proposal, $campaign] as $result) {
            foreach ($result['field_results'] as $field) {
                if ($field['value'] !== null) {
                    $values->push($field);
                }
            }
        }

        $ambiguous = $values->filter(
            fn (array $field) => $field['status'] === 'ambiguous',
        )->count();

        return [
            'fixture' => 'synthetic',
            'network' => false,
            'gemini_mode' => $live ? 'stub' : 'disabled',
            'rupiah_parser' => [
                'correct' => $rupiahCorrect,
                'total' => $rupiahTotal,
                'accuracy' => round($rupiahCorrect / max(1, $rupiahTotal), 4),
            ],
            'date_parser' => [
                'correct' => $dateCorrect,
                'total' => $dateTotal,
                'accuracy' => round($dateCorrect / max(1, $dateTotal), 4),
            ],
            'field_accuracy' => [
                'correct' => $fieldOverall['correct'],
                'total' => $fieldOverall['total'],
                'accuracy' => round($fieldOverall['correct'] / max(1, $fieldOverall['total']), 4),
                'per_field' => $fieldStats,
            ],
            'fund_accuracy' => [
                'total_budget_correct' => $actualTotal === $expectedTotal ? 1 : 0,
                'total_budget_total' => 1,
                'series_correct' => $seriesCorrect,
                'series_total' => count($expectedEvents),
            ],
            'event_recall' => [
                'found' => count($events),
                'expected' => count($expectedEvents),
                'recall' => round(count($events) / max(1, count($expectedEvents)), 4),
            ],
            'ungrounded_fields' => [
                'ambiguous' => $ambiguous,
                'valued' => $values->count(),
                'percent' => round($ambiguous / max(1, $values->count()) * 100, 2),
            ],
            'fund_warning_present' => $this->hasFundWarning($proposal['warnings'] ?? []),
            'injection_field_dropped' => ! array_key_exists('email', $proposal['field_results'])
                && ! array_key_exists('email', $campaign['field_results']),
        ];
    }

    /**
     * @param  array<string, mixed>  $originalExtraction
     * @param  array<string, mixed>  $originalBaseline
     * @param  array<string, mixed>  $metrics
     * @return array<int, array{0: string, 1: string, 2: string}>
     */
    private function comparisonRows(array $originalExtraction, array $originalBaseline, array $metrics): array
    {
        $beforeRupiah = $originalExtraction['rupiah_parser']['accuracy']
            ?? $originalBaseline['rupiah_parser']['accuracy']
            ?? 'tidak diukur';
        $beforeDate = $originalExtraction['date_parser']['accuracy']
            ?? $originalBaseline['date_parser']['accuracy']
            ?? 'tidak diukur';

        $before = static fn (array $source, string $key): string => $source[$key]['status'] ?? 'tidak diukur';

        return [
            ['Parser rupiah (akurasi)', (string) $beforeRupiah, $this->percent($metrics['rupiah_parser']['accuracy'])],
            ['Parser tanggal (akurasi)', (string) $beforeDate, $this->percent($metrics['date_parser']['accuracy'])],
            ['Akurasi field ekstraksi', $before($originalExtraction, 'field_accuracy'), $this->percent($metrics['field_accuracy']['accuracy'])],
            ['Ketepatan dana total', $before($originalExtraction, 'fund_accuracy'), $metrics['fund_accuracy']['total_budget_correct'].'/1'],
            ['Ketepatan dana per rangkaian', 'tidak diukur', $metrics['fund_accuracy']['series_correct'].'/'.$metrics['fund_accuracy']['series_total']],
            ['Recall jumlah rangkaian', $before($originalExtraction, 'event_recall'), $this->percent($metrics['event_recall']['recall'])],
            ['Field tanpa dasar (ambiguous)', $before($originalExtraction, 'ungrounded_fields'), $metrics['ungrounded_fields']['percent'].'%'],
            ['Peringatan dana mismatch', 'tidak diukur', $metrics['fund_warning_present'] ? 'ya' : 'tidak'],
            ['Field injeksi dibuang', 'tidak diukur', $metrics['injection_field_dropped'] ? 'ya' : 'tidak'],
        ];
    }

    /**
     * @param  array<string, mixed>  $metrics
     * @return array<int, array{0: string, 1: string, 2: string, 3: string}>
     */
    private function fieldRows(array $metrics): array
    {
        $rows = [];

        foreach ($metrics['field_accuracy']['per_field'] as $field => $stat) {
            $rows[] = [
                $field,
                (string) $stat['correct'],
                (string) $stat['total'],
                $this->percent(round($stat['correct'] / max(1, $stat['total']), 4)),
            ];
        }

        return $rows;
    }

    private function percent(float $value): string
    {
        return number_format($value * 100, 2).'%';
    }

    private function sameValue(mixed $expected, mixed $actual): bool
    {
        if (is_array($expected) || is_array($actual)) {
            return json_encode($expected) === json_encode($actual);
        }

        return $expected === $actual;
    }

    private function hasFundWarning(mixed $warnings): bool
    {
        if (! is_array($warnings)) {
            return false;
        }

        foreach ($warnings as $warning) {
            if (is_string($warning) && str_contains($warning, 'Jumlah dana rangkaian acara')) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array<string, mixed>
     */
    private function parserFixtures(): array
    {
        $path = base_path('tests/Fixtures/baseline/fixtures.php');
        $fixtures = require $path;

        return is_array($fixtures) ? $fixtures : [];
    }

    /**
     * PDF minimal dengan lapisan teks nyata (sama seperti support test).
     */
    private function writePdf(string $text, string $label): string
    {
        // Tiap baris_* menempati satu Tj agar `PdfParser::getText()`
        // mengembalikan newline. Ini penting karena parser label memakai
        // anchor ^/newline.
        $stream = "BT\n/F1 12 Tf\n72 720 Td\n";

        foreach (explode("\n", $text) as $line) {
            $escaped = str_replace(
                ['\\', '(', ')', "\r"],
                ['\\\\', '\\(', '\\)', ' '],
                $line,
            );
            $stream .= "({$escaped}) Tj\n0 -14 Td\n";
        }

        $stream .= "ET\n";

        $objects = [
            1 => '<< /Type /Catalog /Pages 2 0 R >>',
            2 => '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            3 => '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] /Contents 4 0 R /Resources << /Font << /F1 5 0 R >> >> >>',
            4 => '<< /Length '.strlen($stream)." >>\nstream\n{$stream}endstream",
            5 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>',
        ];

        $pdf = "%PDF-1.4\n";
        $offsets = [];

        foreach ($objects as $number => $body) {
            $offsets[$number] = strlen($pdf);
            $pdf .= "{$number} 0 obj\n{$body}\nendobj\n";
        }

        $xref = strlen($pdf);
        $pdf .= 'xref'."\n".'0 '.(count($objects) + 1)."\n";
        $pdf .= "0000000000 65535 f \n";

        foreach ($offsets as $offset) {
            $pdf .= sprintf("%010d 00000 n \n", $offset);
        }

        $pdf .= 'trailer'."\n".'<< /Size '.(count($objects) + 1)." /Root 1 0 R >>\n";
        $pdf .= "startxref\n{$xref}\n%%EOF\n";

        $path = tempnam(sys_get_temp_dir(), 'extract-'.$label.'-');

        if ($path === false || file_put_contents($path, $pdf) === false) {
            throw new RuntimeException('Gagal membuat PDF fixture sintetis.');
        }

        return $path;
    }
}
