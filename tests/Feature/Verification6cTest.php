<?php

namespace Tests\Feature;

use App\Enums\AccountStatus;
use App\Enums\UserRole;
use App\Enums\VerificationStatus;
use App\Models\AccountSanction;
use App\Models\IdentityNumber;
use App\Models\User;
use App\Models\VerificationDocument;
use App\Models\VerificationSubmission;
use App\Notifications\VerificationResultNotification;
use App\Services\AccountStatusService;
use App\Services\VerificationService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class Verification6cTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Config::set('verification.identity_hash_key', 'test-identity-key');
        Storage::fake('local');
    }

    private function makeUser(UserRole $role = UserRole::Perusahaan, array $attrs = [], array $profile = []): User
    {
        $user = User::factory()->create(array_merge([
            'role' => $role,
            'verification_status' => VerificationStatus::Unsubmitted,
            'account_status' => AccountStatus::Active,
            'isActive' => true,
        ], $attrs));

        if ($role === UserRole::EventOrganizer) {
            $user->eoProfile()->create(array_merge([
                'idUser' => $user->id,
                'eo_name' => 'EO Test',
                'eo_type' => 'individu',
                'is_authorized_representative' => true,
            ], $profile));
        } elseif ($role === UserRole::Perusahaan) {
            $user->companyProfile()->create(array_merge([
                'idUser' => $user->id,
                'companyName' => 'PT Test',
                'is_authorized_representative' => true,
            ], $profile));
        }

        return $user;
    }

    private function pdf(string $name = 'doc.pdf'): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, "%PDF-1.4\n1 0 obj\n<<>>\nendobj\ntrailer\n<<>>\n%%EOF");
    }

    private function svc(): VerificationService
    {
        return app(VerificationService::class);
    }

    public function test_item1_company_matrix_and_conditional_rules(): void
    {
        $company = $this->makeUser(UserRole::Perusahaan, [], ['business_form' => 'pt', 'is_authorized_representative' => true]);
        $reqs = collect($this->svc()->documentRequirements($company));
        $this->assertTrue($reqs->firstWhere('type', 'ktp')['required']);
        $this->assertTrue($reqs->firstWhere('type', 'nib_document')['required']);
        $this->assertTrue($reqs->firstWhere('type', 'npwp_document')['required']);
        $this->assertTrue($reqs->firstWhere('type', 'legalitas')['required']); // pt
        $this->assertFalse($reqs->firstWhere('type', 'surat_kuasa')['required']); // is_auth true
        $nums = $this->svc()->matrixFor($company)['numbers'];
        $this->assertEqualsCanonicalizing(['nik', 'nib', 'npwp'], $nums);

        $ud = $this->makeUser(UserRole::Perusahaan, [], ['business_form' => 'ud', 'is_authorized_representative' => null]);
        $reqsUd = collect($this->svc()->documentRequirements($ud));
        $this->assertFalse($reqsUd->firstWhere('type', 'legalitas')['required']); // ud optional
        $this->assertTrue($reqsUd->firstWhere('type', 'surat_kuasa')['required']); // null treated as false

        $eoBu = $this->makeUser(UserRole::EventOrganizer, [], ['eo_type' => 'badan_usaha', 'business_form' => 'cv', 'is_authorized_representative' => false]);
        $reqsEo = collect($this->svc()->documentRequirements($eoBu));
        $this->assertTrue($reqsEo->firstWhere('type', 'legalitas')['required']); // cv
        $this->assertTrue($reqsEo->firstWhere('type', 'surat_kuasa')['required']); // false

        $eoBuYayasan = $this->makeUser(UserRole::EventOrganizer, [], ['eo_type' => 'badan_usaha', 'business_form' => 'yayasan', 'is_authorized_representative' => true]);
        $this->assertTrue(collect($this->svc()->documentRequirements($eoBuYayasan))->firstWhere('type', 'legalitas')['required']);

        $eoBuUd = $this->makeUser(UserRole::EventOrganizer, [], ['eo_type' => 'badan_usaha', 'business_form' => 'ud', 'is_authorized_representative' => true]);
        $this->assertFalse(collect($this->svc()->documentRequirements($eoBuUd))->firstWhere('type', 'legalitas')['required']);
    }

    public function test_item2_change_applies_all_locked_identity_fields_on_approve(): void
    {
        $admin = $this->makeUser(UserRole::Admin, ['verification_status' => VerificationStatus::Verified]);
        $user = $this->makeUser(UserRole::Perusahaan, ['verification_status' => VerificationStatus::Verified, 'name' => 'Old Name'], [
            'companyName' => 'Old Co',
            'business_form' => 'ud',
            'is_authorized_representative' => true,
        ]);
        $user->identityNumbers()->create(['type' => 'nik', 'number_encrypted' => 'OLDNIK', 'number_hash' => IdentityNumber::hashFor('OLDNIK'), 'verified_at' => now()]);
        $user->identityNumbers()->create(['type' => 'nib', 'number_encrypted' => 'OLDNIB', 'number_hash' => IdentityNumber::hashFor('OLDNIB'), 'verified_at' => now()]);
        $user->identityNumbers()->create(['type' => 'npwp', 'number_encrypted' => 'OLDNPWP', 'number_hash' => IdentityNumber::hashFor('OLDNPWP'), 'verified_at' => now()]);

        $proposed = [
            'name' => 'New Name',
            'company_name' => 'New Co',
            'business_form' => 'pt',
            'is_authorized_representative' => false,
        ];
        $submission = $this->svc()->submit($user, [
            'ktp' => $this->pdf('ktp.pdf'),
            'nib_document' => $this->pdf('nib.pdf'),
            'npwp_document' => $this->pdf('npwp.pdf'),
            'legalitas' => $this->pdf('akta.pdf'),
            'surat_kuasa' => $this->pdf('kuasa.pdf'),
        ], [
            'nik' => '3179999999999999',
            'nib' => 'NEWNIB',
            'npwp' => 'NEWNPWP',
        ], [], VerificationSubmission::TYPE_CHANGE, $proposed);

        $this->assertSame('Old Name', $user->fresh()->name);
        $this->assertSame('Old Co', $user->fresh()->companyProfile->companyName);

        $docStatuses = [];
        foreach ($submission->documents as $d) {
            $docStatuses[$d->id] = VerificationDocument::STATUS_APPROVED;
        }
        $this->svc()->review($admin, $submission->fresh(), 'approve', null, $docStatuses);

        $user->refresh();
        $this->assertSame('New Name', $user->name);
        $this->assertSame('New Co', $user->companyProfile->companyName);
        $this->assertSame('pt', $user->companyProfile->business_form);
        $this->assertFalse((bool) $user->companyProfile->is_authorized_representative);
        $this->assertSame('NEWNIB', $user->identityNumbers()->where('type', 'nib')->first()->number_encrypted);
        $this->assertSame('3179999999999999', $user->identityNumbers()->where('type', 'nik')->first()->number_encrypted);
        $this->assertSame(VerificationStatus::Verified, $user->verification_status);
    }

    public function test_item2_eo_individu_to_badan_usaha_requires_nib_npwp_legalitas(): void
    {
        $admin = $this->makeUser(UserRole::Admin, ['verification_status' => VerificationStatus::Verified]);
        $user = $this->makeUser(UserRole::EventOrganizer, ['verification_status' => VerificationStatus::Verified, 'name' => 'EO Lama'], [
            'eo_name' => 'EO Individu',
            'eo_type' => 'individu',
            'is_authorized_representative' => true,
        ]);
        $user->identityNumbers()->create(['type' => 'nik', 'number_encrypted' => 'NIKLAMA', 'number_hash' => IdentityNumber::hashFor('NIKLAMA'), 'verified_at' => now()]);

        $proposed = [
            'name' => 'EO Baru',
            'eo_name' => 'EO Badan',
            'eo_type' => 'badan_usaha',
            'business_form' => 'pt',
            'is_authorized_representative' => true,
        ];

        // missing nib/npwp/legalitas docs/numbers should fail
        try {
            $this->svc()->submit($user, [
                'ktp' => $this->pdf(),
            ], ['nik' => 'NIKBARU'], [], VerificationSubmission::TYPE_CHANGE, $proposed);
            $this->fail('should fail');
        } catch (ValidationException $e) {
            $errors = $e->errors();
            $this->assertTrue(isset($errors['numbers.nib']) || isset($errors['numbers.npwp']) || isset($errors['documents.nib_document']) || isset($errors['documents.npwp_document']) || isset($errors['documents.legalitas']));
        }

        $submission = $this->svc()->submit($user, [
            'ktp' => $this->pdf('ktp.pdf'),
            'nib_document' => $this->pdf('nib.pdf'),
            'npwp_document' => $this->pdf('npwp.pdf'),
            'legalitas' => $this->pdf('akta.pdf'),
        ], [
            'nik' => 'NIKBARU',
            'nib' => 'NIBBARU',
            'npwp' => 'NPWPBARU',
        ], [], VerificationSubmission::TYPE_CHANGE, $proposed);

        $docStatuses = [];
        foreach ($submission->documents as $d) {
            $docStatuses[$d->id] = VerificationDocument::STATUS_APPROVED;
        }
        $this->svc()->review($admin, $submission->fresh(), 'approve', null, $docStatuses);

        $user->refresh();
        $this->assertSame('badan_usaha', $user->eoProfile->eo_type);
        $this->assertSame('pt', $user->eoProfile->business_form);
        $this->assertSame('NIBBARU', $user->identityNumbers()->where('type', 'nib')->first()->number_encrypted);
        $this->assertSame('NPWPBARU', $user->identityNumbers()->where('type', 'npwp')->first()->number_encrypted);
    }

    public function test_item3_db_unique_hash_blocks_duplicate_even_if_app_check_bypassed(): void
    {
        $u1 = $this->makeUser(UserRole::Perusahaan);
        $u1->identityNumbers()->create([
            'type' => 'nib', 'number_encrypted' => 'SAME', 'number_hash' => IdentityNumber::hashFor('SAME'), 'unique_hash' => IdentityNumber::hashFor('SAME'),
        ]);
        $u2 = $this->makeUser(UserRole::Perusahaan);

        $this->expectException(QueryException::class);
        $u2->identityNumbers()->create([
            'type' => 'nib', 'number_encrypted' => 'SAME', 'number_hash' => IdentityNumber::hashFor('SAME'), 'unique_hash' => IdentityNumber::hashFor('SAME'),
        ]);
    }

    public function test_item3_banned_number_can_be_reused_and_flagged_for_admin(): void
    {
        $admin = $this->makeUser(UserRole::Admin, ['verification_status' => VerificationStatus::Verified]);
        $banned = $this->makeUser(UserRole::Perusahaan);
        $banned->identityNumbers()->create([
            'type' => 'nib', 'number_encrypted' => 'BANNEDNIB', 'number_hash' => IdentityNumber::hashFor('BANNEDNIB'), 'unique_hash' => IdentityNumber::hashFor('BANNEDNIB'),
        ]);
        AccountSanction::create([
            'user_id' => $banned->id, 'type' => 'ban', 'reason_public' => 'internal', 'internal_note' => null,
            'starts_at' => now()->subDay(), 'ends_at' => null, 'lifted_at' => null, 'imposed_by' => $admin->id, 'source' => 'admin',
        ]);
        app(AccountStatusService::class)->ban($banned, now()->subDay(), null, $admin, 'ban', null, 'admin');
        $banned->refresh();
        $this->assertNull($banned->identityNumbers()->where('type', 'nib')->first()->unique_hash);

        $user2 = $this->makeUser(UserRole::Perusahaan);
        $submission = $this->svc()->submit($user2, [
            'ktp' => $this->pdf(), 'nib_document' => $this->pdf(), 'npwp_document' => $this->pdf(),
        ], ['nik' => '3170000000000002', 'nib' => 'BANNEDNIB', 'npwp' => 'UNIQUE-NPWP-2'], [], VerificationSubmission::TYPE_INITIAL);

        $resp = $this->actingAs($admin)->get(route('admin.verifications.show', $submission));
        $resp->assertInertia(fn ($page) => $page->where('identity_flags.nib.banned_match', true));
    }

    public function test_item3_ban_lift_restores_unique_hash_and_handles_collision(): void
    {
        $admin = $this->makeUser(UserRole::Admin, ['verification_status' => VerificationStatus::Verified]);
        $user = $this->makeUser(UserRole::Perusahaan);
        $user->identityNumbers()->create([
            'type' => 'nib', 'number_encrypted' => 'NIBX', 'number_hash' => IdentityNumber::hashFor('NIBX'), 'unique_hash' => IdentityNumber::hashFor('NIBX'),
        ]);

        app(AccountStatusService::class)->ban($user, now()->subDay(), null, $admin, 'ban', null, 'admin');
        $this->assertNull($user->fresh()->identityNumbers()->where('type', 'nib')->first()->unique_hash);

        // another active user takes same number
        $other = $this->makeUser(UserRole::Perusahaan);
        $other->identityNumbers()->create([
            'type' => 'nib', 'number_encrypted' => 'NIBX', 'number_hash' => IdentityNumber::hashFor('NIBX'), 'unique_hash' => IdentityNumber::hashFor('NIBX'),
        ]);

        $this->expectException(ValidationException::class);
        app(AccountStatusService::class)->transition($user->fresh(), AccountStatus::Active);
    }

    public function test_item5a_eo_must_choose_type_before_submit(): void
    {
        $eo = $this->makeUser(UserRole::EventOrganizer, [], ['eo_type' => null, 'is_authorized_representative' => true]);
        try {
            $this->svc()->submit($eo, ['ktp' => $this->pdf()], ['nik' => '3171111111111111'], ['social_portfolio_links' => 'https://example.com']);
            $this->fail('should fail');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('eo_type', $e->errors());
        }

        $this->expectException(ValidationException::class);
        $this->svc()->matrixKeyFor($eo);
    }

    public function test_item5b_reveal_number_log_records_action_not_full_number(): void
    {
        $admin = $this->makeUser(UserRole::Admin, ['verification_status' => VerificationStatus::Verified]);
        $user = $this->makeUser(UserRole::Perusahaan);
        $submission = $this->svc()->submit($user, [
            'ktp' => $this->pdf(), 'nib_document' => $this->pdf(), 'npwp_document' => $this->pdf(),
        ], ['nik' => '3170000000000099', 'nib' => 'NIBLOG', 'npwp' => 'NPWPLOG']);

        $this->actingAs($admin)->postJson(route('admin.verifications.reveal-number', $submission), ['type' => 'nib'])->assertOk();
        $log = DB::table('admin_activity_logs')->where('action', 'reveal_number')->latest('id')->first();
        $this->assertNotNull($log);
        $meta = json_decode($log->metadata ?? '{}', true);
        $this->assertSame('nib', $meta['type'] ?? null);
        $this->assertStringNotContainsString('NIBLOG', $log->metadata ?? '');
    }

    public function test_item5c_null_is_authorized_representative_treated_as_false(): void
    {
        $company = $this->makeUser(UserRole::Perusahaan, [], ['is_authorized_representative' => null, 'business_form' => 'ud']);
        $this->assertFalse($this->svc()->isAuthorizedRepresentative($company));
        $reqs = collect($this->svc()->documentRequirements($company));
        $this->assertTrue($reqs->firstWhere('type', 'surat_kuasa')['required']);
    }

    public function test_item7_verification_result_notifications_without_internal_note(): void
    {
        Notification::fake();

        $admin = $this->makeUser(UserRole::Admin, ['verification_status' => VerificationStatus::Verified]);
        $user = $this->makeUser(UserRole::Perusahaan);
        $submission = $this->svc()->submit($user, [
            'ktp' => $this->pdf(), 'nib_document' => $this->pdf(), 'npwp_document' => $this->pdf(),
        ], ['nik' => '3170000000000007', 'nib' => 'NIB7', 'npwp' => 'NPWP7']);

        $docStatuses = [];
        foreach ($submission->documents as $d) {
            $docStatuses[$d->id] = VerificationDocument::STATUS_APPROVED;
        }
        $this->svc()->review($admin, $submission->fresh(), 'approve', 'ok', $docStatuses);

        Notification::assertSentTo($user, VerificationResultNotification::class, function ($n) {
            $data = $n->toArray($n);

            return $data['result'] === 'approved' && ! str_contains(json_encode($data), 'internal_note');
        });

        $user2 = $this->makeUser(UserRole::Perusahaan);
        $sub2 = $this->svc()->submit($user2, [
            'ktp' => $this->pdf(), 'nib_document' => $this->pdf(), 'npwp_document' => $this->pdf(),
        ], ['nik' => '3170000000000008', 'nib' => 'NIB8', 'npwp' => 'NPWP8']);
        $this->svc()->review($admin, $sub2->fresh(), 'revision', 'perbaiki', []);
        Notification::assertSentTo($user2, VerificationResultNotification::class, fn ($n) => $n->toArray($n)['result'] === 'revision');

        $user3 = $this->makeUser(UserRole::Perusahaan);
        $sub3 = $this->svc()->submit($user3, [
            'ktp' => $this->pdf(), 'nib_document' => $this->pdf(), 'npwp_document' => $this->pdf(),
        ], ['nik' => '3170000000000009', 'nib' => 'NIB9', 'npwp' => 'NPWP9']);
        $this->svc()->review($admin, $sub3->fresh(), 'reject', 'ditolak', []);
        Notification::assertSentTo($user3, VerificationResultNotification::class, fn ($n) => $n->toArray($n)['result'] === 'rejected');
    }
}
