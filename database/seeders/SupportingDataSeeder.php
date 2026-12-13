<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Data contoh tabel pendukung: log tampilan, laporan event, follow-up,
 * notifikasi, bookmark, percobaan login, kode OTP, dan pemakaian AI.
 *
 * Relasi dicari berdasarkan email/judul data demo, bukan ID hardcoded.
 * Sebagian tabel ini murni catatan (append-only) sehingga isinya hanya
 * contoh untuk mengisi tampilan/statistik.
 */
class SupportingDataSeeder extends Seeder
{
    public function run(): void
    {
        $userIds = DB::table('users')
            ->whereIn('email', array_merge(UserSeeder::EO_EMAILS, UserSeeder::COMPANY_EMAILS))
            ->pluck('id', 'email')
            ->map(fn (int|string $id): int => (int) $id)
            ->all();

        $proposalIds = DB::table('proposal')
            ->where('data_origin', 'dummy')
            ->pluck('idProposal', 'title')
            ->map(fn (int|string $id): int => (int) $id)
            ->all();

        $campaignIds = DB::table('campaign')
            ->where('data_origin', 'dummy')
            ->pluck('idCampaign', 'title')
            ->map(fn (int|string $id): int => (int) $id)
            ->all();

        $trackingId = function (string $proposalTitle, string $companyEmail) use ($proposalIds, $userIds): ?int {
            $proposalId = $proposalIds[$proposalTitle] ?? null;
            $companyId = $userIds[$companyEmail] ?? null;

            if ($proposalId === null || $companyId === null) {
                return null;
            }

            $id = DB::table('trackingpipeline')
                ->where('idProposal', $proposalId)
                ->where('company_user_id', $companyId)
                ->value('idTracking');

            return $id !== null ? (int) $id : null;
        };

        $budi = $userIds[UserSeeder::EO_EMAILS[0]] ?? null;
        $rina = $userIds[UserSeeder::EO_EMAILS[1]] ?? null;
        $agus = $userIds[UserSeeder::EO_EMAILS[2]] ?? null;
        $siti = $userIds[UserSeeder::COMPANY_EMAILS[0]] ?? null;
        $dewi = $userIds[UserSeeder::COMPANY_EMAILS[1]] ?? null;
        $hendra = $userIds[UserSeeder::COMPANY_EMAILS[2]] ?? null;

        $festival = $proposalIds['Festival Musik Nusantara'] ?? null;
        $hackathon = $proposalIds['Hackathon AI Indonesia'] ?? null;
        $maraton = $proposalIds['Maraton Kepedulian Sosial'] ?? null;

        $campaignMusik = $campaignIds['Kampanye Produk Baru Maju Jaya'] ?? null;
        $campaignCsr = $campaignIds['Program CSR Literasi Digital'] ?? null;
        $campaignOlahraga = $campaignIds['Sponsorship Event Olahraga Elektronik'] ?? null;

        $trackingFirst = $trackingId('Festival Musik Nusantara', UserSeeder::COMPANY_EMAILS[0]);
        $trackingSecond = $trackingId('Hackathon AI Indonesia', UserSeeder::COMPANY_EMAILS[1]);
        $trackingThird = $trackingId('Maraton Kepedulian Sosial', UserSeeder::COMPANY_EMAILS[2]);

        // ---------- Log tampilan proposal & campaign ----------
        foreach ([
            [$festival, $siti, now()->subHours(5)],
            [$festival, $dewi, now()->subHours(3)],
            [$hackathon, $hendra, now()->subHours(2)],
        ] as [$proposalId, $viewerId, $viewedAt]) {
            if ($proposalId === null || $viewerId === null) {
                continue;
            }

            DB::table('proposalviewlogs')->updateOrInsert(
                ['idProposal' => $proposalId, 'idViewer' => $viewerId],
                ['viewedAt' => $viewedAt],
            );
        }

        if (Schema::hasTable('campaignviewlogs')) {
            foreach ([
                [$campaignMusik, $budi, now()->subHours(6)],
                [$campaignCsr, $rina, now()->subHours(4)],
                [$campaignOlahraga, $agus, now()->subHour()],
            ] as [$campaignId, $viewerId, $viewedAt]) {
                if ($campaignId === null || $viewerId === null) {
                    continue;
                }

                DB::table('campaignviewlogs')->updateOrInsert(
                    ['idCampaign' => $campaignId, 'idViewer' => $viewerId],
                    ['viewedAt' => $viewedAt],
                );
            }
        }

        // ---------- Laporan event & follow-up (milik pipeline 'deal') ----------
        if ($trackingThird !== null) {
            DB::table('event_reports')->updateOrInsert(
                ['idTracking' => $trackingThird],
                [
                    'decription' => 'Event berjalan lancar, target peserta terlampaui 15%.',
                    'goal_achieved' => 1,
                    'submittedAt' => now()->subDays(2),
                ],
            );
        }

        foreach ([$trackingFirst, $trackingSecond] as $index => $tracking) {
            if ($tracking === null) {
                continue;
            }

            DB::table('follow_up_logs')->updateOrInsert(
                ['idTracking' => $tracking],
                ['sentAt' => now()->subDays($index === 0 ? 3 : 1)],
            );
        }

        // ---------- Notifikasi (tabel legacy ERD) ----------
        if (Schema::hasTable('notification')) {
            foreach ([
                [$budi, 'match', 'Proposal Anda cocok dengan kampanye "Kampanye Produk Baru Maju Jaya".', $festival !== null ? '/dashboard/proposal/'.$festival : '/dashboard', now()->subHours(8), null],
                [$siti, 'offer', 'Ada penawaran balik untuk kolaborasi Festival Musik Nusantara.', $trackingFirst !== null ? '/dashboard/pipeline/'.$trackingFirst : '/dashboard', now()->subHours(6), now()->subHours(5)],
                [$agus, 'deal', 'Selamat! Kolaborasi Maraton Kepedulian Sosial telah mencapai tahap deal.', $trackingThird !== null ? '/dashboard/pipeline/'.$trackingThird : '/dashboard', now()->subDays(2), null],
            ] as [$userId, $type, $message, $link, $createdAt, $readAt]) {
                if ($userId === null) {
                    continue;
                }

                DB::table('notification')->updateOrInsert(
                    ['idUser' => $userId, 'type' => $type, 'message' => $message],
                    ['link' => $link, 'createdAt' => $createdAt, 'readAt' => $readAt],
                );
            }
        }

        // ---------- Bookmark (tabel legacy ERD) ----------
        if (Schema::hasTable('bookmark')) {
            foreach ([[$siti, $budi], [$dewi, $rina]] as [$userId, $savedUserId]) {
                if ($userId === null || $savedUserId === null) {
                    continue;
                }

                DB::table('bookmark')->updateOrInsert(
                    ['idUser' => $userId, 'saved_user_id' => $savedUserId],
                    [],
                );
            }
        }

        // ---------- Log percobaan login (audit keamanan) ----------
        foreach ([
            [$budi, UserSeeder::EO_EMAILS[0], 1, now()->subHours(4)],
            [null, UserSeeder::EO_EMAILS[0], 0, now()->subHours(4)],
            [$siti, UserSeeder::COMPANY_EMAILS[0], 1, now()->subHours(2)],
        ] as [$userId, $email, $success, $attemptedAt]) {
            DB::table('loginattemp')->updateOrInsert(
                ['email' => $email, 'succes' => $success],
                ['idUser' => $userId, 'ip_adrress' => '127.0.0.1', 'attemptedAt' => $attemptedAt],
            );
        }

        // ---------- Kode OTP ----------
        if ($budi !== null) {
            DB::table('otp_codes')->updateOrInsert(
                ['idUser' => $budi, 'purpose' => 'login'],
                [
                    'code_hash' => hash('sha256', '123456'),
                    'attemp' => 0,
                    'expiredAt' => now()->addMinutes(10),
                    'createdAt' => now(),
                ],
            );
        }

        // ---------- Pemakaian AI (tabel legacy ERD) ----------
        if (Schema::hasTable('usage_ai')) {
            foreach ([
                [$budi, 'extract_proposal', 3],
                [$siti, 'extract_campaign', 2],
            ] as [$userId, $type, $used]) {
                if ($userId === null) {
                    continue;
                }

                DB::table('usage_ai')->updateOrInsert(
                    ['idUser' => $userId, 'type' => $type, 'usage_date' => now()->toDateString()],
                    ['used' => $used],
                );
            }
        }
    }
}
