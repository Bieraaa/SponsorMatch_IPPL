<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Data contoh untuk alur bisnis inti: proposal → campaign → kecocokan →
 * pipeline → penawaran → transaksi pendukung.
 *
 * Semua baris diberi `data_origin=dummy`. Relasi dicari berdasarkan email
 * akun dan nama kategori/judul, BUKAN ID hardcoded, sehingga seeder aman
 * dijalankan pada database yang sudah berisi data nyata: baris nyata tidak
 * pernah ditimpa.
 *
 * Tanggal bersifat relatif terhadap waktu seed agar data contoh tidak
 * kedaluwarsa. Campaign contoh dibuat aktif dan proposal published selalu
 * memiliki `end_date` di masa depan.
 *
 * URUTAN PENTING (karena ada FOREIGN KEY):
 *   1. proposal & campaign   (butuh user + kategori)
 *   2. matches               (butuh proposal + campaign)
 *   3. trackingpipeline      (butuh proposal + campaign + user perusahaan)
 *   4. offer                 (butuh tracking)
 *   5. riviews               (butuh tracking + 2 user)
 *   6. subscription          (butuh user + subscriptionplans)
 *   7. transaksi             (butuh subscription)
 *   8. log & pendukung       (view logs, notifikasi, bookmark, dll.)
 */
