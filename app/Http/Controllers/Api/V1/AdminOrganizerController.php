<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Organizer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

/**
 * N1: organizers and approval. The super admin reviews new organizers, verifies them (they can then
 * publish events), suspends them (their events leave the public site and stop selling online) or
 * restores them, and may set a commission rate for one organizer instead of the platform rate.
 */
class AdminOrganizerController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'status' => ['nullable', Rule::in(['pending', 'verified', 'suspended'])],
            'q' => ['nullable', 'string', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);

        $query = Organizer::query()->with('user:id,name,email,phone,created_at')
            ->withCount('events')
            ->withCount(['events as published_count' => fn ($q) => $q->where('status', 'published')])
            ->when($data['status'] ?? null, fn ($q, $s) => $q->where('status', $s))
            ->when($data['q'] ?? null, fn ($q, $term) => $q->where(fn ($q) => $q->where('name', 'like', "%$term%")
                ->orWhere('email', 'like', "%$term%")->orWhere('phone', 'like', "%$term%")
                ->orWhereHas('user', fn ($u) => $u->where('name', 'like', "%$term%")->orWhere('email', 'like', "%$term%"))))
            ->orderByRaw("FIELD(status, 'pending', 'verified', 'suspended')")->latest('id');

        $page = $query->paginate(15);
        $ids = collect($page->items())->pluck('id');
        $sales = DB::table('orders')->join('events', 'events.id', '=', 'orders.event_id')
            ->whereIn('events.organizer_id', $ids)->where('orders.status', 'paid')
            ->groupBy('events.organizer_id')
            ->selectRaw('events.organizer_id as oid, SUM(orders.subtotal) as gross, SUM(orders.commission_amount) as commission')
            ->get()->keyBy('oid');

        $counts = Organizer::selectRaw("status, COUNT(*) as n")->groupBy('status')->pluck('n', 'status');

        return response()->json([
            'data' => collect($page->items())->map(fn (Organizer $o) => $this->row($o, $sales->get($o->id)))->values(),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total(), 'from' => $page->firstItem(), 'to' => $page->lastItem()],
            'counts' => [
                'all' => (int) $counts->sum(),
                'pending' => (int) ($counts['pending'] ?? 0),
                'verified' => (int) ($counts['verified'] ?? 0),
                'suspended' => (int) ($counts['suspended'] ?? 0),
            ],
            'platform_rate' => Organizer::make()->effectiveCommissionRate(),
        ]);
    }

    public function show(int $id): JsonResponse
    {
        $o = Organizer::with(['user:id,name,email,phone,created_at,last_login_at', 'events' => fn ($q) => $q->latest('starts_at')->limit(10)])->findOrFail($id);
        $sales = DB::table('orders')->join('events', 'events.id', '=', 'orders.event_id')
            ->where('events.organizer_id', $o->id)->where('orders.status', 'paid')
            ->selectRaw('SUM(orders.subtotal) as gross, SUM(orders.commission_amount) as commission, COUNT(*) as orders')->first();

        return response()->json(['data' => [
            ...$this->row($o, $sales),
            'description' => $o->description,
            'orders' => (int) $sales->orders,
            'balance' => $o->balance(),
            'paid_out' => (int) $o->payouts()->where('status', 'paid')->sum('amount'),
            'payout' => ['method' => $o->payout_method, 'account' => $o->payout_account, 'account_name' => $o->payout_account_name],
            'recent_events' => $o->events->map(fn ($e) => ['id' => $e->id, 'title' => $e->title(), 'status' => $e->status, 'starts_at' => $e->starts_at?->toIso8601String(), 'slug' => $e->slug])->values(),
            'history' => AuditLog::where('subject_type', $o->getMorphClass())->where('subject_id', $o->id)->with('user:id,name')->latest('id')->limit(10)->get()
                ->map(fn ($l) => ['action' => $l->action, 'by' => $l->user?->name, 'note' => $l->context['note'] ?? null, 'at' => $l->created_at->toIso8601String()])->values(),
        ]]);
    }

    /** PATCH /admin/organizers/{id} {status?, note?, commission_rate?} */
    public function update(Request $request, int $id): JsonResponse
    {
        $o = Organizer::findOrFail($id);
        $data = $request->validate([
            'status' => ['sometimes', Rule::in(['verified', 'suspended'])],
            'note' => [Rule::requiredIf(fn () => $request->input('status') === 'suspended'), 'nullable', 'string', 'max:500'],
            'commission_rate' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:50'],
        ]);

        if (array_key_exists('status', $data) && $data['status'] !== $o->status) {
            $changes = ['status' => $data['status'], 'status_note' => $data['note'] ?? null];
            if ($data['status'] === 'verified' && ! $o->verified_at) {
                $changes += ['verified_at' => now(), 'verified_by' => $request->user()->id];
            }
            $action = match (true) {
                $data['status'] === 'suspended' => 'organizer.suspended',
                $o->status === 'suspended' => 'organizer.restored',
                default => 'organizer.verified',
            };
            $o->update($changes);
            AuditLog::record($action, $o, array_filter(['note' => $data['note'] ?? null]));
            $message = __('admin.organizers.'.substr($action, 10));
        }
        if (array_key_exists('commission_rate', $data)) {
            $rate = $data['commission_rate'] === null ? null : round((float) $data['commission_rate'], 2);
            if ((string) $rate !== (string) $o->commission_rate) {
                $o->update(['commission_rate' => $rate]);
                AuditLog::record('organizer.commission', $o, ['rate' => $rate]);
                $message ??= __('admin.organizers.commission_saved');
            }
        }

        $payload = $this->show($o->id)->getData(true);

        return response()->json([...$payload, 'message' => $message ?? __('admin.saved')]);
    }

    private function row(Organizer $o, ?object $sales): array
    {
        return [
            'id' => $o->id,
            'name' => $o->name,
            'slug' => $o->slug,
            'logo_url' => $o->logo_path ? Storage::disk('public')->url($o->logo_path) : null,
            'email' => $o->email ?: $o->user?->email,
            'phone' => $o->phone ?: $o->user?->phone,
            'city' => $o->city,
            'contact' => $o->user?->name,
            'status' => $o->status,
            'status_note' => $o->status_note,
            'commission_rate' => $o->commission_rate !== null ? (float) $o->commission_rate : null,
            'effective_rate' => $o->effectiveCommissionRate(),
            'events' => (int) ($o->events_count ?? $o->events()->count()),
            'published' => (int) ($o->published_count ?? $o->events()->where('status', 'published')->count()),
            'gross' => (int) ($sales->gross ?? 0),
            'commission' => (int) ($sales->commission ?? 0),
            'verified_at' => $o->verified_at?->toIso8601String(),
            'created_at' => $o->created_at->toIso8601String(),
        ];
    }
}
