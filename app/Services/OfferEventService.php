<?php

namespace App\Services;

use App\Models\Offer;
use App\Models\Proposal;
use App\Models\ProposalEvent;
use App\Models\SupportConfirmation;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Target rangkaian untuk penawaran dan konfirmasi minat (Tahap 5).
 *
 * Aturan yang dipaksa di sini:
 *   - `event_ids` opsional; bila diisi harus milik proposal yang sama;
 *   - rangkaian yang sudah di-`deleteAt` tidak boleh dipilih (global scope);
 *   - satu penawaran boleh menyasar banyak rangkaian tanpa token tambahan;
 *   - counter mewarisi target induk bila tidak mengirim `event_ids`;
 *   - target akhir ikut disalin ke `support_confirmations.event_ids`.
 */
class OfferEventService
{
    /**
     * Atur validasi yang dipakai oleh ketiga jalur penulisan (EO offer,
     * counter offer, dan konfirmasi minat).
     *
     * @return array<string, array<int, mixed>>
     */
    public function rules(Proposal $proposal): array
    {
        $available = $this->availableIds($proposal);
        $max = max(1, (int) config('sponsormatch.proposal_events.max', 20));

        return [
            'event_ids' => ['sometimes', 'nullable', 'array', 'max:'.$max],
            'event_ids.*' => [
                'integer',
                'distinct',
                Rule::in($available),
            ],
        ];
    }

    /**
     * Normalkan nilai tervalidasi menjadi daftar ID unik berurutan.
     *
     * @return array<int, int>
     */
    public function normalize(mixed $value): array
    {
        if (! is_array($value)) {
            return [];
        }

        return collect($value)
            ->map(fn (mixed $id): int => (int) $id)
            ->filter(fn (int $id): bool => $id > 0)
            ->unique()
            ->values()
            ->all();
    }

    /**
     * Simpan target penawaran. Pemeriksaan kedua dilakukan di sini agar
     * pemanggilan langsung dari service pun tidak bisa menyasar rangkaian
     * proposal lain atau rangkaian yang sudah dihapus.
     *
     * @param  array<int, int>  $ids
     */
    public function sync(Proposal $proposal, Offer $offer, array $ids): void
    {
        $this->assertOwnedActiveIds($proposal, $ids);
        $offer->events()->sync($ids);
    }

    /**
     * Counter tanpa `event_ids` mempertahankan target induk. Rangkaian induk
     * yang sudah dihapus otomatis gugur karena global scope `active`.
     *
     * @return array<int, int>
     */
    public function inherit(Proposal $proposal, Offer $parent, Offer $counter): array
    {
        $ids = $this->idsFor($parent);
        $this->sync($proposal, $counter, $ids);

        return $ids;
    }

    /**
     * @return array<int, int>
     */
    public function idsFor(Offer $offer): array
    {
        return $offer->events()
            ->pluck('proposal_events.id')
            ->map(fn (mixed $id): int => (int) $id)
            ->values()
            ->all();
    }

    /**
     * Opsi rangkaian untuk form penawaran/konfirmasi.
     *
     * @return array<int, array<string, mixed>>
     */
    public function options(Proposal $proposal): array
    {
        $proposal->loadMissing('events');

        return $proposal->events
            ->map(fn (ProposalEvent $event): array => $this->presentEvent($event))
            ->values()
            ->all();
    }

    /**
     * Target yang ditampilkan pada kartu penawaran dan detail kesepakatan.
     *
     * @return array<int, array<string, mixed>>
     */
    public function targets(Offer $offer): array
    {
        return $offer->events
            ->map(fn (ProposalEvent $event): array => $this->presentEvent($event))
            ->values()
            ->all();
    }

    /**
     * Salin target penawaran yang diterima ke data kesepakatan.
     */
    public function recordDeal(SupportConfirmation $confirmation, Offer $offer): void
    {
        $ids = $this->idsFor($offer);
        $confirmation->update(['event_ids' => $ids === [] ? null : $ids]);
    }

    /**
     * Rangkaian yang dipakai penawaran `pending`/`accepted` tidak boleh
     * dihapus. Pemanggil memastikan kunci deal (423) diperiksa lebih dulu.
     */
    public function assertDeletable(ProposalEvent $event): void
    {
        $used = $event->offers()
            ->whereIn('offer.status', ['pending', 'accepted'])
            ->exists();

        if ($used) {
            throw ValidationException::withMessages([
                'event' => 'Rangkaian tidak bisa dihapus karena dipakai penawaran pending atau accepted.',
            ]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function presentEvent(ProposalEvent $event): array
    {
        return [
            'id' => (int) $event->id,
            'title' => (string) $event->title,
            'type' => $event->type,
            'budget_needed' => $event->budget_needed === null ? null : (int) $event->budget_needed,
        ];
    }

    /**
     * @param  array<int, int>  $ids
     */
    private function assertOwnedActiveIds(Proposal $proposal, array $ids): void
    {
        if ($ids === []) {
            return;
        }

        $available = $this->availableIds($proposal);

        if (array_diff($ids, $available) !== []) {
            throw ValidationException::withMessages([
                'event_ids' => 'Rangkaian harus milik proposal ini dan belum terhapus.',
            ]);
        }
    }

    /**
     * @return array<int, int>
     */
    private function availableIds(Proposal $proposal): array
    {
        /** @var Collection<int, ProposalEvent> $events */
        $events = $proposal->events()->get();

        return $events
            ->pluck('id')
            ->map(fn (mixed $id): int => (int) $id)
            ->values()
            ->all();
    }
}