class BusinessDataSeeder extends Seeder
{
    public function run(): void
    {
        $userIds = $this->userIds();
        $categoryIds = $this->categoryIds();

        // ---------- 1. PROPOSAL (dibuat Event Organizer) ----------
        $proposals = [
            [
                'owner' => UserSeeder::EO_EMAILS[0],
                'category' => 'Musik & Konser',
                'title' => 'Festival Musik Nusantara',
                'desctiption' => 'Festival musik tahunan yang menampilkan musisi lokal dan nasional selama dua hari.',
                'target_audience' => 'Remaja & dewasa muda 18-35 tahun, penggemar musik',
                'location' => 'Gelora Bung Karno, Jakarta',
                'needType' => 'Dana & produk',
                'budgetMin' => 50_000_000, 'budgetMax' => 150_000_000,
                'benefits' => 'Logo pada panggung utama, booth eksklusif, publikasi media sosial',
                'file_path' => 'proposals/festival-musik-nusantara.pdf',
                'status' => 'published',
                'start_date' => now()->addMonths(2)->toDateString(),
                'end_date' => now()->addMonths(2)->addDays(1)->toDateString(),
            ],
            [
                'owner' => UserSeeder::EO_EMAILS[1],
                'category' => 'Teknologi',
                'title' => 'Hackathon AI Indonesia',
                'desctiption' => 'Kompetisi 48 jam membangun solusi berbasis AI untuk masalah nyata di Indonesia.',
                'target_audience' => 'Mahasiswa, developer, startup early-stage',
                'location' => 'Gedung Innovation Center, Bandung',
                'needType' => 'Dana & mentor',
                'budgetMin' => 30_000_000, 'budgetMax' => 80_000_000,
                'benefits' => 'Mentoring session, rekrutmen talenta, logo pada materi acara',
                'file_path' => 'proposals/hackathon-ai-indonesia.pdf',
                'status' => 'published',
                'start_date' => now()->addMonths(3)->toDateString(),
                'end_date' => now()->addMonths(3)->addDays(2)->toDateString(),
            ],
            [
                'owner' => UserSeeder::EO_EMAILS[2],
                'category' => 'Olahraga',
                'title' => 'Maraton Kepedulian Sosial',
                'desctiption' => 'Maraton amal yang hasilnya disalurkan untuk program pendidikan anak kurang mampu.',
                'target_audience' => 'Pelari amatir, komunitas olahraga, keluarga',
                'location' => 'Lapangan Puputan, Denpasar',
                'needType' => 'Dana & logistik',
                'budgetMin' => 25_000_000, 'budgetMax' => 60_000_000,
                'benefits' => 'Jersey sponsor, media coverage, penghargaan CSR',
                'file_path' => 'proposals/maraton-kepedulian-sosial.pdf',
                'status' => 'published',
                'start_date' => now()->addMonth()->toDateString(),
                'end_date' => now()->addMonth()->toDateString(),
            ],
            [
                'owner' => UserSeeder::EO_EMAILS[2],
                'category' => 'Lingkungan',
                'title' => 'Gerakan Pantai Bersih Nusantara',
                'desctiption' => 'Aksi bersih pantai, edukasi pengurangan sampah plastik, dan lokakarya daur ulang bersama relawan lintas komunitas.',
                'target_audience' => 'Keluarga, relawan muda, komunitas peduli alam',
                'location' => 'Pantai Sanur, Denpasar',
                'needType' => 'Dana & perlengkapan relawan',
                'budgetMin' => 25_000_000, 'budgetMax' => 70_000_000,
                'benefits' => 'Logo di kaus relawan, dokumentasi dampak lingkungan, publikasi media sosial, penghargaan CSR',
                'file_path' => 'proposals/gerakan-pantai-bersih-nusantara.pdf',
                'status' => 'published',
                'start_date' => now()->addMonths(2)->addDays(10)->toDateString(),
                'end_date' => now()->addMonths(2)->addDays(11)->toDateString(),
            ],
            [
                'owner' => UserSeeder::EO_EMAILS[0],
                'category' => 'Seni & Budaya',
                'title' => 'Pameran Seni Digital',
                'desctiption' => 'Pameran karya seni digital dari seniman muda Indonesia.',
                'target_audience' => 'Kolektor seni, desainer, mahasiswa seni',
                'location' => 'Museum Nasional, Jakarta',
                'needType' => 'Dana',
                'budgetMin' => 15_000_000, 'budgetMax' => 40_000_000,
                'benefits' => 'Logo pada katalog, undangan VIP pembukaan',
                'file_path' => 'proposals/pameran-seni-digital.pdf',
                'status' => 'draft',
                'start_date' => now()->addMonths(4)->toDateString(),
                'end_date' => now()->addMonths(4)->addDays(3)->toDateString(),
            ],
        ];

        $proposalIds = [];
        foreach ($proposals as $proposal) {
            $ownerId = $userIds[$proposal['owner']] ?? null;
            $categoryId = $categoryIds[$proposal['category']] ?? null;

            if ($ownerId === null || $categoryId === null) {
                continue;
            }

            $values = [
                'idUser' => $ownerId,
                'idKategori' => $categoryId,
                'title' => $proposal['title'],
                'desctiption' => $proposal['desctiption'],
                'target_audience' => $proposal['target_audience'],
                'location' => $proposal['location'],
                'needType' => $proposal['needType'],
                'budgetMin' => $proposal['budgetMin'],
                'budgetMax' => $proposal['budgetMax'],
                'benefits' => $proposal['benefits'],
                'file_path' => $proposal['file_path'],
                'status' => $proposal['status'],
                'start_date' => $proposal['start_date'],
                'end_date' => $proposal['end_date'],
                'data_origin' => 'dummy',
                'createdAt' => now(),
                'updateAt' => now(),
            ];

            $proposalIds[$proposal['title']] = $this->upsertDemoRow(
                'proposal',
                $ownerId,
                $proposal['title'],
                $values,
                'idProposal',
            );
        }

        // ---------- 1b. CAMPAIGN (dibuat Perusahaan) ----------
        $campaigns = [
            [
                'owner' => UserSeeder::COMPANY_EMAILS[0],
                'category' => 'Musik & Konser',
                'title' => 'Kampanye Produk Baru Maju Jaya',
                'description' => 'Memperkenalkan lini produk minuman baru kepada pasar anak muda lewat event musik.',
                'target_audience' => 'Gen Z, penggemar musik',
                'budgetMin' => 40_000_000, 'budgetMax' => 120_000_000,
                'supportType' => 'Dana & sampling produk',
                'estimatedParticipant' => 15000,
            ],
            [
                'owner' => UserSeeder::COMPANY_EMAILS[1],
                'category' => 'Pendidikan',
                'title' => 'Program CSR Literasi Digital',
                'description' => 'Mendukung edukasi literasi digital untuk pelajar di daerah terpencil.',
                'target_audience' => 'Pelajar SMA, guru',
                'budgetMin' => 20_000_000, 'budgetMax' => 50_000_000,
                'supportType' => 'Dana & mentor',
                'estimatedParticipant' => 5000,
            ],
            [
                'owner' => UserSeeder::COMPANY_EMAILS[2],
                'category' => 'Olahraga',
                'title' => 'Sponsorship Event Olahraga Elektronik',
                'description' => 'Mempromosikan gadget terbaru lewat turnamen olahraga komunitas.',
                'target_audience' => 'Remaja, dewasa muda penggemar olahraga',
                'budgetMin' => 30_000_000, 'budgetMax' => 90_000_000,
                'supportType' => 'Produk & dana',
                'estimatedParticipant' => 8000,
            ],
            [
                'owner' => UserSeeder::COMPANY_EMAILS[3],
                'category' => 'Teknologi',
                'title' => 'Beasiswa Cloud dan AI Kampus',
                'description' => 'Memberikan kredit komputasi awan, bimbingan arsitektur AI, dan peluang rekrutmen bagi pengembang muda di kompetisi teknologi.',
                'target_audience' => 'Mahasiswa informatika, pengembang perangkat lunak, startup teknologi',
                'budgetMin' => 30_000_000, 'budgetMax' => 80_000_000,
                'supportType' => 'Dana, kredit cloud & mentor',
                'estimatedParticipant' => 4000,
            ],
            [
                'owner' => UserSeeder::COMPANY_EMAILS[4],
                'category' => 'Teknologi',
                'title' => 'Pameran Infrastruktur Industri Nasional',
                'description' => 'Memperkenalkan inovasi beton pracetak dan peralatan konstruksi berat bagi kontraktor serta pengembang kawasan industri B2B.',
                'target_audience' => 'Kontraktor B2B, insinyur sipil, pengambil keputusan proyek infrastruktur',
                'budgetMin' => 35_000_000, 'budgetMax' => 90_000_000,
                'supportType' => 'Dana & pameran material',
                'estimatedParticipant' => 2500,
            ],
            [
                'owner' => UserSeeder::COMPANY_EMAILS[5],
                'category' => 'Olahraga',
                'title' => 'Gerakan Hidup Bugar Keluarga',
                'description' => 'Mendukung kegiatan lari santai, edukasi nutrisi alami, dan kampanye kebugaran keluarga bersama komunitas lokal.',
                'target_audience' => 'Keluarga, pelari amatir, komunitas kebugaran',
                'budgetMin' => 20_000_000, 'budgetMax' => 65_000_000,
                'supportType' => 'Dana & produk nutrisi herbal',
                'estimatedParticipant' => 6000,
            ],
        ];

        $campaignIds = [];
        foreach ($campaigns as $campaign) {
            $ownerId = $userIds[$campaign['owner']] ?? null;
            $categoryId = $categoryIds[$campaign['category']] ?? null;

            if ($ownerId === null || $categoryId === null) {
                continue;
            }

            $values = [
                'idUser' => $ownerId,
                'idKategori' => $categoryId,
                'title' => $campaign['title'],
                'description' => $campaign['description'],
                'target_audience' => $campaign['target_audience'],
                'budgetMin' => $campaign['budgetMin'],
                'budgetMax' => $campaign['budgetMax'],
                'supportType' => $campaign['supportType'],
                'estimatedParticipant' => $campaign['estimatedParticipant'],
                'periodStart' => now()->subMonth()->toDateString(),
                'periodEnd' => now()->addMonths(2)->toDateString(),
                'file_path' => 'campaigns/'.str()->slug($campaign['title']).'.pdf',
                'status' => 'active',
                'data_origin' => 'dummy',
                'createdAt' => now(),
                'updateAt' => now(),
            ];

            $campaignIds[$campaign['title']] = $this->upsertDemoRow(
                'campaign',
                $ownerId,
                $campaign['title'],
                $values,
                'idCampaign',
            );
        }

        // ---------- 2. MATCHES (kecocokan proposal ↔ campaign) ----------
        $matches = [
            ['proposal' => 'Festival Musik Nusantara', 'campaign' => 'Kampanye Produk Baru Maju Jaya', 'company' => UserSeeder::COMPANY_EMAILS[0], 'score' => 92, 'reason' => 'Target audiens dan jenis event sangat sesuai dengan kampanye produk baru.'],
            ['proposal' => 'Hackathon AI Indonesia', 'campaign' => 'Program CSR Literasi Digital', 'company' => UserSeeder::COMPANY_EMAILS[1], 'score' => 85, 'reason' => 'Tema pendidikan teknologi sejalan dengan program CSR literasi digital.'],
            ['proposal' => 'Maraton Kepedulian Sosial', 'campaign' => 'Sponsorship Event Olahraga Elektronik', 'company' => UserSeeder::COMPANY_EMAILS[2], 'score' => 78, 'reason' => 'Event olahraga cocok dengan sponsorship gadget olahraga.'],
        ];

        foreach ($matches as $match) {
            $proposalId = $proposalIds[$match['proposal']] ?? null;
            $campaignId = $campaignIds[$match['campaign']] ?? null;
            $companyId = $userIds[$match['company']] ?? null;

            if ($proposalId === null || $campaignId === null || $companyId === null) {
                continue;
            }

            DB::table('matches')->updateOrInsert(
                [
                    'idProposal' => $proposalId,
                    'idCampaign' => $campaignId,
                    'company_user_id' => $companyId,
                    'direction' => 'eo_to_company',
                ],
                [
                    'score' => $match['score'],
                    'reason' => $match['reason'],
                    'input_hash' => hash('sha256', $proposalId.'-'.$campaignId),
                    'generateAt' => now(),
                    'notifiedAt' => now(),
                ],
            );
        }

        // ---------- 3. TRACKING PIPELINE ----------
        $trackings = [
            ['proposal' => 'Festival Musik Nusantara', 'company' => UserSeeder::COMPANY_EMAILS[0], 'campaign' => 'Kampanye Produk Baru Maju Jaya', 'stage' => 'negotiating', 'initiatedBy' => 'Event_Organizer'],
            ['proposal' => 'Hackathon AI Indonesia', 'company' => UserSeeder::COMPANY_EMAILS[1], 'campaign' => 'Program CSR Literasi Digital', 'stage' => 'viewed', 'initiatedBy' => 'Perusahaan'],
            ['proposal' => 'Maraton Kepedulian Sosial', 'company' => UserSeeder::COMPANY_EMAILS[2], 'campaign' => 'Sponsorship Event Olahraga Elektronik', 'stage' => 'done', 'initiatedBy' => 'Event_Organizer'],
            ['proposal' => 'Festival Musik Nusantara', 'company' => UserSeeder::COMPANY_EMAILS[1], 'campaign' => null, 'stage' => 'sent', 'initiatedBy' => 'Event_Organizer'],
        ];

        $trackingIds = [];
        foreach ($trackings as $tracking) {
            $proposalId = $proposalIds[$tracking['proposal']] ?? null;
            $companyId = $userIds[$tracking['company']] ?? null;
            $campaignId = $tracking['campaign'] !== null
                ? ($campaignIds[$tracking['campaign']] ?? null)
                : null;

            if ($proposalId === null || $companyId === null) {
                continue;
            }

            $values = [
                'idCampaign' => $campaignId,
                'stage' => $tracking['stage'],
                'initiatedBy' => $tracking['initiatedBy'],
                'agreementPath' => in_array($tracking['stage'], ['deal', 'done'], true)
                    ? 'agreements/deal-'.$proposalId.'.pdf'
                    : null,
                'createdAt' => now(),
                'updatedAt' => now(),
            ];

            DB::table('trackingpipeline')->updateOrInsert(
                ['idProposal' => $proposalId, 'company_user_id' => $companyId],
                $values,
            );

            $trackingIds[$tracking['proposal'].'|'.$tracking['company']] = (int) DB::table('trackingpipeline')
                ->where('idProposal', $proposalId)
                ->where('company_user_id', $companyId)
                ->value('idTracking');
        }

        // ---------- 4. OFFER (penawaran dalam pipeline) ----------
        $firstTracking = $trackingIds['Festival Musik Nusantara|'.UserSeeder::COMPANY_EMAILS[0]] ?? null;
        $thirdTracking = $trackingIds['Maraton Kepedulian Sosial|'.UserSeeder::COMPANY_EMAILS[2]] ?? null;
        $firstCompanyId = $userIds[UserSeeder::COMPANY_EMAILS[0]] ?? null;
        $firstOwnerId = $userIds[UserSeeder::EO_EMAILS[0]] ?? null;
        $thirdCompanyId = $userIds[UserSeeder::COMPANY_EMAILS[2]] ?? null;

        if ($firstTracking !== null && $firstCompanyId !== null && $firstOwnerId !== null) {
            DB::table('offer')->where('idTracking', $firstTracking)->delete();

            DB::table('offer')->insert([
                [
                    'idTracking' => $firstTracking, 'from_user_id' => $firstCompanyId, 'parent_offer_id' => null,
                    'support_type' => 'Dana', 'amount' => 75_000_000,
                    'description' => 'Penawaran dana sponsorship untuk panggung utama.',
                    'benefits' => 'Logo di panggung utama & 10 booth',
                    'status' => 'counter', 'rejectReason' => null,
                    'createdAt' => now(), 'updateAt' => now(),
                ],
                [
                    'idTracking' => $firstTracking, 'from_user_id' => $firstOwnerId, 'parent_offer_id' => null,
                    'support_type' => 'Dana', 'amount' => 90_000_000,
                    'description' => 'Penawaran balik dengan paket benefit tambahan.',
                    'benefits' => 'Logo panggung utama, booth, dan publikasi media sosial',
                    'status' => 'pending', 'rejectReason' => null,
                    'createdAt' => now(), 'updateAt' => now(),
                ],
            ]);

            $parentId = (int) DB::table('offer')->where('idTracking', $firstTracking)->orderBy('idOffer')->value('idOffer');
            DB::table('offer')->where('idTracking', $firstTracking)->where('from_user_id', $firstOwnerId)->update([
                'parent_offer_id' => $parentId,
            ]);
        }

        if ($thirdTracking !== null && $thirdCompanyId !== null) {
            DB::table('offer')->where('idTracking', $thirdTracking)->delete();
            DB::table('offer')->insert([
                'idTracking' => $thirdTracking, 'from_user_id' => $thirdCompanyId, 'parent_offer_id' => null,
                'support_type' => 'Produk & dana', 'amount' => 50_000_000,
                'description' => 'Sponsorship berupa produk gadget dan dana tunai.',
                'benefits' => 'Stand produk & jersey peserta',
                'status' => 'accepted', 'rejectReason' => null,
                'createdAt' => now(), 'updateAt' => now(),
            ]);
        }

        // ---------- 5. RIVIEWS (ulasan antar pihak) ----------
        $thirdOwnerId = $userIds[UserSeeder::EO_EMAILS[2]] ?? null;

        if ($thirdTracking !== null && $thirdOwnerId !== null && $thirdCompanyId !== null) {
            DB::table('riviews')->where('idTracking', $thirdTracking)->delete();
            DB::table('riviews')->insert([
                'idTracking' => $thirdTracking, 'from_user_id' => $thirdOwnerId, 'to_user_id' => $thirdCompanyId,
                'rating' => 5, 'comment' => 'Kerja sama sangat profesional, komunikasi lancar.',
                'createdAt' => now(), 'updateAt' => now(),
            ]);
        }

        if ($firstTracking !== null && $firstOwnerId !== null && $firstCompanyId !== null) {
            DB::table('riviews')->where('idTracking', $firstTracking)->delete();
            DB::table('riviews')->insert([
                'idTracking' => $firstTracking, 'from_user_id' => $firstOwnerId, 'to_user_id' => $firstCompanyId,
                'rating' => 4, 'comment' => 'Responsif, meski ada sedikit keterlambatan konfirmasi.',
                'createdAt' => now(), 'updateAt' => now(),
            ]);
        }

        // ---------- 6. SUBSCRIPTION PLANS & SUBSCRIPTION (tabel legacy ERD) ----------
        // Guarded `Schema::hasTable`: pada DB MySQL baru tanpa impor ERD, tabel
        // legacy ini tidak ada (aplikasi memakai `subscriptions` & `payments`).
        if (Schema::hasTable('subscriptionplans')) {
            $plans = [
                ['name' => 'Gratis', 'price' => 0, 'targetRole' => 'Event Organizer', 'durationDays' => 30, 'isActive' => 1],
                ['name' => 'Premium EO', 'price' => 149_000, 'targetRole' => 'Event Organizer', 'durationDays' => 30, 'isActive' => 1],
                ['name' => 'Gratis', 'price' => 0, 'targetRole' => 'Perusahaan', 'durationDays' => 30, 'isActive' => 1],
                ['name' => 'Premium Perusahaan', 'price' => 299_000, 'targetRole' => 'Perusahaan', 'durationDays' => 30, 'isActive' => 1],
            ];

            foreach ($plans as $plan) {
                DB::table('subscriptionplans')->updateOrInsert(
                    ['name' => $plan['name'], 'targetRole' => $plan['targetRole']],
                    $plan,
                );
            }

            $premiumCompanyPlanId = (int) DB::table('subscriptionplans')
                ->where('name', 'Premium Perusahaan')
                ->where('targetRole', 'Perusahaan')
                ->value('idSubsPlans');

            $secondCompanyId = $userIds[UserSeeder::COMPANY_EMAILS[1]] ?? null;

            if (Schema::hasTable('subscription')) {
                if ($secondCompanyId !== null && $premiumCompanyPlanId > 0) {
                    DB::table('subscription')->updateOrInsert(
                        ['idUser' => $secondCompanyId, 'idSubsPlans' => $premiumCompanyPlanId],
                        [
                            'starts' => now()->subDays(10), 'ends' => now()->addDays(20),
                            'status' => 'active', 'createdAt' => now(), 'updateAt' => now(),
                        ],
                    );
                }

                if ($thirdCompanyId !== null && $premiumCompanyPlanId > 0) {
                    DB::table('subscription')->updateOrInsert(
                        ['idUser' => $thirdCompanyId, 'idSubsPlans' => $premiumCompanyPlanId],
                        [
                            'starts' => now()->subDays(40), 'ends' => now()->subDays(10),
                            'status' => 'expired', 'createdAt' => now(), 'updateAt' => now(),
                        ],
                    );
                }

                // ---------- 7. TRANSAKSI (pembayaran langganan legacy) ----------
                if (Schema::hasTable('transaksi')) {
                    $subscriptionRows = DB::table('subscription')
                        ->whereIn('idUser', array_filter([$secondCompanyId, $thirdCompanyId]))
                        ->orderBy('idSubscription')
                        ->get();

                    foreach ($subscriptionRows as $index => $subscription) {
                        DB::table('transaksi')->updateOrInsert(
                            ['idOrder' => 'ORD-SUB-'.str_pad((string) ($index + 1), 4, '0', STR_PAD_LEFT)],
                            [
                                'idSubscription' => $subscription->idSubscription,
                                'provider' => 'midtrans',
                                'provider_ref' => 'MID-SUB-'.str_pad((string) ($index + 1), 4, '0', STR_PAD_LEFT),
                                'amount' => 299_000,
                                'status' => $subscription->status === 'active' ? 'paid' : 'expired',
                                'paidAt' => now()->subDays($subscription->status === 'active' ? 10 : 40),
                                'createdAt' => now(),
                                'updateAt' => now(),
                            ],
                        );
                    }
                }
            }
        }
    }

