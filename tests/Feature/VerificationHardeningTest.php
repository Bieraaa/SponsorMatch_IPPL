<?php

namespace Tests\Feature;

use App\Actions\Fortify\CreateNewUser;
use App\Enums\AccountStatus;
use App\Enums\UserRole;
use App\Enums\VerificationStatus;
use App\Models\AccountSanction;
use App\Models\IdentityNumber;
use App\Models\User;
use App\Models\VerificationDocument;
use App\Models\VerificationSubmission;
use App\Services\VerificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class VerificationHardeningTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Config::set('verification.identity_hash_key', 'test-identity-key');
        Storage::fake('local');
    }

    private function makeUser(UserRole $role = UserRole::Perusahaan, array $attrs = []): User
    {
        $user = User::factory()->create(array_merge([
            'role' => $role,
            'verification_status' => VerificationStatus::Unsubmitted,
            'account_status' => AccountStatus::Active,
            'isActive' => true,
        ], $attrs));

        if ($role === UserRole::EventOrganizer) {
            $user->eoProfile()->create([
                'idUser' => $user->id,
                'eo_name' => 'EO Test',
                'eo_type' => 'badan_usaha',
                'business_form' => 'PT',
                'is_authorized_representative' => true,
            ]);
        } elseif ($role === UserRole::Perusahaan) {
            $user->companyProfile()->create([
                'idUser' => $user->id,
                'companyName' => 'PT Test',
                'is_authorized_representative' => true,
            ]);
        }

        return $user;
    }

    private function validPdf(string $name = 'doc.pdf'): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, "%PDF-1.4\n1 0 obj\n<<>>\nendobj\ntrailer\n<<>>\n%%EOF");
    }

    private function submitCompany(User $user, array $overrides = []): VerificationSubmission
    {
        /** @var VerificationService $svc */
        $svc = app(VerificationService::class);

        $numbers = array_merge([
            'nik' => $overrides['nik'] ?? '3171234567890001',
            'nib' => $overrides['nib'] ?? '1234567890',
            'npwp' => $overrides['npwp'] ?? '12.345.678.9-012.345',
        ], $overrides['numbers'] ?? []);
        $documents = array_merge([
            'ktp' => $this->validPdf('ktp.pdf'),
            'nib_document' => $this->validPdf('nib.pdf'),
            'npwp_document' => $this->validPdf('npwp.pdf'),
        ], $overrides['documents'] ?? []);

        return $svc->submit($user, $documents, $numbers, $overrides['text_fields'] ?? [], $overrides['type'] ?? VerificationSubmission::TYPE_INITIAL, $overrides['proposed_identity'] ?? []);
    }

    public function test_item2_non_admin_ditolak_pada_semua_route_admin_verifications(): void
    {
        $user = $this->makeUser(UserRole::EventOrganizer, ['verification_status' => VerificationStatus::Verified]);
        $admin = $this->makeUser(UserRole::Admin, ['verification_status' => VerificationStatus::Verified]);
        $submission = $this->submitCompany($this->makeUser());

        $this->actingAs($user)->get(route('admin.verifications.index'))->assertForbidden();
        $this->actingAs($user)->get(route('admin.verifications.show', $submission))->assertForbidden();
        $this->actingAs($user)->post(route('admin.verifications.review', $submission), ['decision' => 'approve'])->assertForbidden();
        $doc = $submission->documents->first();
        $this->actingAs($user)->get(route('admin.verifications.documents.show', [$submission, $doc]))->assertForbidden();
        $this->actingAs($user)->post(route('admin.verifications.reveal-number', $submission), ['type' => 'nib'])->assertForbidden();

        $this->actingAs($admin)->get(route('admin.verifications.index'))->assertOk();
    }

    public function test_item2_8_unduh_dokumen_hanya_pemilik_admin_dan_header_keamanan(): void
    {
        $owner = $this->makeUser();
        $other = $this->makeUser(UserRole::Perusahaan);
        $admin = $this->makeUser(UserRole::Admin, ['verification_status' => VerificationStatus::Verified]);
        $submission = $this->submitCompany($owner);
        $doc = $submission->documents->first();

        $this->actingAs($other)->get(route('verification.documents.show', [$submission, $doc]))->assertForbidden();

        $ownerResp = $this->actingAs($owner)->get(route('verification.documents.show', [$submission, $doc]));
        $ownerResp->assertOk();
        $this->assertStringContainsString('no-store', (string) $ownerResp->headers->get('Cache-Control'));
        $ownerResp->assertHeader('X-Content-Type-Options', 'nosniff');

        $adminResp = $this->actingAs($admin)->get(route('admin.verifications.documents.show', [$submission, $doc]));
        $adminResp->assertOk();
        $this->assertStringContainsString('no-store', (string) $adminResp->headers->get('Cache-Control'));
        $adminResp->assertHeader('X-Content-Type-Options', 'nosniff');
    }

    public function test_item2_8_berkas_palsu_ditolak_dan_nama_file_uuid(): void
    {
        $user = $this->makeUser();
        $fake = UploadedFile::fake()->createWithContent('palsu.pdf', 'ini bukan pdf');

        try {
            $this->submitCompany($user, ['documents' => ['nib_document' => $fake, 'npwp_document' => $this->validPdf()]]);
            $this->fail('should have thrown');
        } catch (ValidationException $e) {
            $this->assertNotEmpty($e->errors());
        }

        $user2 = $this->makeUser();
        $submission = $this->submitCompany($user2);
        $doc = $submission->documents->first();
        $this->assertMatchesRegularExpression('/[0-9a-f\-]{36}\.pdf$/', $doc->file_path);
        $this->assertTrue(Storage::disk('local')->exists($doc->file_path));
        $this->assertStringStartsWith('verification-documents/', $doc->file_path);
    }

    public function test_item2_unggah_ulang_membuat_versi_baru_dan_versi_lama_tetap_ada(): void
    {
        $user = $this->makeUser();
        $s1 = $this->submitCompany($user);
        $doc1 = $s1->documents->first();
        $s1->forceFill(['status' => VerificationSubmission::STATUS_REVISION])->save();
        $user->forceFill(['verification_status' => VerificationStatus::Revision])->save();

        $s2 = app(VerificationService::class)->submit($user, [
            'ktp' => $this->validPdf('ktp2.pdf'),
            'nib_document' => $this->validPdf('nib2.pdf'),
            'npwp_document' => $this->validPdf('npwp2.pdf'),
        ], ['nik' => '3171234567890001', 'nib' => '1234567890', 'npwp' => '12.345.678.9-012.345'], [], VerificationSubmission::TYPE_INITIAL);

        $this->assertGreaterThan(0, VerificationDocument::query()->where('verification_submission_id', $s1->id)->count());
        $this->assertGreaterThan(0, VerificationDocument::query()->where('verification_submission_id', $s2->id)->count());
        $this->assertGreaterThan($s1->version, $s2->version);
        $this->assertTrue(Storage::disk('local')->exists($doc1->file_path));
    }

    public function test_item2_setujui_ditolak_bila_dokumen_wajib_belum_approved_alasan_wajib_dan_ajukan_ditolak_bila_tidak_lengkap(): void
    {
        $admin = $this->makeUser(UserRole::Admin, ['verification_status' => VerificationStatus::Verified]);
        $user = $this->makeUser();
        $submission = $this->submitCompany($user);

        try {
            app(VerificationService::class)->review($admin, $submission, 'approve', null, []);
            $this->fail();
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('decision', $e->errors());
        }
        try {
            app(VerificationService::class)->review($admin, $submission->fresh(), 'revision', null, []);
            $this->fail();
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('note', $e->errors());
        }
        try {
            app(VerificationService::class)->review($admin, $submission->fresh(), 'reject', '', []);
            $this->fail();
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('note', $e->errors());
        }

        $user2 = $this->makeUser();
        try {
            app(VerificationService::class)->submit($user2, [
                'nib_document' => $this->validPdf('nib.pdf'),
            ], ['nib' => '1234567890', 'npwp' => '12.345.678.9-012.345']);
            $this->fail();
        } catch (ValidationException $e) {
            $this->assertNotEmpty($e->errors());
        }
    }

    public function test_item2_tunggu_7_hari_batas_3_penolakan_dan_reopen_penolakan_final(): void
    {
        Config::set('verification.rejected_wait_days', 7);
        Config::set('verification.max_rejections', 3);
        $user = $this->makeUser();
        $admin = $this->makeUser(UserRole::Admin, ['verification_status' => VerificationStatus::Verified]);

        for ($i = 0; $i < 3; $i++) {
            $submission = $this->submitCompany($user, ['nib' => '1234567890', 'npwp' => '12.345.678.9-012.345']);
            app(VerificationService::class)->review($admin, $submission, 'reject', 'alasan', []);
            $user->refresh();
            $this->assertSame(VerificationStatus::Rejected, $user->verification_status);
            $submission->fresh()->forceFill(['reviewed_at' => now()->subDays(8)])->save();
        }

        $user->refresh();
        try {
            $this->submitCompany($user, ['nib' => '1234567890', 'npwp' => '12.345.678.9-012.345']);
            $this->fail('should be blocked by max rejections');
        } catch (ValidationException $e) {
            $this->assertNotEmpty($e->errors());
        }

        $last = VerificationSubmission::query()->where('user_id', $user->id)->orderByDesc('id')->first();
        $this->actingAs($admin)->post(route('admin.verifications.review', $last), [
            'decision' => 'reopen',
            'note' => 'dibuka kembali',
        ])->assertRedirect();
        $this->assertSame(VerificationStatus::Pending, $user->fresh()->verification_status);
    }

    public function test_item2_penanda_banned_hanya_admin_aktif_dan_akses_admin_tercatat_log(): void
    {
        $admin = $this->makeUser(UserRole::Admin, ['verification_status' => VerificationStatus::Verified]);
        $banned = $this->makeUser(UserRole::Perusahaan);
        $banned->identityNumbers()->create([
            'type' => 'nib', 'number_encrypted' => '9999999999', 'number_hash' => IdentityNumber::hashFor('9999999999'),
        ]);
        AccountSanction::create([
            'user_id' => $banned->id, 'type' => 'ban', 'reason_public' => 'test', 'internal_note' => null,
            'starts_at' => now()->subDay(), 'ends_at' => null, 'lifted_at' => null, 'imposed_by' => $admin->id, 'source' => 'admin',
        ]);

        $user = $this->makeUser();
        $user->identityNumbers()->create([
            'type' => 'nib', 'number_encrypted' => '9999999999', 'number_hash' => IdentityNumber::hashFor('9999999999'),
        ]);
        $submission = VerificationSubmission::create([
            'user_id' => $user->id, 'type' => 'initial', 'status' => 'pending', 'version' => 1, 'submitted_at' => now(), 'payload' => [],
        ]);
        $doc = VerificationDocument::create([
            'verification_submission_id' => $submission->id, 'document_type' => 'nib_document', 'file_path' => 'verification-documents/x.pdf',
            'original_name' => 'x.pdf', 'mime_type' => 'application/pdf', 'file_size' => 10, 'version' => 1, 'review_status' => 'pending',
        ]);
        Storage::disk('local')->put('verification-documents/x.pdf', '%PDF-1.4 test');

        $resp = $this->actingAs($admin)->get(route('admin.verifications.show', $submission));
        $resp->assertOk();
        $resp->assertInertia(fn ($page) => $page->where('identity_flags.nib.banned_match', true));

        $this->actingAs($admin)->post(route('admin.verifications.reveal-number', $submission), ['type' => 'nib'])->assertOk();
        $this->actingAs($admin)->get(route('admin.verifications.documents.show', [$submission, $doc]))->assertOk();

        $this->assertTrue(DB::table('admin_activity_logs')->where('action', 'reveal_number')->exists());
        $this->assertTrue(DB::table('admin_activity_logs')->where('action', 'view_document')->exists());
    }

    public function test_item3_change_flow_rules(): void
    {
        $admin = $this->makeUser(UserRole::Admin, ['verification_status' => VerificationStatus::Verified]);

        $unsubmitted = $this->makeUser(UserRole::Perusahaan, ['verification_status' => VerificationStatus::Unsubmitted]);
        try {
            app(VerificationService::class)->submit($unsubmitted, [
                'ktp' => $this->validPdf(), 'nib_document' => $this->validPdf(), 'npwp_document' => $this->validPdf(),
            ], ['nik' => '3171111111111111', 'nib' => '111', 'npwp' => '222'], [], VerificationSubmission::TYPE_CHANGE);
            $this->fail();
        } catch (ValidationException $e) {
            $this->assertNotEmpty($e->errors());
        }

        $verified = $this->makeUser(UserRole::Perusahaan, ['verification_status' => VerificationStatus::Verified]);
        $verified->identityNumbers()->create(['type' => 'nib', 'number_encrypted' => 'OLDNIB', 'number_hash' => IdentityNumber::hashFor('OLDNIB'), 'verified_at' => now()]);
        $verified->identityNumbers()->create(['type' => 'npwp', 'number_encrypted' => 'OLDNPWP', 'number_hash' => IdentityNumber::hashFor('OLDNPWP'), 'verified_at' => now()]);

        $change = app(VerificationService::class)->submit($verified, [
            'ktp' => $this->validPdf('ktp2.pdf'), 'nib_document' => $this->validPdf('nib2.pdf'), 'npwp_document' => $this->validPdf('npwp2.pdf'),
        ], ['nik' => '3171234567890001', 'nib' => 'NEWNIB', 'npwp' => 'NEWNPWP'], [], VerificationSubmission::TYPE_CHANGE);

        $this->assertSame(VerificationStatus::Verified, $verified->fresh()->verification_status);
        $this->assertSame('OLDNIB', $verified->fresh()->identityNumbers()->where('type', 'nib')->first()->number_encrypted);

        try {
            app(VerificationService::class)->submit($verified->fresh(), [
                'ktp' => $this->validPdf(), 'nib_document' => $this->validPdf(), 'npwp_document' => $this->validPdf(),
            ], ['nik' => '3171234567890001', 'nib' => 'NEWNIB2', 'npwp' => 'NEWNPWP2'], [], VerificationSubmission::TYPE_CHANGE);
            $this->fail('should block second active change');
        } catch (ValidationException $e) {
            $this->assertNotEmpty($e->errors());
        }

        $docStatuses = [];
        foreach ($change->documents as $d) {
            $docStatuses[$d->id] = VerificationDocument::STATUS_REVISION;
        }
        app(VerificationService::class)->review($admin, $change->fresh(), 'revision', 'perbaiki', $docStatuses);
        $this->assertSame(VerificationStatus::Verified, $verified->fresh()->verification_status);
        $this->assertSame('OLDNIB', $verified->fresh()->identityNumbers()->where('type', 'nib')->first()->number_encrypted);

        app(VerificationService::class)->review($admin, $change->fresh(), 'reject', 'ditolak', $docStatuses);
        $this->assertSame(VerificationStatus::Verified, $verified->fresh()->verification_status);
        $this->assertSame('OLDNIB', $verified->fresh()->identityNumbers()->where('type', 'nib')->first()->number_encrypted);
    }

    public function test_item3_change_approved_applies_identity_numbers_and_syncs_company_profile(): void
    {
        $admin = $this->makeUser(UserRole::Admin, ['verification_status' => VerificationStatus::Verified]);
        $verified = $this->makeUser(UserRole::Perusahaan, ['verification_status' => VerificationStatus::Verified]);
        $verified->identityNumbers()->create(['type' => 'nib', 'number_encrypted' => 'OLDNIB', 'number_hash' => IdentityNumber::hashFor('OLDNIB'), 'verified_at' => now()]);
        $verified->identityNumbers()->create(['type' => 'npwp', 'number_encrypted' => 'OLDNPWP', 'number_hash' => IdentityNumber::hashFor('OLDNPWP'), 'verified_at' => now()]);

        $change = app(VerificationService::class)->submit($verified, [
            'ktp' => $this->validPdf(), 'nib_document' => $this->validPdf(), 'npwp_document' => $this->validPdf(),
        ], ['nik' => '3171234567890001', 'nib' => 'NEWNIB', 'npwp' => 'NEWNPWP'], [], VerificationSubmission::TYPE_CHANGE);

        $docStatuses = [];
        foreach ($change->documents as $d) {
            $docStatuses[$d->id] = VerificationDocument::STATUS_APPROVED;
        }
        app(VerificationService::class)->review($admin, $change->fresh(), 'approve', null, $docStatuses);

        $verified->refresh();
        $this->assertSame(VerificationStatus::Verified, $verified->verification_status);
        $this->assertSame('NEWNIB', $verified->identityNumbers()->where('type', 'nib')->first()->number_encrypted);
        $this->assertSame('NEWNIB', $verified->companyProfile->fresh()->nib);
    }

    public function test_item4_non_banned_duplicate_rejected_neutral_banned_match_forwarded_to_admin(): void
    {
        $existing = $this->makeUser(UserRole::Perusahaan);
        $existing->identityNumbers()->create(['type' => 'nib', 'number_encrypted' => 'SAME', 'number_hash' => IdentityNumber::hashFor('SAME')]);

        $user = $this->makeUser(UserRole::Perusahaan);
        try {
            $this->submitCompany($user, ['nib' => 'SAME', 'npwp' => 'DIFF']);
            $this->fail('should have thrown');
        } catch (ValidationException $e) {
            $msg = strtolower(implode(' ', $e->errors()['numbers.nib'] ?? $e->errors()['nib'] ?? []));
            $this->assertStringContainsString('tidak dapat digunakan', $msg);
            $this->assertStringNotContainsString('banned', $msg);
            $this->assertStringNotContainsString('ban', $msg);
        }

        $admin = $this->makeUser(UserRole::Admin, ['verification_status' => VerificationStatus::Verified]);
        $banned = $this->makeUser(UserRole::Perusahaan);
        $banned->identityNumbers()->create(['type' => 'npwp', 'number_encrypted' => 'BANNEDNPWP', 'number_hash' => IdentityNumber::hashFor('BANNEDNPWP')]);
        AccountSanction::create([
            'user_id' => $banned->id, 'type' => 'ban', 'reason_public' => 'internal', 'internal_note' => null,
            'starts_at' => now()->subDay(), 'ends_at' => null, 'lifted_at' => null, 'imposed_by' => $admin->id, 'source' => 'admin',
        ]);
        $banned->forceFill(['account_status' => AccountStatus::Banned, 'isActive' => false])->save();

        $user2 = $this->makeUser(UserRole::Perusahaan);
        $submission = $this->submitCompany($user2, ['nib' => 'UNIQUE', 'npwp' => 'BANNEDNPWP']);
        $this->assertInstanceOf(VerificationSubmission::class, $submission);

        $resp = $this->actingAs($admin)->get(route('admin.verifications.show', $submission));
        $resp->assertInertia(fn ($page) => $page->where('identity_flags.npwp.banned_match', true));
    }

    public function test_item5_identity_hash_fails_clearly_outside_testing_when_key_missing(): void
    {
        Config::set('verification.identity_hash_key', '');
        $hash = IdentityNumber::hashFor('123');
        $this->assertNotEmpty($hash);

        $app = app();
        $orig = $app['env'];
        $app['env'] = 'production';
        try {
            IdentityNumber::hashFor('123');
            $this->fail('should throw');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('IDENTITY_HASH_KEY', $e->getMessage());
        } finally {
            $app['env'] = $orig;
        }
    }

    public function test_item6_admin_decision_recorded_in_verification_histories_and_shown(): void
    {
        $admin = $this->makeUser(UserRole::Admin, ['verification_status' => VerificationStatus::Verified]);
        $user = $this->makeUser();
        $submission = $this->submitCompany($user);
        $docStatuses = [];
        foreach ($submission->documents as $d) {
            $docStatuses[$d->id] = VerificationDocument::STATUS_APPROVED;
        }
        app(VerificationService::class)->review($admin, $submission, 'approve', 'ok', $docStatuses);

        $this->assertTrue(DB::table('verification_histories')->where('user_id', $user->id)->where('to_status', 'verified')->exists());

        $resp = $this->actingAs($admin)->get(route('admin.verifications.show', $submission->fresh()));
        $resp->assertOk();
        $resp->assertInertia(fn ($page) => $page->has('histories')->where('histories.0.to_status', 'verified'));
    }

    public function test_item8_internal_path_not_exposed_in_inertia_json(): void
    {
        $user = $this->makeUser();
        $submission = $this->submitCompany($user);

        $resp = $this->actingAs($user)->get(route('verification.pending'));
        $resp->assertOk();
        $content = $resp->getContent();
        $this->assertStringNotContainsString('verification-documents/', $content);
        $this->assertStringNotContainsString('file_path', $content);

        $admin = $this->makeUser(UserRole::Admin, ['verification_status' => VerificationStatus::Verified]);
        $adminResp = $this->actingAs($admin)->get(route('admin.verifications.show', $submission));
        $adminResp->assertOk();
        $this->assertStringNotContainsString('file_path', $adminResp->getContent());
    }

    public function test_item4_registration_rejects_duplicate_non_banned_identity_with_neutral_message(): void
    {
        $existing = $this->makeUser(UserRole::Perusahaan);
        $existing->identityNumbers()->create(['type' => 'nib', 'number_encrypted' => '12345678', 'number_hash' => IdentityNumber::hashFor('12345678')]);

        $action = app(CreateNewUser::class);
        try {
            $action->create([
                'name' => 'Test', 'email' => 'new@example.com', 'password' => 'Password123!', 'password_confirmation' => 'Password123!',
                'role' => 'sponsor', 'jabatan' => 'Owner', 'nomor_telepon' => '081234567890',
                'nama_perusahaan' => 'PT Baru', 'npwp' => '11.111.111.1-111.111', 'nib' => '12345678',
            ]);
            $this->fail('should have thrown');
        } catch (ValidationException $e) {
            $flat = strtolower(implode(' ', array_merge(...array_values($e->errors()))));
            $this->assertStringContainsString('tidak dapat digunakan', $flat);
        }
    }
}
