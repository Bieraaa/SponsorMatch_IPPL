<?php

namespace App\Services;

use App\Models\Proposal;
use App\Models\ProposalEvent;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * Aturan bisnis rangkaian acara proposal.
 *
 * - Opsional, tanpa token.
 * - Total dana rangkaian tidak boleh melebihi `budgetMax` proposal; selisihnya
 *   ditampilkan sebagai dana umum/operasional.
 * - Tanggal di luar rentang induk hanya memunculkan peringatan, bukan error.
 */
class ProposalEventService
{
    /**
     * Aturan validasi satu baris rangkaian acara.
     *
     * @return array<string, array<int, string>>
     */
    public function rules(string $prefix = ''): array
    {
        $max = max(100, (int) config('sponsormatch.proposal_events.max_description_chars', 500));

        return [
            $prefix.'title' => ['required', 'string', 'max:120'],
            $prefix.'type' => ['nullable', 'in:'.implode(',', ProposalEvent::TYPES)],
            $prefix.'description' => ['nullable', 'string', 'max:'.$max],
            $prefix.'target' => ['nullable', 'string', 'max:'.$max],
            $prefix.'starts_at' => ['nullable', 'date'],
            $prefix.'ends_at' => ['nullable', 'date', 'after_or_equal:'.$prefix.'starts_at'],
            $prefix.'location' => ['nullable', 'string', 'max:150'],
            $prefix.'expected_participants' => ['nullable', 'integer', 'min:0'],
            $prefix.'budget_needed' => ['nullable', 'integer', 'min:0'],
            $prefix.'sponsor_benefits' => ['nullable', 'string', 'max:'.$max],
            $prefix.'sort_order' => ['nullable', 'integer', 'min:0'],
        ];
    }

