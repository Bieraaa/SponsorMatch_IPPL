<?php

namespace App\Http\Controllers;

use App\Models\Proposal;
use App\Models\ProposalEvent;
use App\Services\OfferEventService;
use App\Services\ProposalEventService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * CRUD rangkaian acara proposal — JSON, tanpa token.
 *
 * Hanya pemilik proposal yang boleh mengubah. Setelah ada kolaborasi diterima
 * atau penawaran accepted, rangkaian dikunci (semua mutasi ditolak 423).
 */
class ProposalEventController extends Controller
{
    public function __construct(
        private readonly ProposalEventService $events,
        private readonly OfferEventService $offerEvents,
    ) {}

    public function index(Request $request, Proposal $proposal): JsonResponse
    {
        $this->authorizeOwner($request, $proposal);

        return response()->json($this->events->summary($proposal));
    }

    public function store(Request $request, Proposal $proposal): JsonResponse
    {
        $this->authorizeOwner($request, $proposal);
        $this->assertUnlocked($proposal);

        $validated = $request->validate($this->events->rules());
        $this->events->assertCount($proposal->events()->count() + 1);
        $this->events->assertBudget($proposal, (int) ($validated['budget_needed'] ?? 0));

        $event = $this->events->make($proposal, $validated, $proposal->events()->count());

        return response()->json([
            'event' => $this->events->present($event),
            ...$this->events->summary($proposal),
        ], 201);
    }

    public function update(Request $request, Proposal $proposal, ProposalEvent $event): JsonResponse
    {
        $this->authorizeOwner($request, $proposal);
        $this->assertUnlocked($proposal);
        $this->assertBelongsToProposal($proposal, $event);

        $validated = $request->validate($this->events->rules());
        $this->events->assertBudget(
            $proposal,
            (int) ($validated['budget_needed'] ?? 0),
            (int) $event->id,
        );

        $this->events->update($event, $validated);

        return response()->json([
            'event' => $this->events->present($event->fresh()),
            ...$this->events->summary($proposal),
        ]);
    }

    public function destroy(Request $request, Proposal $proposal, ProposalEvent $event): JsonResponse
    {
        $this->authorizeOwner($request, $proposal);
        $this->assertUnlocked($proposal);
        $this->assertBelongsToProposal($proposal, $event);
        $this->offerEvents->assertDeletable($event);

        $event->deleteAt = now();
        $event->save();

        return response()->json($this->events->summary($proposal));
    }

    public function reorder(Request $request, Proposal $proposal): JsonResponse
    {
        $this->authorizeOwner($request, $proposal);
        $this->assertUnlocked($proposal);

        $validated = $request->validate([
            'ids' => ['required', 'array'],
            'ids.*' => ['integer'],
        ]);

        $ids = array_values(array_unique(array_map('intval', $validated['ids'])));
        $existing = $proposal->events()->pluck('id')->all();

        if (count($ids) !== count($existing) || array_diff($ids, $existing) !== []) {
            throw ValidationException::withMessages([
                'ids' => 'Daftar urutan harus memuat seluruh rangkaian acara proposal ini.',
            ]);
        }

        foreach ($ids as $order => $id) {
            $proposal->events()->whereKey($id)->update(['sort_order' => $order]);
        }

        return response()->json($this->events->summary($proposal->fresh()));
    }

    private function authorizeOwner(Request $request, Proposal $proposal): void
    {
        abort_unless(
            (int) $proposal->idUser === (int) $request->user()?->id,
            403,
            'Hanya pemilik proposal yang boleh mengubah rangkaian acara.',
        );
    }

    private function assertUnlocked(Proposal $proposal): void
    {
        if ($proposal->isLockedForEditing()) {
            abort(423, 'Rangkaian acara dikunci karena proposal sudah memiliki kolaborasi atau penawaran diterima.');
        }
    }

    private function assertBelongsToProposal(Proposal $proposal, ProposalEvent $event): void
    {
        abort_unless((int) $event->proposal_id === (int) $proposal->idProposal, 404);
    }
}
