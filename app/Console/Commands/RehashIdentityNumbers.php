<?php

namespace App\Console\Commands;

use App\Models\IdentityNumber;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

class RehashIdentityNumbers extends Command
{
    /**
     * @var string
     */
    protected $signature = 'identity:rehash-numbers {--dry-run : Hitung dan laporkan tanpa menulis ke database}';

    /**
     * @var string
     */
    protected $description = 'Rehash blind index identity_numbers ke IDENTITY_HASH_KEY. Jalankan hanya setelah backup database.';

    public function handle(): int
    {
        $key = (string) config('verification.identity_hash_key', '');

        if ($key === '') {
            $this->error('IDENTITY_HASH_KEY belum diisi. Rehash dibatalkan.');

            return self::FAILURE;
        }

        $dryRun = (bool) $this->option('dry-run');
        $collisions = [];
        $updated = 0;
        $unchanged = 0;

        IdentityNumber::query()
            ->orderBy('id')
            ->chunkById(100, function ($rows) use (&$collisions, &$updated, &$unchanged, $dryRun, $key): void {
                foreach ($rows as $row) {
                    try {
                        $plain = Crypt::decryptString($row->getRawOriginal('number_encrypted'));
                    } catch (\Throwable) {
                        $collisions[] = [
                            'id' => $row->id,
                            'user_id' => $row->user_id,
                            'type' => $row->type,
                            'reason' => 'decrypt_failed',
                        ];

                        continue;
                    }

                    $normalized = IdentityNumber::normalize($plain);
                    $newHash = hash_hmac('sha256', $normalized, $key);

                    if (hash_equals($row->number_hash, $newHash)) {
                        $unchanged++;

                        continue;
                    }

                    $collision = IdentityNumber::query()
                        ->where('type', $row->type)
                        ->where('number_hash', $newHash)
                        ->where('id', '!=', $row->id)
                        ->first();

                    if ($collision !== null) {
                        $collisions[] = [
                            'id' => $row->id,
                            'user_id' => $row->user_id,
                            'type' => $row->type,
                            'reason' => 'hash_collision',
                            'conflicts_with_id' => $collision->id,
                            'conflicts_with_user_id' => $collision->user_id,
                        ];

                        continue;
                    }

                    if (! $dryRun) {
                        DB::transaction(function () use ($row, $newHash): void {
                            $row->forceFill(['number_hash' => $newHash])->save();
                        });
                    }

                    $updated++;
                }
            });

        $this->line(($dryRun ? '[DRY-RUN] ' : '')."Updated: {$updated}, unchanged: {$unchanged}, collisions: ".count($collisions));

        foreach ($collisions as $collision) {
            $this->warn(json_encode($collision, JSON_UNESCAPED_SLASHES));
        }

        if ($collisions !== []) {
            $this->error('Tabrakan/error ditemukan. Tidak ada baris bertabrakan yang ditimpa.');

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