    /**
     * Simpan beberapa rangkaian saat proposal dibuat. Dipanggil di dalam
     * transaksi yang sama dengan pembuatan proposal.
     *
     * @param  array<int, array<string, mixed>>  $events
     */
    public function createMany(Proposal $proposal, array $events): void
    {
        $this->assertCount(count($events));
        $this->assertBudget($proposal, $this->sum($events));

        foreach (array_values($events) as $index => $event) {
            $this->make($proposal, $event, $index);
        }
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function make(Proposal $proposal, array $data, int $order = 0): ProposalEvent
    {
        return ProposalEvent::create([
            'proposal_id' => $proposal->idProposal,
            'title' => trim((string) $data['title']),
            'type' => $this->nullableString($data['type'] ?? null),
            'description' => $this->nullableString($data['description'] ?? null),
            'target' => $this->nullableString($data['target'] ?? null),
            'starts_at' => $this->nullableString($data['starts_at'] ?? null),
            'ends_at' => $this->nullableString($data['ends_at'] ?? null),
            'location' => $this->nullableString($data['location'] ?? null),
            'expected_participants' => isset($data['expected_participants']) && $data['expected_participants'] !== ''
                ? (int) $data['expected_participants']
                : null,
            'budget_needed' => isset($data['budget_needed']) && $data['budget_needed'] !== ''
                ? (int) $data['budget_needed']
                : null,
            'sponsor_benefits' => $this->nullableString($data['sponsor_benefits'] ?? null),
            'sort_order' => (int) ($data['sort_order'] ?? $order),
        ]);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function update(ProposalEvent $event, array $data): ProposalEvent
    {
        $event->fill([
            'title' => trim((string) $data['title']),
            'type' => $this->nullableString($data['type'] ?? null),
            'description' => $this->nullableString($data['description'] ?? null),
            'target' => $this->nullableString($data['target'] ?? null),
            'starts_at' => $this->nullableString($data['starts_at'] ?? null),
            'ends_at' => $this->nullableString($data['ends_at'] ?? null),
            'location' => $this->nullableString($data['location'] ?? null),
            'expected_participants' => isset($data['expected_participants']) && $data['expected_participants'] !== ''
                ? (int) $data['expected_participants']
                : null,
            'budget_needed' => isset($data['budget_needed']) && $data['budget_needed'] !== ''
                ? (int) $data['budget_needed']
                : null,
            'sponsor_benefits' => $this->nullableString($data['sponsor_benefits'] ?? null),
        ]);

        if (array_key_exists('sort_order', $data) && $data['sort_order'] !== '') {
            $event->sort_order = (int) $data['sort_order'];
        }

        $event->save();

        return $event;
    }

    public function assertCount(int $count): void
    {
        $max = max(1, (int) config('sponsormatch.proposal_events.max', 20));

        if ($count > $max) {
            throw ValidationException::withMessages([
                'events' => 'Jumlah rangkaian acara maksimal '.$max.' per proposal.',
            ]);
        }
    }

    /**
     * Sinkronkan seluruh rangkaian acara saat proposal draft diperbarui.
     *
     * @param  array<int, array<string, mixed>>  $events
     */
    public function syncForProposal(Proposal $proposal, array $events): void
    {
        $this->assertCount(count($events));
        $this->assertTotalBudget($proposal, $this->sum($events));

        $existing = $proposal->events()->get()->keyBy('id');
        $keptIds = [];

        foreach (array_values($events) as $index => $item) {
            $eventId = isset($item['id']) && is_numeric($item['id']) ? (int) $item['id'] : null;

            if ($eventId !== null && $existing->has($eventId)) {
                /** @var ProposalEvent $model */
                $model = $existing->get($eventId);
                $this->update($model, [...$item, 'sort_order' => $index]);
                $keptIds[] = $eventId;
            } else {
                $created = $this->make($proposal, $item, $index);
                $keptIds[] = (int) $created->id;
            }
        }

        foreach ($existing as $id => $model) {
            if (! in_array((int) $id, $keptIds, true)) {
                $model->deleteAt = now();
                $model->save();
            }
        }
    }

    /**
     * Total seluruh rangkaian harus ≤ total dana proposal.
     */
    public function assertBudget(Proposal $proposal, int $incomingTotal, ?int $excludeId = null): void
    {
        $used = (int) $proposal->events()
            ->when($excludeId !== null, fn ($query) => $query->whereKeyNot($excludeId))
            ->sum('budget_needed');

        if ($used + $incomingTotal > (int) $proposal->budgetMax) {
            throw ValidationException::withMessages([
                'budget_needed' => 'Total dana rangkaian melebihi total dana proposal. '
                    .'Sisa yang bisa dialokasikan: Rp '.number_format(
                        max(0, (int) $proposal->budgetMax - $used),
                        0,
                        ',',
                        '.',
                    ).'.',
            ]);
        }
    }

    /**
     * Pastikan total seluruh rangkaian (saat diganti penuh) ≤ total dana proposal.
     */
    public function assertTotalBudget(Proposal $proposal, int $totalBudget): void
    {
        if ($totalBudget > (int) $proposal->budgetMax) {
            throw ValidationException::withMessages([
                'budget_needed' => 'Total dana rangkaian melebihi anggaran maksimum proposal (maks. Rp '
                    .number_format((int) $proposal->budgetMax, 0, ',', '.').').',
            ]);
        }
    }

    /**
     * Ringkasan untuk form/detail proposal.
     *
     * @return array<string, mixed>
     */
    public function summary(Proposal $proposal): array
    {
        $proposal->loadMissing('events');
        $events = $proposal->events;
        $used = (int) $events->sum('budget_needed');
        $total = (int) $proposal->budgetMax;

        return [
            'events' => $events->map(fn (ProposalEvent $event) => $this->present($event))->values()->all(),
            'budget_total' => $total,
            'budget_used' => $used,
            'budget_remaining' => max(0, $total - $used),
            'locked' => $proposal->isLockedForEditing(),
            'warnings' => $this->warnings($proposal, $events),
        ];
    }

    /**
     * @return array<int, string>
     */
    public function warnings(Proposal $proposal, ?Collection $events = null): array
    {
        $events ??= $proposal->events;

        return $events
            ->filter(fn (ProposalEvent $event) => $event->starts_at !== null
                || $event->ends_at !== null)
            ->map(function (ProposalEvent $event) use ($proposal): ?string {
                $start = $event->starts_at?->toDateString();
                $end = $event->ends_at?->toDateString();
                $parentStart = $proposal->start_date?->toDateString();
                $parentEnd = $proposal->end_date?->toDateString();

                if ($start !== null && $parentStart !== null && $start < $parentStart) {
                    return 'Rangkaian "'.$event->title.'" mulai sebelum tanggal proposal induk.';
                }

                if ($end !== null && $parentEnd !== null && $end > $parentEnd) {
                    return 'Rangkaian "'.$event->title.'" berakhir setelah tanggal proposal induk.';
                }

                return null;
            })
            ->filter()
            ->values()
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    public function present(ProposalEvent $event): array
    {
        return [
            'id' => (int) $event->id,
            'title' => $event->title,
            'type' => $event->type,
            'description' => $event->description,
            'target' => $event->target,
            'starts_at' => $event->starts_at?->toDateString(),
            'ends_at' => $event->ends_at?->toDateString(),
            'location' => $event->location,
            'expected_participants' => $event->expected_participants === null
                ? null
                : (int) $event->expected_participants,
            'budget_needed' => $event->budget_needed === null ? null : (int) $event->budget_needed,
            'sponsor_benefits' => $event->sponsor_benefits,
            'sort_order' => (int) $event->sort_order,
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $events
     */
    private function sum(array $events): int
    {
        return collect($events)->sum(fn (array $event) => (int) ($event['budget_needed'] ?? 0));
    }

    private function nullableString(mixed $value): ?string
    {
        if ($value === null || (is_string($value) && trim($value) === '')) {
            return null;
        }

        return trim((string) $value);
    }
}
