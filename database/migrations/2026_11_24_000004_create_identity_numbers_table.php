<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('identity_numbers')) {
            Schema::create('identity_numbers', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
                $table->string('type', 20); // nib | npwp | nik
                $table->text('number_encrypted');
                $table->string('number_hash', 64);
                $table->timestamp('verified_at')->nullable();
                $table->timestamps();

                $table->index(['type', 'number_hash']);
                $table->index(['user_id', 'type']);
            });
        }

        $this->backfillFromCompanyProfiles();
    }

    public function down(): void
    {
        Schema::dropIfExists('identity_numbers');
    }

    private function backfillFromCompanyProfiles(): void
    {
        if (! Schema::hasTable('company_profiles') || ! Schema::hasTable('identity_numbers')) {
            return;
        }

        if (! Schema::hasColumn('company_profiles', 'nib') && ! Schema::hasColumn('company_profiles', 'npwp')) {
            return;
        }

        $now = now();

        DB::table('company_profiles')
            ->select(['idCompany', 'idUser', 'nib', 'npwp'])
            ->orderBy('idCompany')
            ->chunkById(100, function ($rows) use ($now): void {
                foreach ($rows as $row) {
                    $this->backfillOne((int) $row->idUser, 'nib', $row->nib, $now);
                    $this->backfillOne((int) $row->idUser, 'npwp', $row->npwp, $now);
                }
            }, 'idCompany');
    }

    private function backfillOne(int $userId, string $type, mixed $encrypted, $now): void
    {
        if (! is_string($encrypted) || $encrypted === '') {
            return;
        }

        try {
            $plain = Crypt::decryptString($encrypted);
        } catch (Throwable) {
            // Nilai mungkin sudah plaintext pada data lama/tidak lazim.
            $plain = $encrypted;
        }

        $normalized = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $plain) ?? $plain);
        if ($normalized === '') {
            return;
        }

        $hash = hash_hmac('sha256', $normalized, $this->identityHashKey());

        $exists = DB::table('identity_numbers')
            ->where('user_id', $userId)
            ->where('type', $type)
            ->where('number_hash', $hash)
            ->exists();

        if ($exists) {
            return;
        }

        $collision = DB::table('identity_numbers')
            ->where('type', $type)
            ->where('number_hash', $hash)
            ->where('user_id', '!=', $userId)
            ->first();

        if ($collision) {
            Log::warning('identity_numbers backfill collision', [
                'user_id' => $userId,
                'type' => $type,
                'existing_user_id' => $collision->user_id,
            ]);

            return;
        }

        DB::table('identity_numbers')->insert([
            'user_id' => $userId,
            'type' => $type,
            'number_encrypted' => $encrypted,
            'number_hash' => $hash,
            'verified_at' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    private function identityHashKey(): string
    {
        $key = (string) config('verification.identity_hash_key', '');
        if ($key !== '') {
            return $key;
        }

        return (string) config('app.key');
    }
};
