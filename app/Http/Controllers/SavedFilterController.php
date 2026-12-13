<?php

namespace App\Http\Controllers;

use App\Models\SavedFilter;
use App\Services\SavedFilterService;
use App\Services\SubscriptionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

/**
 * CRUD Filter Lanjutan Tersimpan untuk akun Premium (KF-3.4).
 *
 * Aturan:
 *  - Menyimpan filter baru wajib akun Premium (dicek di backend → HTTP 403).
 *  - Maksimal 10 filter tersimpan per pengguna (semua konteks).
 *  - Kunci JSON filter divalidasi dengan whitelist ketat per konteks.
 *  - Setelah Premium berakhir, filter tetap tersimpan dan boleh dihapus,
 *    tetapi tidak dapat ditambah atau dipakai.
 */
class SavedFilterController extends Controller
{
    public function __construct(
        private readonly SubscriptionService $subscriptions,
        private readonly SavedFilterService $savedFilters,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_unless($user !== null, 403);

        $context = (string) $request->query('context', SavedFilter::CONTEXT_RECOMMENDATIONS_EO);
        if (! in_array($context, SavedFilter::CONTEXTS, true)) {
            $context = SavedFilter::CONTEXT_RECOMMENDATIONS_EO;
        }

        return response()->json([
            'context' => $context,
            'can_use' => $this->subscriptions->isPremium($user),
            'filters' => $this->savedFilters->listForUser($user, $context),
        ]);
    }

    public function store(Request $request): RedirectResponse|JsonResponse
    {
        $user = $request->user();
        abort_unless($user !== null, 403);

        abort_unless(
            $this->subscriptions->isPremium($user),
            403,
            'Filter lanjutan tersimpan hanya tersedia untuk akun Premium.',
        );

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:80'],
            'context' => ['required', 'string', Rule::in(SavedFilter::CONTEXTS)],
            'filters' => ['required', 'array'],
        ], [
            'name.required' => 'Nama preset filter wajib diisi.',
            'name.max' => 'Nama preset filter maksimal 80 karakter.',
            'context.in' => 'Konteks filter tidak valid.',
            'filters.required' => 'Minimal satu kriteria filter harus diisi.',
        ]);

        $count = SavedFilter::query()->where('user_id', $user->id)->count();

        if ($count >= SavedFilter::MAX_PER_USER) {
            throw ValidationException::withMessages([
                'name' => 'Maksimal '.SavedFilter::MAX_PER_USER.' filter tersimpan per akun. Hapus filter lama terlebih dahulu.',
            ]);
        }

        $context = (string) $validated['context'];
        $cleanFilters = $this->savedFilters->validateAndSanitize($context, (array) $validated['filters']);

        if ($cleanFilters === []) {
            throw ValidationException::withMessages([
                'filters' => 'Pilih minimal satu kriteria filter sebelum menyimpan.',
            ]);
        }

        $created = SavedFilter::create([
            'user_id' => $user->id,
            'name' => trim((string) $validated['name']),
            'context' => $context,
            'filters' => $cleanFilters,
        ]);

        if ($request->expectsJson()) {
            return response()->json([
                'id' => $created->id,
                'name' => $created->name,
                'context' => $created->context,
                'filters' => $created->filters,
            ], 201);
        }

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => 'Filter lanjutan "'.$created->name.'" berhasil disimpan.',
        ]);

        return back();
    }

    public function destroy(Request $request, SavedFilter $savedFilter): RedirectResponse|JsonResponse
    {
        $user = $request->user();
        abort_unless($user !== null && (int) $savedFilter->user_id === (int) $user->id, 403);

        $savedFilter->delete();

        if ($request->expectsJson()) {
            return response()->json(['deleted' => true]);
        }

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => 'Filter tersimpan dihapus.',
        ]);

        return back();
    }
}
