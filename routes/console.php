<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

/*
 | Rekomendasi hybrid AI — precompute berkala.
 |
 | Perhitungan interval vs durasi batch:
 |   interval_detik = interval_minutes * 60
 |   batas_aman     = floor(interval_detik * 0.8 / timeout_seconds)
 |   limit          = min(limits.batch, batas_aman)
 |
 | Default: 10 menit = 600 detik, timeout 20 detik, batch 20 →
 | batas_aman floor(600 * 0.8 / 20) = 24, sehingga limit 20.
 | `withoutOverlapping` memakai batas kedaluwarsa 15 menit agar proses
 | yatim (mis. server restart) tidak memblokir jadwal selamanya.
 |
 | Tugas tetap terdaftar walau fitur mati; `when()` membuatnya no-op
 | sampai `AI_RECOMMENDATION_ENABLED=true` dan policy bukan `off`.
 */
$aiInterval = max(5, min(59, (int) config('recommendation_ai.schedule.interval_minutes', 10)));
$aiOverlap = max(5, (int) config('recommendation_ai.schedule.overlap_expires_minutes', 15));

Schedule::command('recommendations:precompute-ai')
    ->cron('*/'.$aiInterval.' * * * *')
    ->withoutOverlapping($aiOverlap)
    ->when(static fn (): bool => (bool) config('recommendation_ai.enabled', false))
    ->description('Precompute analisis relevansi AI (default mati)');

/*
 | Follow-up otomatis EO Premium ke perusahaan mitra selesai (KF-8.4).
 | Membutuhkan cron `php artisan schedule:run` aktif di server.
 */
Schedule::command('followups:send-auto')
    ->dailyAt('09:00')
    ->withoutOverlapping(60)
    ->description('Kirim follow-up otomatis in-app EO Premium (KF-8.4)');