    /**
     * @return array<string, int>
     */
    private function userIds(): array
    {
        return DB::table('users')
            ->whereIn('email', array_merge(UserSeeder::EO_EMAILS, UserSeeder::COMPANY_EMAILS))
            ->pluck('id', 'email')
            ->map(fn (int|string $id): int => (int) $id)
            ->all();
    }

    /**
     * @return array<string, int>
     */
    private function categoryIds(): array
    {
        return DB::table('kategori')
            ->pluck('idKategori', 'name')
            ->map(fn (int|string $id): int => (int) $id)
            ->all();
    }

    /**
     * Perbarui baris demo yang sudah ada (dicocokkan dengan judul + pemilik),
     * atau buat baru. Baris nyata tidak pernah disentuh.
     *
     * @param  array<string, mixed>  $values
     */
    private function upsertDemoRow(string $table, int $ownerId, string $title, array $values, string $primaryKey): int
    {
        $query = DB::table($table)
            ->where('idUser', $ownerId)
            ->where('title', $title)
            ->where('data_origin', 'dummy');

        $existingId = $query->value($primaryKey);

        if ($existingId !== null) {
            DB::table($table)->where($primaryKey, $existingId)->update($values);

            return (int) $existingId;
        }

        return (int) DB::table($table)->insertGetId($values, $primaryKey);
    }
}
